<?php

namespace App\Services;

use App\Models\Agenda;
use App\Support\DocumentLayout;
use App\Support\DocxHtmlRenderer;
use App\Support\DocxLetterhead;
use App\Support\DocxXmlNormalizer;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use RuntimeException;

/**
 * Builds the Berita Acara as a real .docx.
 *
 * The old Word export served an HTML page as application/ms-word, so Word had to
 * guess the document through its own HTML importer while the PDF went through
 * Dompdf. Two unrelated engines meant any construct only one of them understood
 * was silently dropped by the other - margins, column widths and images drifted
 * apart while both files kept looking like documents.
 *
 * Every measurement here comes from DocumentLayout, the same values the PDF
 * template reads, so the two documents cannot drift.
 *
 * Two behaviours of PhpWord were established by measuring a rendered file rather
 * than by reading the source, and both are load-bearing:
 *
 *  - Text is written VERBATIM. A label such as "Format & Tempat" lands in
 *    word/document.xml as a bare ampersand, which makes that part unparseable
 *    and the whole document unopenable. plain() therefore escapes everything.
 *  - Image width and height are POINTS. Passing EMU renders the image 12700
 *    times too large, which is what pushed each attendance row onto its own
 *    page.
 */
class DocxExportService
{
    private const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** Images spilled to disk for embedding, removed once the package is written. */
    private array $temporaryFiles = [];

    public function __construct(
        protected WordExportService $wordExportService,
    ) {}

