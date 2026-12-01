<?php

namespace App\Services;

use App\Models\Agenda;
use App\Support\DocumentLayout;
use App\Support\DocxHtmlRenderer;
use App\Support\DocxLetterhead;
use App\Support\DocxXmlNormalizer;
use App\Support\Html;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Element\Header;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use RuntimeException;

class SuratEdaranService
{
    public function __construct(
        protected DompdfRenderer $dompdfRenderer
    ) {}

    /**
     * Save or update digital circular letter / meeting invitation.
     *
     * Disk uploads happen BEFORE the DB transaction (with rollback cleanup), while
     * deleting superseded logos and rendering the cached Dompdf PDF run AFTER commit
     * so DB connections and room advisory locks are never held during PDF generation.
     */
    public function saveDigitalSurat(Agenda $agenda, array $data, ?Request $request = null, bool $generatePdf = true): Agenda
    {
        $resolved = $agenda->resolved_surat_edaran_config;
        $existingLogoPath = $resolved['custom_logo_path'] ?? null;
        $customLogoPath = $existingLogoPath;
        $newUploadedLogoPath = null;
        $oldLogoToDelete = null;

        if ($request?->boolean('reset_custom_logo')) {
            if ($existingLogoPath) {
                $oldLogoToDelete = $existingLogoPath;
            }
            $customLogoPath = null;
        } elseif ($request?->hasFile('custom_logo')) {
            $newUploadedLogoPath = $request->file('custom_logo')->store("agendas/{$agenda->id}/logos", 'public');
            $customLogoPath = $newUploadedLogoPath;
            if ($existingLogoPath && $existingLogoPath !== $newUploadedLogoPath) {
                $oldLogoToDelete = $existingLogoPath;
            }
        } elseif (! empty($data['custom_logo_path'])) {
            $customLogoPath = strip_tags((string) $data['custom_logo_path']);
        }

        try {
            $savedAgenda = DB::transaction(function () use ($agenda, $data, $resolved, $customLogoPath) {
                $config = [
                    'template_type' => in_array($data['template_type'] ?? 'undangan', ['undangan', 'edaran'], true)
                        ? $data['template_type']
                        : 'undangan',
                    'show_kop' => isset($data['show_kop']) ? (bool) $data['show_kop'] : ($resolved['show_kop'] ?? true),
                    'show_logo' => isset($data['show_logo']) ? (bool) $data['show_logo'] : ($resolved['show_logo'] ?? true),
                    'custom_logo_path' => $customLogoPath,
                    'instansi_induk' => strip_tags((string) ($data['instansi_induk'] ?? ($resolved['instansi_induk'] ?? "KEMENTERIAN PENDIDIKAN TINGGI,\nSAINS, DAN TEKNOLOGI"))),
                    'instansi_pelaksana' => strip_tags((string) ($data['instansi_pelaksana'] ?? ($resolved['instansi_pelaksana'] ?? 'LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X'))),
                    'alamat_kontak' => strip_tags((string) ($data['alamat_kontak'] ?? ($resolved['alamat_kontak'] ?? "Jalan Khatib Sulaiman Padang 25137\nTelepon (0751) 70567376\nLaman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id"))),
                    'nomor_surat' => strip_tags((string) ($data['nomor_surat'] ?? ($resolved['nomor_surat'] ?? ''))),
                    'sifat' => strip_tags((string) ($data['sifat'] ?? ($resolved['sifat'] ?? 'Biasa'))),
                    'lampiran' => strip_tags((string) ($data['lampiran'] ?? ($resolved['lampiran'] ?? '-'))),
                    'perihal' => strip_tags((string) ($data['perihal'] ?? ($resolved['perihal'] ?? ('Undangan Rapat '.$agenda->judul_rapat)))),
                    'tempat_surat' => strip_tags((string) ($data['tempat_surat'] ?? ($resolved['tempat_surat'] ?? 'Padang'))),
                    'tanggal_surat' => strip_tags((string) ($data['tanggal_surat'] ?? ($resolved['tanggal_surat'] ?? now()->translatedFormat('d F Y')))),
                    'tujuan_surat' => strip_tags((string) ($data['tujuan_surat'] ?? ($resolved['tujuan_surat'] ?? ''))),
                    'pembuka' => Html::sanitize((string) ($data['pembuka'] ?? ($resolved['pembuka'] ?? ''))),
                    'catatan' => Html::sanitize((string) ($data['catatan'] ?? ($resolved['catatan'] ?? ''))),
                    'penutup' => Html::sanitize((string) ($data['penutup'] ?? ($resolved['penutup'] ?? ''))),
                    'signer_role' => strip_tags((string) ($data['signer_role'] ?? ($resolved['signer_role'] ?? 'Kepala'))),
                    'signer_name' => strip_tags((string) ($data['signer_name'] ?? ($resolved['signer_name'] ?? 'Afdalisma'))),
                    'signer_nip' => strip_tags((string) ($data['signer_nip'] ?? ($resolved['signer_nip'] ?? '197012051992032002'))),
                    'signature_mode' => $signatureMode = $this->resolveSignatureModeFromInput($data, $resolved),
                    'show_signature' => $signatureMode !== 'blank',
                    'hari_tanggal_text' => strip_tags((string) ($data['hari_tanggal_text'] ?? ($resolved['hari_tanggal_text'] ?? ''))),
                    'pukul_text' => strip_tags((string) ($data['pukul_text'] ?? ($resolved['pukul_text'] ?? ''))),
                    'tempat_text' => strip_tags((string) ($data['tempat_text'] ?? ($resolved['tempat_text'] ?? ''))),
                    'acara_text' => strip_tags((string) ($data['acara_text'] ?? ($resolved['acara_text'] ?? ''))),
                    'tembusan' => strip_tags((string) ($data['tembusan'] ?? ($resolved['tembusan'] ?? ''))),
                    'show_lampiran' => isset($data['show_lampiran']) ? (bool) $data['show_lampiran'] : ($resolved['show_lampiran'] ?? false),
                    'lampiran_title' => trim(strip_tags((string) ($data['lampiran_title'] ?? ($resolved['lampiran_title'] ?? 'Daftar Undangan')))) ?: 'Daftar Undangan',
                    'lampiran_content' => Html::sanitize((string) ($data['lampiran_content'] ?? ($resolved['lampiran_content'] ?? ''))),
                ];

                $content = Html::sanitize((string) ($data['surat_edaran_content'] ?? $agenda->surat_edaran_content ?? ''));

                $agenda->update([
                    'surat_edaran_type' => 'digital',
                    'surat_edaran_content' => $content,
                    'surat_edaran_config' => $config,
                ]);
                $agenda->refresh();

                ActivityLogger::log(
                    type: 'UPDATE_AGENDA_CIRCULAR',
                    description: "Naskah surat dinas rapat '{$agenda->judul_rapat}' berhasil diperbarui.",
                    targetModel: Agenda::class,
                    targetId: $agenda->id
                );

                return $agenda;
            });
        } catch (\Throwable $e) {
            if ($newUploadedLogoPath && Storage::disk('public')->exists($newUploadedLogoPath)) {
                Storage::disk('public')->delete($newUploadedLogoPath);
            }

            throw $e;
        }

        if ($oldLogoToDelete && Storage::disk('public')->exists($oldLogoToDelete)) {
            Storage::disk('public')->delete($oldLogoToDelete);
        }

        // Auto-generate PDF outside the DB transaction for mobile & download compatibility
        if ($generatePdf) {
            $this->generateAndStorePdf($savedAgenda);
        }

        return $savedAgenda;
    }

