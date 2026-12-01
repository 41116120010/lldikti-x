<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\AgendaDocumentation;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AgendaManagementTest extends TestCase
{
    public function test_admin_can_view_agendas_index_but_staff_is_forbidden(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $staff = User::where('role', 'staff')->first();

        $this->actingAs($superadmin)->get('/admin/agendas')->assertStatus(200)->assertSee('Agenda Rapat Kedinasan');
        $this->actingAs($staff)->get('/admin/agendas')->assertStatus(403);
    }

    public function test_administrator_can_create_universal_agenda_with_circular_file(): void
    {
        Storage::fake('public');
        $superadmin = User::where('role', 'administrator')->first();
        $file = UploadedFile::fake()->create('surat_undangan.pdf', 1024, 'application/pdf');

        $uniqueTitle = 'Rapat Pleno Koordinasi ' . uniqid();

        $response = $this->actingAs($superadmin)->post('/admin/agendas', [
            'judul_rapat' => $uniqueTitle,
            'jenis_rapat' => 'pleno',
            'tipe_rapat' => 'hybrid',
            'lokasi_ruang' => 'Auditorium Utama Lantai 3',
            'link_meeting' => 'https://zoom.us/j/987654321',
            'waktu_mulai' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDays(2)->addHours(3)->format('Y-m-d H:i:s'),
            'is_all_units' => true,
            'surat_edaran' => $file,
            'status' => 'scheduled',
        ]);

        $this->assertDatabaseHas('agendas', [
            'judul_rapat' => $uniqueTitle,
            'is_all_units' => true,
            'tipe_rapat' => 'hybrid',
        ]);

        $agenda = Agenda::where('judul_rapat', $uniqueTitle)->first();
        $this->assertNotNull($agenda->surat_edaran_path);
        Storage::disk('public')->assertExists($agenda->surat_edaran_path);

        $response->assertRedirect("/admin/agendas/{$agenda->id}");

        $this->assertDatabaseHas('activity_logs', [
            'activity_type' => 'CREATE_AGENDA',
            'user_id' => $superadmin->id,
        ]);
    }

    public function test_admin_unit_can_create_scoped_agenda(): void
    {
        $unitAkm = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $adminAkm = User::where('unit_id', $unitAkm->id)->firstOrFail();
        $adminAkm->update(['role' => 'admin']);
        $unitKlb = Unit::where('kode_unit', 'POKJA-KLB')->first();

        $uniqueTitle = 'Rapat Koordinasi Bersama ' . uniqid();

        $response = $this->actingAs($adminAkm)->post('/admin/agendas', [
            'judul_rapat' => $uniqueTitle,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Pokja AKM',
            'waktu_mulai' => now()->addDays(4)->setHour(9)->setMinute(0)->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDays(4)->setHour(11)->setMinute(0)->format('Y-m-d H:i:s'),
            'is_all_units' => false,
            'unit_ids' => [$unitAkm->id, $unitKlb->id],
            'status' => 'scheduled',
        ]);

        $agenda = Agenda::where('judul_rapat', $uniqueTitle)->first();
        $this->assertNotNull($agenda);
        $this->assertCount(2, $agenda->units);
    }

    public function test_staff_cannot_create_agenda(): void
    {
        $staff = User::where('role', 'staff')->first();

        $response = $this->actingAs($staff)->post('/admin/agendas', [
            'judul_rapat' => 'Rapat Ilegal',
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang 1',
            'waktu_mulai' => now()->addDay()->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDay()->addHours(2)->format('Y-m-d H:i:s'),
            'is_all_units' => true,
        ]);

        $response->assertStatus(403);
    }

    public function test_agenda_status_transition_works(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Uji Transisi Status ' . uniqid(),
            'slug' => 'rapat-uji-transisi-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat 1',
            'waktu_mulai' => now()->subMinutes(5),
            'waktu_selesai' => now()->addHour(),
            'is_all_units' => true,
            'status' => 'scheduled',
            'pimpinan_id' => $superadmin->id,
        ]);

        $response = $this->actingAs($superadmin)->patch("/admin/agendas/{$agenda->id}/status", [
            'status' => 'ongoing',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('agendas', [
            'id' => $agenda->id,
            'status' => 'ongoing',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'activity_type' => 'UPDATE_AGENDA_STATUS',
            'user_id' => $superadmin->id,
        ]);
    }

    public function test_user_can_update_notulensi_and_upload_documentation_photos(): void
    {
        Storage::fake('public');
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        $photo1 = UploadedFile::fake()->create('foto_suasana_1.jpg', 500, 'image/jpeg');
        $photo2 = UploadedFile::fake()->create('foto_suasana_2.webp', 500, 'image/webp');

        $response = $this->actingAs($superadmin)->put("/admin/agendas/{$agenda->id}/notulen", [
            'notulensi' => "1. Pembukaan oleh Kepala Lembaga.\n2. Pembahasan evaluasi pelaporan semester.",
            'kesimpulan' => "Seluruh PTS wajib merampungkan sinkronisasi data selambatnya akhir bulan ini.",
            'photos' => [$photo1, $photo2],
            'captions' => ['Suasana Pembukaan Rapat', 'Pemaparan Materi Pokja'],
        ]);

        $response->assertRedirect("/admin/agendas/{$agenda->id}");

        $this->assertDatabaseHas('agendas', [
            'id' => $agenda->id,
            'notulensi' => "1. Pembukaan oleh Kepala Lembaga.\n2. Pembahasan evaluasi pelaporan semester.",
        ]);

        $this->assertDatabaseHas('agenda_documentations', [
            'agenda_id' => $agenda->id,
            'caption' => 'Suasana Pembukaan Rapat',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'activity_type' => 'UPDATE_AGENDA_MINUTES',
            'user_id' => $superadmin->id,
        ]);
    }

    public function test_user_can_delete_photo_documentation(): void
    {
        Storage::fake('public');
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();
        $doc = AgendaDocumentation::where('agenda_id', $agenda->id)->first();

        if (!$doc) {
            $doc = AgendaDocumentation::create([
                'agenda_id' => $agenda->id,
                'file_path' => 'documentations/sample.jpg',
                'caption' => 'Sample Doc',
            ]);
        }

        $response = $this->actingAs($superadmin)->delete("/admin/agendas/{$agenda->id}/documentations/{$doc->id}");

        $response->assertRedirect();
        $this->assertDatabaseMissing('agenda_documentations', ['id' => $doc->id]);
    }

    public function test_admin_unit_can_access_create_agenda_page(): void
    {
        $unitAkm = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $adminAkm = User::where('unit_id', $unitAkm->id)->firstOrFail();
        $adminAkm->update(['role' => 'admin']);

        $response = $this->actingAs($adminAkm)->get(route('admin.agendas.create'));

        $response->assertStatus(200);
        $response->assertSee('Buat Agenda Rapat Baru');
        $response->assertSee($adminAkm->unit->nama_unit);
    }

    public function test_agenda_creation_auto_calculates_waktu_selesai_if_omitted(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $uniqueTitle = 'Rapat Auto Selesai ' . uniqid();

        $startTime = now()->addDays(3)->startOfHour();

        $response = $this->actingAs($superadmin)->post('/admin/agendas', [
            'judul_rapat' => $uniqueTitle,
            'jenis_rapat' => 'evaluasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Lantai 1',
            'waktu_mulai' => $startTime->format('Y-m-d H:i:s'),
            'waktu_selesai' => '', // omitted
            'is_all_units' => true,
        ]);

        $agenda = Agenda::where('judul_rapat', $uniqueTitle)->first();
        $this->assertNotNull($agenda);
        $this->assertNull($agenda->waktu_selesai);
        $this->assertStringContainsString('WIB s.d. Selesai', $agenda->rentang_waktu);

        // Verify view rendering is null-safe
        $showResponse = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");
        $showResponse->assertStatus(200);
        $showResponse->assertSee('WIB s.d. Selesai');

        $agenda->delete();
    }

    public function test_agenda_creation_normalizes_meeting_link(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $uniqueTitle = 'Rapat Daring Normalisasi ' . uniqid();

        $response = $this->actingAs($superadmin)->post('/admin/agendas', [
            'judul_rapat' => $uniqueTitle,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'meet.google.com/abc-defg-hij', // without https://
            'waktu_mulai' => now()->addDay()->format('Y-m-d H:i:s'),
            'is_all_units' => true,
        ]);

        $agenda = Agenda::where('judul_rapat', $uniqueTitle)->first();
        $this->assertNotNull($agenda);
        $this->assertEquals('https://meet.google.com/abc-defg-hij', $agenda->link_meeting);
    }

    public function test_staff_can_view_agenda_details_via_non_admin_route_and_cannot_view_attendees(): void
    {
        $staff = User::where('role', 'staff')->first();

        // Build the meeting this test needs rather than borrowing one from the seed.
        // `Agenda::where('is_all_units', true)->first()` returns whichever universal
        // meeting happens to hold the lowest id, and the dashboard lists only live or
        // upcoming ones — so the moment that row was marked finished during UAT this
        // assertion failed for reasons that had nothing to do with staff access.
        // A meeting created here is ongoing, so it sorts ahead of the seeded backlog.
        $agenda = Agenda::create([
            'created_by' => User::where('role', 'administrator')->value('id'),
            'judul_rapat' => 'Rapat Detail Staff ' . uniqid(),
            'slug' => 'rapat-detail-staff-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Uji Detail Staff',
            'waktu_mulai' => now()->subMinutes(30),
            'waktu_selesai' => now()->addHour(),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        // Check dashboard displays non-admin link for staff
        $dashboardResponse = $this->actingAs($staff)->get('/dashboard');
        $dashboardResponse->assertStatus(200);
        $dashboardResponse->assertSee("agendas/{$agenda->id}");
        $dashboardResponse->assertDontSee("admin/agendas/{$agenda->id}");

        // Check staff is forbidden from admin agenda detail route
        $adminRouteResponse = $this->actingAs($staff)->get("/admin/agendas/{$agenda->id}");
        $adminRouteResponse->assertStatus(403);

        // Check staff can access the dedicated non-admin agenda detail page
        $detailResponse = $this->actingAs($staff)->get("/agendas/{$agenda->id}");
        $detailResponse->assertStatus(200);
        $detailResponse->assertSee($agenda->judul_rapat);
        $detailResponse->assertSee('Notulensi');
        $detailResponse->assertSee('Kesimpulan Rapat');
        $detailResponse->assertSee('Dokumentasi Foto Rapat');
        $detailResponse->assertSee('Kembali ke Dashboard');

        // Verify staff CANNOT see other participants' attendance list
        $detailResponse->assertDontSee('Peserta Hadir');
        $detailResponse->assertSee('Status Presensi Anda');
    }

    public function test_staff_cannot_bypass_to_view_draft_agenda(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $staff = User::where('role', 'staff')->first();

        $draftAgenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Konsep Agenda Rahasia Internal ' . uniqid(),
            'slug' => 'konsep-agenda-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'status' => 'draft',
            'waktu_mulai' => now()->addDays(5),
            'waktu_selesai' => now()->addDays(5)->addHours(2),
            'is_all_units' => true,
        ]);

        $response = $this->actingAs($staff)->get("/agendas/{$draftAgenda->id}");
        $response->assertStatus(403);
    }

    public function test_staff_cannot_bypass_to_view_other_unit_restricted_agenda(): void
    {
        $unitKlb = \App\Models\Unit::where('kode_unit', 'POKJA-KLB')->first();
        $staffAkm = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-AKM'))->firstOrFail(); // staff in POKJA-AKM
        $superadmin = User::where('role', 'administrator')->first();

        $agendaKlb = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Terbatas KLB Khusus ' . uniqid(),
            'slug' => 'rapat-klb-khusus-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'offline',
            'status' => 'scheduled',
            'waktu_mulai' => now()->addDays(2),
            'waktu_selesai' => now()->addDays(2)->addHours(2),
            'is_all_units' => false,
        ]);
        $agendaKlb->units()->attach($unitKlb->id);

        $response = $this->actingAs($staffAkm)->get("/agendas/{$agendaKlb->id}");
        $response->assertStatus(403);
    }

    public function test_staff_sees_attendance_button_on_ongoing_agenda_detail(): void
    {
        $staff = User::where('role', 'staff')->first();
        $agenda = Agenda::where('is_all_units', true)->first();
        $agenda->update(['status' => 'ongoing']);

        // Remove any prior attendance for this staff so we test the check-in button
        $agenda->attendances()->where('user_id', $staff->id)->delete();

        $response = $this->actingAs($staff)->get("/agendas/{$agenda->id}");
        $response->assertStatus(200);
        $response->assertSee('Isi Presensi Sekarang');
    }

    public function test_admin_agenda_detail_renders_clean_management_actions_without_glitch(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::where('is_all_units', true)->first();
        $agenda->update(['status' => 'ongoing']);

        $response = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");
        $response->assertStatus(200);

        // Assert clean management buttons are present in hero
        $response->assertSee('Daftar Agenda');
        $response->assertSee('Edit Agenda');
        $response->assertSee('Ekspor PDF');
        $response->assertSee('Ekspor Word');
        $response->assertSee('Tutup Rapat &amp; Selesaikan', false);

        // Assert attendance list is visible to admin
        $response->assertSee('Peserta Hadir');

        // Assert shortcut links on panels
        $response->assertSee('Edit Notulensi');
        $response->assertSee('Kelola Notulensi &amp; Foto', false);
    }

    public function test_admin_can_create_and_update_agenda_with_custom_meeting_type(): void
    {
        $superadmin = User::where('role', 'administrator')->first();

        // 1. Create agenda with custom free-text meeting type
        $customTitle = 'Sosialisasi BKD LLDIKTI ' . uniqid();
        $customType = 'Sosialisasi & Workshop BKD 2026';

        $createResponse = $this->actingAs($superadmin)->post('/admin/agendas', [
            'judul_rapat' => $customTitle,
            'jenis_rapat' => $customType,
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Aula Gedung A Lantai 3',
            'waktu_mulai' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDays(2)->addHours(4)->format('Y-m-d H:i:s'),
            'is_all_units' => true,
        ]);

        $agenda = Agenda::where('judul_rapat', $customTitle)->first();
        $this->assertNotNull($agenda);
        $createResponse->assertRedirect(route('admin.agendas.show', $agenda));
        $this->assertEquals($customType, $agenda->jenis_rapat);

        // 2. View create form and assert input text and datalist exist
        $createFormRes = $this->actingAs($superadmin)->get('/admin/agendas/create');
        $createFormRes->assertStatus(200);
        $createFormRes->assertSee('id="jenis_rapat"', false);
        $createFormRes->assertSee('list="jenis_rapat_suggestions"', false);
        $createFormRes->assertSee('<datalist id="jenis_rapat_suggestions">', false);

        // 3. Update agenda with another custom free-text meeting type
        $updatedType = 'Bimbingan Teknis Akreditasi Mandiri';
        $updateResponse = $this->actingAs($superadmin)->put("/admin/agendas/{$agenda->id}", [
            'judul_rapat' => $customTitle,
            'jenis_rapat' => $updatedType,
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang Utama',
            'waktu_mulai' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDays(2)->addHours(4)->format('Y-m-d H:i:s'),
            'is_all_units' => true,
        ]);

        $updateResponse->assertRedirect(route('admin.agendas.show', $agenda));
        $agenda->refresh();
        $this->assertEquals($updatedType, $agenda->jenis_rapat);

        // 4. Detail page displays the custom meeting type
        $detailResponse = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}");
        $detailResponse->assertStatus(200);
        $detailResponse->assertSee($updatedType);
    }

    public function test_administrator_can_filter_agendas_by_unit(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $unitKlb = Unit::where('kode_unit', 'POKJA-KLB')->first();
        $unitTu = Unit::where('kode_unit', 'BAG-TU')->first();

        $agendaKlb = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Internal KLB Filter Test ' . uniqid(),
            'slug' => 'rapat-klb-filter-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang KLB',
            'waktu_mulai' => now()->addDays(3),
            'waktu_selesai' => now()->addDays(3)->addHours(2),
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $agendaKlb->units()->sync([$unitKlb->id]);

        $agendaTu = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Internal TU Filter Test ' . uniqid(),
            'slug' => 'rapat-tu-filter-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang TU',
            'waktu_mulai' => now()->addDays(4),
            'waktu_selesai' => now()->addDays(4)->addHours(2),
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $agendaTu->units()->sync([$unitTu->id]);

        // 1. Agenda index shows unit filter dropdown for Administrator
        $indexResponse = $this->actingAs($superadmin)->get('/admin/agendas');
        $indexResponse->assertStatus(200);
        $indexResponse->assertSee('name="unit_id"', false);
        $indexResponse->assertSee('Semua Sasaran Unit Kerja');

        // 2. Filter by unit KLB
        $filterKlbResponse = $this->actingAs($superadmin)->get("/admin/agendas?unit_id={$unitKlb->id}");
        $filterKlbResponse->assertStatus(200);
        $filterKlbResponse->assertSee($agendaKlb->judul_rapat);
        $filterKlbResponse->assertDontSee($agendaTu->judul_rapat);

        // 3. Filter by unit TU
        $filterTuResponse = $this->actingAs($superadmin)->get("/admin/agendas?unit_id={$unitTu->id}");
        $filterTuResponse->assertStatus(200);
        $filterTuResponse->assertSee($agendaTu->judul_rapat);
        $filterTuResponse->assertDontSee($agendaKlb->judul_rapat);
    }

    public function test_agenda_cannot_be_deleted_if_it_has_attendances(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $staff = User::where('role', 'staff')->first();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat dengan Presensi ' . uniqid(),
            'slug' => 'rapat-presensi-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang 1',
            'waktu_mulai' => now()->subHours(2),
            'waktu_selesai' => now()->subHour(),
            'is_all_units' => true,
            'status' => 'completed',
        ]);

        // Add an attendance record
        \App\Models\Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
            'signed_at' => now()->subHours(2),
            'selfie_path' => 'selfies/test.jpg',
            'signature_path' => 'signatures/test.png',
        ]);

        // Attempt deletion
        $response = $this->actingAs($superadmin)->delete("/admin/agendas/{$agenda->id}");
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('agendas', ['id' => $agenda->id]);

        // Clean up
        $agenda->attendances()->delete();
        $agenda->delete();
    }

    public function test_cannot_manage_minutes_for_cancelled_agenda(): void
    {
        $superadmin = User::where('role', 'administrator')->first();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Dibatalkan ' . uniqid(),
            'slug' => 'rapat-batal-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang 1',
            'waktu_mulai' => now()->addDays(1),
            'waktu_selesai' => now()->addDays(1)->addHours(2),
            'is_all_units' => true,
            'status' => 'cancelled',
        ]);

        // Accessing minutes editor on cancelled agenda should be forbidden (403)
        $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}/notulen")->assertStatus(403);

        // Submitting minutes update on cancelled agenda should be forbidden (403)
        $this->actingAs($superadmin)->put("/admin/agendas/{$agenda->id}/notulen", [
            'notulensi' => 'Catatan rapat dibatalkan',
        ])->assertStatus(403);

        $agenda->delete();
    }

    public function test_agendas_index_displays_draft_tab_after_all_tab(): void
    {
        $superadmin = User::where('role', 'administrator')->first();

        // Create a draft agenda
        $draftAgenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Draf Konsep Rapat ' . uniqid(),
            'slug' => 'draf-konsep-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Draf',
            'waktu_mulai' => now()->addDays(3),
            'waktu_selesai' => now()->addDays(3)->addHours(2),
            'is_all_units' => true,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($superadmin)->get('/admin/agendas');
        $response->assertStatus(200);

        $content = $response->getContent();
        $posSemua = strpos($content, 'Semua (');
        $posDraft = strpos($content, 'Draf / Konsep (');
        $posBerlangsung = strpos($content, 'Sedang Berlangsung (');

        $this->assertNotFalse($posSemua, 'Tab Semua should be visible');
        $this->assertNotFalse($posDraft, 'Tab Draf / Konsep should be visible');
        $this->assertNotFalse($posBerlangsung, 'Tab Sedang Berlangsung should be visible');
        $this->assertTrue($posSemua < $posDraft, 'Tab Draf / Konsep must be placed after tab Semua');
        $this->assertTrue($posDraft < $posBerlangsung, 'Tab Draf / Konsep must be placed before tab Sedang Berlangsung');

        // Clean up
        $draftAgenda->delete();
    }

    public function test_filter_draft_agendas_works_for_admin_and_admin_unit(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $unitAkm = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $adminAkm = User::where('unit_id', $unitAkm->id)->firstOrFail();
        $adminAkm->update(['role' => 'admin']);
        $unitKlb = Unit::where('kode_unit', 'POKJA-KLB')->first();

        // Draft for all units
        $draftUniversal = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Universal Draft ' . uniqid(),
            'slug' => 'universal-draft-' . uniqid(),
            'jenis_rapat' => 'pleno',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Pleno',
            'waktu_mulai' => now()->addDays(4),
            'waktu_selesai' => now()->addDays(4)->addHours(2),
            'is_all_units' => true,
            'status' => 'draft',
        ]);

        // Draft for AKM unit only
        $draftAkm = Agenda::create([
            'created_by' => $adminAkm->id,
            'judul_rapat' => 'AKM Draft ' . uniqid(),
            'slug' => 'akm-draft-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang AKM',
            'waktu_mulai' => now()->addDays(5),
            'waktu_selesai' => now()->addDays(5)->addHours(2),
            'is_all_units' => false,
            'status' => 'draft',
        ]);
        $draftAkm->units()->attach($unitAkm->id);

        // Draft for KLB unit only
        $draftKlb = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'KLB Draft ' . uniqid(),
            'slug' => 'klb-draft-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang KLB',
            'waktu_mulai' => now()->addDays(6),
            'waktu_selesai' => now()->addDays(6)->addHours(2),
            'is_all_units' => false,
            'status' => 'draft',
        ]);
        $draftKlb->units()->attach($unitKlb->id);

        // Verify scopeDraft method
        $this->assertTrue(Agenda::draft()->where('id', $draftUniversal->id)->exists());

        // Superadmin filters ?status=draft -> sees all 3 drafts
        $superadminResponse = $this->actingAs($superadmin)->get('/admin/agendas?status=draft');
        $superadminResponse->assertStatus(200);
        $superadminResponse->assertSee($draftUniversal->judul_rapat);
        $superadminResponse->assertSee($draftAkm->judul_rapat);
        $superadminResponse->assertSee($draftKlb->judul_rapat);

        // Admin AKM filters ?status=draft -> sees universal and AKM draft, but NOT KLB draft
        $akmResponse = $this->actingAs($adminAkm)->get('/admin/agendas?status=draft');
        $akmResponse->assertStatus(200);
        $akmResponse->assertSee($draftUniversal->judul_rapat);
        $akmResponse->assertSee($draftAkm->judul_rapat);
        $akmResponse->assertDontSee($draftKlb->judul_rapat);

        // Clean up
        $draftAkm->units()->detach();
        $draftAkm->delete();
        $draftKlb->units()->detach();
        $draftKlb->delete();
        $draftUniversal->delete();
    }

    public function test_create_and_edit_agenda_page_renders_wib_schedule_picker(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $agenda = Agenda::first();

        // 1. Create page checks
        $createRes = $this->actingAs($superadmin)->get('/admin/agendas/create');
        $createRes->assertStatus(200);
        $createRes->assertSee('wib-schedule-picker-root', false);
        $createRes->assertSee('Waktu Mulai Rapat');
        $createRes->assertSee('Waktu Selesai Rapat');
        $createRes->assertSee('Pukul (WIB)');
        $createRes->assertSee('WIB (UTC+7)');
        $createRes->assertSee('Hingga Selesai');
        $createRes->assertDontSee('24 Jam (WIB)');
        $createRes->assertDontSee('(Opsional)');
        $createRes->assertDontSee('Pilihan Cepat Jam:');
        $createRes->assertDontSee('Tambah Durasi / Preset:');
        $createRes->assertDontSee('type="datetime-local"', false);

        // 2. Edit page checks
        $editRes = $this->actingAs($superadmin)->get("/admin/agendas/{$agenda->id}/edit");
        $editRes->assertStatus(200);
        $editRes->assertSee('wib-schedule-picker-root', false);
        $editRes->assertSee('Waktu Mulai Rapat');
        $editRes->assertSee('Waktu Selesai Rapat');
        $editRes->assertSee('Pukul (WIB)');
        $editRes->assertDontSee('24 Jam (WIB)');
        $editRes->assertDontSee('(Opsional)');
        $editRes->assertDontSee('Pilihan Cepat Jam:');
        $editRes->assertDontSee('type="datetime-local"', false);
    }

    public function test_admin_can_create_agenda_without_end_time(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $title = 'Rapat Koordinasi Hingga Selesai ' . uniqid();
        $startStr = now()->addDays(2)->format('Y-m-d') . 'T09:00';

        $response = $this->actingAs($superadmin)->post('/admin/agendas', [
            'judul_rapat' => $title,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Utama',
            'waktu_mulai' => $startStr,
            'waktu_selesai' => '', // Empty string for "Hingga Selesai"
            'is_all_units' => true,
            'status' => 'scheduled',
        ]);

        $agenda = Agenda::where('judul_rapat', $title)->first();
        $this->assertNotNull($agenda);
        // The system stores null for "Hingga Selesai" agendas
        $this->assertNull($agenda->waktu_selesai);
        $this->assertStringContainsString('WIB s.d. Selesai', $agenda->rentang_waktu);
        $response->assertRedirect("/admin/agendas/{$agenda->id}");

        $agenda->delete();
    }

    public function test_admin_can_update_agenda_to_until_finished(): void
    {
        $superadmin = User::where('role', 'administrator')->first();
        $startTime = now()->addDays(4)->setTime(10, 0);
        $endTime = now()->addDays(4)->setTime(12, 0);

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Update Hingga Selesai ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat 2',
            'waktu_mulai' => $startTime,
            'waktu_selesai' => $endTime,
            'is_all_units' => true,
            'status' => 'scheduled',
        ]);

        $this->assertNotNull($agenda->waktu_selesai);

        // Update with empty waktu_selesai (checking "Hingga Selesai")
        $response = $this->actingAs($superadmin)->put("/admin/agendas/{$agenda->id}", [
            'judul_rapat' => $agenda->judul_rapat,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat 2',
            'waktu_mulai' => $startTime->format('Y-m-d H:i:s'),
            'waktu_selesai' => '',
            'is_all_units' => true,
            'status' => 'scheduled',
        ]);

        $response->assertRedirect("/admin/agendas/{$agenda->id}");

        $agenda->refresh();
        $this->assertNull($agenda->waktu_selesai);
        $this->assertEquals('10:00 WIB s.d. Selesai', $agenda->rentang_waktu);

        // Verify views render correctly without errors
        $indexResponse = $this->actingAs($superadmin)->get('/admin/agendas');
        $indexResponse->assertStatus(200);
        $indexResponse->assertSee('WIB s.d. Selesai');

        $agenda->delete();
    }

    public function test_admin_and_admin_unit_can_access_edit_form_for_ongoing_agenda_with_null_end_time(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Ongoing Null End ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Utama ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(30),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $response = $this->actingAs($superadmin)->get(route('admin.agendas.edit', $agenda));
        $response->assertStatus(200);
        $response->assertSee('Agenda Rapat Sedang Berlangsung (Presensi Dibuka)');
        $response->assertSee('Hingga Selesai');

        // Admin Unit can also access edit form for their own unit's ongoing agenda
        $unit = Unit::firstOrFail();
        $adminUnit = User::where('unit_id', $unit->id)->firstOrFail();
        $adminUnit->update(['role' => 'admin']);

        $agendaUnit = Agenda::create([
            'created_by' => $adminUnit->id,
            'judul_rapat' => 'Rapat Unit Ongoing ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Unit ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(20),
            'waktu_selesai' => null,
            'is_all_units' => false,
            'status' => 'ongoing',
        ]);
        $agendaUnit->units()->attach($unit->id);

        $responseUnit = $this->actingAs($adminUnit)->get(route('admin.agendas.edit', $agendaUnit));
        $responseUnit->assertStatus(200);
        $responseUnit->assertSee('Agenda Rapat Sedang Berlangsung (Presensi Dibuka)');
    }

    public function test_admin_can_update_ongoing_agenda_with_null_end_time(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Koordinasi Berjalan ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang 1 ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $newTitle = 'Rapat Koordinasi Berjalan (Diperbarui) ' . uniqid();
        $newRoom = 'Ruang Sidang 2 ' . uniqid();

        $response = $this->actingAs($superadmin)->put(route('admin.agendas.update', $agenda), [
            'judul_rapat' => $newTitle,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => $newRoom,
            'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
            'waktu_selesai' => '',
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $response->assertRedirect(route('admin.agendas.show', $agenda));
        $response->assertSessionHas('success');

        $agenda->refresh();
        $this->assertEquals($newTitle, $agenda->judul_rapat);
        $this->assertEquals($newRoom, $agenda->lokasi_ruang);
        $this->assertNull($agenda->waktu_selesai);
        $this->assertEquals('ongoing', $agenda->status);
    }

    public function test_admin_can_update_ongoing_agenda_from_null_to_definite_end_time(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Fleksibel Menjadi Definitif ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang 3 ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $endTime = now()->addHours(2)->setMinute(0);

        $response = $this->actingAs($superadmin)->put(route('admin.agendas.update', $agenda), [
            'judul_rapat' => $agenda->judul_rapat,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => $agenda->lokasi_ruang,
            'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
            'waktu_selesai' => $endTime->format('Y-m-d\TH:i'),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $response->assertRedirect(route('admin.agendas.show', $agenda));
        $response->assertSessionHas('success');

        $agenda->refresh();
        $this->assertNotNull($agenda->waktu_selesai);
        $this->assertEquals($endTime->format('Y-m-d H:i'), $agenda->waktu_selesai->format('Y-m-d H:i'));
    }

    public function test_status_scheduled_is_disabled_in_edit_view_if_ongoing_agenda_has_attendances(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat dengan Presensi ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang 4 ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(25),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        \App\Models\Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $superadmin->id,
            'selfie_path' => 'attendances/test_selfie.jpg',
            'signature_path' => 'attendances/test_sig.png',
            'signed_at' => now(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit Test',
        ]);

        $response = $this->actingAs($superadmin)->get(route('admin.agendas.edit', $agenda));
        $response->assertStatus(200);
        $response->assertSee('(Terkunci: Presensi Masuk)');
    }

    public function test_edit_agenda_renders_cleanly_when_suggestions_config_is_null(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Config Null ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Test ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        config(['agenda.jenis_rapat_suggestions' => null]);

        $response = $this->actingAs($superadmin)->get(route('admin.agendas.edit', $agenda));
        $response->assertStatus(200);
        $response->assertSee('Jenis Pertemuan');
        $response->assertSee('id="jenis_rapat_suggestions"', false);
    }

    public function test_edit_agenda_handles_unexpected_exception_with_graceful_redirect(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Test Graceful ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Test ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $mockAgenda = \Mockery::mock($agenda)->makePartial();
        $mockAgenda->shouldReceive('load')->andThrow(new \RuntimeException('Simulasi kegagalan query relasi'));
        \Illuminate\Support\Facades\Gate::policy(get_class($mockAgenda), \App\Policies\AgendaPolicy::class);

        $this->actingAs($superadmin);
        $controller = app(\App\Http\Controllers\AgendaController::class);
        $response = $controller->edit($mockAgenda);

        $this->assertTrue($response->isRedirect(route('admin.agendas.show', $agenda)));
        $this->assertEquals(
            'Terjadi kendala saat memuat formulir edit agenda. Silakan coba kembali beberapa saat lagi.',
            session('error')
        );
    }

    public function test_update_agenda_request_handles_conflict_exception_gracefully(): void
    {
        Agenda::query()->delete();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Test Request ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Test ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => null,
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $request = \App\Http\Requests\Agenda\UpdateAgendaRequest::create(
            route('admin.agendas.update', $agenda),
            'PUT',
            [
                'judul_rapat' => 'Judul Diperbarui',
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'offline',
                'lokasi_ruang' => 'Ruang Test',
                'waktu_mulai' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
                'is_all_units' => true,
                'status' => 'ongoing',
            ]
        );
        $route = new \Illuminate\Routing\Route('PUT', 'admin/agendas/{agenda}', []);
        $route->bind($request);
        $route->setParameter('agenda', $agenda);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $superadmin);

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $request->rules());
        $request->withValidator($validator);

        // Request completes without throwing unhandled HTTP 500 exception
        $this->assertFalse($validator->fails());
    }

    public function test_admin_can_fetch_paginated_candidates_and_staff_is_forbidden(): void
    {
        $superadmin = User::where('role', 'administrator')->firstOrFail();
        $staff = User::where('role', 'staff')->where('is_active', true)->firstOrFail();

        $staffResponse = $this->actingAs($staff)->getJson('/admin/agendas/candidates?search=a');
        $staffResponse->assertStatus(403);

        $adminResponse = $this->actingAs($superadmin)->getJson('/admin/agendas/candidates?search=' . urlencode($superadmin->name) . '&per_page=100');
        $adminResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => ['id', 'name', 'nip', 'unit_id', 'unit_code', 'unit_name', 'initials'],
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'has_more'],
            ]);

        $this->assertLessThanOrEqual(25, (int) $adminResponse->json('meta.per_page'));
        $ids = collect($adminResponse->json('data'))->pluck('id')->all();
        $this->assertContains($superadmin->id, $ids);
    }

    public function test_unit_id_filter_includes_all_units_and_selected_users_from_target_unit(): void
    {
        $superadmin = User::where('role', 'administrator')->firstOrFail();
        $unitA = Unit::firstOrFail();
        $unitB = Unit::where('id', '!=', $unitA->id)->firstOrFail();
        $staffInUnitA = User::where('unit_id', $unitA->id)->where('is_active', true)->firstOrFail();

        $plenoAgenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Pleno Filter Unit ' . uniqid(),
            'slug' => 'rapat-pleno-filter-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Aula Pleno',
            'waktu_mulai' => now()->addDays(5),
            'waktu_selesai' => now()->addDays(5)->addHours(2),
            'target_type' => 'all_units',
            'is_all_units' => true,
            'status' => 'scheduled',
        ]);

        $selectedUserAgenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Undangan ASN Unit A ' . uniqid(),
            'slug' => 'rapat-asn-unita-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/9988776655',
            'waktu_mulai' => now()->addDays(6),
            'waktu_selesai' => now()->addDays(6)->addHours(2),
            'target_type' => 'selected_users',
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $selectedUserAgenda->invitedUsers()->sync([$staffInUnitA->id]);

        $otherUnitAgenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Internal Unit B ' . uniqid(),
            'slug' => 'rapat-internal-unitb-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Unit B',
            'waktu_mulai' => now()->addDays(7),
            'waktu_selesai' => now()->addDays(7)->addHours(2),
            'target_type' => 'selected_units',
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $otherUnitAgenda->units()->sync([$unitB->id]);

        $response = $this->actingAs($superadmin)->get("/admin/agendas?unit_id={$unitA->id}");
        $response->assertOk();
        $response->assertSee($plenoAgenda->judul_rapat);
        $response->assertSee($selectedUserAgenda->judul_rapat);
        $response->assertDontSee($otherUnitAgenda->judul_rapat);
    }

    public function test_pimpinan_and_admin_can_add_adhoc_participants_on_selected_units_meeting_without_overwriting_units(): void
    {
        $superadmin = User::where('role', 'administrator')->firstOrFail();
        $units = Unit::where('is_active', true)->orderBy('id')->take(2)->get();
        $this->assertCount(2, $units);
        [$unitA, $unitB] = [$units[0], $units[1]];

        $plainStaff = User::create([
            'name' => 'Staff Biasa Unit A',
            'username' => 'staff_plain_' . uniqid(),
            'nip' => (string) random_int(100000000000000000, 999999999999999999),
            'email' => 'plain_' . uniqid() . '@lldikti10.test',
            'password' => bcrypt('Secret123!'),
            'role' => 'staff',
            'unit_id' => $unitA->id,
            'is_active' => true,
        ]);

        $pimpinan = User::create([
            'name' => 'Staff Pimpinan Unit B',
            'username' => 'staff_pimp_' . uniqid(),
            'nip' => (string) random_int(100000000000000000, 999999999999999999),
            'email' => 'pimp_' . uniqid() . '@lldikti10.test',
            'password' => bcrypt('Secret123!'),
            'role' => 'staff',
            'unit_id' => $unitB->id,
            'is_active' => true,
        ]);

        $extraStaff = User::create([
            'name' => 'ASN Tambahan Unit B',
            'username' => 'staff_extra_' . uniqid(),
            'nip' => (string) random_int(100000000000000000, 999999999999999999),
            'email' => 'extra_' . uniqid() . '@lldikti10.test',
            'password' => bcrypt('Secret123!'),
            'role' => 'staff',
            'unit_id' => $unitB->id,
            'is_active' => true,
        ]);

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'pimpinan_id' => $pimpinan->id,
            'judul_rapat' => 'Rapat Unit A + Adhoc ' . uniqid(),
            'slug' => 'rapat-unit-adhoc-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/555666',
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'status' => 'ongoing',
        ]);
        $agenda->units()->sync([$unitA->id]);

        $this->assertFalse($agenda->fresh()->isUserEligible($extraStaff));

        // Plain staff cannot access candidates or add participants
        $this->actingAs($plainStaff)
            ->getJson("/admin/agendas/candidates?agenda_id={$agenda->id}")
            ->assertForbidden();

        $this->actingAs($plainStaff)
            ->postJson("/admin/agendas/{$agenda->id}/participants", ['user_ids' => [$extraStaff->id]])
            ->assertForbidden();

        // Pimpinan (even with role=staff) can fetch candidates & add ad-hoc participants
        $this->actingAs($pimpinan)
            ->getJson("/admin/agendas/candidates?agenda_id={$agenda->id}")
            ->assertOk();

        $this->actingAs($pimpinan)
            ->postJson("/admin/agendas/{$agenda->id}/participants", [
                'user_ids' => [$extraStaff->id],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $agenda->refresh()->load(['units', 'invitedUsers']);
        $this->assertTrue($agenda->units->contains('id', $unitA->id));
        $this->assertTrue($agenda->invitedUsers->contains('id', $extraStaff->id));
        $this->assertTrue($agenda->isUserEligible($extraStaff));
        $this->assertSame(
            $unitA->users()->where('is_active', true)->count() + 3, // + pimpinan, creator as effective notulis, & extraStaff in unitB
            $agenda->total_invited
        );
    }
}