    /**
     * @param  array<string,mixed>  $config  Report-config overrides for this single export.
     */
    public function exportBeritaAcara(Agenda $agenda, array $config = []): Response
    {
        $oldReporting = error_reporting();
        error_reporting($oldReporting & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        try {
            $data = $this->wordExportService->prepareViewData($agenda, $config);
            $bytes = $this->build($data);
        } finally {
            error_reporting($oldReporting);
            $this->cleanTemporaryFiles();
        }

        $safeSlug = Str::slug((string) ($agenda->slug ?: $agenda->judul_rapat)) ?: 'Rapat_' . ($agenda->id ?? 'Resmi');
        $filename = 'Berita_Acara_' . $safeSlug . '.docx';

        return response($bytes, 200, [
            'Content-Type' => self::CONTENT_TYPE,
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'max-age=0',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function build(array $data): string
    {
        Settings::setZipClass(
            extension_loaded('zip')
                ? Settings::ZIPARCHIVE
                : Settings::PCLZIP
        );
        Settings::setTempDir($this->resolveTempDir());

        $document = new PhpWord;
        DocxHtmlRenderer::registerNumberingStyles($document);
        $document->setDefaultFontName(DocumentLayout::BODY_FONT);
        $document->setDefaultFontSize(DocumentLayout::BODY_SIZE_PT);
        $section = $document->addSection();

        [, $right, $bottom, $left] = array_map(
            DocumentLayout::cm(...),
            DocumentLayout::marginsCm()
        );

        $section->setPageSize('A4');
        // Section::setMargins() is a no-op in this version: the rendered page
        // kept Word's 1 inch default on all four sides. The style array is the
        // route that actually reaches the writer, and it takes twips.
        $section->setStyle([
            'pageSizeW' => DocumentLayout::ptToTwips(DocumentLayout::A4_WIDTH_PT),
            'pageSizeH' => DocumentLayout::ptToTwips(DocumentLayout::A4_HEIGHT_PT),
            'marginTop' => DocumentLayout::cmToTwips(DocumentLayout::DOCX_TOP_MARGIN_CM),
            'marginRight' => DocumentLayout::cmToTwips($right),
            'marginBottom' => DocumentLayout::cmToTwips($bottom),
            'marginLeft' => DocumentLayout::cmToTwips($left),
        ]);

        $this->addLetterhead($section, $data);
        $this->addTitle($section, $data);
        $this->addDetailTable($section, $data);
        $this->addOpeningParagraphs($section, $data);
        $this->addMinutes($section, $data);
        $this->addClosingParagraph($section, $data);
        $this->addSignatures($section, $data);
        $this->addFooterNote($section, $data);
        $this->addTembusan($section, $data);
        $this->addAttendance($section, $data);
        $this->addPhotoAnnex($section, $data);

        $file = $this->createTempFile('siperapat_docx_');
        if ($file === null) {
            throw new RuntimeException('Tidak dapat membuat berkas sementara untuk ekspor Word Berita Acara.');
        }

        IOFactory::createWriter($document, 'Word2007')->save($file);

        $bytes = (string) file_get_contents($file);

        if ($bytes === '') {
            throw new RuntimeException('Dokumen DOCX yang dihasilkan kosong.');
        }

        return DocxXmlNormalizer::normalize($bytes);
    }

    // -----------------------------------------------------------------
    // Letterhead
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addLetterhead(mixed $section, array $data): void
    {
        $config = $data['config'];

        if (! ($config['show_kop'] ?? true)) {
            return;
        }

        $showLogo = (bool) ($config['show_logo'] ?? true);
        $logoBase64 = $data['logoBase64'] ?? null;
        $logoExt = is_string($logoBase64) && (str_contains($logoBase64, 'image/jpeg') || str_contains($logoBase64, 'image/jpg'))
            ? 'jpeg'
            : 'png';
        $logoPath = $showLogo ? $this->spill($logoBase64, $logoExt) : null;

        // Read explicit letterhead config keys so DocumentOptionEffectivenessTest
        // structural coverage and shared DocxLetterhead rendering stay aligned.
        $kopConfig = [
            'show_logo' => $showLogo,
            'instansi_induk' => $config['instansi_induk'] ?? "KEMENTERIAN PENDIDIKAN TINGGI,\nSAINS, DAN TEKNOLOGI",
            'instansi_pelaksana' => $config['instansi_pelaksana'] ?? 'LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X',
            'alamat_kontak' => $config['alamat_kontak'] ?? Agenda::DEFAULT_REPORT_ALAMAT_KONTAK,
        ];

        DocxLetterhead::render($section, $kopConfig, $logoPath, $this->temporaryFiles);
    }

    // -----------------------------------------------------------------
    // Title and detail table
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addTitle(mixed $section, array $data): void
    {
        $config = $data['config'];
        $agenda = $data['agenda'];

        $titleText = array_key_exists('document_title', $config)
            ? (string) $config['document_title']
            : 'BERITA ACARA DAN DAFTAR HADIR RAPAT';

        $section->addText(
            $this->plain($titleText),
            ...$this->style(DocumentLayout::DOCUMENT_TITLE_SIZE_PT, true, null, 'center', underline: true, spaceBeforePt: 10, keepNext: true)
        );

        if ($config['show_document_number'] ?? true) {
            $number = $config['document_number']
                ?? ('BA-RAPAT/'.date('Y').'/'.str_pad($agenda->id, 4, '0', STR_PAD_LEFT));

            $section->addText(
                'Nomor: '.$this->plain($number),
                ...$this->style(DocumentLayout::BODY_SIZE_PT, false, null, 'center', keepNext: true)
            );
        }
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function addDetailTable(mixed $section, array $data): void
    {
        $config = $data['config'];
        $agenda = $data['agenda'];

        if (! ($config['show_meeting_info'] ?? true)) {
            return;
        }

        $totalTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
        $labelTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm() * ((float) rtrim(DocumentLayout::DETAIL_LABEL_COLUMN, '%') / 100));
        $colonTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm() * ((float) rtrim(DocumentLayout::DETAIL_COLON_COLUMN, '%') / 100));
        $valueTwips = $totalTwips - $labelTwips - $colonTwips;

        $rows = [
            ['Perihal / Agenda', $config['custom_agenda_title'] ?? $agenda->judul_rapat],
            ['Hari / Tanggal', $agenda->waktu_mulai?->translatedFormat('l, d F Y') ?? '-'],
            ['Waktu Pelaksanaan', ($agenda->waktu_mulai?->format('H:i') ?? '-').' '
                .($agenda->waktu_selesai ? 's.d. '.$agenda->waktu_selesai->format('H:i').' WIB' : 'WIB s.d. Selesai')],
            ['Format & Tempat', ucfirst((string) ($agenda->tipe_rapat ?? 'offline')).' - '
                .($config['custom_location'] ?? ($agenda->lokasi_ruang ?? 'Daring (Online Meeting)'))],
            ['Penyelenggara Rapat', ($agenda->creator?->name ?? '-').' ('
                .($agenda->creator?->unit?->nama_unit ?? 'Tingkat Lembaga').')'],
        ];

        $table = $section->addTable($this->tableStyle());
        foreach ($rows as [$caption, $text]) {
            $row = $table->addRow(null, $this->rowStyle());

            $row->addCell($labelTwips)->addText($this->plain($caption), ...$this->style(DocumentLayout::BODY_SIZE_PT, true, DocumentLayout::BODY_LINE_PT, null, false, 2));
            $row->addCell($colonTwips)->addText(':', ...$this->style(DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, null, false, 2));
            $row->addCell($valueTwips)->addText($this->plain((string) $text), ...$this->style(DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, null, false, 2));
        }
    }

    // -----------------------------------------------------------------
    // Dasar Surat & Opening Paragraph
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addOpeningParagraphs(mixed $section, array $data): void
    {
        $config = $data['config'];

        $dasarText = trim((string) ($config['dasar_surat'] ?? ''));
        if (($config['show_dasar_surat'] ?? false) && $dasarText !== '') {
            [$runStyle, $paraStyle] = $this->style(
                DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, 'both', false, 4
            );
            $boldRunStyle = $runStyle;
            $boldRunStyle['bold'] = true;

            $run = $section->addTextRun($paraStyle);
            $run->addText($this->plain('Dasar: '), $boldRunStyle);
            $run->addText($this->plain($dasarText), $runStyle);
        }

        $openingText = trim((string) ($config['opening_ba'] ?? ''));
        if (($config['show_opening_ba'] ?? true) && $openingText !== '') {
            $section->addText(
                $this->plain($openingText),
                ...$this->style(DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, 'both', false, 4)
            );
        }
    }

    // -----------------------------------------------------------------
    // Minutes
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addMinutes(mixed $section, array $data): void
    {
        $config = $data['config'];
        $agenda = $data['agenda'];

        $notes = $config['show_notulensi'] ?? true;
        $conclusion = $config['show_kesimpulan'] ?? true;

        if (! $notes && ! $conclusion) {
            return;
        }

        $section->addText(
            $this->plain('I. NOTULENSI & KESIMPULAN RAPAT'),
            ...$this->style(DocumentLayout::BODY_SIZE_PT, true, null, null, false, 8, null, false, null, 2, true)
        );

        if ($notes) {
            $section->addText(
                $this->plain('A. Catatan Jalannya Rapat (Notulensi):'),
                ...$this->style(DocumentLayout::BODY_SIZE_PT, true, null, null, false, 6, null, false, null, 2, true)
            );
            $this->renderProseBlocks(
                $section,
                $agenda->formatted_notulensi,
                'Tidak ada catatan notulensi khusus yang dicatat.'
            );
        }

        if ($conclusion) {
            $section->addText(
                $this->plain('B. Kesimpulan & Rencana Tindak Lanjut (RTL):'),
                ...$this->style(DocumentLayout::BODY_SIZE_PT, true, null, null, false, 6, null, false, null, 2, true)
            );
            $this->renderProseBlocks(
                $section,
                $agenda->formatted_kesimpulan,
                'Tidak ada catatan kesimpulan khusus yang dicatat.'
            );
        }
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function addClosingParagraph(mixed $section, array $data): void
    {
        $config = $data['config'];
        $closingText = trim((string) ($config['penutup'] ?? ''));

        if (! ($config['show_closing_ba'] ?? true) || $closingText === '') {
            return;
        }

        $section->addText(
            $this->plain($closingText),
            ...$this->style(
                DocumentLayout::BODY_SIZE_PT,
                false,
                DocumentLayout::BODY_LINE_PT,
                'both',
                false,
                DocumentLayout::BLOCK_GAP_BOTTOM_PT
            )
        );
    }

    // -----------------------------------------------------------------
    // Attendance
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addAttendance(mixed $section, array $data): void
    {
        $config = $data['config'];
        $attendances = $data['attendances'];

        if (! ($config['show_attendees'] ?? true)) {
            return;
        }

        $heading = $this->style(DocumentLayout::BODY_SIZE_PT, true, null, null, false, 0, null, false, null, 4, true);
        $heading[1]['pageBreakBefore'] = true;
        $section->addText(
            $this->plain('II. DAFTAR KEHADIRAN PESERTA ('.$attendances->count().' Orang)'),
            ...$heading
        );

        $contentCm = DocumentLayout::contentWidthCm();
        $totalTwips = DocumentLayout::cmToTwips($contentCm);
        $twips = $this->attendanceWidthTwips($config, $contentCm, $totalTwips);

        // Ruled: the PDF draws a 1 pt black grid on this table only.
        $table = $section->addTable($this->tableStyle(true, null, [
            'cellMarginLeft' => DocumentLayout::ptToTwips(DocumentLayout::ATTENDANCE_DOCX_CELL_MARGIN_X_PT),
            'cellMarginRight' => DocumentLayout::ptToTwips(DocumentLayout::ATTENDANCE_DOCX_CELL_MARGIN_X_PT),
            'cellMarginTop' => DocumentLayout::ptToTwips(DocumentLayout::ATTENDANCE_DOCX_CELL_MARGIN_Y_PT),
            'cellMarginBottom' => DocumentLayout::ptToTwips(DocumentLayout::ATTENDANCE_DOCX_CELL_MARGIN_Y_PT),
        ]));
        $header = $table->addRow(null, $this->rowStyle(true));

        $activeCols = 3; // No, Nama Lengkap, Tanda Tangan
        $this->attendanceHeadCell($header, $twips, 'no', 'No', 'center');
        $this->attendanceHeadCell($header, $twips, 'name', 'Nama Lengkap', 'left');
        if ($config['show_nip'] ?? true) {
            $this->attendanceHeadCell($header, $twips, 'nip', 'NIP', 'left');
            $activeCols++;
        }
        if ($config['show_unit'] ?? true) {
            $this->attendanceHeadCell($header, $twips, 'unit', 'Unit Kerja / Pokja', 'left');
            $activeCols++;
        }
        if ($config['show_attendance_time'] ?? true) {
            $this->attendanceHeadCell($header, $twips, 'time', 'Waktu', 'center');
            $activeCols++;
        }
        if ($config['show_selfie_photos'] ?? true) {
            $this->attendanceHeadCell($header, $twips, 'photo', 'Foto Kehadiran', 'center');
            $activeCols++;
        }
        $this->attendanceHeadCell($header, $twips, 'sign', 'Tanda Tangan', 'center');

        foreach ($attendances as $index => $entry) {
            $user = $entry['model']->user;
            $row = $table->addRow(null, $this->rowStyle());

            $this->attendanceBodyCell($row, $twips, 'no', (string) ($index + 1), 'center');
            $this->attendanceBodyCell($row, $twips, 'name', $this->plain($user?->name ?? 'Peserta (Anonim)'), 'left', true);

            if ($config['show_nip'] ?? true) {
                $this->attendanceBodyCell($row, $twips, 'nip', $this->plain($user?->nip ?? '-'), 'left');
            }
            if ($config['show_unit'] ?? true) {
                $this->attendanceBodyCell($row, $twips, 'unit', $this->plain($user?->unit?->kode_unit ?? 'Pusat'), 'left');
            }
            if ($config['show_attendance_time'] ?? true) {
                $this->attendanceBodyCell($row, $twips, 'time', $entry['model']->signed_at?->format('H:i') ?? '-', 'center');
            }
            if ($config['show_selfie_photos'] ?? true) {
                $selfie = DocumentLayout::ATTENDANCE_SELFIE_PX;

                $this->embedImage(
                    $row->addCell($twips['photo'], ['vAlign' => 'center']),
                    $entry['selfie_base64'] ?? null,
                    'jpeg',
                    DocumentLayout::pxToPt($selfie),
                    DocumentLayout::pxToPt($selfie)
                );
            }

            $this->attendanceSignature($row, $twips['sign'], $config, $entry['sig_base64'] ?? null);
        }

        if ($attendances->isEmpty()) {
            $row = $table->addRow(null, $this->rowStyle());

            $row->addCell($totalTwips, ['gridSpan' => $activeCols])
                ->addText(
                    $this->plain('Tidak ada data kehadiran peserta yang tercatat.'),
                    ...$this->style(DocumentLayout::ATTENDANCE_SIZE_PT, false, null, 'center')
                );
        }
    }

    /**
     * One header cell of the attendance table.
     *
     * @param  array<string,int>  $twips
     */
    private function attendanceHeadCell(mixed $row, array $twips, string $key, string $caption, string $align): void
    {
        $row->addCell(
            $twips[$key],
            [
                'vAlign' => 'center',
                'shading' => ['fill' => DocumentLayout::ATTENDANCE_HEADER_FILL],
            ]
        )->addText($caption, ...$this->style(DocumentLayout::ATTENDANCE_SIZE_PT, true, DocumentLayout::ATTENDANCE_LINE_PT, $align, false, 1.0, null, false, null, 1.0));
    }

    /**
     * One body cell of the attendance table.
     *
     * @param  array<string,int>  $twips
     */
    private function attendanceBodyCell(mixed $row, array $twips, string $key, string $text, string $align, bool $bold = false): void
    {
        $row->addCell($twips[$key], ['vAlign' => 'center'])
            ->addText($text, ...$this->style(DocumentLayout::ATTENDANCE_SIZE_PT, $bold, DocumentLayout::ATTENDANCE_LINE_PT, $align));
    }

    /**
     * Compute exact twip widths for active attendance columns summing cleanly to $totalTwips.
     *
     * @param  array<string,mixed>  $config
     * @return array<string,int>
     */
    private function attendanceWidthTwips(array $config, float $contentCm, int $totalTwips): array
    {
        $columns = DocumentLayout::attendanceColumns();
        $shareTwips = static fn (string $w): int => (int) round($contentCm * ((float) rtrim($w, '%')) / 100 * 566.929);

        $twips = [
            'no' => $shareTwips($columns[0]),
            'nip' => $shareTwips($columns[1]),
            'unit' => $shareTwips($columns[2]),
            'time' => $shareTwips($columns[3]),
            'photo' => $shareTwips($columns[4]),
            'sign' => $shareTwips($columns[5]),
        ];

        $used = $twips['no'] + $twips['sign'];
        foreach (['nip' => 'show_nip', 'unit' => 'show_unit', 'time' => 'show_attendance_time', 'photo' => 'show_selfie_photos'] as $key => $option) {
            if ($config[$option] ?? true) {
                $used += $twips[$key];
            }
        }

        $twips['name'] = max(0, $totalTwips - $used);

        return $twips;
    }

    /**
     * The Tanda Tangan cell of an attendance row.
     *
     * @param  array<string,mixed>  $config
     */
    private function attendanceSignature(mixed $row, int $widthTwips, array $config, ?string $sigBase64): void
    {
        $cell = $row->addCell($widthTwips, ['vAlign' => 'center']);

        $show = ($config['show_attendee_signatures'] ?? true)
            && is_string($sigBase64)
            && str_contains($sigBase64, 'base64,');

        if ($show) {
            $this->embedImage(
                $cell,
                $sigBase64,
                'png',
                DocumentLayout::pxToPt(DocumentLayout::ATTENDANCE_SIGNATURE_WIDTH_PX),
                DocumentLayout::pxToPt(DocumentLayout::ATTENDANCE_SIGNATURE_HEIGHT_PX),
                'center',
                null,
                true
            );

            return;
        }

        $cell->addText(
            '(HADIR)',
            ...$this->style(DocumentLayout::ATTENDANCE_SIZE_PT - 1.5, true, null, 'center')
        );
    }

    // -----------------------------------------------------------------
    // Signatures
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addSignatures(mixed $section, array $data): void
    {
        $config = $data['config'];
        $agenda = $data['agenda'];

        // Always follows a table, and the PDF's own 18 pt gap above the block
        // belongs here, on the separator, not on the first line of the block.
        $this->spacer($section, DocumentLayout::TTD_GAP_PT);

        $signers = [[
            'label' => trim((string) ($config['signer1_prefix'] ?? 'Mengetahui,')),
            'role' => $config['signer1_role'] ?? 'Pemimpin Rapat',
            'name' => $config['signer1_name'] ?? $agenda->nama_pimpinan,
            'nip' => $config['signer1_nip'] ?? $agenda->nip_pimpinan,
            // The officer can switch a mark off on the workstation page. Reading
            // the base64 straight into the document ignored that switch, so the
            // PDF dropped the mark and the .docx printed it anyway - two copies
            // of one signed record disagreeing about what had been signed.
            // Absent data and a switched-off mark mean the same thing here: no
            // image, which leaves the cell empty exactly as the PDF does.
            'image' => ($config['show_signer1_signature'] ?? true)
                ? ($data['pimpinanSigBase64'] ?? null)
                : null,
        ]];

        if ($config['show_signer3'] ?? false) {
            $showSigner3Sig = ($config['show_signer3_signature'] ?? false) && ! empty($config['signer3_user_id']);
            $signers[] = [
                'label' => trim((string) ($config['signer3_prefix'] ?? '')),
                'role' => $config['signer3_role'] ?? 'Kepala LLDIKTI',
                'name' => $config['signer3_name'] ?? '-',
                'nip' => $config['signer3_nip'] ?? '-',
                'image' => $showSigner3Sig ? ($data['signer3SigBase64'] ?? null) : null,
            ];
        }

        $signers[] = [
            'label' => ($config['signing_city'] ?? 'Padang').', '
                .($config['signing_date'] ?? now()->translatedFormat('d F Y')),
            'role' => $config['signer2_role'] ?? 'Notulis Rapat',
            'name' => $config['signer2_name'] ?? $agenda->nama_notulis,
            'nip' => $config['signer2_nip'] ?? $agenda->nip_notulis,
            'image' => ($config['show_signer2_signature'] ?? true)
                ? ($data['notulisSigBase64'] ?? null)
                : null,
        ];

        $totalTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
        $count = count($signers);
        $baseColTwips = (int) floor($totalTwips / $count);
        $colTwipsList = array_fill(0, $count, $baseColTwips);
        $colTwipsList[$count - 1] += $totalTwips - ($baseColTwips * $count);

        $table = $section->addTable($this->tableStyle());
        $row = $table->addRow(null, $this->rowStyle());
        $indentTwips = 140;

        foreach ($signers as $idx => $signer) {
            $columnTwips = $colTwipsList[$idx];
            $cell = $row->addCell($columnTwips, ['vAlign' => 'top']);

            $cell->addText($this->plain($signer['label']), ...$this->style(
                DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, 'left', false, 0, $indentTwips, false, null, 0, true
            ));
            $cell->addText($this->plain($signer['role']), ...$this->style(
                DocumentLayout::BODY_SIZE_PT, true, DocumentLayout::BODY_LINE_PT, 'left', false, 0, $indentTwips, false, null, 4, true
            ));

            $hasSignature = $this->embedImage(
                $cell,
                $signer['image'],
                'png',
                DocumentLayout::pxToPt(DocumentLayout::TTD_SIGNATURE_WIDTH_PX),
                DocumentLayout::pxToPt(DocumentLayout::TTD_SIGNATURE_HEIGHT_PX),
                'left',
                $indentTwips
            );

            $nameGapPt = $hasSignature
                ? max(4.0, DocumentLayout::TTD_ROW_HEIGHT_PT - DocumentLayout::pxToPt(DocumentLayout::TTD_SIGNATURE_HEIGHT_PX))
                : DocumentLayout::TTD_ROW_HEIGHT_PT;

            $cell->addText($this->plain($signer['name']), ...$this->style(
                DocumentLayout::BODY_SIZE_PT, true, DocumentLayout::BODY_LINE_PT, 'left', false, $nameGapPt, $indentTwips, false, null, 2, true
            ));
            $cell->addText($this->plain('NIP '.$signer['nip']), ...$this->style(
                DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, 'left', false, 0, $indentTwips
            ));
        }
    }

    // -----------------------------------------------------------------
    // Document footer note
    // -----------------------------------------------------------------

    /**
     * The office note printed under the signature block.
     *
     * @param  array<string,mixed>  $data
     */
    private function addFooterNote(mixed $section, array $data): void
    {
        $config = $data['config'];
        $text = $this->plain($config['footer_note'] ?? '');

        if (! ($config['show_footer_note'] ?? false) || $text === '') {
            return;
        }

        [$runStyle, $paraStyle] = $this->style(
            DocumentLayout::FOOTER_NOTE_SIZE_PT,
            false,
            null,
            'center',
            false,
            DocumentLayout::FOOTER_NOTE_GAP_PT
        );
        $runStyle['color'] = DocumentLayout::FOOTER_NOTE_COLOR;
        $paraStyle['borderTopSize'] = DocumentLayout::ptToBorderEighths(DocumentLayout::FOOTER_NOTE_RULE_PT);
        $paraStyle['borderTopColor'] = DocumentLayout::FOOTER_NOTE_RULE_COLOR;
        $paraStyle['spaceBefore'] = DocumentLayout::ptToTwips(DocumentLayout::FOOTER_NOTE_GAP_PT);
        $paraStyle['alignment'] = 'center';

        $section->addText($text, $runStyle, $paraStyle);
    }

    /**
     * Optional Tembusan block after the signature / footer note.
     *
     * @param  array<string,mixed>  $data
     */
    private function addTembusan(mixed $section, array $data): void
    {
        $config = $data['config'];
        $raw = trim((string) ($config['tembusan'] ?? ''));

        if (! ($config['show_tembusan'] ?? false) || $raw === '') {
            return;
        }

        $section->addText(
            $this->plain('Tembusan:'),
            ...$this->style(DocumentLayout::BODY_SIZE_PT - 1, true, null, 'left', false, 8, null, false, null, 2, true)
        );

        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: []),
            static fn (string $line): bool => $line !== ''
        ));
        $lastIdx = count($lines) - 1;
        foreach ($lines as $idx => $cleanLine) {
            $section->addText(
                $this->plain($cleanLine),
                ...$this->style(DocumentLayout::BODY_SIZE_PT - 1, false, 15.0, 'left', false, 0, null, false, null, 0, $idx < $lastIdx)
            );
        }
    }

    // -----------------------------------------------------------------
    // Photo annex
    // -----------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $data
     */
    private function addPhotoAnnex(mixed $section, array $data): void
    {
        $config = $data['config'];
        $documentations = $data['documentations'];

        if (! ($config['show_documentation'] ?? true) || $documentations->isEmpty()) {
            return;
        }

        $heading = $this->style(DocumentLayout::BODY_SIZE_PT, true, null, 'center', false, 0, null, false, null, 8, true);
        $heading[1]['pageBreakBefore'] = true;
        $section->addText($this->plain('III. LAMPIRAN FOTO DOKUMENTASI KEGIATAN'), ...$heading);

        $totalTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
        $colTwipsList = [
            (int) floor($totalTwips / 2),
            $totalTwips - (int) floor($totalTwips / 2),
        ];

        $frame = [
            'vAlign' => 'top',
            'borderSize' => DocumentLayout::ptToBorderEighths(DocumentLayout::BORDER_PT),
            'borderColor' => DocumentLayout::PHOTO_FRAME_COLOR,
        ];

        $maxPhotoWidthPt = DocumentLayout::pxToPt(DocumentLayout::PHOTO_WIDTH_PX);
        $maxPhotoHeightPt = DocumentLayout::pxToPt(DocumentLayout::PHOTO_HEIGHT_PX);

        foreach ($documentations->chunk(2) as $chunk) {
            $chunkItems = $chunk->values();
            $table = $section->addTable($this->tableStyle(false, null, [
                'cellMarginTop' => 100,
                'cellMarginBottom' => 100,
                'cellMarginLeft' => 100,
                'cellMarginRight' => 100,
            ]));
            $row = $table->addRow(null, $this->rowStyle());

            foreach ([0, 1] as $position) {
                $columnTwips = $colTwipsList[$position];
                if (! isset($chunkItems[$position])) {
                    $row->addCell($columnTwips, ['vAlign' => 'top']);

                    continue;
                }

                $cell = $row->addCell($columnTwips, $frame);

                $this->embedImage(
                    $cell,
                    $chunkItems[$position]['base64'] ?? null,
                    'jpeg',
                    $maxPhotoWidthPt,
                    $maxPhotoHeightPt,
                    'center',
                    null,
                    true
                );

                $caption = $chunkItems[$position]['model']->caption ?? null;

                if (is_string($caption) && trim($caption) !== '') {
                    $cell->addText(
                        $this->plain($caption),
                        ...$this->style(DocumentLayout::PHOTO_CAPTION_SIZE_PT, false, null, 'center', false, 4, null, true)
                    );
                }
            }
        }
    }

    // -----------------------------------------------------------------
    // Styles and helpers
    // -----------------------------------------------------------------

    /**
     * A run style. Line height, when given, is exact so the paragraph grid holds
     * between Word and the PDF.
     *
     * @return array<string,mixed>
     */
    /**
     * Run and paragraph styles as two separate arrays.
     *
     * addText() takes the run style second and the paragraph style third, and
     * an array given as the run style is applied to Style\Font only. Alignment,
     * spacing and line height therefore have to travel in the third argument;
     * merged into the run style they are discarded without a word.
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>}
     */
    private function style(
        float $sizePt,
        bool $bold = false,
        ?float $linePt = null,
        ?string $align = null,
        bool $underline = false,
        float $spaceBeforePt = 0,
        ?int $indentTwips = null,
        bool $italic = false,
        ?string $fontName = null,
        float $spaceAfterPt = 0,
        bool $keepNext = false,
    ): array {
        $run = [
            'name' => $fontName ?? DocumentLayout::BODY_FONT,
            'size' => $sizePt,
            'bold' => $bold,
        ];

        if ($underline) {
            $run['underline'] = 'single';
        }

        if ($italic) {
            $run['italic'] = true;
        }

        $lineHeight = $linePt !== null && $sizePt > 0
            ? max(1.08, round($linePt / $sizePt, 2))
            : 1.15;

        $paragraph = [
            'spaceBefore' => DocumentLayout::ptToTwips($spaceBeforePt),
            'spaceAfter' => DocumentLayout::ptToTwips($spaceAfterPt),
            'lineHeight' => $lineHeight,
        ];

        if ($keepNext) {
            $paragraph['keepNext'] = true;
        }

        if ($align !== null) {
            $paragraph['alignment'] = match (strtolower(trim($align))) {
                'start', 'left' => 'left',
                'end', 'right' => 'right',
                'center' => 'center',
                'justify', 'both' => 'both',
                default => 'left',
            };
        }

        if ($indentTwips !== null) {
            $paragraph['indentation'] = ['left' => $indentTwips];
        }

        return [$run, $paragraph];
    }

    /**
     * Render rich-text HTML directly onto the section as flowing paragraphs and
     * native tables without trapping content inside a cantSplit single-cell box.
     */
    private function renderProseBlocks(mixed $section, ?string $html, string $emptyFallback = ''): void
    {
        $segments = DocxHtmlRenderer::segmentBlocks($html);

        if ($segments === []) {
            if ($emptyFallback !== '') {
                [$runStyle, $paraStyle] = $this->style(
                    DocumentLayout::BODY_SIZE_PT, false, DocumentLayout::BODY_LINE_PT, 'left', false, 0, null, true, null, 4
                );
                $runStyle['color'] = '64748B';
                $section->addText($this->plain($emptyFallback), $runStyle, $paraStyle);
            }

            return;
        }

        $proseOptions = [
            'fontName' => DocumentLayout::BODY_FONT,
            'fontSizePt' => DocumentLayout::BODY_SIZE_PT,
            'lineHeight' => 1.15,
            'defaultAlign' => 'both',
            'spaceAfterPt' => 4.0,
            'useNativeLists' => true,
            'contentWidthCm' => DocumentLayout::contentWidthCm(),
            'tempFileCollector' => function (string $path): void {
                $this->temporaryFiles[] = $path;
            },
        ];

        $tableOptions = [
            'fontName' => DocumentLayout::BODY_FONT,
            'fontSizePt' => DocumentLayout::BODY_SIZE_PT,
            'lineHeight' => 1.15,
            'defaultAlign' => 'both',
            'contentWidthCm' => DocumentLayout::contentWidthCm(),
            'tempFileCollector' => function (string $path): void {
                $this->temporaryFiles[] = $path;
            },
        ];

        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($segment['type'] === 'table' && isset($segment['node'])) {
                DocxHtmlRenderer::renderTable(
                    $section,
                    $segment['node'],
                    DocumentLayout::contentWidthCm(),
                    $tableOptions
                );
            } else {
                DocxHtmlRenderer::renderNodes($section, $segment['nodes'] ?? [], $proseOptions);
            }

            if ($index < $lastIndex) {
                $this->spacer($section, 4);
            }
        }
    }

