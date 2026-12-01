<?php

namespace Tests\Unit;

use App\Models\Agenda;
use App\Models\User;
use App\Services\DocxExportService;
use App\Services\WordExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Collection;
use PhpOffice\PhpWord\Settings;

class DocxExportServiceUnitTest extends BaseTestCase
{
    private function createMockAgenda(): Agenda
    {
        $creator = new User([
            'name' => 'Dr. Penyelenggara Rapat',
            'nip' => '197501012000011001',
        ]);

        $agenda = new Agenda([
            'id' => 999,
            'judul_rapat' => 'Rapat Koordinasi Evaluasi Perencanaan Anggaran',
            'slug' => 'rakor-evaluasi-anggaran-2026',
            'tipe_rapat' => 'hybrid',
            'lokasi_ruang' => 'Ruang Rapat Utama LLDIKTI',
            'waktu_mulai' => Carbon::parse('2026-11-09 09:00:00'),
            'waktu_selesai' => Carbon::parse('2026-11-09 12:00:00'),
            'notulensi' => '<p>Notulensi rapat koordinasi mengenai tindak lanjut program kerja.</p>',
            'kesimpulan' => '<p>Kesimpulan disepakati seluruh peserta.</p>',
        ]);
        $agenda->id = 999;
        $agenda->setRelation('creator', $creator);

        return $agenda;
    }

    private function createMockViewData(Agenda $agenda, ?Collection $attendances = null): array
    {
        if ($attendances === null) {
            $user = new User([
                'name' => 'Budi Santoso, S.Kom',
                'nip' => '198502022010011002',
            ]);

            $attendanceModel = (object) [
                'user' => $user,
                'signed_at' => Carbon::parse('2026-11-09 09:15:00'),
            ];

            $attendances = collect([
                [
                    'model' => $attendanceModel,
                    'sig_base64' => null,
                    'selfie_base64' => null,
                ],
            ]);
        }

        return [
            'agenda' => $agenda,
            'config' => [
                'show_kop' => true,
                'show_logo' => false,
                'show_nip' => true,
                'show_unit' => true,
                'show_attendance_time' => true,
                'show_selfie_photos' => true,
                'show_attendee_signatures' => true,
                'show_signatures' => true,
                'show_footer_note' => true,
                'show_documentation_photos' => true,
            ],
            'pageMode' => 'named',
            'logoBase64' => null,
            'logoSize' => null,
            'attendances' => $attendances,
            'documentations' => collect([]),
            'pimpinanSigBase64' => null,
            'notulisSigBase64' => null,
            'generatedAt' => Carbon::now(),
        ];
    }

    public function test_builds_docx_with_standard_ziparchive_engine(): void
    {
        $agenda = $this->createMockAgenda();
        $viewData = $this->createMockViewData($agenda);

        $wordServiceMock = $this->createMock(WordExportService::class);
        $wordServiceMock->method('prepareViewData')
            ->willReturn($viewData);

        $docxService = new DocxExportService($wordServiceMock);
        $response = $docxService->exportBeritaAcara($agenda);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Berita_Acara_rakor-evaluasi-anggaran-2026.docx', $response->headers->get('Content-Disposition'));

        $content = $response->getContent();
        $this->assertStringStartsWith('PK', $content, 'Output harus berupa ZIP archive (.docx)');
    }

    public function test_builds_docx_with_pclzip_fallback_engine(): void
    {
        $agenda = $this->createMockAgenda();
        $viewData = $this->createMockViewData($agenda);

        $wordServiceMock = $this->createMock(WordExportService::class);
        $wordServiceMock->method('prepareViewData')
            ->willReturn($viewData);

        // Force PclZip engine directly
        Settings::setZipClass(Settings::PCLZIP);

        $docxService = new DocxExportService($wordServiceMock);
        $response = $docxService->exportBeritaAcara($agenda);

        $this->assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        $this->assertStringStartsWith('PK', $content, 'Output PclZip harus berupa ZIP archive (.docx) valid');
    }