    /**
     * Render the official HTML view for PDF generation or print.
     */
    public function renderHtml(Agenda $agenda): string
    {
        $config = $agenda->resolved_surat_edaran_config;

        $logoDataUri = null;
        $kopLogoSize = null;
        if (! empty($config['show_logo'])) {
            $customLogo = $config['custom_logo_path'] ?? null;
            if ($customLogo && Storage::disk('public')->exists($customLogo)) {
                $fullPath = Storage::disk('public')->path($customLogo);
                $logoDataUri = $this->fileToDataUri($fullPath);
                $dims = is_file($fullPath) ? @getimagesize($fullPath) : false;
                if (is_array($dims) && ($dims[0] ?? 0) > 0 && ($dims[1] ?? 0) > 0) {
                    $kopLogoSize = [(int) $dims[0], (int) $dims[1]];
                }
            } else {
                $bundled = public_path('images/tut-wuri-handayani-kop.png');
                if (is_file($bundled)) {
                    $logoDataUri = $this->fileToDataUri($bundled);
                    $dims = @getimagesize($bundled);
                    $kopLogoSize = (is_array($dims) && ($dims[0] ?? 0) > 0 && ($dims[1] ?? 0) > 0)
                        ? [(int) $dims[0], (int) $dims[1]]
                        : [520, 556];
                }
            }
        }

        return view('agendas.pdf.surat_edaran', [
            'agenda' => $agenda,
            'config' => $config,
            'logoDataUri' => $logoDataUri,
            'kopLogoSize' => $kopLogoSize,
            'eventDetails' => $this->resolveEventDetails($agenda, $config),
        ])->render();
    }

