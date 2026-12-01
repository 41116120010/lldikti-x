<?php

namespace Tests\Unit;

use App\Http\Requests\Agenda\UpdateSuratEdaranRequest;
use App\Models\Agenda;
use App\Models\User;
use App\Policies\AgendaPolicy;
use App\Services\DompdfRenderer;
use App\Services\SuratEdaranService;
use App\Support\Html;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

class SuratEdaranTest extends BaseTestCase
{
    private AgendaPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new AgendaPolicy();
    }

    public function test_is_surat_edaran_digital_attribute(): void
    {
        $digitalAgenda = new Agenda(['surat_edaran_type' => 'digital']);
        $this->assertTrue($digitalAgenda->is_surat_edaran_digital);

        $uploadAgenda = new Agenda(['surat_edaran_type' => 'upload']);
        $this->assertFalse($uploadAgenda->is_surat_edaran_digital);

        $nullAgenda = new Agenda();
        $this->assertFalse($nullAgenda->is_surat_edaran_digital);
    }

    public function test_default_surat_edaran_config_structure(): void
    {
        $agenda = new Agenda([
            'judul_rapat' => 'Rapat Koordinasi Mutu Pendidikan Tinggi',
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'link_meeting' => 'https://meet.google.com/lldikti-x',
        ]);

        $defaultConfig = $agenda->getDefaultSuratEdaranConfig();

        $this->assertIsArray($defaultConfig);
        $this->assertArrayHasKey('template_type', $defaultConfig);
        $this->assertSame('undangan', $defaultConfig['template_type']);
        $this->assertArrayHasKey('nomor_surat', $defaultConfig);
        $this->assertArrayHasKey('sifat', $defaultConfig);
        $this->assertArrayHasKey('lampiran', $defaultConfig);
        $this->assertArrayHasKey('perihal', $defaultConfig);
        $this->assertArrayHasKey('tujuan_surat', $defaultConfig);
        $this->assertArrayHasKey('signer_role', $defaultConfig);
        $this->assertSame('Kepala', $defaultConfig['signer_role']);
        $this->assertArrayHasKey('signer_name', $defaultConfig);
        $this->assertSame('Afdalisma', $defaultConfig['signer_name']);
        $this->assertArrayHasKey('signer_nip', $defaultConfig);
        $this->assertSame('197012051992032002', $defaultConfig['signer_nip']);
        $this->assertSame('blank', $defaultConfig['signature_mode']);
        $this->assertFalse($defaultConfig['show_signature']);
        $this->assertSame('', $defaultConfig['hari_tanggal_text']);
        $this->assertSame('', $defaultConfig['pukul_text']);
        $this->assertSame('', $defaultConfig['tempat_text']);
        $this->assertSame('', $defaultConfig['acara_text']);
        $this->assertSame('Daftar Undangan', $defaultConfig['lampiran_title']);
        $this->assertArrayHasKey('tembusan', $defaultConfig);
        $this->assertArrayHasKey('show_lampiran', $defaultConfig);
        $this->assertArrayHasKey('lampiran_content', $defaultConfig);
        $this->assertStringContainsString('lldikti10.kemdiktisaintek.go.id', $defaultConfig['alamat_kontak']);
    }

    public function test_resolved_surat_edaran_config_merges_custom_values(): void
    {
        $agenda = new Agenda([
            'judul_rapat' => 'Rapat Khusus Pimpinan',
            'surat_edaran_config' => [
                'template_type' => 'edaran',
                'nomor_surat' => '123/LL10/KP/2026',
                'sifat' => 'Sangat Rahasia',
                'signer_name' => 'Ibu Kepala Lembaga',
                'signer_nip' => '197001011995032001',
            ],
        ]);

        $resolved = $agenda->resolved_surat_edaran_config;

        $this->assertSame('edaran', $resolved['template_type']);
        $this->assertSame('123/LL10/KP/2026', $resolved['nomor_surat']);
        $this->assertSame('Sangat Rahasia', $resolved['sifat']);
        $this->assertSame('Ibu Kepala Lembaga', $resolved['signer_name']);
        $this->assertSame('197001011995032001', $resolved['signer_nip']);
        // Verify default keys that were not overwritten are still present
        $this->assertArrayHasKey('instansi_induk', $resolved);
        $this->assertArrayHasKey('instansi_pelaksana', $resolved);
        $this->assertArrayHasKey('tempat_surat', $resolved);
    }

    public function test_update_surat_edaran_request_rules(): void
    {
        $request = new UpdateSuratEdaranRequest();
        $rules = $request->rules();

        $this->assertArrayHasKey('template_type', $rules);
        $this->assertArrayHasKey('nomor_surat', $rules);
        $this->assertArrayHasKey('sifat', $rules);
        $this->assertArrayHasKey('lampiran', $rules);
        $this->assertArrayHasKey('perihal', $rules);
        $this->assertArrayHasKey('tujuan_surat', $rules);
        $this->assertArrayHasKey('surat_edaran_content', $rules);
        $this->assertArrayHasKey('signer_role', $rules);
        $this->assertArrayHasKey('signer_name', $rules);
        $this->assertArrayHasKey('signer_nip', $rules);
        $this->assertArrayHasKey('signature_mode', $rules);
        $this->assertArrayHasKey('hari_tanggal_text', $rules);
        $this->assertArrayHasKey('pukul_text', $rules);
        $this->assertArrayHasKey('tempat_text', $rules);
        $this->assertArrayHasKey('acara_text', $rules);
        $this->assertArrayHasKey('lampiran_title', $rules);
        $this->assertArrayHasKey('custom_logo', $rules);
    }

    public function test_html_sanitize_strips_unsafe_tags(): void
    {
        $dirty = '<p>Halo Rekan ASN <script>alert("xss")</script><a href="javascript:steal()">Link</a></p>';
        $clean = Html::sanitize($dirty);

        $this->assertStringNotContainsString('<script>', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('Halo Rekan ASN', $clean);
    }

    public function test_agenda_policy_manage_circular_for_administrator(): void
    {
        $admin = new User();
        $admin->id = 1;
        $admin->role = 'administrator';

        $agenda = new Agenda();

        $this->assertTrue($this->policy->manageCircular($admin, $agenda));
    }

    public function test_agenda_policy_manage_circular_for_creator(): void
    {
        $creator = new User();
        $creator->id = 5;
        $creator->role = 'admin';

        $agenda = new Agenda(['created_by' => 5]);

        $this->assertTrue($this->policy->manageCircular($creator, $agenda));
    }

    public function test_agenda_policy_manage_circular_for_organizing_unit(): void
    {
        $unitAdmin = new User();
        $unitAdmin->id = 8;
        $unitAdmin->role = 'admin';
        $unitAdmin->unit_id = 2;

        $creatorUser = new User();
        $creatorUser->id = 9;
        $creatorUser->unit_id = 2;

        $agenda = new Agenda(['created_by' => 9]);
        $agenda->setRelation('creator', $creatorUser);

        $this->assertTrue($this->policy->manageCircular($unitAdmin, $agenda));
    }

    public function test_agenda_policy_manage_circular_denied_for_unrelated_staff(): void
    {
        $staff = new User();
        $staff->id = 15;
        $staff->role = 'staff';
        $staff->unit_id = 3;

        $creatorUser = new User();
        $creatorUser->id = 9;
        $creatorUser->unit_id = 2;

        $agenda = new Agenda(['created_by' => 9]);
        $agenda->setRelation('creator', $creatorUser);

        $this->assertFalse($this->policy->manageCircular($staff, $agenda));
    }

    public function test_digital_surat_edaran_resolved_config_integrity(): void
    {
        $agenda = new Agenda([
            'id' => 42,
            'judul_rapat' => 'Rapat Penjaminan Mutu Perguruan Tinggi',
            'surat_edaran_type' => 'digital',
            'surat_edaran_config' => [
                'nomor_surat' => '123/LL10/TU/2026',
                'tempat_surat' => 'Padang',
                'tanggal_surat' => '04 November 2026',
                'tujuan_surat' => 'Yth. Pimpinan Perguruan Tinggi Swasta',
                'template_type' => 'undangan',
            ],
        ]);

        $this->assertTrue($agenda->is_surat_edaran_digital);
        $config = $agenda->resolved_surat_edaran_config;

        $this->assertSame('123/LL10/TU/2026', $config['nomor_surat']);
        $this->assertSame('Padang', $config['tempat_surat']);
        $this->assertSame('04 November 2026', $config['tanggal_surat']);
        $this->assertSame('undangan', $config['template_type']);
        $this->assertSame('Yth. Pimpinan Perguruan Tinggi Swasta', $config['tujuan_surat']);
        $this->assertSame('Kepala', $config['signer_role']);
        $this->assertSame('Afdalisma', $config['signer_name']);
        $this->assertSame('197012051992032002', $config['signer_nip']);
    }

    public function test_legacy_surat_edaran_config_normalizes_to_official_template_standard(): void
    {
        $agenda = new Agenda([
            'id' => 99,
            'judul_rapat' => 'Rapat Koordinasi Lama',
            'surat_edaran_type' => 'digital',
            'surat_edaran_config' => [
                'instansi_induk' => 'KEMENTERIAN PENDIDIKAN TINGGI, SAINS, DAN TEKNOLOGI',
                'instansi_pelaksana' => 'LEMBAGA LAYANAN PENDIDIKAN TINGGI (LLDIKTI) WILAYAH X',
                'alamat_kontak' => 'Jalan Khatib Sulaiman, Padang, Sumatera Barat • Laman: lldikti10.kemdikbud.go.id',
                'signer_role' => 'Kepala Lembaga Layanan Pendidikan Tinggi Wilayah X',
                'signer_name' => 'Afdalisma, S.H., M.Pd.',
                'signer_nip' => '196909281994032001',
            ],
        ]);

        $resolved = $agenda->resolved_surat_edaran_config;

        $this->assertSame("KEMENTERIAN PENDIDIKAN TINGGI,\nSAINS, DAN TEKNOLOGI", $resolved['instansi_induk']);
        $this->assertSame('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $resolved['instansi_pelaksana']);
        $this->assertStringContainsString('lldikti10.kemdiktisaintek.go.id', $resolved['alamat_kontak']);
        $this->assertStringContainsString('info.lldikti10@kemdiktisaintek.go.id', $resolved['alamat_kontak']);
        $this->assertSame('Kepala', $resolved['signer_role']);
        $this->assertSame('Afdalisma', $resolved['signer_name']);
        $this->assertSame('197012051992032002', $resolved['signer_nip']);
    }

    public function test_html_sanitize_preserves_editor_table_and_font_attributes(): void
    {
        $html = '<table border="1" cellpadding="6" cellspacing="0" style="width:100%; border-collapse:collapse; margin:10px 0;"><tbody><tr><td style="border:1px solid #cbd5e1; padding:6px 10px;"><font face="Times New Roman" size="4" color="#1e3a8a">Agenda Pembahasan</font></td></tr></tbody></table>';
        $sanitized = Html::sanitize($html);

        $this->assertStringContainsString('<table border="1" cellpadding="6" cellspacing="0"', $sanitized);
        $this->assertStringContainsString('border-collapse: collapse', $sanitized);
        $this->assertStringContainsString('border: 1px solid #cbd5e1', $sanitized);
        $this->assertStringContainsString('<font face="Times New Roman" size="4" color="#1e3a8a">Agenda Pembahasan</font>', $sanitized);
    }

    public function test_update_surat_edaran_request_messages_and_defaults(): void
    {
        $request = new UpdateSuratEdaranRequest();
        $messages = $request->messages();

        $this->assertArrayHasKey('custom_logo.image', $messages);
        $this->assertArrayHasKey('custom_logo.mimes', $messages);
        $this->assertArrayHasKey('custom_logo.max', $messages);
        $this->assertArrayHasKey('reset_custom_logo', $request->rules());
    }

    public function test_surat_edaran_service_has_generate_pdf_alias(): void
    {
        $this->assertTrue(method_exists(SuratEdaranService::class, 'generatePdf'));
        $this->assertTrue(method_exists(SuratEdaranService::class, 'renderPdf'));
        $this->assertTrue(method_exists(SuratEdaranService::class, 'downloadPdfResponse'));
        $this->assertTrue(method_exists(DompdfRenderer::class, 'render'));
    }

    public function test_surat_edaran_workstation_view_and_js_parity_with_notulen(): void
    {
        $bladePath = dirname(__DIR__, 2) . '/resources/views/agendas/surat_edaran.blade.php';
        $jsPath = dirname(__DIR__, 2) . '/resources/js/app.js';
        $cssPath = dirname(__DIR__, 2) . '/resources/css/app.css';

        $blade = (string) file_get_contents($bladePath);
        $js = (string) file_get_contents($jsPath);
        $css = (string) file_get_contents($cssPath);

        // Verify ribbon commands parity with notulen editor
        $this->assertStringContainsString('data-command="superscript"', $blade);
        $this->assertStringContainsString('data-command="subscript"', $blade);
        $this->assertStringContainsString('data-command="blockquote"', $blade);
        $this->assertStringContainsString('data-action="clearAll"', $blade);
        $this->assertStringContainsString('<option value="3" selected>12pt (Standar)</option>', $blade);
        $this->assertStringNotContainsString('<option value="">12pt (Standar)</option>', $blade);

        // Verify status bar parity
        $this->assertStringContainsString('id="office-status-page"', $blade);
        $this->assertStringContainsString('id="office-status-size"', $blade);
        $this->assertStringContainsString('id="office-status-zoom"', $blade);

        // Verify JS selection isolation and keyboard shortcuts
        $this->assertStringContainsString('isNodeInsideEditableBox', $js);
        $this->assertStringContainsString('sel.collapseToEnd()', $js);
        $this->assertStringContainsString("l: 'justifyLeft'", $js);
        $this->assertStringContainsString("e: 'justifyCenter'", $js);
        $this->assertStringContainsString("r: 'justifyRight'", $js);
        $this->assertStringContainsString("j: 'justifyFull'", $js);

        // Verify CSS font-smoothing stabilization and canvas focus-ring protection
        $this->assertStringNotContainsString('.office-desk-canvas :focus-visible:not(.office-editable-box)', $css);
        $this->assertStringContainsString('-webkit-font-smoothing: antialiased;', $css);
    }

    public function test_agenda_edit_view_has_balanced_form_dom_and_submit_button(): void
    {
        $editBladePath = dirname(__DIR__, 2) . '/resources/views/agendas/edit.blade.php';
        $editBlade = (string) file_get_contents($editBladePath);

        // 1. Ensure no duplicate IDs or orphaned clearSuratEdaranInput() buttons exist
        $this->assertSame(1, substr_count($editBlade, 'id="preview-image-viewport"'));
        $this->assertSame(1, substr_count($editBlade, 'id="preview-image-img"'));
        $this->assertSame(1, substr_count($editBlade, 'onclick="clearSuratEdaranInput()"'));

        // 2. Extract the main update <form> block and verify balanced <div> tags inside it
        $formStart = strpos($editBlade, '<form method="POST" action="{{ route(\'admin.agendas.update\', $agenda) }}"');
        $this->assertNotFalse($formStart);
        $formEnd = strpos($editBlade, '</form>', $formStart);
        $this->assertNotFalse($formEnd);

        $formContent = substr($editBlade, $formStart, $formEnd - $formStart + 7);

        $openDivCount = preg_match_all('/<div\b/i', $formContent);
        $closeDivCount = preg_match_all('/<\/div>/i', $formContent);
        $this->assertSame($openDivCount, $closeDivCount, 'Semua tag <div> di dalam <form> edit agenda harus seimbang agar tombol Simpan Perubahan tidak terlempar keluar dari form.');

        // 3. Verify both Batal and Simpan Perubahan buttons are inside the main update <form>
        $this->assertStringContainsString('<span>Simpan Perubahan</span>', $formContent);
        $this->assertStringContainsString('type="submit"', $formContent);
        $this->assertStringContainsString("route('admin.agendas.show', \$agenda)", $formContent);
        $this->assertStringContainsString('name="open_surat_edaran_after_save"', $formContent);
    }

    public function test_official_surat_dinas_parity_and_event_details_resolution(): void
    {
        $agenda = new Agenda([
            'id' => 77,
            'judul_rapat' => 'Rapat Pleno Koordinasi Kurikulum',
            'tipe_rapat' => 'hybrid',
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'waktu_mulai' => now()->setTime(9, 0),
            'waktu_selesai' => now()->setTime(12, 0),
            'surat_edaran_type' => 'digital',
            'surat_edaran_config' => [
                'signature_mode' => 'blank',
                'hari_tanggal_text' => 'Kamis, 20 November 2026',
                'pukul_text' => '09.00 s.d. 12.00 WIB',
                'tempat_text' => 'Ruang Sidang Senat Lantai 2',
                'acara_text' => 'Evaluasi Dokumen Kurikulum',
                'lampiran_title' => 'Daftar Nama Peserta Pleno',
            ],
        ]);

        $service = new SuratEdaranService(new DompdfRenderer());
        $details = $service->resolveEventDetails($agenda, $agenda->resolved_surat_edaran_config);

        $this->assertSame('Kamis, 20 November 2026', $details['hari_tanggal']);
        $this->assertSame('09.00 s.d. 12.00 WIB', $details['pukul']);
        $this->assertSame('Ruang Sidang Senat Lantai 2', $details['tempat']);
        $this->assertSame('Evaluasi Dokumen Kurikulum', $details['acara']);

        $config = $agenda->resolved_surat_edaran_config;
        $this->assertSame('blank', $config['signature_mode']);
        $this->assertFalse($config['show_signature']);
        $this->assertSame('Daftar Nama Peserta Pleno', $config['lampiran_title']);

        // Verify monochrome Kop logo exists in public path
        $this->assertFileExists(dirname(__DIR__, 2) . '/public/images/tut-wuri-handayani-kop.png');
    }

    public function test_surat_edaran_signature_modes_backward_compatibility(): void
    {
        // Legacy agenda with show_signature = true and no signature_mode
        $legacyAgenda = new Agenda([
            'surat_edaran_config' => [
                'show_signature' => true,
            ],
        ]);
        $legacyConfig = $legacyAgenda->resolved_surat_edaran_config;
        $this->assertSame('stamp', $legacyConfig['signature_mode']);
        $this->assertTrue($legacyConfig['show_signature']);

        // Legacy agenda with show_signature = false and no signature_mode
        $legacyAgendaOff = new Agenda([
            'surat_edaran_config' => [
                'show_signature' => false,
            ],
        ]);
        $legacyConfigOff = $legacyAgendaOff->resolved_surat_edaran_config;
        $this->assertSame('blank', $legacyConfigOff['signature_mode']);
        $this->assertFalse($legacyConfigOff['show_signature']);

        // TTE placeholder mode
        $tteAgenda = new Agenda([
            'surat_edaran_config' => [
                'signature_mode' => 'tte_placeholder',
            ],
        ]);
        $tteConfig = $tteAgenda->resolved_surat_edaran_config;
        $this->assertSame('tte_placeholder', $tteConfig['signature_mode']);
        $this->assertTrue($tteConfig['show_signature']);
    }

    public function test_surat_edaran_bug2_static_text_bold_regression_fixed(): void
    {
        $root = dirname(__DIR__, 2);
        $blade = file_get_contents($root.'/resources/views/agendas/surat_edaran.blade.php');
        $js = file_get_contents($root.'/resources/js/app.js');
        $css = file_get_contents($root.'/resources/css/app.css');

        $this->assertNotFalse($blade);
        $this->assertNotFalse($js);
        $this->assertNotFalse($css);

        $this->assertMatchesRegularExpression('/<div[^>]*id="office-zoom-container"[^>]*data-current-zoom="100"/', $blade);
        $this->assertDoesNotMatchRegularExpression('/<div[^>]*id="office-zoom-container"[^>]*\bdata-zoom=/', $blade);

        $this->assertStringContainsString('zoomContainer.dataset.currentZoom = String(numericVal);', $js);
        $this->assertStringNotContainsString('zoomContainer.dataset.zoom = numericVal;', $js);
        $this->assertGreaterThanOrEqual(2, substr_count($js, "querySelectorAll('button[data-zoom]')"));

        $this->assertMatchesRegularExpression('/\.office-paper-sheet\s*\{[^}]*font-weight:\s*400;/s', $css);
    }

    public function test_surat_dinas_docx_ooxml_alignment_and_zero_border_fix(): void
    {
        $agenda = new Agenda([
            'id' => 88,
            'judul_rapat' => 'Rapat Evaluasi Kinerja PTS',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Aula Utama LLDIKTI Wilayah X',
            'waktu_mulai' => now()->setDate(2026, 4, 15)->setTime(9, 0),
            'waktu_selesai' => now()->setDate(2026, 4, 15)->setTime(12, 0),
            'surat_edaran_type' => 'digital',
            'surat_edaran_content' => '<p>Dengan hormat,</p><table><tr><th>No</th><th>Agenda</th></tr><tr><td>1</td><td>Evaluasi Triwulan</td></tr></table>',
            'surat_edaran_config' => [
                'template_type' => 'undangan',
                'show_kop' => true,
                'show_logo' => true,
                'show_lampiran' => true,
                'nomor_surat' => '0834/LL10/AL.01/2026',
                'tanggal_surat' => '15 April 2026',
                'tembusan' => "1. Sekretaris Jenderal Kemdiktisaintek\n2. Arsip",
                'lampiran_content' => '<ol><li>Rektor Universitas Bung Hatta</li></ol><table><tr><th>Unit</th><th>Kuota</th></tr><tr><td>AKM</td><td>2</td></tr></table>',
            ],
        ]);
        $agenda->id = 88;

        $docxBytes = (new SuratEdaranService(new DompdfRenderer))->renderDocx($agenda);
        $tmp = tempnam(sys_get_temp_dir(), 'surat_ooxml_');
        file_put_contents($tmp, $docxBytes);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);

        $docXml = (string) $zip->getFromName('word/document.xml');
        $headersXml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^word/header\d+\.xml$#', $name)) {
                $headersXml .= (string) $zip->getFromName($name);
            }
        }
        $zip->close();
        @unlink($tmp);

        $this->assertStringNotContainsString('w:sz="0"', $docXml, 'Tabel tanpa border tidak boleh menulis w:sz="0"');
        $this->assertStringNotContainsString('w:sz="0"', $headersXml, 'Header tidak boleh menulis w:sz="0"');

        // Editable Kop Surat lives in Page 1 body (word/document.xml) at 9071 twips, not in header1.xml
        $this->assertStringContainsString('<w:tblW w:w="9071" w:type="dxa"/>', $docXml);
        $this->assertStringContainsString('<w:bottom w:val="single" w:sz="18"', $docXml);
        $this->assertStringNotContainsString('w:w="-714"', $docXml);
        $this->assertStringNotContainsString('w:w="-714"', $headersXml);
        $this->assertStringNotContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $headersXml);
        $this->assertStringContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $docXml);

        $this->assertStringContainsString('<w:gridCol w:w="1140"', $docXml, 'Kolom label Tanggal pada lampiranMeta harus cukup 1140 twips agar tidak terpotong');
        $this->assertStringNotContainsString('<w:tblInd w:w="-76"', $docXml);
        $this->assertStringNotContainsString('<w:tblInd w:w="-142"', $docXml);
        $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $docXml);
        $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $headersXml);

        // HTML <table> in surat_edaran_content and lampiran_content must render as native <w:tbl>, not pipe "|" text
        $this->assertStringNotContainsString('No | Agenda', $docXml);
        $this->assertStringNotContainsString('Unit | Kuota', $docXml);
        $this->assertStringContainsString('Evaluasi Triwulan', $docXml);
        $this->assertStringContainsString('Kuota', $docXml);
        $this->assertGreaterThanOrEqual(6, substr_count($docXml, '<w:tbl>'));

        // Tembusan must be outside any <w:tbl> (separate body paragraphs after signature table)
        $this->assertStringContainsString('Tembusan:', $docXml);
        $this->assertDoesNotMatchRegularExpression('#<w:tbl>(?:(?!</w:tbl>).)*Tembusan:.*?</w:tbl>#s', $docXml);
    }

    public function test_render_docx_converts_webp_custom_logo_and_preserves_unified_kop_typography(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('Ekstensi GD WebP tidak tersedia.');
        }

        $relativePath = 'surat_edaran_logos/test_unit_kop_logo_'.uniqid().'.webp';
        $fullPath = Storage::disk('public')->path($relativePath);
        @mkdir(dirname($fullPath), 0755, true);

        $img = imagecreatetruecolor(520, 556);
        $bg = imagecolorallocate($img, 30, 58, 138);
        imagefilledrectangle($img, 0, 0, 519, 555, $bg);
        $this->assertTrue(imagewebp($img, $fullPath));
        imagedestroy($img);

        $tmpDocx = null;

        try {
            $agenda = new Agenda([
                'judul_rapat' => 'Rapat Verifikasi Logo WebP Surat Dinas',
                'lokasi_ruang' => 'Ruang Rapat Utama',
                'tipe_rapat' => 'offline',
                'surat_edaran_type' => 'digital',
                'surat_edaran_config' => [
                    'template_type' => 'undangan',
                    'show_kop' => true,
                    'show_logo' => true,
                    'custom_logo_path' => $relativePath,
                    'nomor_surat' => '0999/LL10/AL.01/2026',
                    'tanggal_surat' => '20 April 2026',
                ],
            ]);
            $agenda->id = 89;

            $docxBytes = (new SuratEdaranService(new DompdfRenderer))->renderDocx($agenda);
            $this->assertStringStartsWith('PK', $docxBytes);

            $tmpDocx = tempnam(sys_get_temp_dir(), 'surat_webp_ooxml_');
            file_put_contents($tmpDocx, $docxBytes);

            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tmpDocx) === true);

            $docXml = (string) $zip->getFromName('word/document.xml');
            $headersXml = '';
            $hasEmbeddedPng = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/header\d+\.xml$#', $name)) {
                    $headersXml .= (string) $zip->getFromName($name);
                }
                if (preg_match('#^word/media/.*\.png$#i', $name)) {
                    $hasEmbeddedPng = true;
                }
            }
            $zip->close();

            $this->assertTrue($hasEmbeddedPng, 'Logo .webp harus dikonversi otomatis menjadi PNG tersemat pada paket .docx.');
            $this->assertStringNotContainsString('w:lineRule="exact"', $docXml);
            $this->assertStringNotContainsString('w:lineRule="exact"', $headersXml);
            $this->assertStringContainsString('Times New Roman', $docXml);
            $this->assertStringContainsString('<w:sz w:val="32"/>', $docXml);
            $this->assertStringContainsString('<w:sz w:val="27"/>', $docXml);
            $this->assertStringContainsString('<w:sz w:val="22"/>', $docXml);
            $this->assertStringContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $docXml);
            $this->assertStringNotContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $headersXml);
            $this->assertStringContainsString('Laman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id', $docXml);
            $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $docXml);
            $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $headersXml);
        } finally {
            if ($tmpDocx && file_exists($tmpDocx)) {
                @unlink($tmpDocx);
            }
            Storage::disk('public')->delete($relativePath);
        }
    }

    public function test_render_html_uses_unified_kop_partial_and_preserves_double_space(): void
    {
        $agenda = new Agenda([
            'judul_rapat' => 'Rapat Paritas Kop Surat PDF',
            'lokasi_ruang' => 'Ruang Sidang',
            'tipe_rapat' => 'offline',
            'surat_edaran_type' => 'digital',
            'surat_edaran_config' => [
                'template_type' => 'undangan',
                'show_kop' => true,
                'show_logo' => true,
            ],
        ]);
        $agenda->id = 90;

        $html = (new SuratEdaranService(new DompdfRenderer))->renderHtml($agenda);

        $this->assertStringContainsString('id="sheet-header-kop"', $html);
        $this->assertStringContainsString('font-size: 16pt; line-height: 17.5pt;', $html);
        $this->assertStringContainsString('font-size: 14pt; line-height: 16pt;', $html);
        $this->assertStringContainsString('font-size: 12pt; line-height: 13.5pt;', $html);
        $this->assertMatchesRegularExpression('/id="sheet-instansi-induk"[^>]*text-align:\s*center;/', $html);
        $this->assertMatchesRegularExpression('/id="sheet-instansi-pelaksana"[^>]*text-align:\s*center;/', $html);
        $this->assertMatchesRegularExpression('/id="sheet-alamat-kontak"[^>]*text-align:\s*center;/', $html);
        $this->assertStringContainsString('Laman lldikti10.kemdiktisaintek.go.id&nbsp; Pos-el info.lldikti10@kemdiktisaintek.go.id', $html);
        $this->assertStringNotContainsString('class="kop-wrapper"', $html);
        $this->assertStringNotContainsString('class="kop-ministry-line"', $html);
    }
}
