<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\User;
use App\Services\DocxExportService;
use App\Services\SuratEdaranService;
use App\Services\WordExportService;
use Illuminate\Support\Facades\Log;
use Psr\Log\AbstractLogger;
use Tests\Support\InspectsDocx;
use Tests\TestCase;

/**
 * The Word export is a real .docx package, not HTML wearing a .doc filename.
 *
 * These tests therefore assert on the OpenXML inside the archive - a ZIP whose
 * text lives in word/document.xml and whose images live under word/media -
 * rather than on the response body, which is binary.
 */
class WordExportIntegrityTest extends TestCase
{
    use InspectsDocx;

    private function docxFor(Agenda $agenda): string
    {
        return app(DocxExportService::class)->exportBeritaAcara($agenda)->getContent();
    }

    public function test_word_export_returns_correct_http_headers_and_filename(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $response = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}/export/word");

        $response->assertStatus(200);
        $response->assertHeader(
            'Content-Type',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );
        $response->assertHeader('X-Accel-Buffering', 'no');
        $this->assertStringContainsString('Berita_Acara_', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.docx', $response->headers->get('Content-Disposition'));
    }

    public function test_word_export_is_a_zip_archive_and_not_a_renamed_html_page(): void
    {
        $agenda = Agenda::first();
        $body = $this->docxFor($agenda);

        // A .docx is a ZIP container. The old export was an HTML page, which
        // started with "<!DOCTYPE"; that must not come back.
        $this->assertStringStartsWith('PK', $body);
        $this->assertStringNotContainsString('<!DOCTYPE', $body);

        $xml = $this->docxXml($body);
        $this->assertNotFalse(simplexml_load_string($xml), 'word/document.xml harus XML yang valid.');
    }

    public function test_word_export_carries_an_a4_page_setup_with_the_configured_margins(): void
    {
        $agenda = Agenda::first();
        $xml = $this->docxXml($this->docxFor($agenda));

        // A4 in twentieths of a point: 21.0 cm and 29.7 cm.
        $this->assertStringContainsString('w:w="11906"', $xml, 'Lebar halaman harus A4 (11906 twip).');
        $this->assertStringContainsString('w:h="16838"', $xml, 'Tinggi halaman harus A4 (16838 twip).');

        // Margins come from config: left 2 cm, right 2 cm, top/bottom 1.5 cm.
        $twips = fn (string $key): int => (int) round(
            \App\Support\DocumentLayout::cm((string) config($key)) * 566.929
        );

        $this->assertStringContainsString(
            'w:left="'.$twips('export.page.left').'"',
            $xml,
            'Margin kiri harus mengikuti config export.page.left.'
        );
        $this->assertStringContainsString(
            'w:right="'.$twips('export.page.right').'"',
            $xml,
            'Margin kanan harus mengikuti config export.page.right.'
        );
    }

    public function test_word_export_contains_kop_info_attendance_and_signature_blocks(): void
    {
        $agenda = Agenda::first();
        $xml = $this->docxAllXml($this->docxFor($agenda));

        // Kop surat
        $this->assertStringContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $xml);

        // Document title
        $this->assertStringContainsString('BERITA ACARA DAN DAFTAR HADIR RAPAT', $xml);

        // Attendance and signature blocks
        $this->assertStringContainsString('DAFTAR KEHADIRAN PESERTA', $xml);
        $this->assertStringContainsString('Tanda Tangan', $xml);
        $this->assertStringContainsString('Mengetahui,', $xml);
        $this->assertStringContainsString('Notulis Rapat', $xml);

        // Rows refuse to split and the attendance header repeats on each page.
        $this->assertStringContainsString('cantSplit', $xml);
        $this->assertStringContainsString('tblHeader', $xml);