    /**
     * Render raw PDF bytes using Dompdf.
     */
    public function renderPdf(Agenda $agenda): string
    {
        $html = $this->renderHtml($agenda);

        return $this->dompdfRenderer->render($html, [
            'page_number_header' => true,
        ]);
    }

    /**
     * Alias for renderPdf() to maintain backward compatibility with mobile API endpoints.
     */
    public function generatePdf(Agenda $agenda): string
    {
        return $this->renderPdf($agenda);
    }

    /**
     * Generate PDF file and store it in storage/app/public/surat_edaran/
     */
    public function generateAndStorePdf(Agenda $agenda): ?string
    {
        try {
            $pdfBytes = $this->renderPdf($agenda);
            $relativePath = "surat_edaran/surat_digital_{$agenda->id}.pdf";

            Storage::disk('public')->put($relativePath, $pdfBytes);

            if ($agenda->surat_edaran_path !== $relativePath) {
                $agenda->update(['surat_edaran_path' => $relativePath]);
            }

            return $relativePath;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Return cached PDF bytes if up-to-date against template sources, otherwise render and cache fresh bytes.
     */
    public function resolveCachedOrFreshPdfBytes(Agenda $agenda): string
    {
        $pdfBytes = null;

        if ($agenda->is_surat_edaran_digital && $agenda->surat_edaran_path && Storage::disk('public')->exists($agenda->surat_edaran_path)) {
            $cachedMtime = Storage::disk('public')->lastModified($agenda->surat_edaran_path);
            $templateMtime = max(
                (int) @filemtime(resource_path('views/agendas/pdf/surat_edaran.blade.php')),
                (int) @filemtime(app_path('Services/SuratEdaranService.php')),
                (int) @filemtime(app_path('Services/DompdfRenderer.php')),
            );
            $agendaMtime = $agenda->updated_at ? $agenda->updated_at->getTimestamp() : 0;

            if ($cachedMtime >= $templateMtime && $cachedMtime >= $agendaMtime) {
                $cached = Storage::disk('public')->get($agenda->surat_edaran_path);
                if (is_string($cached) && str_starts_with($cached, '%PDF')) {
                    $pdfBytes = $cached;
                }
            }
        }

        if ($pdfBytes === null) {
            $pdfBytes = $this->renderPdf($agenda);

            if ($agenda->is_surat_edaran_digital && $agenda->exists) {
                try {
                    $relativePath = "surat_edaran/surat_digital_{$agenda->id}.pdf";
                    Storage::disk('public')->put($relativePath, $pdfBytes);
                    if ($agenda->surat_edaran_path !== $relativePath) {
                        $agenda->update(['surat_edaran_path' => $relativePath]);
                    }
                } catch (\Throwable) {
                    // Ignore storage write failure during read-only preview
                }
            }
        }

        return $pdfBytes;
    }

    /**
     * Return a binary PDF download or inline preview response.
     */
    public function downloadPdfResponse(Agenda $agenda, bool $forceDownload = false): Response
    {
        $pdfBytes = $this->resolveCachedOrFreshPdfBytes($agenda);

        $filename = 'Surat_Undangan_'.(Str::slug((string) $agenda->judul_rapat) ?: 'Rapat_'.($agenda->id ?? 'Resmi')).'.pdf';
        $disposition = $forceDownload ? 'attachment' : 'inline';

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Render raw OpenXML (.docx) bytes for the digital circular letter / meeting invitation on fixed A4 paper.
     */
    public function renderDocx(Agenda $agenda): string
    {
        WordExportService::applyRuntimeLimits(512, 120);

        $config = $agenda->resolved_surat_edaran_config;
        $tempFiles = [];

        $oldReporting = error_reporting();
        error_reporting($oldReporting & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        try {
            Settings::setZipClass(
                extension_loaded('zip')
                    ? Settings::ZIPARCHIVE
                    : Settings::PCLZIP
            );
            Settings::setTempDir($this->resolveTempDir());

            $word = new PhpWord;
            DocxHtmlRenderer::registerNumberingStyles($word);
            $word->setDefaultFontName(DocumentLayout::BODY_FONT);
            $word->setDefaultFontSize(DocumentLayout::BODY_SIZE_PT);
            $word->getSettings()->setEvenAndOddHeaders(false);

            // Fixed A4 Portrait (21.0 cm × 29.7 cm = 11906 × 16838 dxa)
            // Printable width = 16.0 cm = 9071 dxa
            $printableTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
            $section = $word->addSection([
                'paperSize' => 'A4',
                'orientation' => 'portrait',
                'pageSizeW' => 11906,
                'pageSizeH' => 16838,
                'marginTop' => DocumentLayout::cmToTwips(DocumentLayout::DOCX_LETTER_TOP_MARGIN_CM),
                'marginRight' => 1134,
                'marginBottom' => 1418,
                'marginLeft' => 1701,
                'headerHeight' => DocumentLayout::DOCX_LETTER_HEADER_HEIGHT_TWIPS,
            ]);

            // Keep Page 1 free from running page numbers while putting "-{PAGE}-" on Page 2+
            $section->addHeader(Header::FIRST);
            $runningHeader = $section->addHeader(Header::AUTO);
            $runningHeader->addPreserveText(
                '-{PAGE}-',
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT],
                ['alignment' => 'center', 'spaceBefore' => 0, 'spaceAfter' => 180]
            );

            // 1. Kop Surat Dinas Resmi di badan Halaman 1 (editable natively in Word/LibreOffice)
            if (! empty($config['show_kop'])) {
                $logoPath = $this->resolveKopLogoPath($config);
                DocxLetterhead::render($section, $config, $logoPath, $tempFiles);
            }

        $instansiTemplate = $config['template_type'] ?? 'undangan';
        $tujuanRaw = trim((string) ($config['tujuan_surat'] ?? ''));
        $tujuanFormatted = preg_replace('/^Yth\.?\s*/i', '', $tujuanRaw) ?? $tujuanRaw;
        $signerRoleClean = rtrim(trim((string) ($config['signer_role'] ?? 'Kepala')), ',');
        $signerNameClean = trim((string) ($config['signer_name'] ?? 'Afdalisma'));
        $signerNipClean = trim((string) ($config['signer_nip'] ?? '197012051992032002'));

        if ($instansiTemplate === 'edaran') {
            // Format Surat Edaran Resmi
            $section->addText(
                $this->xmlSafe('SURAT EDARAN'),
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT, 'bold' => true, 'underline' => 'single'],
                ['alignment' => 'center', 'spaceBefore' => 120, 'spaceAfter' => 40, 'keepNext' => true]
            );
            $section->addText(
                $this->xmlSafe('NOMOR '.($config['nomor_surat'] ?? '-')),
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT],
                ['alignment' => 'center', 'spaceBefore' => 0, 'spaceAfter' => 40, 'keepNext' => true]
            );
            $section->addText(
                $this->xmlSafe('TENTANG'),
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT, 'bold' => true],
                ['alignment' => 'center', 'spaceBefore' => 0, 'spaceAfter' => 20, 'keepNext' => true]
            );
            $section->addText(
                $this->xmlSafe(mb_strtoupper((string) ($config['perihal'] ?? $agenda->judul_rapat))),
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT, 'bold' => true],
                ['alignment' => 'center', 'spaceBefore' => 0, 'spaceAfter' => 200]
            );

            $this->addMultilineText($section, 'Yth. '.$tujuanFormatted, ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT], ['spaceAfter' => 320]);

            if (! empty($config['pembuka'])) {
                $this->appendHtmlBlocksToSection($section, (string) $config['pembuka']);
            }
            if (! empty($agenda->surat_edaran_content)) {
                $this->appendHtmlBlocksToSection($section, (string) $agenda->surat_edaran_content);
            }
            if (! empty($config['penutup'])) {
                $this->appendHtmlBlocksToSection($section, (string) $config['penutup'], false);
            }

            $this->addDocxFooterSignature(
                $section,
                $config,
                $signerRoleClean,
                $signerNameClean,
                $signerNipClean,
                $printableTwips,
                true
            );
        } else {
            // Format Surat Undangan Rapat Kedinasan
            $metaWidth = $printableTwips;
            $metaTable = $section->addTable([
                'cellMarginTop' => 20,
                'cellMarginBottom' => 20,
                'cellMarginLeft' => 0,
                'cellMarginRight' => 0,
                'width' => $metaWidth,
                'unit' => TblWidth::TWIP,
                'layout' => 'fixed',
            ]);

            $c1 = 1226;
            $c2 = 285;
            $c3 = 3871;
            $c4 = $metaWidth - $c1 - $c2 - $c3;

            $noStyle = ['valign' => 'top'];
            $fontMeta = ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT];
            $paraLeft = ['alignment' => 'left', 'spaceBefore' => 0, 'spaceAfter' => 20];
            $paraRight = ['alignment' => 'right', 'spaceBefore' => 0, 'spaceAfter' => 20];

