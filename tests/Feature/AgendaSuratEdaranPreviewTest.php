<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Unit;
use App\Models\User;
use Tests\TestCase;

class AgendaSuratEdaranPreviewTest extends TestCase
{
    private function getOrCreateSuperadmin(): User
    {
        return User::where('role', 'administrator')->where('is_active', true)->first() ?? User::create([
            'name' => 'Super Administrator',
            'nip' => '197001011990011001',
            'username' => 'superadmin_test',
            'email' => 'superadmin_test@lldikti.test',
            'password' => bcrypt('password'),
            'role' => 'administrator',
            'is_active' => true,
        ]);
    }

    private function getOrCreateStaff(Unit $unit): User
    {
        return User::create([
            'name' => 'Staf Pegawai Test',
            'nip' => '199501012020011002',
            'username' => 'staf_preview_test_'.uniqid(),
            'email' => 'staf_'.uniqid().'@lldikti.test',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'unit_id' => $unit->id,
            'is_active' => true,
        ]);
    }

    private function getOrCreateUnitAdmin(Unit $unit): User
    {
        return User::create([
            'name' => 'Admin Unit Test',
            'nip' => '198501012015011003',
            'username' => 'admin_preview_test_'.uniqid(),
            'email' => 'admin_unit_'.uniqid().'@lldikti.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'unit_id' => $unit->id,
            'is_active' => true,
        ]);
    }

    public function test_agenda_model_helper_accessors_detect_pdf_and_image_correctly(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agendaPdf = Agenda::create([
            'judul_rapat' => 'Rapat Uji PDF Accessor',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang 1',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/sample_invitation.pdf',
        ]);

        $this->assertEquals('pdf', $agendaPdf->surat_edaran_extension);
        $this->assertTrue($agendaPdf->is_surat_edaran_pdf);
        $this->assertFalse($agendaPdf->is_surat_edaran_image);
        $this->assertStringContainsString('surat_edaran/sample_invitation.pdf', $agendaPdf->surat_edaran_url);

        $agendaImg = Agenda::create([
            'judul_rapat' => 'Rapat Uji JPG Accessor',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang 2',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/sample_flyer.PNG',
        ]);

        $this->assertEquals('png', $agendaImg->surat_edaran_extension);
        $this->assertFalse($agendaImg->is_surat_edaran_pdf);
        $this->assertTrue($agendaImg->is_surat_edaran_image);
        $this->assertStringContainsString('surat_edaran/sample_flyer.PNG', $agendaImg->surat_edaran_url);

        $agendaEmpty = Agenda::create([
            'judul_rapat' => 'Rapat Tanpa Berkas',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang 3',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => null,
        ]);

        $this->assertNull($agendaEmpty->surat_edaran_url);
        $this->assertNull($agendaEmpty->surat_edaran_extension);
        $this->assertFalse($agendaEmpty->is_surat_edaran_pdf);
        $this->assertFalse($agendaEmpty->is_surat_edaran_image);
    }