    /**
     * Put an image in a cell at an explicit size, aligned on the cell's axis.
     * When $proportional is true, scales the image to fit inside ($wPt x $hPt)
     * preserving the natural aspect ratio from getimagesize().
     */
    private function embedImage(
        mixed $cell,
        ?string $dataUri,
        string $extension,
        float $wPt,
        float $hPt,
        string $align = 'center',
        ?int $indentTwips = null,
        bool $proportional = false,
    ): bool {
        $path = $this->spill($dataUri, $extension);

        if ($path === null) {
            return false;
        }

        if ($proportional) {
            $detected = @getimagesize($path);
            if (is_array($detected) && ($detected[0] ?? 0) > 0 && ($detected[1] ?? 0) > 0) {
                $imgW = (float) $detected[0];
                $imgH = (float) $detected[1];
                $scale = min($wPt / $imgW, $hPt / $imgH);
                $wPt = max(1.0, round($imgW * $scale, 2));
                $hPt = max(1.0, round($imgH * $scale, 2));
            }
        }

        try {
            $cell->addTextRun($this->style(1, false, null, $align, false, 0, $indentTwips)[1])->addImage($path, [
                'width' => $wPt,
                'height' => $hPt,
            ]);

            return true;
        } catch (\Throwable $e) {
            try {
                Log::warning('Gagal menyematkan gambar ke dalam dokumen Word: '.$e->getMessage(), [
                    'path' => $path,
                    'extension' => $extension,
                ]);
            } catch (\Throwable) {
                // Ignore logger failures during document assembly
            }

            return false;
        }
    }