            $row1 = $metaTable->addRow(null, ['cantSplit' => true]);
            $row1->addCell($c1, $noStyle)->addText('Nomor', $fontMeta, $paraLeft);
            $row1->addCell($c2, $noStyle)->addText(':', $fontMeta, $paraLeft);
            $row1->addCell($c3, $noStyle)->addText($this->xmlSafe((string) ($config['nomor_surat'] ?? '-')), $fontMeta, $paraLeft);
            $row1->addCell($c4, $noStyle)->addText($this->xmlSafe((string) ($config['tanggal_surat'] ?? now()->translatedFormat('d F Y'))), $fontMeta, $paraRight);

            $row2 = $metaTable->addRow(null, ['cantSplit' => true]);
            $row2->addCell($c1, $noStyle)->addText('Lampiran', $fontMeta, $paraLeft);
            $row2->addCell($c2, $noStyle)->addText(':', $fontMeta, $paraLeft);
            $row2->addCell($c3 + $c4, array_merge($noStyle, ['gridSpan' => 2]))
                ->addText($this->xmlSafe((string) ($config['lampiran'] ?? '-')), $fontMeta, $paraLeft);

            $row3 = $metaTable->addRow(null, ['cantSplit' => true]);
            $row3->addCell($c1, $noStyle)->addText('Hal', $fontMeta, $paraLeft);
            $row3->addCell($c2, $noStyle)->addText(':', $fontMeta, $paraLeft);
            $halCell = $row3->addCell($c3 + $c4, array_merge($noStyle, ['gridSpan' => 2]));
            $this->addMultilineText(
                $halCell,
                (string) ($config['perihal'] ?? $agenda->judul_rapat),
                $fontMeta,
                ['alignment' => 'both', 'spaceBefore' => 0, 'spaceAfter' => 20]
            );