    public function test_admin_agenda_detail_shows_direct_pdf_preview_and_modal_trigger(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Pleno Koordinasi PDF',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/undangan_resmi_pleno.pdf',
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('PDF');
        $response->assertSee('Pratinjau Layar Penuh');
        $response->assertSee('Tab Baru');
        $response->assertSee('Unduh File');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('h-[90vh]', false);
        $response->assertSee('view=Fit', false);
        $response->assertSee('view=FitH', false);
        $response->assertSee('iframe', false);
        $response->assertSee('undangan_resmi_pleno.pdf');

        // Ensure CSP header includes frame-src and object-src
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp);
        $this->assertStringContainsString("frame-src 'self' data: blob:", $csp);
        $this->assertStringContainsString("object-src 'self' data: blob:", $csp);
    }

    public function test_admin_agenda_detail_shows_direct_image_preview_and_modal_trigger(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Sosialisasi Brosur Gambar',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang Rapat 2',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/brosur_kegiatan.webp',
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('GAMBAR');
        $response->assertSee('Klik untuk perbesar');
        $response->assertSee('Pratinjau Layar Penuh');
        $response->assertSee('Tab Baru');
        $response->assertSee('Unduh File');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('brosur_kegiatan.webp');
    }

    public function test_admin_agenda_detail_shows_empty_state_when_no_surat_edaran(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Evaluasi Tanpa Surat',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang Rapat 3',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => null,
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('Tidak ada berkas surat edaran atau undangan terlampir.');
        $response->assertDontSee('Layar Penuh');
        $response->assertDontSee('modal-surat-preview-'.$agenda->id);
    }

    public function test_staff_agenda_detail_shows_direct_pdf_preview_and_modal_trigger(): void
    {
        $unit = Unit::create(['nama_unit' => 'Unit Kepegawaian Preview Test', 'kode_unit' => 'UKPT']);
        $superadmin = $this->getOrCreateSuperadmin();
        $staff = $this->getOrCreateStaff($unit);

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Sosialisasi Staf PDF',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Aula Gedung B',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => false,
            'surat_edaran_path' => 'surat_edaran/undangan_staf.pdf',
        ]);
        $agenda->units()->attach($unit->id);

        $response = $this->actingAs($staff)->get("/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('Pratinjau Layar Penuh');
        $response->assertSee('Tab Baru');
        $response->assertSee('Unduh File');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('undangan_staf.pdf');
    }

    public function test_staff_agenda_detail_shows_direct_image_preview_and_modal_trigger(): void
    {
        $unit = Unit::create(['nama_unit' => 'Unit Riset Preview Test', 'kode_unit' => 'URPT']);
        $superadmin = $this->getOrCreateSuperadmin();
        $staff = $this->getOrCreateStaff($unit);

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Sosialisasi Riset Gambar',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Gedung C',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => false,
            'surat_edaran_path' => 'surat_edaran/poster_undangan.jpg',
        ]);
        $agenda->units()->attach($unit->id);

        $response = $this->actingAs($staff)->get("/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('GAMBAR');
        $response->assertSee('Klik untuk perbesar');
        $response->assertSee('Pratinjau Layar Penuh');
        $response->assertSee('Tab Baru');
        $response->assertSee('Unduh File');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('poster_undangan.jpg');
    }

    public function test_unit_admin_can_view_direct_surat_preview_for_their_agenda(): void
    {
        $unit = Unit::create(['nama_unit' => 'Unit Tata Usaha Preview Test', 'kode_unit' => 'UTUPT']);
        $unitAdmin = $this->getOrCreateUnitAdmin($unit);

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Internal Tata Usaha',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang TU',
            'status' => 'scheduled',
            'created_by' => $unitAdmin->id,
            'is_all_units' => false,
            'surat_edaran_path' => 'surat_edaran/surat_tu.pdf',
        ]);
        $agenda->units()->attach($unit->id);

        $response = $this->actingAs($unitAdmin)->get("/admin/agendas/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('PDF');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('surat_tu.pdf');
    }

    public function test_admin_agenda_edit_shows_active_surat_preview_card_and_modal_dialog(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Koordinasi Edit Preview',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'lokasi_ruang' => 'Ruang Rapat A',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/surat_aktif.pdf',
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}/edit");

        $response->assertStatus(200);
        $response->assertSee('Berkas Undangan Aktif Terlampir');
        $response->assertSee('Pratinjau Berkas');
        $response->assertSee('Unduh');
        $response->assertSee('surat-edaran-client-preview');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('handleSuratEdaranChange', false);
    }

    public function test_admin_agenda_create_contains_client_side_preview_container_and_handlers(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $response = $this->actingAs($superadmin)->get('/admin/agendas/create');

        $response->assertStatus(200);
        $response->assertSee('Unggah Dokumen Undangan Resmi');
        $response->assertSee('surat-edaran-client-preview');
        $response->assertSee('preview-icon-box');
        $response->assertSee('preview-filename');
        $response->assertSee('handleSuratEdaranChange', false);
        $response->assertSee('clearSuratEdaranInput', false);
    }

    public function test_notulen_workstation_shows_surat_undangan_trigger_and_modal_when_surat_exists(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Notulensi Dengan Surat',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->subHour(),
            'lokasi_ruang' => 'Ruang Notulensi',
            'status' => 'ongoing',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/undangan_notulen.pdf',
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}/notulen");

        $response->assertStatus(200);
        $response->assertSee('Surat Undangan');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('suratEdaranImageViewer', false);
    }

    public function test_notulen_workstation_does_not_show_surat_trigger_when_no_surat(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Notulensi Tanpa Surat',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->subHour(),
            'lokasi_ruang' => 'Ruang Notulensi 2',
            'status' => 'ongoing',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => null,
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}/notulen");

        $response->assertStatus(200);
        $response->assertDontSee('modal-surat-preview-'.$agenda->id);
    }

    public function test_attendance_checkin_shows_surat_undangan_trigger_and_modal_when_surat_exists(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Presensi Terbuka',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->subMinutes(10),
            'lokasi_ruang' => 'Ruang Sidang Bersama',
            'status' => 'ongoing',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/undangan_terbuka.png',
        ]);

        $response = $this->actingAs($superadmin)->get(route('attendances.create', $agenda));

        $response->assertStatus(200);
        $response->assertSee('Lihat Surat Undangan Resmi');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('undangan_terbuka.png');
        $response->assertSee('suratEdaranImageViewer', false);
    }

    public function test_attendance_checkin_does_not_show_surat_trigger_when_no_surat(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Presensi Tanpa Undangan',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->subMinutes(10),
            'lokasi_ruang' => 'Ruang 4',
            'status' => 'ongoing',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => null,
        ]);

        $response = $this->actingAs($superadmin)->get(route('attendances.create', $agenda));

        $response->assertStatus(200);
        $response->assertDontSee('Lihat Surat Undangan Resmi');
        $response->assertDontSee('modal-surat-preview-'.$agenda->id);
    }

    public function test_report_detail_shows_surat_edaran_preview_and_interactive_controls(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Laporan Akhir',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->subHours(2),
            'waktu_selesai' => now()->subHour(),
            'lokasi_ruang' => 'Ruang Laporan',
            'status' => 'completed',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_path' => 'surat_edaran/laporan_lampiran.jpg',
        ]);

        $response = $this->actingAs($superadmin)->get("/admin/reports/{$agenda->id}");

        $response->assertStatus(200);
        $response->assertSee('Surat Edaran / Undangan');
        $response->assertSee('GAMBAR');
        $response->assertSee('modal-surat-preview-'.$agenda->id);
        $response->assertSee('suratEdaranImageViewer', false);
        $response->assertSee('suratEdaranImageViewer.zoomIn', false);
        $response->assertSee('suratEdaranImageViewer.rotate', false);
    }

    public function test_surat_edaran_workstation_locks_a4_paper_and_exports_valid_pdf_and_docx(): void
    {
        $superadmin = $this->getOrCreateSuperadmin();

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Koordinasi Surat Dinas A4',
            'tanggal_rapat' => now()->toDateString(),
            'waktu_mulai' => now()->addHour(),
            'waktu_selesai' => now()->addHours(3),
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'status' => 'scheduled',
            'created_by' => $superadmin->id,
            'is_all_units' => true,
            'surat_edaran_type' => 'digital',
            'surat_edaran_content' => '<p>Pembahasan evaluasi dan monitoring kinerja triwulan.</p><table><tr><th>Materi</th><th>PIC</th></tr><tr><td>Evaluasi Mutu</td><td>AKM</td></tr></table>',
            'surat_edaran_config' => [
                'template_type' => 'undangan',
                'show_kop' => true,
                'show_logo' => true,
                'nomor_surat' => '0123/LL10/UND/2026',
                'lampiran' => '1 (satu) berkas',
                'perihal' => 'Undangan Rapat Koordinasi Surat Dinas A4',
                'tempat_surat' => 'Padang',
                'tanggal_surat' => '12 November 2026',
                'tujuan_surat' => 'Seluruh Ketua Tim Kerja LLDIKTI Wilayah X',
                'signer_role' => 'Kepala',
                'signer_name' => 'Afdalisma',
                'signer_nip' => '197012051992032002',
                'show_signature' => true,
                'tembusan' => "1. Kepala Lembaga\n2. Arsip",
                'show_lampiran' => true,
                'lampiran_content' => '<ol><li>Ketua Tim Kerja Kelembagaan</li><li>Ketua Tim Kerja Sumber Daya</li></ol><table><tr><th>No</th><th>Unit</th></tr><tr><td>1</td><td>Kelembagaan</td></tr></table>',
            ],
        ]);

        // 1. Verify workstation locks paper size to A4 and removes F4 / Folio option
        $workstationResponse = $this->actingAs($superadmin)->get(route('admin.agendas.surat-edaran', $agenda));
        $workstationResponse->assertStatus(200);
        $workstationResponse->assertSee('data-paper-size="a4"', false);
        $workstationResponse->assertSee('A4 (210 × 297 mm)');
        $workstationResponse->assertDontSee('data-paper-size="f4"', false);
        $workstationResponse->assertDontSee('F4 / Folio');
        $workstationResponse->assertSee('Unduh PDF Resmi (.pdf)');
        $workstationResponse->assertSee('Unduh Dokumen Word (.docx)');

        // 2. Verify PDF export integrity
        $pdfResponse = $this->actingAs($superadmin)->get(route('admin.agendas.export-surat-edaran-pdf', ['agenda' => $agenda, 'download' => 1]));
        $pdfResponse->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());

        // 3. Verify Word (.docx) export integrity & A4 OpenXML geometry (11906 × 16838 twips)
        $wordResponse = $this->actingAs($superadmin)->get(route('admin.agendas.export-surat-edaran-word', $agenda));
        $wordResponse->assertStatus(200);
        $wordResponse->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $docxBytes = $wordResponse->getContent();
        $this->assertStringStartsWith('PK', $docxBytes);

        $tempZip = tempnam(sys_get_temp_dir(), 'test_surat_docx_');
        file_put_contents($tempZip, $docxBytes);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tempZip) === true);
        $xml = $zip->getFromName('word/document.xml');
        $headersXml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^word/header\d+\.xml$#', $name)) {
                $headersXml .= (string) $zip->getFromName($name);
            }
        }
        $zip->close();
        @unlink($tempZip);

        $this->assertIsString($xml);
        $this->assertNotFalse(simplexml_load_string($xml), 'word/document.xml harus berupa XML yang valid.');
        $this->assertStringContainsString('w:w="11906"', $xml, 'Lebar halaman Surat Dinas Word harus A4 (11906 twip).');
        $this->assertStringContainsString('w:h="16838"', $xml, 'Tinggi halaman Surat Dinas Word harus A4 (16838 twip).');
        $this->assertStringContainsString('0123/LL10/UND/2026', $xml);
        $this->assertStringContainsString('197012051992032002', $xml);
        $this->assertStringContainsString('Daftar Undangan', $xml);

        // Editable Kop lives in document.xml (not header*.xml), HTML tables become native <w:tbl>,
        // Tembusan sits outside any signature <w:tbl>, and every <w:tblPr> precedes <w:tblGrid>.
        $this->assertStringContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $xml);
        $this->assertStringNotContainsString('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X', $headersXml);
        $this->assertStringNotContainsString('Materi | PIC', $xml);
        $this->assertStringNotContainsString('No | Unit', $xml);
        $this->assertStringContainsString('Evaluasi Mutu', $xml);
        $this->assertStringContainsString('Kelembagaan', $xml);
        $this->assertGreaterThanOrEqual(6, substr_count($xml, '<w:tbl>'));
        $this->assertDoesNotMatchRegularExpression('#<w:tbl>(?:(?!</w:tbl>).)*Tembusan:.*?</w:tbl>#s', $xml);

        $docDom = new \DOMDocument();
        $this->assertTrue($docDom->loadXML($xml));
        foreach ($docDom->getElementsByTagName('tbl') as $tbl) {
            $childNames = array_values(array_map(
                static fn (\DOMNode $n): string => $n->localName,
                array_filter(iterator_to_array($tbl->childNodes), static fn (\DOMNode $n): bool => $n instanceof \DOMElement)
            ));
            $tblPrPos = array_search('tblPr', $childNames, true);
            $tblGridPos = array_search('tblGrid', $childNames, true);
            $this->assertNotFalse($tblPrPos);
            $this->assertNotFalse($tblGridPos);
            $this->assertLessThan($tblGridPos, $tblPrPos, 'Setiap <w:tblPr> harus mendahului <w:tblGrid>.');
        }
    }

    public function test_surat_edaran_workstation_shares_unified_kop_and_handles_webp_logo_word_export(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('Ekstensi GD WebP tidak tersedia.');
        }

        $superadmin = $this->getOrCreateSuperadmin();
        $relativePath = 'surat_edaran_logos/test_feature_kop_'.uniqid().'.webp';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);
        @mkdir(dirname($fullPath), 0755, true);

        $img = imagecreatetruecolor(520, 556);
        $bg = imagecolorallocate($img, 15, 23, 42);
        imagefilledrectangle($img, 0, 0, 519, 555, $bg);
        $this->assertTrue(imagewebp($img, $fullPath));
        imagedestroy($img);

        $tempZip = null;

        try {
            $agenda = Agenda::create([
                'judul_rapat' => 'Rapat Paritas Kop & Logo WebP Surat Dinas',
                'tanggal_rapat' => now()->toDateString(),
                'waktu_mulai' => now()->addHour(),
                'waktu_selesai' => now()->addHours(2),
                'lokasi_ruang' => 'Ruang Rapat Utama',
                'status' => 'scheduled',
                'created_by' => $superadmin->id,
                'is_all_units' => true,
                'surat_edaran_type' => 'digital',
                'surat_edaran_config' => [
                    'template_type' => 'undangan',
                    'show_kop' => true,
                    'show_logo' => true,
                    'custom_logo_path' => $relativePath,
                    'nomor_surat' => '0777/LL10/UND/2026',
                    'tanggal_surat' => '20 November 2026',
                ],
            ]);

            $workstation = $this->actingAs($superadmin)->get(route('admin.agendas.surat-edaran', $agenda));
            $workstation->assertStatus(200);
            $workstation->assertSee('id="sheet-header-kop"', false);
            $workstation->assertSee('Laman lldikti10.kemdiktisaintek.go.id&nbsp; Pos-el info.lldikti10@kemdiktisaintek.go.id', false);
            $workstation->assertSee('font-size: 16pt; line-height: 17.5pt;', false);
            $workstation->assertSee('font-size: 14pt; line-height: 16pt;', false);
            $workstation->assertSee('font-size: 12pt; line-height: 13.5pt;', false);

            $wordResponse = $this->actingAs($superadmin)->get(route('admin.agendas.export-surat-edaran-word', $agenda));
            $wordResponse->assertStatus(200);
            $docxBytes = $wordResponse->getContent();
            $this->assertStringStartsWith('PK', $docxBytes);

            $tempZip = tempnam(sys_get_temp_dir(), 'test_surat_webp_');
            file_put_contents($tempZip, $docxBytes);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tempZip) === true);

            $hasEmbeddedPng = false;
            $docXml = (string) $zip->getFromName('word/document.xml');
            $headersXml = '';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/media/.*\.png$#i', $name)) {
                    $hasEmbeddedPng = true;
                }
                if (preg_match('#^word/header\d+\.xml$#', $name)) {
                    $headersXml .= (string) $zip->getFromName($name);
                }
            }
            $zip->close();

            $this->assertTrue($hasEmbeddedPng, 'Custom logo .webp harus terkonversi menjadi PNG pada ZIP .docx.');
            $this->assertStringContainsString('Laman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id', $docXml);
            $this->assertStringNotContainsString('Laman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id', $headersXml);
            $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $docXml);
            $this->assertDoesNotMatchRegularExpression('#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s', $headersXml);
        } finally {
            if ($tempZip && file_exists($tempZip)) {
                @unlink($tempZip);
            }
            \Illuminate\Support\Facades\Storage::disk('public')->delete($relativePath);
        }
    }
}