    public function test_survives_null_user_on_attendance_record(): void
    {
        $agenda = $this->createMockAgenda();

        // Attendance with null user (e.g. deleted or anomalous relation)
        $brokenAttendance = (object) [
            'user' => null,
            'signed_at' => Carbon::parse('2026-11-09 09:20:00'),
        ];

        $viewData = $this->createMockViewData($agenda, collect([
            [
                'model' => $brokenAttendance,
                'sig_base64' => null,
                'selfie_base64' => null,
            ],
        ]));

        $wordServiceMock = $this->createMock(WordExportService::class);
        $wordServiceMock->method('prepareViewData')
            ->willReturn($viewData);

        $docxService = new DocxExportService($wordServiceMock);
        $response = $docxService->exportBeritaAcara($agenda);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('PK', $response->getContent());
    }

    public function test_handles_webp_data_uri_without_crash(): void
    {
        $agenda = $this->createMockAgenda();

        // Small 1x1 WebP binary data URI
        $webpBase64 = 'data:image/webp;base64,UklGRkAAAABXRUJQVlA4IDQAAADwAQCdASoBAAEAAQAcJaACdLoB+AAA/v5e9gAAAAAAAAAAAA==';

        $attendanceModel = (object) [
            'user' => new User(['name' => 'WebP User', 'nip' => '123456789']),
            'signed_at' => Carbon::now(),
        ];

        $viewData = $this->createMockViewData($agenda, collect([
            [
                'model' => $attendanceModel,
                'sig_base64' => null,
                'selfie_base64' => $webpBase64,
            ],
        ]));

        $wordServiceMock = $this->createMock(WordExportService::class);
        $wordServiceMock->method('prepareViewData')
            ->willReturn($viewData);

        $docxService = new DocxExportService($wordServiceMock);
        $response = $docxService->exportBeritaAcara($agenda);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('PK', $response->getContent());
    }

    public function test_cleans_temporary_files_after_export(): void
    {
        $agenda = $this->createMockAgenda();

        // Image with data URI to force spill() to allocate temporary files
        $pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        $attendanceModel = (object) [
            'user' => new User(['name' => 'Peserta Temp Clean', 'nip' => '123456789']),
            'signed_at' => Carbon::now(),
        ];

        $viewData = $this->createMockViewData($agenda, collect([
            [
                'model' => $attendanceModel,
                'sig_base64' => $pngBase64,
                'selfie_base64' => $pngBase64,
            ],
        ]));

        $wordServiceMock = $this->createMock(WordExportService::class);
        $wordServiceMock->method('prepareViewData')
            ->willReturn($viewData);

        $docxService = new DocxExportService($wordServiceMock);

        $tmpBefore = glob(sys_get_temp_dir().'/siperapat_*') ?: [];

        $response = $docxService->exportBeritaAcara($agenda);

        $this->assertSame(200, $response->getStatusCode());

        $tmpAfter = glob(sys_get_temp_dir().'/siperapat_*') ?: [];
        $newLeakedFiles = array_diff($tmpAfter, $tmpBefore);

        $this->assertEmpty($newLeakedFiles, 'Tidak boleh ada file sementara siperapat_* yang tertinggal di /tmp');
    }

    public function test_docx_html_renderer_splits_tables_from_prose_segments(): void
    {
        $html = '<p>Pembuka</p><div><table><tr><th>Kolom</th></tr><tr><td>Isi</td></tr></table></div><p>Penutup</p>';
        $segments = \App\Support\DocxHtmlRenderer::segmentBlocks($html);

        $this->assertCount(3, $segments);
        $this->assertSame('prose', $segments[0]['type']);
        $this->assertSame('table', $segments[1]['type']);
        $this->assertSame('prose', $segments[2]['type']);
    }

