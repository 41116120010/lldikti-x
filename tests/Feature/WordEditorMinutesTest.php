<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Unit;
use App\Models\User;
use App\Services\AgendaService;
use App\Support\Html;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InspectsDocx;
use Tests\TestCase;
use ZipArchive;

class WordEditorMinutesTest extends TestCase
{
    use DatabaseTransactions;
    use InspectsDocx;

    private User $admin;

    private User $staff;

    private Agenda $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('role', 'administrator')->first() ?? User::create([
            'name' => 'Admin Test Editor',
            'username' => 'admin_test_editor_'.uniqid(),
            'email' => 'admin_editor_'.uniqid().'@lldikti.test',
            'nip' => '198801012010011001',
            'password' => bcrypt('password'),
            'role' => 'administrator',
            'is_active' => true,
        ]);

        $this->staff = User::where('role', 'staff')->first() ?? User::create([
            'name' => 'Pegawai Test Editor',
            'username' => 'staff_test_editor_'.uniqid(),
            'email' => 'staff_editor_'.uniqid().'@lldikti.test',
            'nip' => '199505052020011002',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $unit = $this->admin->unit ?? Unit::first();

        $this->agenda = Agenda::create([
            'unit_id' => $unit?->id,
            'created_by' => $this->admin->id,
            'judul_rapat' => 'Rapat Koordinasi Uji Editor Word',
            'slug' => 'rapat-koordinasi-uji-editor-word-'.uniqid(),
            'deskripsi' => 'Pengujian toolbar editor Word pada notulensi rapat.',
            'tanggal' => now()->toDateString(),
            'waktu_mulai' => now()->setTime(9, 0),
            'waktu_selesai' => now()->setTime(11, 0),
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'status' => 'completed',
            'notulensi' => null,
            'kesimpulan' => null,
        ]);
    }

    public function test_accessors_support_both_legacy_plain_text_and_rich_html(): void
    {
        // 1. Empty/null handling
        $this->assertNull($this->agenda->formatted_notulensi);
        $this->assertNull($this->agenda->formatted_kesimpulan);

        // 2. Legacy plain text conversion with line breaks
        $this->agenda->notulensi = "Poin pertama\nPoin kedua\nPoin ketiga";
        $this->assertStringContainsString('<br />', $this->agenda->formatted_notulensi);
        $this->assertStringContainsString('Poin pertama', $this->agenda->formatted_notulensi);

        // 3. Rich HTML text preserved
        $richHtml = '<h2>Agenda Pokok</h2><ul><li>Diskusi Anggaran</li><li>Timeline Pelaksanaan</li></ul>';
        $this->agenda->notulensi = $richHtml;
        $this->assertSame($richHtml, $this->agenda->formatted_notulensi);
    }

    public function test_admin_can_update_minutes_with_rich_text_formatting(): void
    {
        $richNotulensi = '<h2>Jalannya Rapat</h2><p>Pimpinan membuka rapat dengan <b>tegas</b> dan <i>lugas</i>.</p><ul><li>Poin A: Realisasi anggaran 90%</li><li>Poin B: Evaluasi server</li></ul>';
        $richKesimpulan = '<blockquote>Arahan Pimpinan: Percepat integrasi data minggu ini.</blockquote><ol><li>RTL 1: Penyiapan API</li></ol>';

        $response = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => $richNotulensi,
                'kesimpulan' => $richKesimpulan,
            ]
        );

        $response->assertRedirect(route('admin.agendas.show', $this->agenda));
        $response->assertSessionHas('success');