            $this->addTableSpacer($section, 120);

            $this->addMultilineText($section, 'Yth. '.$tujuanFormatted, $fontMeta, [
                'alignment' => 'both',
                'spaceBefore' => 160,
                'spaceAfter' => 340,
            ]);

            if (! empty($config['pembuka'])) {
                $this->appendHtmlBlocksToSection($section, (string) $config['pembuka'], false);
            } else {
                $section->addText(
                    $this->xmlSafe('Dalam rangka pelaksanaan program kerja dan koordinasi pelaksanaan tugas kedinasan, dengan hormat kami mengharapkan kehadiran Bapak/Ibu pada'),
                    $fontMeta,
                    ['alignment' => 'both', 'spaceBefore' => 0, 'spaceAfter' => 20]
                );
            }

            $this->addTableSpacer($section, 100);

            // Tabel Rincian Acara (1596 | 240 | 7235 dxa = 9071 dxa, sejajar kiri paragraf pembuka)
            $detailWidth = $printableTwips;
            $detailTable = $section->addTable([
                'cellMarginTop' => 30,
                'cellMarginBottom' => 30,
                'cellMarginLeft' => 0,
                'cellMarginRight' => 0,
                'width' => $detailWidth,
                'unit' => TblWidth::TWIP,
                'layout' => 'fixed',
            ]);

            $d1 = 1596;
            $d2 = 240;
            $d3 = $detailWidth - $d1 - $d2;

            $eventDetails = $this->resolveEventDetails($agenda, $config);
            $details = [
                ['hari, tanggal', $eventDetails['hari_tanggal']],
                ['pukul', $eventDetails['pukul']],
                ['tempat', $eventDetails['tempat']],
                ['acara', $eventDetails['acara']],
            ];

            foreach ($details as [$dLabel, $dVal]) {
                $dRow = $detailTable->addRow(417, ['exactHeight' => false, 'cantSplit' => true]);
                $dRow->addCell($d1, $noStyle)->addText($this->xmlSafe($dLabel), $fontMeta, $paraLeft);
                $dRow->addCell($d2, $noStyle)->addText(':', $fontMeta, $paraLeft);
                $dRow->addCell($d3, $noStyle)->addText($this->xmlSafe($dVal), $fontMeta, $paraLeft);
            }

            $this->addTableSpacer($section, 120);

            if (! empty($agenda->surat_edaran_content)) {
                $this->appendHtmlBlocksToSection($section, (string) $agenda->surat_edaran_content);
            }
            if (! empty($config['catatan'])) {
                $this->appendHtmlBlocksToSection($section, (string) $config['catatan']);
            }

            if (! empty($config['penutup'])) {
                $this->appendHtmlBlocksToSection($section, (string) $config['penutup'], false);
            } else {
                $section->addText(
                    $this->xmlSafe('Atas perhatian dan kerja sama yang baik, kami ucapkan terima kasih.'),
                    $fontMeta,
                    ['alignment' => 'both', 'spaceBefore' => 80, 'spaceAfter' => 280]
                );
            }