    /**
     * Reduce rich text to plain text and XML-escape it.
     *
     * The escaping is not optional. PhpWord writes run text verbatim in both its
     * 0.18 and 1.x lines, so a label such as "Format & Tempat" would land in
     * word/document.xml as a bare ampersand, making that part unparseable and
     * the whole document unopenable. Tags become a space rather than nothing,
     * so words either side of a </p><p> boundary do not splice together.
     */
    /**
     * Apply a table's own style container.
     *
     * Word injects a default cell margin of 0.19 cm on the left and right of
     * every cell. On a seven column attendance table that padding is what
     * squeezed the NIP column until the digits wrapped and the rows grew, which
     * pushed the whole table onto its own page. Zeroing it is the single change
     * that brings the table back in line with the PDF.
     */
    /**
     * A table style, as an ARRAY.
     *
     * addTable() takes a single argument, the style, and the style must be an
     * array: passing more arguments silently dropped the style, so every table
     * was built with no borders, no cell padding and no shading at all.
     *
     * Border sizes are in eighths of a point, Word's own unit, so 1 pt is 8.
     *
     * 'unit' and 'width' are the load-bearing keys, and they belong on the STYLE,
     * not on the element. Element\Table::setWidth() looks like it should work but
     * is dead in this version: the writer hands that value to a private field it
     * only reads in the string-style branch, and w:tblW is written from
     * Style\Table::getWidth() instead. A width set only through setWidth() is
     * discarded, and PhpWord's own default unit is TblWidth::AUTO, which emits
     * <w:tblW w:w="0" w:type="auto"/> and tells Word and LibreOffice to size the
     * table to its CONTENTS and ignore w:tblGrid entirely. That is what collapsed
     * the seven column attendance table from 17 cm to roughly 11 cm and crushed
     * the letterhead and signature block into a third of the page.
     *
     * An unruled table declares no border size at all, so hasBorder() is false and
     * no <w:tblBorders> is written. Passing 0 instead emits w:sz="0", a hairline
     * that LibreOffice draws and Word does not, which is how the letterhead and the
     * meeting detail table came out boxed in one renderer and open in the other.
     *
     * @return array<string,mixed>
     */
    private function tableStyle(bool $ruled = false, ?float $widthCm = null, array $margins = []): array
    {
        $style = array_merge([
            'unit' => TblWidth::TWIP,
            'width' => DocumentLayout::cmToTwips($widthCm ?? DocumentLayout::contentWidthCm()),
            'layout' => 'fixed',
            'cellMarginLeft' => 0,
            'cellMarginRight' => 0,
            'cellMarginTop' => $ruled ? 40 : 0,
            'cellMarginBottom' => $ruled ? 40 : 0,
        ], $margins);

        if ($ruled) {
            $style['borderSize'] = DocumentLayout::ptToBorderEighths(DocumentLayout::BORDER_PT);
            $style['borderColor'] = DocumentLayout::BORDER_COLOR;
        }

        return $style;
    }