        $this->agenda->refresh();
        $this->assertStringContainsString('<h2>Jalannya Rapat</h2>', $this->agenda->notulensi);
        $this->assertStringContainsString('<b>tegas</b>', $this->agenda->notulensi);
        $this->assertStringContainsString('<blockquote>Arahan Pimpinan:', $this->agenda->kesimpulan);
    }

    public function test_xss_scripts_and_malicious_handlers_are_stripped(): void
    {
        $maliciousNotulensi = '<p>Catatan penting <script>alert("XSS-ATTACK");</script> dan aman.</p><img src="x" onerror="alert(1)">';
        $maliciousKesimpulan = '<a href="javascript:alert(\'hack\')">Klik Disini</a><iframe src="https://evil.com"></iframe><b>Kesimpulan Resmi</b>';

        $response = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => $maliciousNotulensi,
                'kesimpulan' => $maliciousKesimpulan,
            ]
        );

        $response->assertRedirect();

        $this->agenda->refresh();

        // Must NOT contain any dangerous vectors
        $this->assertStringNotContainsString('<script>', $this->agenda->notulensi);
        $this->assertStringNotContainsString('alert("XSS-ATTACK")', $this->agenda->notulensi);
        $this->assertStringNotContainsString('onerror=', $this->agenda->notulensi);
        $this->assertStringNotContainsString('<iframe>', $this->agenda->kesimpulan);
        $this->assertStringNotContainsString('javascript:', $this->agenda->kesimpulan);

        // Safe tags must be preserved
        $this->assertStringContainsString('Catatan penting', $this->agenda->notulensi);
        $this->assertStringContainsString('<b>Kesimpulan Resmi</b>', $this->agenda->kesimpulan);
    }

    public function test_agenda_detail_page_renders_rich_formatted_minutes_with_clean_view(): void
    {
        $this->agenda->update([
            'notulensi' => '<h3>Poin Strategis</h3><ul><li>Peningkatan Akreditasi</li></ul>',
            'kesimpulan' => '<blockquote>Patuhi target waktu.</blockquote>',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.agendas.show', $this->agenda));

        $response->assertOk();
        $response->assertSee('<h3>Poin Strategis</h3>', false);
        $response->assertSee('Peningkatan Akreditasi');
        $response->assertSee('<blockquote>Patuhi target waktu.</blockquote>', false);
        $response->assertSee('Edit Notulensi');

        // Verify that the detail page is kept pristine, clean, and without embedded editor ribbon
        $response->assertDontSee('word-editor-ribbon');
        $response->assertDontSee('word-btn');
    }

    public function test_dedicated_notulen_page_renders_word_ribbon_editor(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        $response->assertSee('word-editor-ribbon');
        $response->assertSee('word-btn');
        $response->assertSee('Kembali ke Detail Agenda');
        $response->assertSee('Simpan Notulensi');
        $response->assertSee('id="office-status-words"', false);
        $response->assertDontSee('0 Karakter');

        // Verify that the title bar header and save status badge have been removed
        $response->assertDontSee('PENGOLAH KATA RESMI');
        $response->assertDontSee('Standar Tata Naskah Dinas');
        $response->assertDontSee('Siap Disimpan');

        // Verify sticky ribbon houses Simpan Draf and Simpan & Selesai actions
        $html = $response->getContent();
        $ribbonStart = strpos($html, 'class="word-editor-ribbon');
        $formStart = strpos($html, 'id="notulen-form"');
        $this->assertNotFalse($ribbonStart);
        $this->assertNotFalse($formStart);
        $ribbonSlice = substr($html, $ribbonStart, $formStart - $ribbonStart);
        $this->assertStringContainsString('id="word-ribbon-save-actions"', $ribbonSlice);
        $this->assertStringContainsString('id="btn-save-draft-ajax"', $ribbonSlice);
        $this->assertStringContainsString('Simpan Draf', $ribbonSlice);
        $this->assertStringContainsString('Simpan &amp; Selesai', $ribbonSlice);
    }

    public function test_dedicated_notulen_page_contains_photo_preview_dropzone_and_grid(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        $response->assertSee('photo-uploader-container');
        $response->assertSee('photo-dropzone');
        $response->assertSee('photo-counter-badge');
        $response->assertSee('photo-preview-grid');
        $response->assertSee('name="photos[]"', false);
    }

    public function test_pdf_and_word_exports_render_formatted_minutes(): void
    {
        $this->agenda->update([
            'notulensi' => '<p>Poin pembahasan <b>sangat penting</b>.</p>',
            'kesimpulan' => '<ol><li>Tindak lanjut nomor 1</li></ol>',
        ]);

        // Direct PDF Export: binary PDF (LibreOffice) or HTML fallback
        $pdfResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.pdf', $this->agenda));
        $pdfResponse->assertOk();
        $isBinaryPdf = str_contains($pdfResponse->headers->get('Content-Type', ''), 'application/pdf');
        if ($isBinaryPdf) {
            $this->assertStringContainsString('application/pdf', $pdfResponse->headers->get('Content-Type', ''));
            $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());
        } else {
            $this->assertStringContainsString('<b>sangat penting</b>', $pdfResponse->getContent());
            $this->assertStringContainsString('<ol><li>Tindak lanjut nomor 1</li></ol>', $pdfResponse->getContent());
        }

        // Word Export always returns HTML as .doc attachment
        $wordResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.word', $this->agenda));
        $wordResponse->assertOk();
        $this->assertStringContainsString('<b>sangat penting</b>', $this->documentBodyHtml($this->agenda));
        $this->assertStringContainsString('<ol><li>Tindak lanjut nomor 1</li></ol>', $this->documentBodyHtml($this->agenda));
    }

    public function test_advanced_formatting_features_are_rendered_on_editor_ribbon(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        $response->assertSee('data-action="fontSize"', false);
        $response->assertSee('data-action="textColor"', false);
        $response->assertSee('data-action="highlight"', false);
        $response->assertSee('data-action="insertTable"', false);
        $response->assertSee('data-action="clearAll"', false);
        $response->assertSee('data-command="superscript"', false);
        $response->assertSee('data-command="subscript"', false);
        $response->assertSee('data-command="indent"', false);
        $response->assertSee('data-command="outdent"', false);
        $response->assertSee('Heading 4');
        $response->assertSee('word-table-picker');
    }

    public function test_admin_can_save_advanced_rich_elements_like_tables_and_sub_sup(): void
    {
        $tableHtml = '<table><thead><tr><th>No</th><th>Kegiatan</th></tr></thead><tbody><tr><td>1</td><td>Audit ISO</td></tr></tbody></table>';
        $subSupHtml = '<p>Formula H<sub>2</sub>O dan Luas 100 m<sup>2</sup> serta <font size="4">teks besar</font>.</p>';

        $response = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => $tableHtml,
                'kesimpulan' => $subSupHtml,
            ]
        );

        $response->assertRedirect(route('admin.agendas.show', $this->agenda));
        $this->agenda->refresh();

        $this->assertStringContainsString('<table>', $this->agenda->notulensi);
        $this->assertStringContainsString('<th>Kegiatan</th>', $this->agenda->notulensi);
        $this->assertStringContainsString('<td>Audit ISO</td>', $this->agenda->notulensi);
        $this->assertStringContainsString('H<sub>2</sub>O', $this->agenda->kesimpulan);
        $this->assertStringContainsString('m<sup>2</sup>', $this->agenda->kesimpulan);
        $this->assertStringContainsString('<font size="4">teks besar</font>', $this->agenda->kesimpulan);
    }

    public function test_long_words_in_minutes_and_conclusions_are_safely_wrapped_with_zero_width_space(): void
    {
        $longUrl = 'https://lldikti3.kemdikbud.go.id/portal/v2/dokumen/verifikasi/token_kehadiran_rapat_koordinasi_bidang_kelembagaan_dan_sumber_daya_2026.pdf';
        $longHash = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
        $normalIndonesian = 'Pimpinan rapat mempertanggungjawabkannya sesuai ketentuan tata naskah dinas.';
        $htmlWithLinksAndEntities = '<p>Dokumen dapat diunduh pada <a href="'.$longUrl.'">'.$longUrl.'</a>&nbsp;dengan verifikasi hash '.$longHash.'.</p>';

        $this->agenda->update([
            'notulensi' => $htmlWithLinksAndEntities,
            'kesimpulan' => $normalIndonesian.' '.$longUrl,
        ]);

        $formattedNotulensi = $this->agenda->formatted_notulensi;
        $formattedKesimpulan = $this->agenda->formatted_kesimpulan;

        // 1. Invisible zero-width space (\u{200B}) must be inserted into the long visible text to prevent layout overflow
        $zwsp = "\u{200B}";
        $this->assertStringContainsString($zwsp, $formattedNotulensi);
        $this->assertStringContainsString($zwsp, $formattedKesimpulan);

        // 2. HTML attribute values (such as href="https://...") MUST NOT be corrupted by ZWSP
        $this->assertStringContainsString('href="'.$longUrl.'"', $formattedNotulensi);

        // 3. Normal Indonesian words (even long ones like "mempertanggungjawabkannya" ~25 chars) must not be split
        $this->assertStringContainsString('mempertanggungjawabkannya', $formattedKesimpulan);

        // 4. HTML entities like &nbsp; must remain completely intact
        $this->assertStringContainsString('&nbsp;', $formattedNotulensi);

        // 5. Test exports are successful (content assertions differ by response type)
        $pdfResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.pdf', $this->agenda));
        $pdfResponse->assertOk();
        $isBinaryPdf = str_contains($pdfResponse->headers->get('Content-Type', ''), 'application/pdf');
        if ($isBinaryPdf) {
            $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());
        } else {
            $this->assertStringContainsString($zwsp, $pdfResponse->getContent());
        }

        $wordResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.word', $this->agenda));
        $wordResponse->assertOk();
        $this->assertStringContainsString($zwsp, $this->docxXml($wordResponse->getContent()));
    }

    public function test_dedicated_notulen_page_renders_office_workstation_with_a4_and_f4_paper_layouts_and_page_separators(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();

        // 1. Office Desk Canvas & Zoom Container
        $response->assertSee('office-desk-canvas');
        $response->assertSee('office-zoom-container');

        // 2. Fixed A4 Paper Size Indicator (F4 / Folio removed)
        $response->assertSee('data-paper-size="a4"', false);
        $response->assertSee('A4 (210 × 297 mm)');
        $response->assertDontSee('data-paper-size="f4"', false);
        $response->assertDontSee('F4 / Folio');

        // 3. Zoom Controls & Active Editor Indicator
        $response->assertSee('data-zoom="75"', false);
        $response->assertSee('data-zoom="100"', false);
        $response->assertSee('data-zoom="fit"', false);
        $response->assertDontSee('id="office-active-editor-indicator"', false);
        $response->assertDontSee('word-counter-words', false);
        $response->assertDontSee('word-counter-chars', false);

        // 4. Multi-Page Discrete Sheets Structure
        $response->assertSee('data-page="1"', false);
        $response->assertSee('office-paper-sheet');
        $response->assertSee('office-page-separator');
        $response->assertSee('Pemisah Halaman');
        $response->assertSee('Menuju Halaman 2');

        // 5. Official Format Elements pre-rendered on sheets.
        // Urutan seksi mengikuti dokumen yang diekspor: Notulensi & Kesimpulan ->
        // Blok Tanda Tangan -> Daftar Kehadiran Peserta -> Lampiran Foto.
        $response->assertSee('KEMENTERIAN PENDIDIKAN TINGGI,');
        $response->assertSee('SAINS, DAN TEKNOLOGI');
        $response->assertSee('LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X');
        $response->assertSee('BERITA ACARA');
        $response->assertSee('I. NOTULENSI &amp; KESIMPULAN RAPAT', false);
        $response->assertSee('II. DAFTAR KEHADIRAN PESERTA');
        $response->assertSee('III. LAMPIRAN DOKUMENTASI');
        $response->assertDontSee('III. LAMPIRAN FOTO DOKUMENTASI KEGIATAN');
        $response->assertSee('id="sheet-documentation-annex" class="sheet-documentation-annex" style="page-break-before: always;', false);
        $response->assertDontSee('LEMBAR PENGESAHAN BERITA ACARA');
        $response->assertDontSee('attendance-annex-page-break');
        $response->assertDontSee('Halaman Lampiran Baru — Daftar Kehadiran Peserta');
        $response->assertSee('data-action="insertImage"', false);
        $response->assertSee('notulen-editor-v2.js');
        $response->assertSee('Lampiran Foto');

        $content = $response->getContent();
        $notulensiAt = strpos($content, 'id="sheet-seksi-1-container"');
        $signatureAt = strpos($content, 'id="sheet-pengesahan-final"');
        $attendanceAt = strpos($content, 'id="sheet-seksi-2-container"');

        $this->assertNotFalse($notulensiAt, 'Wadah seksi notulensi tidak ditemukan pada lembar.');
        $this->assertNotFalse($signatureAt, 'Wadah blok tanda tangan tidak ditemukan pada lembar.');
        $this->assertNotFalse($attendanceAt, 'Wadah seksi kehadiran tidak ditemukan pada lembar.');
        $this->assertLessThan(
            $signatureAt,
            $notulensiAt,
            'Notulensi harus tampil sebelum blok tanda tangan pada lembar.'
        );
        $this->assertLessThan(
            $attendanceAt,
            $signatureAt,
            'Blok tanda tangan harus tampil sebelum daftar kehadiran pada lembar.'
        );

        // 6. Interactive Editable Sections inside document
        $response->assertSee('id="notulensi-content"', false);
        $response->assertSee('id="kesimpulan-content"', false);
        $response->assertSee('id="notulensi-hidden"', false);
        $response->assertSee('id="kesimpulan-hidden"', false);

        // 7. Dynamic Continuation Container & Modular Final Sheet
        $response->assertSee('id="dynamic-continuation-sheets"', false);
        $response->assertSee('id="sheet-pengesahan-final"', false);
        $response->assertSee('id="modal-notulen-dokumentasi"', false);
        $response->assertSee('Kelola Lampiran Foto Dokumentasi');
    }

    public function test_workstation_page_renders_modular_pagination_containers_and_handles_long_paragraphs(): void
    {
        $longNotulensi = '';
        for ($i = 1; $i <= 6; $i++) {
            $longNotulensi .= "<p>Paragraf pembahasan resmi {$i}: Pembahasan koordinasi LLDIKTI mengenai tata kelola pelaporan data.</p>";
        }
        $longKesimpulan = '';
        for ($j = 1; $j <= 4; $j++) {
            $longKesimpulan .= "<p>RTL Poin {$j}: Tindak lanjut wajib diselesaikan satker pada jadwal yang telah ditetapkan.</p>";
        }

        $this->agenda->update([
            'notulensi' => $longNotulensi,
            'kesimpulan' => $longKesimpulan,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        $response->assertSee('id="dynamic-continuation-sheets"', false);
        $response->assertSee('id="sheet-pengesahan-final"', false);
        $response->assertSee('data-editor="notulensi"', false);
        $response->assertSee('data-editor="kesimpulan"', false);
        $response->assertSee('Paragraf pembahasan resmi 1');
        $response->assertSee('Paragraf pembahasan resmi 6');
        $response->assertSee('RTL Poin 1');
        $response->assertSee('RTL Poin 4');

        // Test updating via put
        $updateResponse = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => $longNotulensi,
                'kesimpulan' => $longKesimpulan,
            ]
        );
        $updateResponse->assertRedirect(route('admin.agendas.show', $this->agenda));

        // Test PDF & Word export with multi-paragraph content
        $pdfResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.pdf', $this->agenda));
        $pdfResponse->assertOk();
        $isBinaryPdf = str_contains($pdfResponse->headers->get('Content-Type', ''), 'application/pdf');
        if ($isBinaryPdf) {
            $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());
        } else {
            $this->assertStringContainsString('Paragraf pembahasan resmi 6', $pdfResponse->getContent());
        }

        $wordResponse = $this->actingAs($this->admin)->get(route('admin.reports.export.word', $this->agenda));
        $wordResponse->assertOk();
        $this->assertStringContainsString('Paragraf pembahasan resmi 6', $this->docxXml($wordResponse->getContent()));

    }

    public function test_notulen_workstation_enforces_bottom_margin_and_footer_locking(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        // Check running footer presence and layout structure
        $response->assertSee('doc-running-footer');
        $response->assertSee('office-paper-sheet');
        $response->assertSee('sheet-section-kesimpulan-wrapper');
        $response->assertSee('SIPERAPAT &bull; LLDIKTI Wilayah X', false);
    }

    public function test_signature_block_fills_remaining_space_in_continuous_flow(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        // 1. Signature block exists as a modular wrapper inside document flow (without redundant standalone header)
        $response->assertSee('id="sheet-pengesahan-final"', false);
        $response->assertSee('class="sheet-signature-wrapper"', false);
        $response->assertDontSee('id="sheet-signature-standalone-header"', false);

        // 2. Signer roles & details are present
        $response->assertSee('id="sheet-signer1-role"', false);
        $response->assertSee('id="sheet-signer2-role"', false);
        $response->assertSee('id="sheet-signer1-name"', false);
        $response->assertSee('id="sheet-signer2-name"', false);
        $response->assertSee('id="sheet-signer1-nip"', false);
        $response->assertSee('id="sheet-signer2-nip"', false);
        $response->assertSee('Mengetahui,');
    }

    public function test_photo_documentation_upload_controls_are_separated_from_sheets_into_modal(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));

        $response->assertOk();
        // 1. Modal exists outside office-paper-sheet
        $response->assertSee('id="modal-notulen-dokumentasi"', false);
        $response->assertSee('Kelola Lampiran Foto Dokumentasi');
        $response->assertSee('id="photo-uploader-container"', false);
        $response->assertSee('id="photo-dropzone"', false);
        $response->assertSee('name="photos[]"', false);
        $response->assertSee('id="photo-preview-grid"', false);

        // 2. Top action bar contains quick button to open documentation modal
        $response->assertSee('id="nav-photo-count"', false);
        $response->assertSee('Lampiran Foto');
        $response->assertSee('openDokumentasiModal()', false);
    }

    public function test_saved_minutes_with_stored_documentation_photos_have_no_nested_forms_and_can_be_edited_repeatedly(): void
    {
        // 1. Simpan notulensi awal dan tambahkan foto dokumentasi tersimpan
        $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => '<p>Notulensi awal pertama yang disimpan.</p>',
                'kesimpulan' => '<p>Kesimpulan awal pertama yang disimpan.</p>',
            ]
        )->assertRedirect(route('admin.agendas.show', $this->agenda));

        $doc = $this->agenda->documentations()->create([
            'file_path' => 'documentations/sample-doc-photo.jpg',
            'caption' => 'Dokumentasi Rapat Koordinasi',
            'uploaded_by' => $this->admin->id,
        ]);

        // 2. Buka kembali halaman edit notulensi (GET /admin/agendas/{agenda}/notulen)
        $pageResponse = $this->actingAs($this->admin)->get(route('admin.agendas.notulen', $this->agenda));
        $pageResponse->assertOk();

        $html = $pageResponse->getContent();

        // Pastikan tidak ada nested <form> atau @method('DELETE') di dalam #notulen-form
        $formIdPos = strpos($html, 'id="notulen-form"');
        $this->assertNotFalse($formIdPos, 'Form utama #notulen-form harus ditemukan.');
        $formStart = strrpos(substr($html, 0, $formIdPos), '<form');
        $this->assertNotFalse($formStart, 'Tag pembuka <form untuk #notulen-form harus ditemukan.');
        $formEnd = strpos($html, '</form>', $formIdPos);
        $this->assertNotFalse($formEnd, 'Penutup </form> untuk #notulen-form harus ditemukan.');

        $notulenFormInnerHtml = substr($html, $formStart, $formEnd - $formStart + 7);
        $this->assertSame(
            1,
            substr_count($notulenFormInnerHtml, '<form'),
            '#notulen-form tidak boleh memiliki nested <form> di dalamnya.'
        );
        $this->assertStringNotContainsString(
            'value="DELETE"',
            $notulenFormInnerHtml,
            '#notulen-form tidak boleh memuat input _method=DELETE yang menimpa _method=PUT.'
        );
        $this->assertStringContainsString(
            'value="PUT"',
            $notulenFormInnerHtml,
            '#notulen-form harus mempertahankan _method=PUT.'
        );

        // Pastikan tombol hapus dokumentasi dirender menggunakan atribut data-delete-doc-btn tanpa nested <form>
        $deleteBtnPos = strpos($html, 'data-delete-doc-btn="'.$doc->id.'"');
        $this->assertNotFalse($deleteBtnPos, 'Tombol hapus dokumentasi harus dirender dengan data-delete-doc-btn.');

        // Pastikan wrapper seksi utuh tersedia untuk non-destructive pagination
        $pageResponse->assertSee('id="sheet-section-notulensi-wrapper"', false);
        $pageResponse->assertSee('id="sheet-section-kesimpulan-wrapper"', false);
        $pageResponse->assertSee('id="sheet-seksi-2-wrapper"', false);

        // 3. Lakukan edit kedua dan ketiga secara beruntun untuk memastikan tidak ada error MethodNotAllowed / gagal simpan
        $secondEditResponse = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => '<p>Notulensi hasil revisi kedua setelah dokumentasi diunggah.</p>',
                'kesimpulan' => '<p>Kesimpulan hasil revisi kedua.</p>',
            ]
        );
        $secondEditResponse->assertRedirect(route('admin.agendas.show', $this->agenda));
        $secondEditResponse->assertSessionHasNoErrors();

        $this->agenda->refresh();
        $this->assertStringContainsString('Notulensi hasil revisi kedua', $this->agenda->notulensi);
        $this->assertStringContainsString('Kesimpulan hasil revisi kedua', $this->agenda->kesimpulan);

        $thirdEditResponse = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => '<p>Notulensi hasil revisi ketiga (final).</p>',
                'kesimpulan' => '<p>Kesimpulan hasil revisi ketiga (final).</p>',
            ]
        );
        $thirdEditResponse->assertRedirect(route('admin.agendas.show', $this->agenda));
        $thirdEditResponse->assertSessionHasNoErrors();

        $this->agenda->refresh();
        $this->assertStringContainsString('Notulensi hasil revisi ketiga (final)', $this->agenda->notulensi);
        $this->assertStringContainsString('Kesimpulan hasil revisi ketiga (final)', $this->agenda->kesimpulan);
    }

    public function test_rich_text_html_with_tables_lists_links_blockquote_renders_natively_in_docx_and_pdf(): void
    {
        $richHtml = '<h2>Pokok Pembahasan</h2>'
            .'<p>Arahan dengan <b>tebal</b>, <i>miring</i>, <u>garis</u>, <s>coret</s>, dan <a href="https://lldikti10.kemdiktisaintek.go.id">Laman Resmi</a>.</p>'
            .'<blockquote>Catatan penting pimpinan rapat.</blockquote>'
            .'<ul><li>Butir Pertama<ul><li>Sub-butir A</li></ul></li></ul>'
            .'<table><thead><tr><th>No</th><th>Uraian Tindak Lanjut</th></tr></thead><tbody><tr><td>1</td><td>Integrasi Data</td></tr></tbody></table>'
            .'<p>Paragraf penutup sesudah tabel.</p>';

        $this->agenda->update([
            'notulensi' => $richHtml,
            'kesimpulan' => '<ol><li>Keputusan Satu</li><li>Keputusan Dua</li></ol>',
        ]);

        // 1. PDF HTML preserves sanitized rich-text & print .prose-gov table rules
        $pdfHtml = app(\App\Services\WordExportService::class)->generateDocumentContent($this->agenda->fresh(), [], 'plain');
        $this->assertStringContainsString('.prose-gov table', $pdfHtml);
        $this->assertStringContainsString('<h2>Pokok Pembahasan</h2>', $pdfHtml);
        $this->assertStringContainsString('<blockquote>Catatan penting pimpinan rapat.</blockquote>', $pdfHtml);
        $this->assertStringContainsString('https://lldikti10.kemdiktisaintek.go.id', $pdfHtml);
        $this->assertStringContainsString('<table>', $pdfHtml);

        // 2. DOCX XML renders formatting natively without stripping HTML or nesting <w:tbl>
        $docxBytes = app(\App\Services\DocxExportService::class)->exportBeritaAcara($this->agenda->fresh())->getContent();
        $xml = $this->docxXml($docxBytes);
        $plainDocxText = html_entity_decode(strip_tags($xml), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        foreach ([
            'Pokok Pembahasan',
            'tebal',
            'miring',
            'Laman Resmi',
            'Catatan penting pimpinan rapat.',
            'Butir Pertama',
            'Sub-butir A',
            'Uraian Tindak Lanjut',
            'Integrasi Data',
            'Paragraf penutup sesudah tabel.',
            'Keputusan Satu',
            'Keputusan Dua',
        ] as $expectedText) {
            $this->assertStringContainsString($expectedText, $plainDocxText);
        }

        $this->assertStringContainsString('<w:numPr>', $xml);

        $this->assertStringContainsString('<w:strike', $xml);
        $this->assertStringContainsString('<w:u ', $xml);
        $this->assertStringContainsString('<w:hyperlink', $xml);

        // Ensure no adjacent tables or nested tables in word/document.xml
        $this->assertSame(0, preg_match_all('#</w:tbl>\s*<w:tbl>#', $xml));
        foreach ($this->docxTables($docxBytes) as $tableXml) {
            $this->assertSame(1, substr_count($tableXml, '<w:tbl>'), 'Tidak boleh ada <w:tbl> bersarang di DOCX.');
            $expectedWidth = \App\Support\DocumentLayout::cmToTwips(\App\Support\DocumentLayout::contentWidthCm());
            $this->assertStringContainsString('<w:tblW w:w="'.$expectedWidth.'" w:type="dxa"/>', $tableXml);
        }
    }

    public function test_ajax_notulen_save_and_optimistic_concurrency_conflict_409(): void
    {
        $initialUpdatedAt = $this->agenda->fresh()->updated_at?->toIso8601String();
        $this->assertNotNull($initialUpdatedAt);

        // 1. Valid AJAX JSON save with matching X-Expected-Updated-At returns 200 JSON without redirect
        $okResponse = $this->actingAs($this->admin)
            ->withHeaders(['X-Expected-Updated-At' => $initialUpdatedAt])
            ->putJson(route('admin.agendas.update-notulen', $this->agenda), [
                'notulensi' => '<p>Draft tersimpan via AJAX pertama.</p>',
                'kesimpulan' => '<p>Kesimpulan AJAX pertama.</p>',
            ]);

        $okResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'message', 'updated_at', 'saved_at_label']);

        // 2. Stale X-Expected-Updated-At returns 409 Conflict and preserves existing DB content
        $staleResponse = $this->actingAs($this->admin)
            ->withHeaders(['X-Expected-Updated-At' => '2020-01-01T00:00:00+07:00'])
            ->putJson(route('admin.agendas.update-notulen', $this->agenda), [
                'notulensi' => '<p>Suntingan usang yang harus ditolak.</p>',
            ]);

        $staleResponse->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['success', 'message', 'current_updated_at']);

        $this->assertStringContainsString('Draft tersimpan via AJAX pertama.', $this->agenda->fresh()->notulensi);

        // 3. Stale X-Expected-Updated-At with X-Force-Overwrite: 1 succeeds
        $forceResponse = $this->actingAs($this->admin)
            ->withHeaders([
                'X-Expected-Updated-At' => '2020-01-01T00:00:00+07:00',
                'X-Force-Overwrite' => '1',
            ])
            ->putJson(route('admin.agendas.update-notulen', $this->agenda), [
                'notulensi' => '<p>Suntingan paksa menimpa versi lama.</p>',
            ]);

        $forceResponse->assertOk()
            ->assertJsonPath('success', true);
        $this->assertStringContainsString('Suntingan paksa menimpa versi lama.', $this->agenda->fresh()->notulensi);
    }

    public function test_authorized_user_can_upload_inline_notulen_image_and_save_in_minutes(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('bagan-alur.png', 1600, 900);

        $uploadResponse = $this->actingAs($this->admin)->postJson(
            route('admin.agendas.notulen-images.store', $this->agenda),
            [
                'image' => $file,
                'alt' => 'Bagan Alur Koordinasi',
            ]
        );

        $uploadResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'message', 'data' => ['path', 'url', 'width', 'height', 'alt']]);

        $uploadedPath = (string) $uploadResponse->json('data.path');
        $uploadedUrl = (string) $uploadResponse->json('data.url');

        $this->assertStringStartsWith("agendas/{$this->agenda->id}/notulen_images/", $uploadedPath);
        $this->assertStringStartsWith("/storage/agendas/{$this->agenda->id}/notulen_images/", $uploadedUrl);
        Storage::disk('public')->assertExists($uploadedPath);
        $this->assertLessThanOrEqual(1200, (int) $uploadResponse->json('data.width'));

        $htmlWithImage = '<p>Berikut diagram alur kerja:</p><p style="text-align: center;"><img src="'.$uploadedUrl.'" alt="Bagan Alur Koordinasi" style="width: 65%; max-width: 100%; height: auto; display: block; margin: 6pt auto;"></p>';

        $saveResponse = $this->actingAs($this->admin)->put(
            route('admin.agendas.update-notulen', $this->agenda),
            [
                'notulensi' => $htmlWithImage,
            ]
        );

        $saveResponse->assertRedirect(route('admin.agendas.show', $this->agenda));
        $this->agenda->refresh();

        $this->assertStringContainsString($uploadedUrl, $this->agenda->notulensi);
        $this->assertStringNotContainsString('data:image/', $this->agenda->notulensi);
    }

    public function test_unauthorized_user_cannot_upload_inline_notulen_image(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('unauthorized.png', 400, 300);

        $response = $this->actingAs($this->staff)->postJson(
            route('admin.agendas.notulen-images.store', $this->agenda),
            ['image' => $file]
        );

        $response->assertForbidden();
    }

    public function test_sanitizer_rejects_external_data_uri_and_traversal_img_sources(): void
    {
        $validSrc = "/storage/agendas/{$this->agenda->id}/notulen_images/abc123DEF_image.png";
        $rawHtml = '<p>Pembukaan</p>'
            .'<img src="https://evil.test/tracker.png" alt="Evil">'
            .'<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=">'
            .'<img src="/storage/attendances/1/selfie.jpg">'
            ."<img src=\"/storage/agendas/{$this->agenda->id}/notulen_images/../../secret.png\">"
            .'<img src="'.$validSrc.'" alt="Valid" onerror="alert(1)" style="width: 65%; max-width: 100%; height: auto; display: block; margin: 6pt auto; position: fixed;">';

        $sanitized = Html::sanitize($rawHtml);

        $this->assertNotNull($sanitized);
        $this->assertStringNotContainsString('evil.test', $sanitized);
        $this->assertStringNotContainsString('data:image', $sanitized);
        $this->assertStringNotContainsString('attendances/1/selfie.jpg', $sanitized);
        $this->assertStringNotContainsString('secret.png', $sanitized);
        $this->assertStringNotContainsString('onerror', $sanitized);
        $this->assertStringNotContainsString('position:', $sanitized);
        $this->assertStringContainsString('src="'.$validSrc.'"', $sanitized);
        $this->assertStringContainsString('width: 65%', $sanitized);
    }

    public function test_inline_notulen_images_render_in_pdf_and_docx_exports(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('grafik-kinerja.png', 800, 500);
        $stored = app(AgendaService::class)->storeNotulenInlineImage($this->agenda, $file, 'Grafik Kinerja');

        $this->agenda->update([
            'notulensi' => '<p>Penjelasan grafik:</p><p style="text-align: center;"><img src="'.$stored['url'].'" alt="Grafik Kinerja" style="width: 65%; max-width: 100%; height: auto; display: block; margin: 6pt auto;"></p>',
        ]);

        // 1. Export HTML / PDF embeds image in-memory while DB remains relative URL
        $pdfHtml = app(\App\Services\WordExportService::class)->generateDocumentContent($this->agenda->fresh(), [], 'plain');
        $this->assertStringContainsString('data:image/png;base64,', $pdfHtml);
        $this->assertStringContainsString($stored['url'], $this->agenda->fresh()->notulensi);

        // 2. Native DOCX embeds inline image into word/media/ and produces valid document.xml
        $docxBytes = app(\App\Services\DocxExportService::class)->exportBeritaAcara($this->agenda->fresh())->getContent();
        $xml = $this->docxXml($docxBytes);
        $this->assertStringContainsString('<v:imagedata', $xml);
        $this->assertGreaterThanOrEqual(2, substr_count($xml, '<v:imagedata'));
        $this->assertSame(0, preg_match_all('#</w:tbl>\s*<w:tbl>#', $xml));

        $tmpZip = tempnam(sys_get_temp_dir(), 'docx_img_');
        file_put_contents($tmpZip, $docxBytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpZip) === true);
        $mediaEntries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && str_starts_with($name, 'word/media/')) {
                $mediaEntries[] = $name;
            }
        }
        $zip->close();
        @unlink($tmpZip);

        // Should include at least letterhead logo + inline notulensi image
        $this->assertGreaterThanOrEqual(2, count($mediaEntries));
    }

    public function test_deleting_agenda_cleans_up_inline_notulen_images(): void
    {
        Storage::fake('public');

        $deletableAgenda = Agenda::create([
            'unit_id' => $this->agenda->unit_id,
            'created_by' => $this->admin->id,
            'judul_rapat' => 'Rapat Hapus Gambar Inline',
            'slug' => 'rapat-hapus-gambar-'.uniqid(),
            'deskripsi' => 'Uji cleanup berkas gambar inline.',
            'tanggal' => now()->addDays(2)->toDateString(),
            'waktu_mulai' => now()->addDays(2)->setTime(9, 0),
            'waktu_selesai' => now()->addDays(2)->setTime(11, 0),
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat 2',
            'status' => 'scheduled',
        ]);

        $file = UploadedFile::fake()->image('lampiran-inline.png', 500, 400);
        $stored = app(AgendaService::class)->storeNotulenInlineImage($deletableAgenda, $file);
        Storage::disk('public')->assertExists($stored['path']);

        app(AgendaService::class)->deleteAgenda($deletableAgenda, $this->admin);

        Storage::disk('public')->assertMissing($stored['path']);
    }
}