        // The letterhead rule follows the official solid 2.25 pt style.
        $html = $this->documentBodyHtml($agenda);
        $this->assertStringContainsString('border-bottom: 2.25pt solid #000000', $html);
        $this->assertStringNotContainsString('double', $html);
    }

    public function test_word_export_keeps_table_columns_and_images_at_their_intended_size(): void
    {
        $agenda = Agenda::first();
        $body = $this->docxFor($agenda);
        $docXml = $this->docxXml($body);

        $this->assertGreaterThan(0, $this->docxMediaCount($body), 'Logo harus tertanam di paket.');
        $this->assertStringContainsString(
            'w:w="'.\App\Support\DocumentLayout::DOCX_KOP_LOGO_COL_TWIPS.'"',
            $docXml,
            'Kolom logo kop editable harus '.\App\Support\DocumentLayout::DOCX_KOP_LOGO_COL_TWIPS.' twip di badan halaman 1.'
        );
    }

    public function test_berita_acara_and_surat_edaran_enforce_strict_ooxml_schema_and_flowing_prose(): void
    {
        $superadmin = User::where('role', 'administrator')->firstOrFail();
        $longParagraphs = implode('', array_map(
            static fn (int $i): string => "<p>Paragraf notulensi ke-{$i} membahas evaluasi kinerja layanan akademik, tindak lanjut akreditasi perguruan tinggi, serta koordinasi tata kelola administrasi lintas unit secara rinci dan berkesinambungan.</p>",
            range(1, 14)
        ));
        $notulensiHtml = $longParagraphs
            .'<ul><li>Butir daftar tidak terurut pertama</li><li>Butir daftar tidak terurut kedua</li></ul>'
            .'<ol><li>Langkah tindak lanjut pertama</li><li>Langkah tindak lanjut kedua</li></ol>'
            .'<table><tr><th>Komponen</th><th>Target</th></tr><tr><td>Mutu Layanan</td><td>100%</td></tr></table>';

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'pimpinan_id' => $superadmin->id,
            'notulis_id' => $superadmin->id,
            'judul_rapat' => 'Rapat Audit Ketat OOXML '.uniqid(),
            'slug' => 'audit-ooxml-'.uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Audit',
            'waktu_mulai' => now()->subHour(),
            'waktu_selesai' => now()->addHour(),
            'target_type' => 'all_units',
            'is_all_units' => true,
            'status' => 'ongoing',
            'notulensi' => $notulensiHtml,
            'kesimpulan' => '<p>Kesimpulan rapat audit OOXML.</p><ol><li>Tindak lanjut segera</li></ol>',
            'surat_edaran_type' => 'digital',
            'surat_edaran_content' => '<p>Surat pengantar resmi.</p><ul><li>Membawa laporan triwulan</li></ul><table><tr><th>Sesi</th><th>Waktu</th></tr><tr><td>Pembukaan</td><td>09.00 WIB</td></tr></table>',
            'surat_edaran_config' => [
                'template_type' => 'undangan',
                'show_kop' => true,
                'show_logo' => true,
                'nomor_surat' => '0555/LL10/AL.01/2026',
                'tanggal_surat' => '15 April 2026',
                'show_lampiran' => true,
                'lampiran_content' => '<ol><li>Peserta Unit A</li></ol><table><tr><th>No</th><th>Unit</th></tr><tr><td>1</td><td>AKM</td></tr></table>',
                'tembusan' => "1. Kepala LLDIKTI\n2. Arsip",
            ],
        ]);

        try {
            $baBytes = $this->docxFor($agenda);
            $seBytes = app(SuratEdaranService::class)->renderDocx($agenda);

            $maxBodyTwips = \App\Support\DocumentLayout::cmToTwips(\App\Support\DocumentLayout::contentWidthCm());
            $sectPrOrder = [
                'headerReference', 'footerReference', 'type', 'pgSz', 'pgMar', 'paperSrc',
                'pgBorders', 'lnNumType', 'pgNumType', 'cols', 'formProt', 'vAlign',
                'noEndnote', 'titlePg', 'textDirection', 'bidi', 'rtlGutter', 'docGrid',
            ];

            foreach (['Berita Acara' => $baBytes, 'Surat Edaran' => $seBytes] as $label => $bytes) {
                $docXml = $this->docxXml($bytes);
                $headerXml = $this->docxHeaderXml($bytes);

                $this->assertStringNotContainsString('w:lineRule="exact"', $docXml, "{$label}: tidak boleh ada w:lineRule=\"exact\" di document.xml.");
                $this->assertStringContainsString('<w:numPr>', $docXml, "{$label}: list HTML ul/ol harus menghasilkan native w:numPr.");

                foreach (['document.xml' => $docXml, 'headers' => $headerXml] as $partName => $xmlPart) {
                    if ($xmlPart === '') {
                        continue;
                    }
                    $wrapped = str_contains($xmlPart, '<?xml')
                        ? $xmlPart
                        : '<w:root xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$xmlPart.'</w:root>';

                    // For concatenated headers, iterate each header part directly
                    $partsToCheck = $partName === 'document.xml' ? [$docXml] : array_filter(preg_split('/(?=<\?xml )/', $headerXml) ?: []);
                    foreach ($partsToCheck as $singleXml) {
                        $dom = new \DOMDocument();
                        $this->assertTrue($dom->loadXML($singleXml), "{$label} ({$partName}): XML harus valid.");

                        foreach ($dom->getElementsByTagName('tbl') as $tblIdx => $tbl) {
                            $childNames = array_values(array_map(
                                static fn (\DOMNode $n): string => $n->localName,
                                array_filter(iterator_to_array($tbl->childNodes), static fn (\DOMNode $n): bool => $n instanceof \DOMElement)
                            ));
                            $tblPrPos = array_search('tblPr', $childNames, true);
                            $tblGridPos = array_search('tblGrid', $childNames, true);
                            $this->assertNotFalse($tblPrPos, "{$label} tbl#{$tblIdx}: wajib memiliki w:tblPr.");
                            $this->assertNotFalse($tblGridPos, "{$label} tbl#{$tblIdx}: wajib memiliki w:tblGrid.");
                            $this->assertLessThan($tblGridPos, $tblPrPos, "{$label} tbl#{$tblIdx}: w:tblPr harus sebelum w:tblGrid.");

                            $gridSum = 0;
                            foreach ($tbl->childNodes as $child) {
                                if ($child instanceof \DOMElement && $child->localName === 'tblGrid') {
                                    foreach ($child->getElementsByTagName('gridCol') as $col) {
                                        $this->assertFalse($col->hasAttribute('w:type'), "{$label} tbl#{$tblIdx}: w:gridCol dilarang memiliki w:type.");
                                        $wAttr = $col->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w') ?: $col->getAttribute('w:w');
                                        $gridSum += (int) $wAttr;
                                    }
                                }
                                if ($child instanceof \DOMElement && $child->localName === 'tblPr') {
                                    foreach ($child->getElementsByTagName('tblW') as $tblW) {
                                        $wVal = (int) ($tblW->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w') ?: $tblW->getAttribute('w:w'));
                                        $this->assertLessThanOrEqual($maxBodyTwips, $wVal, "{$label} tbl#{$tblIdx}: w:tblW melebihi {$maxBodyTwips} twips.");
                                    }
                                    foreach ($child->getElementsByTagName('tblInd') as $tblInd) {
                                        $indVal = (int) ($tblInd->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w') ?: $tblInd->getAttribute('w:w'));
                                        $this->assertGreaterThanOrEqual(0, $indVal, "{$label} tbl#{$tblIdx}: dilarang w:tblInd negatif.");
                                    }
                                }
                            }
                            $this->assertLessThanOrEqual($maxBodyTwips, $gridSum, "{$label} tbl#{$tblIdx}: jumlah gridCol melebihi {$maxBodyTwips} twips.");
                        }

                        foreach ($dom->getElementsByTagName('sectPr') as $sectIdx => $sectPr) {
                            $lastOrderIdx = -1;
                            foreach ($sectPr->childNodes as $child) {
                                if (! $child instanceof \DOMElement) {
                                    continue;
                                }
                                $pos = array_search($child->localName, $sectPrOrder, true);
                                if ($pos !== false) {
                                    $this->assertGreaterThanOrEqual(
                                        $lastOrderIdx,
                                        $pos,
                                        "{$label} sectPr#{$sectIdx}: urutan {$child->localName} melanggar WordprocessingML."
                                    );
                                    $lastOrderIdx = $pos;
                                }
                            }
                        }
                    }
                }
            }

            // Long notulensi paragraphs must flow directly in body, never trapped inside a cantSplit table cell
            $baDom = new \DOMDocument();
            $this->assertTrue($baDom->loadXML($this->docxXml($baBytes)));
            $xpath = new \DOMXPath($baDom);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $notulenParas = $xpath->query('//w:p[contains(., "Paragraf notulensi ke-14")]');
            $this->assertNotFalse($notulenParas);
            $this->assertGreaterThan(0, $notulenParas->length);
            foreach ($notulenParas as $pNode) {
                $ancTbl = $xpath->query('ancestor::w:tbl', $pNode);
                $this->assertNotFalse($ancTbl);
                $this->assertSame(0, $ancTbl->length, 'Paragraf notulensi panjang tidak boleh terkurung di dalam tabel cantSplit.');
            }
        } finally {
            $this->docxCleanup();
            $agenda->forceDelete();
        }
    }

    public function test_word_export_survives_missing_attendance_media(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $testUser = User::create([
            'nip' => '199999999999999999',
            'name' => 'Pengguna Pengujian Resiliensi',
            'username' => 'test_resilience_'.uniqid(),
            'email' => 'test_resilience_'.uniqid().'@lldikti.test',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'unit_id' => $agenda->unit_id,
            'is_active' => true,
        ]);

        $brokenAttendance = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $testUser->id,
            'signed_at' => now(),
            'selfie_path' => 'nonexistent/path/to/corrupted_selfie.jpg',
            'signature_path' => 'nonexistent/path/to/corrupted_signature.png',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit Test',
        ]);

        $xml = $this->docxXml($this->docxFor($agenda));

        $this->assertStringContainsString($testUser->name, $xml);

        $brokenAttendance->delete();
        $testUser->delete();
    }

    public function test_shared_document_body_renders_cleanly_into_a_pdf(): void
    {
        $agenda = Agenda::first();

        // The same body the .docx is built from must also be renderable by the
        // PDF engine, otherwise the two formats drift apart.
        $html = app(WordExportService::class)->generateDocumentContent($agenda, [], 'plain');

        $pdf = app(\App\Services\DompdfRenderer::class)->render($html);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf), 'PDF hasil render terlalu kecil untuk berisi dokumen.');
    }

    public function test_word_export_seamlessly_falls_back_to_doc_when_docx_fails(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $mockDocx = $this->createMock(DocxExportService::class);
        $mockDocx->method('exportBeritaAcara')
            ->willThrowException(new \RuntimeException('Simulated DOCX failure'));

        $this->app->instance(DocxExportService::class, $mockDocx);

        $response = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}/export/word");
        $response->assertStatus(200);
        $this->assertStringContainsString('ms-word', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Berita_Acara_', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_word_export_error_handling_gracefully_redirects_on_controller_failure(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $mockDocx = $this->createMock(DocxExportService::class);
        $mockDocx->method('exportBeritaAcara')
            ->willThrowException(new \RuntimeException('Simulated DOCX failure'));

        $mockWord = $this->createMock(WordExportService::class);
        $mockWord->method('exportBeritaAcara')
            ->willThrowException(new \RuntimeException('Simulated Word fallback failure'));

        $this->app->instance(DocxExportService::class, $mockDocx);
        $this->app->instance(WordExportService::class, $mockWord);

        $response = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}/export/word");
        $response->assertRedirect(route('admin.reports.show', $agenda));
        $response->assertSessionHas('error');

        $agendaRefererResponse = $this->actingAs($superadmin)
            ->from(route('admin.agendas.show', $agenda))
            ->get("/admin/reports/{$agenda->id}/export/word");
        $agendaRefererResponse->assertRedirect(route('admin.agendas.show', $agenda));
        $agendaRefererResponse->assertSessionHas('error');
    }

    public function test_surat_edaran_word_export_seamlessly_falls_back_to_doc_when_docx_fails(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $this->partialMock(SuratEdaranService::class, function ($mock): void {
            $mock->shouldReceive('downloadWordResponse')
                ->once()
                ->andThrow(new \RuntimeException('Simulated Surat Dinas DOCX failure'));
        });

        $response = $this->actingAs($superadmin)
            ->get(route('admin.agendas.export-surat-edaran-word', $agenda));

        $response->assertStatus(200);
        $this->assertStringContainsString('ms-word', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.doc', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_surat_edaran_word_export_error_handling_gracefully_redirects_on_controller_failure(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $mock = $this->createMock(SuratEdaranService::class);
        $mock->method('downloadWordResponse')
            ->willThrowException(new \RuntimeException('Simulated Surat Dinas Word export failure'));
        $mock->method('downloadLegacyWordResponse')
            ->willThrowException(new \RuntimeException('Simulated Surat Dinas Word fallback failure'));

        $this->app->instance(SuratEdaranService::class, $mock);

        $response = $this->actingAs($superadmin)
            ->from(route('admin.agendas.surat-edaran', $agenda))
            ->get(route('admin.agendas.export-surat-edaran-word', $agenda));

        $response->assertRedirect(route('admin.agendas.surat-edaran', $agenda));
        $response->assertSessionHas('error');
    }

    public function test_word_export_succeeds_even_when_logger_throws_permission_denied(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $originalLog = Log::getFacadeRoot();
        $failingLogger = new class extends AbstractLogger
        {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \UnexpectedValueException('The stream or file "storage/logs/laravel.log" could not be opened in append mode: Permission denied');
            }
        };

        Log::swap($failingLogger);

        try {
            // 1. Happy path must succeed without hitting any file logger (Web & API)
            $webResponse = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}/export/word");
            $webResponse->assertStatus(200);
            $this->assertStringContainsString('wordprocessingml.document', (string) $webResponse->headers->get('Content-Type'));

            $apiResponse = $this->actingAs($superadmin, 'sanctum')->get("/api/v1/reports/agendas/{$agenda->id}/export/word");
            $apiResponse->assertStatus(200);
            $this->assertStringContainsString('wordprocessingml.document', (string) $apiResponse->headers->get('Content-Type'));

            // 2. Fallback path must STILL succeed when DocxExportService throws AND logger throws
            $mockDocx = $this->createMock(DocxExportService::class);
            $mockDocx->method('exportBeritaAcara')
                ->willThrowException(new \RuntimeException('Simulated DOCX write failure'));
            $this->app->instance(DocxExportService::class, $mockDocx);

            $webFallback = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}/export/word");
            $webFallback->assertStatus(200);
            $this->assertStringContainsString('ms-word', (string) $webFallback->headers->get('Content-Type'));

            $apiFallback = $this->actingAs($superadmin, 'sanctum')->get("/api/v1/reports/agendas/{$agenda->id}/export/word");
            $apiFallback->assertStatus(200);
            $this->assertStringContainsString('ms-word', (string) $apiFallback->headers->get('Content-Type'));
        } finally {
            Log::swap($originalLog);
        }
    }

    public function test_word_export_fallback_handles_null_attendee_user_and_array_query_params_safely(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        // 1. Verify legacy HTML .doc template renders safely even when attendee user, signed_at, or agenda waktu_mulai is null
        $viewData = app(WordExportService::class)->prepareViewData($agenda);
        $nullAttendance = new Attendance([
            'agenda_id' => $agenda->id,
            'status' => 'hadir',
            'signed_at' => null,
        ]);
        $nullAttendance->setRelation('user', null);
        $viewData['attendances'] = collect([[
            'model' => $nullAttendance,
            'sig_base64' => null,
            'selfie_base64' => null,
        ]]);
        $agendaClone = clone $agenda;
        $agendaClone->waktu_mulai = null;
        $agendaClone->waktu_selesai = null;
        $viewData['agenda'] = $agendaClone;

        $renderedHtml = view('exports.word_berita_acara', $viewData)->render();
        $this->assertStringContainsString('Peserta (Anonim)', $renderedHtml);

        // 2. Verify array query parameters (?instansi_induk[]=bad) do not cause TypeError in ReportConfigService
        $mockDocx = $this->createMock(DocxExportService::class);
        $mockDocx->method('exportBeritaAcara')
            ->willThrowException(new \RuntimeException('Simulated DOCX failure'));
        $this->app->instance(DocxExportService::class, $mockDocx);

        $response = $this->actingAs($superadmin)
            ->get("/admin/reports/{$agenda->id}/export/word?instansi_induk[]=bad&signer1_name[]=bad");
        $response->assertStatus(200);
        $this->assertStringContainsString('ms-word', (string) $response->headers->get('Content-Type'));
    }
}