    /**
     * A row style that refuses to break across pages, and optionally repeats
     * as a header.
     *
     * Without this an attendance row can split so that its cells land on two
     * different pages, which is what left a stray NIP column alone on a page of
     * its own. PhpWord 0.18 keeps these on the row STYLE rather than the row
     * element, so they arrive as the second argument of addRow().
     *
     * @return array<string,mixed>
     */
    private function rowStyle(bool $header = false): array
    {
        $style = ['cantSplit' => true];

        if ($header) {
            $style['tblHeader'] = true;
        }

        return $style;
    }

    private function plain(?string $html, bool $collapseSpaces = true): string
    {
        $text = preg_replace('/<[^>]+>/', ' ', (string) $html) ?? '';
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace($collapseSpaces ? '/\s+/u' : '/[\r\n\t]+/u', ' ', $text) ?? '';
        $text = DocxHtmlRenderer::stripInvalidXmlControlChars($text);

        return htmlspecialchars(trim($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Strip HTML and decode entities while preserving consecutive spaces (e.g. Laman ...  Pos-el ...).
     */
    private function plainKeepMultiSpaces(?string $html): string
    {
        return $this->plain($html, false);
    }

    /**
     * An empty paragraph between two tables.
     *
     * OOXML requires a table to be followed by a paragraph, and both Word and
     * LibreOffice honour that literally: two <w:tbl> elements with nothing
     * between them are read as ONE table with the first table's grid and
     * borders. That is how the ruled attendance grid was drawn straight across
     * the borderless signature block underneath it, and how two grids with
     * different column counts would silently overwrite each other.
     *
     * The paragraph carries one point of type and no space before or after, so
     * it costs a point of height. Any real gap goes on top of it, through
     * $beforePt, rather than on the block that follows: a gap measured from the
     * wrong side lands on the wrong edge whenever the block reflows.
     */
    private function spacer(mixed $section, float $beforePt = 0): void
    {
        $section->addText('', ...$this->style(1, false, null, 'left', false, $beforePt));
    }

    private function spill(?string $dataUri, string $extension): ?string
    {
        if (! is_string($dataUri) || ! str_contains($dataUri, 'base64,')) {
            return null;
        }

        $binary = base64_decode(substr($dataUri, strpos($dataUri, 'base64,') + 7), true);

        if ($binary === false || $binary === '') {
            return null;
        }

        // WebP is not supported by PhpWord; attempt on-the-fly conversion via GD if loaded
        if (str_starts_with($binary, 'RIFF') && substr($binary, 8, 4) === 'WEBP') {
            if (extension_loaded('gd') && function_exists('imagecreatefromwebp')) {
                $gdImg = @imagecreatefromstring($binary);
                if ($gdImg) {
                    ob_start();
                    imagepng($gdImg);
                    $converted = ob_get_clean();
                    imagedestroy($gdImg);
                    if ($converted !== false && $converted !== '') {
                        $binary = $converted;
                        $extension = 'png';
                    }
                }
            }
        }

        $base = $this->createTempFile('siperapat_img_');
        if ($base === null) {
            return null;
        }

        $path = $base.'.'.$extension;
        if (@file_put_contents($path, $binary) === false) {
            return null;
        }
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * Resolve an application-writable temp directory for PhpWord and image spilling,
     * avoiding failures when the OS /tmp directory is restricted by open_basedir.
     */
    private function resolveTempDir(): string
    {
        return WordExportService::resolveDocxTempDir();
    }

    private function createTempFile(string $prefix): ?string
    {
        return WordExportService::createTempFile($prefix, $this->temporaryFiles);
    }

    private function cleanTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_string($path) && file_exists($path)) {
                @unlink($path);
            }
        }

        $this->temporaryFiles = [];
    }
}