            $this->addDocxFooterSignature(
                $section,
                $config,
                $signerRoleClean,
                $signerNameClean,
                $signerNipClean,
                $printableTwips,
                false
            );
        }

        // Halaman 2: Lampiran Daftar Undangan (jika diaktifkan; header "-{PAGE}-" ditangani Header::AUTO)
        $hasLampiranPage = ! empty($config['show_lampiran']) || (! empty($config['lampiran']) && trim((string) $config['lampiran']) !== '-');
        if ($hasLampiranPage && ! empty($config['lampiran_content'])) {
            $section->addPageBreak();
            $section->addText(
                'Lampiran Surat',
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT],
                ['alignment' => 'left', 'spaceBefore' => 160, 'spaceAfter' => 40, 'keepNext' => true]
            );

            $lampiranWidth = $printableTwips;
            $lampiranMeta = $section->addTable([
                'cellMarginTop' => 20,
                'cellMarginBottom' => 20,
                'cellMarginLeft' => 0,
                'cellMarginRight' => 0,
                'width' => $lampiranWidth,
                'unit' => TblWidth::TWIP,
                'layout' => 'fixed',
            ]);

            $l1 = 1140;
            $l2 = 283;
            $l3 = $lampiranWidth - $l1 - $l2;
            $noStyle = ['valign' => 'top'];
            $fontMeta = ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT];
            $paraLeft = ['alignment' => 'left', 'spaceBefore' => 0, 'spaceAfter' => 20];

            $lr1 = $lampiranMeta->addRow(null, ['cantSplit' => true]);
            $lr1->addCell($l1, $noStyle)->addText('Nomor', $fontMeta, $paraLeft);
            $lr1->addCell($l2, $noStyle)->addText(':', $fontMeta, $paraLeft);
            $lr1->addCell($l3, $noStyle)->addText($this->xmlSafe((string) ($config['nomor_surat'] ?? '-')), $fontMeta, $paraLeft);

            $lr2 = $lampiranMeta->addRow(null, ['cantSplit' => true]);
            $lr2->addCell($l1, $noStyle)->addText('Tanggal', $fontMeta, $paraLeft);
            $lr2->addCell($l2, $noStyle)->addText(':', $fontMeta, $paraLeft);
            $lr2->addCell($l3, $noStyle)->addText($this->xmlSafe((string) ($config['tanggal_surat'] ?? now()->translatedFormat('d F Y'))), $fontMeta, $paraLeft);

            $this->addTableSpacer($section, 240);

            $lampiranTitle = trim((string) ($config['lampiran_title'] ?? 'Daftar Undangan')) ?: 'Daftar Undangan';
            $section->addText(
                $this->xmlSafe($lampiranTitle),
                ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT],
                ['alignment' => 'left', 'spaceBefore' => 120, 'spaceAfter' => 120, 'keepNext' => true]
            );

            $this->appendHtmlBlocksToSection($section, (string) $config['lampiran_content'], false);
        }

            $tempDocx = WordExportService::createTempFile('siperapat_surat_docx_', $tempFiles);
            if ($tempDocx === null) {
                throw new RuntimeException('Tidak dapat membuat berkas sementara untuk ekspor Word Surat Dinas.');
            }

            IOFactory::createWriter($word, 'Word2007')->save($tempDocx);
            $bytes = file_get_contents($tempDocx);
            if ($bytes === false) {
                throw new RuntimeException('Gagal membaca hasil ekspor Word Surat Dinas.');
            }

            return DocxXmlNormalizer::normalize($bytes);
        } finally {
            error_reporting($oldReporting);
            foreach ($tempFiles as $tmp) {
                if (is_string($tmp) && file_exists($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * Return a binary OpenXML (.docx) download response for the circular letter / meeting invitation.
     */
    public function downloadWordResponse(Agenda $agenda): Response
    {
        $docxBytes = $this->renderDocx($agenda);
        $filename = 'Surat_Undangan_'.(Str::slug((string) $agenda->judul_rapat) ?: 'Rapat_'.($agenda->id ?? 'Resmi')).'.docx';

        return response($docxBytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Return a Microsoft Word HTML-compatible (.doc) fallback response when OpenXML (.docx) generation fails.
     */
    public function downloadLegacyWordResponse(Agenda $agenda): Response
    {
        WordExportService::applyRuntimeLimits(512, 120);
        $html = $this->renderHtml($agenda);
        $filename = 'Surat_Undangan_'.(Str::slug((string) $agenda->judul_rapat) ?: 'Rapat_'.($agenda->id ?? 'Resmi')).'.doc';

        return response("\xef\xbb\xbf".$html, 200, [
            'Content-Type' => 'application/vnd.ms-word; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Resolve letterhead logo path when show_logo is enabled (custom upload or bundled emblem).
     *
     * @param  array<string, mixed>  $config
     */
    private function resolveKopLogoPath(array $config): ?string
    {
        if (empty($config['show_logo'])) {
            return null;
        }

        $customLogo = $config['custom_logo_path'] ?? null;
        if ($customLogo && Storage::disk('public')->exists($customLogo)) {
            $candidate = Storage::disk('public')->path($customLogo);
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $bundled = public_path('images/tut-wuri-handayani-kop.png');

        return is_file($bundled) ? $bundled : null;
    }

    private function addDocxFooterSignature(
        $section,
        array $config,
        string $signerRoleClean,
        string $signerNameClean,
        string $signerNipClean,
        int $printableTwips,
        bool $isEdaran
    ): void {
        $this->addTableSpacer($section, 200);

        $footerTable = $section->addTable([
            'cellMarginTop' => 20,
            'cellMarginBottom' => 20,
            'cellMarginLeft' => 0,
            'cellMarginRight' => 0,
            'width' => $printableTwips,
            'unit' => TblWidth::TWIP,
            'layout' => 'fixed',
        ]);

        $leftTwips = 4800;
        $rightTwips = $printableTwips - $leftTwips;
        $noBorder = ['valign' => 'top'];
        $font = ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT];
        $fontNormal = ['name' => DocumentLayout::BODY_FONT, 'size' => DocumentLayout::BODY_SIZE_PT, 'bold' => false];
        $para = ['alignment' => 'left', 'spaceBefore' => 0, 'spaceAfter' => 20];
        $paraKeep = array_merge($para, ['keepNext' => true]);

        $row = $footerTable->addRow(null, ['cantSplit' => true]);
        $row->addCell($leftTwips, $noBorder)->addText('', $font, $para);
        $rightCell = $row->addCell($rightTwips, $noBorder);

        if ($isEdaran) {
            $rightCell->addText($this->xmlSafe('Ditetapkan di '.($config['tempat_surat'] ?? 'Padang')), $font, $paraKeep);
            $rightCell->addText(
                $this->xmlSafe('pada tanggal '.($config['tanggal_surat'] ?? now()->translatedFormat('d F Y'))),
                $font,
                ['alignment' => 'left', 'spaceBefore' => 0, 'spaceAfter' => 80, 'keepNext' => true]
            );
        }

        $rightCell->addText($this->xmlSafe($signerRoleClean.','), $font, $paraKeep);

        $signatureMode = $config['signature_mode'] ?? (! empty($config['show_signature']) ? 'stamp' : 'blank');
        if ($signatureMode === 'stamp') {
            $rightCell->addText(
                $this->xmlSafe('[Tanda Tangan Digital Tersertifikasi SIPERAPAT]'),
                ['name' => DocumentLayout::BODY_FONT, 'size' => 8, 'bold' => true, 'color' => '1E3A8A'],
                ['alignment' => 'left', 'spaceBefore' => 240, 'spaceAfter' => 240, 'keepNext' => true]
            );
        } elseif ($signatureMode === 'tte_placeholder') {
            $rightCell->addText(
                $this->xmlSafe('     ${ttd_pengirim}'),
                $fontNormal,
                ['alignment' => 'left', 'spaceBefore' => 240, 'spaceAfter' => 240, 'keepNext' => true]
            );
        } else {
            $rightCell->addText('', $font, ['spaceBefore' => 380, 'spaceAfter' => 380, 'keepNext' => true]);
        }

        $rightCell->addText($this->xmlSafe($signerNameClean), $fontNormal, $paraKeep);

        $nipRun = $rightCell->addTextRun($para);
        $nipRun->addText('NIP ', $fontNormal);
        $nipRun->addText($this->xmlSafe($signerNipClean), $fontNormal);

        $tembusanRaw = trim((string) ($config['tembusan'] ?? ''));
        if ($tembusanRaw !== '') {
            $lines = array_values(array_filter(
                array_map('trim', preg_split('/\r\n|\r|\n/', $tembusanRaw) ?: []),
                static fn (string $line): bool => $line !== ''
            ));

            if ($lines !== []) {
                $section->addText(
                    'Tembusan:',
                    $fontNormal,
                    ['alignment' => 'left', 'spaceBefore' => 140, 'spaceAfter' => 20, 'keepNext' => true]
                );

                $lastIdx = count($lines) - 1;
                foreach ($lines as $idx => $tLine) {
                    $lineStyle = ['alignment' => 'left', 'spaceBefore' => 0, 'spaceAfter' => 20];
                    if ($idx < $lastIdx) {
                        $lineStyle['keepNext'] = true;
                    }
                    $section->addText($this->xmlSafe($tLine), $fontNormal, $lineStyle);
                }
            }
        }
    }

    private function appendHtmlBlocksToSection($section, string $html, bool $addTrailingSpacer = true): void
    {
        $segments = DocxHtmlRenderer::segmentBlocks($html);
        if ($segments === []) {
            return;
        }

        $proseOptions = [
            'fontName' => DocumentLayout::BODY_FONT,
            'fontSizePt' => DocumentLayout::BODY_SIZE_PT,
            'lineHeight' => 1.15,
            'defaultAlign' => 'both',
            'spaceAfterPt' => 4.0,
            'listLeftStepTwips' => 360,
            'listHangingTwips' => 360,
            'listSpaceAfterPt' => 2.0,
            'useNativeLists' => true,
        ];

        $tableOptions = [
            'fontName' => DocumentLayout::BODY_FONT,
            'fontSizePt' => DocumentLayout::BODY_SIZE_PT,
            'lineHeight' => 1.15,
            'defaultAlign' => 'both',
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
                $this->addTableSpacer($section, 80);
            }
        }

        if ($addTrailingSpacer) {
            $this->addTableSpacer($section, 100);
        }
    }

    /**
     * Resolve event detail row texts, honoring optional manual overrides over Agenda model defaults.
     *
     * @param  array<string,mixed>  $config
     * @return array{hari_tanggal: string, pukul: string, tempat: string, acara: string}
     */
    public function resolveEventDetails(Agenda $agenda, array $config): array
    {
        $defaultHariTanggal = $agenda->waktu_mulai ? $agenda->waktu_mulai->translatedFormat('l, d F Y') : '-';
        $defaultPukul = ($agenda->waktu_mulai ? $agenda->waktu_mulai->format('H.i') : '-')
            .' '
            .($agenda->waktu_selesai ? 's.d. '.$agenda->waktu_selesai->format('H.i').' WIB' : 'WIB s.d. selesai');
        $defaultTempat = match ($agenda->tipe_rapat) {
            'online' => 'Daring (Online Meeting) — '.($agenda->link_meeting ?? 'Tautan rapat dibagikan melalui grup koordinasi'),
            'hybrid' => ($agenda->lokasi_ruang ?? 'Ruang Rapat LLDIKTI Wilayah X').' (Hybrid / Luring & Daring)',
            default => $agenda->lokasi_ruang ?? 'Ruang Rapat Utama LLDIKTI Wilayah X',
        };
        $defaultAcara = (string) ($agenda->judul_rapat ?? '-');

        $pick = static fn (string $key, string $fallback): string => trim((string) ($config[$key] ?? '')) !== ''
            ? trim((string) $config[$key])
            : $fallback;

        return [
            'hari_tanggal' => $pick('hari_tanggal_text', $defaultHariTanggal),
            'pukul' => $pick('pukul_text', $defaultPukul),
            'tempat' => $pick('tempat_text', $defaultTempat),
            'acara' => $pick('acara_text', $defaultAcara),
        ];
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $resolved
     */
    private function resolveSignatureModeFromInput(array $data, array $resolved): string
    {
        if (isset($data['signature_mode']) && in_array($data['signature_mode'], ['blank', 'stamp', 'tte_placeholder'], true)) {
            return $data['signature_mode'];
        }

        if (array_key_exists('show_signature', $data)) {
            return ((bool) $data['show_signature']) ? 'stamp' : 'blank';
        }

        $fallback = $resolved['signature_mode'] ?? 'blank';

        return in_array($fallback, ['blank', 'stamp', 'tte_placeholder'], true) ? $fallback : 'blank';
    }

    private function addMultilineText($section, string $text, array $fontStyle, array $paraStyle): void
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
        foreach ($lines as $idx => $line) {
            $isLast = $idx === count($lines) - 1;
            $pStyle = $paraStyle;
            if (! $isLast) {
                $pStyle['spaceAfter'] = 20;
            }
            $section->addText($this->xmlSafe(trim($line)), $fontStyle, $pStyle);
        }
    }

    private function addTableSpacer($section, int $spaceAfter = 0): void
    {
        $section->addText('', ['size' => 1], [
            'spaceBefore' => 0,
            'spaceAfter' => $spaceAfter,
            'lineHeight' => 1.0,
        ]);
    }

    private function resolveTempDir(): string
    {
        return WordExportService::resolveDocxTempDir();
    }

    private function xmlSafe(string $text): string
    {
        return htmlspecialchars(DocxHtmlRenderer::stripInvalidXmlControlChars($text), ENT_XML1 | ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function xmlSafeKeepSpaces(string $text): string
    {
        $normalized = preg_replace('/[\r\n\t]+/u', ' ', trim($text)) ?? trim($text);

        return $this->xmlSafe($normalized);
    }

    /**
     * Convert an image file path to a base64 Data URI.
     */
    protected function fileToDataUri(string $filePath): ?string
    {
        if (! is_file($filePath)) {
            return null;
        }

        $mime = mime_content_type($filePath) ?: 'image/png';
        $contents = file_get_contents($filePath);

        if ($contents === false) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