    public function test_docx_xml_normalizer_enforces_ooxml_ordering_and_compatibility_defaults(): void
    {
        $docXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'
            .'<w:tbl>'
            .'<w:tblGrid><w:gridCol w:w="4000" w:type="dxa"/><w:gridCol w:w="5071" w:type="dxa"/></w:tblGrid>'
            .'<w:tr><w:tc><w:p><w:pPr><w:jc w:val="end"/></w:pPr><w:r><w:t>Sel</w:t></w:r></w:p></w:tc></w:tr>'
            .'<w:tblPr><w:tblW w:w="9071" w:type="dxa"/><w:jc w:val="start"/></w:tblPr>'
            .'</w:tbl>'
            .'<w:sectPr>'
            .'<w:titlePg/>'
            .'<w:cols w:space="708"/>'
            .'<w:pgMar w:top="850" w:right="1134" w:bottom="850" w:left="1701"/>'
            .'<w:pgSz w:w="11906" w:h="16838"/>'
            .'<w:headerReference w:type="default" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="rId1"/>'
            .'</w:sectPr>'
            .'</w:body>'
            .'</w:document>';

        $settingsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="12"/></w:compat>'
            .'</w:settings>';

        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>';

        $tmpZip = tempnam(sys_get_temp_dir(), 'norm_test_');
        $this->assertIsString($tmpZip);

        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
            $zip->addFromString('word/document.xml', $docXml);
            $zip->addFromString('word/settings.xml', $settingsXml);
            $zip->addFromString('word/styles.xml', $stylesXml);
            $zip->close();

            $normalizedBytes = \App\Support\DocxXmlNormalizer::normalize((string) file_get_contents($tmpZip));
            file_put_contents($tmpZip, $normalizedBytes);

            $outZip = new \ZipArchive();
            $this->assertTrue($outZip->open($tmpZip) === true);
            $outDoc = (string) $outZip->getFromName('word/document.xml');
            $outSettings = (string) $outZip->getFromName('word/settings.xml');
            $outStyles = (string) $outZip->getFromName('word/styles.xml');
            $outZip->close();

            // 1. tblPr before tblGrid and tr; no w:type on gridCol; jc start/end mapped
            $docDom = new \DOMDocument();
            $this->assertTrue($docDom->loadXML($outDoc));
            $tbl = $docDom->getElementsByTagName('tbl')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $tbl);
            $tblChildren = array_values(array_map(
                static fn (\DOMNode $n): string => $n->localName,
                array_filter(iterator_to_array($tbl->childNodes), static fn (\DOMNode $n): bool => $n instanceof \DOMElement)
            ));
            $this->assertSame(['tblPr', 'tblGrid', 'tr'], $tblChildren);

            foreach ($docDom->getElementsByTagName('gridCol') as $col) {
                $this->assertFalse($col->hasAttribute('w:type'));
                $this->assertFalse($col->hasAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'type'));
            }

            $sectPr = $docDom->getElementsByTagName('sectPr')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $sectPr);
            $sectChildren = array_values(array_map(
                static fn (\DOMNode $n): string => $n->localName,
                array_filter(iterator_to_array($sectPr->childNodes), static fn (\DOMNode $n): bool => $n instanceof \DOMElement)
            ));
            $this->assertSame(['headerReference', 'pgSz', 'pgMar', 'cols', 'titlePg'], $sectChildren);

            $jcVals = [];
            foreach ($docDom->getElementsByTagName('jc') as $jc) {
                $jcVals[] = $jc->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'val') ?: $jc->getAttribute('w:val');
            }
            $this->assertSame(['left', 'right'], $jcVals);

            // 2. settings compatibilityMode = 15
            $this->assertMatchesRegularExpression('/compatibilityMode[^>]*w:val="15"/', $outSettings);

            // 3. styles.xml has id-ID docDefaults + Normal Arial 12pt 1.15 auto
            $this->assertStringContainsString('<w:lang w:val="id-ID"/>', $outStyles);
            $this->assertStringContainsString('w:styleId="Normal"', $outStyles);
            $this->assertStringContainsString('w:ascii="Arial"', $outStyles);
            $this->assertStringContainsString('<w:sz w:val="24"/>', $outStyles);
            $this->assertStringContainsString('w:line="276"', $outStyles);
            $this->assertStringContainsString('w:lineRule="auto"', $outStyles);
        } finally {
            @unlink($tmpZip);
        }
    }
}
