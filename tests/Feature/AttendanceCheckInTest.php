<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendanceCheckInTest extends TestCase
{
    private string $validJpegBase64 = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    private string $validPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $staff = User::where('role', 'staff')->first();
        if ($staff) {
            Attendance::where('user_id', $staff->id)->delete();
        }
    }

    public function test_user_can_view_attendance_portal(): void
    {
        $staff = User::where('role', 'staff')->first();

        $response = $this->actingAs($staff)->get('/presensi');

        $response->assertStatus(200);
        $response->assertSee('Portal Presensi Kehadiran');
    }

    public function test_staff_sidebar_navigation_contains_only_dashboard_and_history(): void
    {
        $staff = User::where('role', 'staff')->first();

        $response = $this->actingAs($staff)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertSee('Dashboard');
        $response->assertSee('Riwayat Presensi');
        $response->assertDontSee('Portal Presensi');
    }

    public function test_attendance_history_filter_does_not_contain_portal_presensi_button(): void
    {
        $staff = User::where('role', 'staff')->first();

        $response = $this->actingAs($staff)->get(route('attendances.history'));

        $response->assertStatus(200);
        $response->assertDontSee('Portal Presensi Aktif');
    }

    public function test_user_can_view_checkin_form_for_ongoing_meeting(): void
    {
        $staff = User::where('role', 'staff')->first();
        $agenda = Agenda::first();
        $agenda->update(['status' => 'ongoing', 'is_all_units' => true]);

        $response = $this->actingAs($staff)->get("/agendas/{$agenda->id}/presensi");

        $response->assertStatus(200);
        $response->assertSee('Formulir Presensi Rapat Kedinasan');
        $response->assertSee('Foto Selfie Wajah');
        $response->assertSee('Tanda Tangan Digital');
    }

    public function test_user_cannot_access_checkin_for_scheduled_meeting(): void
    {
        $staff = User::where('role', 'staff')->first();
        $scheduledAgenda = Agenda::first();
        $scheduledAgenda->update(['status' => 'scheduled']);

        $response = $this->actingAs($staff)->get("/agendas/{$scheduledAgenda->id}/presensi");

        $response->assertRedirect("/agendas/{$scheduledAgenda->id}");
        $response->assertSessionHas('error');
    }

    public function test_ineligible_user_cannot_access_checkin_for_restricted_unit_meeting(): void
    {
        $unitKlb = Unit::where('kode_unit', 'POKJA-KLB')->first();
        $staffAkm = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-AKM'))->firstOrFail(); // staff in POKJA-AKM
        $creatorKlb = User::where('unit_id', $unitKlb->id)->first()
            ?? User::where('role', 'administrator')->firstOrFail();

        $agendaKlb = Agenda::create([
            'created_by' => $creatorKlb->id,
            'judul_rapat' => 'Rapat Terbatas Khusus KLB ' . uniqid(),
            'slug' => 'rapat-klb-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang 1',
            'waktu_mulai' => now(),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'status' => 'ongoing',
        ]);
        $agendaKlb->units()->sync([$unitKlb->id]);

        $response = $this->actingAs($staffAkm)->get("/agendas/{$agendaKlb->id}/presensi");

        $response->assertStatus(403);
    }

    public function test_user_can_successfully_check_in_with_canvas_base64_media(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $staff = User::where('role', 'staff')->firstOrFail();
        
        $agenda = Agenda::create([
            'created_by' => $staff->id,
            'judul_rapat' => 'Rapat Presensi Test ' . uniqid(),
            'slug' => 'rapat-presensi-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'waktu_mulai' => now(),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $response = $this->actingAs($staff)->post("/agendas/{$agenda->id}/presensi", [
            'selfie_data' => $this->validJpegBase64,
            'signature_data' => $this->validPngBase64,
        ]);

        $this->assertDatabaseHas('attendances', [
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
        ]);

        $attendance = Attendance::where('agenda_id', $agenda->id)->where('user_id', $staff->id)->first();
        $this->assertNotNull($attendance);

        // Verify biometric files stored in private local disk, never public disk
        Storage::disk('local')->assertExists($attendance->selfie_path);
        Storage::disk('local')->assertExists($attendance->signature_path);
        Storage::disk('public')->assertMissing($attendance->selfie_path);
        Storage::disk('public')->assertMissing($attendance->signature_path);

        // Verify Audit Log
        $this->assertDatabaseHas('activity_logs', [
            'activity_type' => 'RECORD_ATTENDANCE',
            'user_id' => $staff->id,
        ]);

        $response->assertRedirect("/agendas/{$agenda->id}/presensi/{$attendance->id}/sukses");

        // Receipt page must reference protected streaming routes, not public /storage URLs
        $receipt = $this->actingAs($staff)->get(route('attendances.success', [$agenda, $attendance]));
        $receipt->assertStatus(200);
        $receipt->assertSee(route('attendances.selfie', $attendance));
        $receipt->assertSee(route('attendances.signature', $attendance));
        $receipt->assertDontSee('/storage/attendances/');
    }

    public function test_anti_double_checkin_prevention(): void
    {
        Storage::fake('public');
        $staff = User::where('role', 'staff')->firstOrFail();
        $agenda = Agenda::where('judul_rapat', 'like', 'Rapat Presensi Test%')->first();

        if (!$agenda) {
            $agenda = Agenda::create([
                'created_by' => $staff->id,
                'judul_rapat' => 'Rapat Double Test ' . uniqid(),
                'slug' => 'rapat-double-' . uniqid(),
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'offline',
                'waktu_mulai' => now(),
                'waktu_selesai' => now()->addHours(2),
                'is_all_units' => true,
                'status' => 'ongoing',
            ]);
            Attendance::create([
                'agenda_id' => $agenda->id,
                'user_id' => $staff->id,
                'signed_at' => now(),
                'selfie_path' => 'attendances/test_selfie.jpg',
                'signature_path' => 'attendances/test_sig.png',
            ]);
        }

        // Second attempt by the same staff
        $response = $this->actingAs($staff)->post("/agendas/{$agenda->id}/presensi", [
            'selfie_data' => $this->validJpegBase64,
            'signature_data' => $this->validPngBase64,
        ]);

        $this->assertEquals(1, Attendance::where('agenda_id', $agenda->id)->where('user_id', $staff->id)->count());
    }

    public function test_user_can_view_official_attendance_receipt(): void
    {
        $staff = User::where('role', 'staff')->firstOrFail();
        $attendance = Attendance::where('user_id', $staff->id)->latest('id')->first();

        if (!$attendance) {
            $agenda = Agenda::first();
            $attendance = Attendance::create([
                'agenda_id' => $agenda->id,
                'user_id' => $staff->id,
                'signed_at' => now(),
                'selfie_path' => 'attendances/test_selfie.jpg',
                'signature_path' => 'attendances/test_sig.png',
            ]);
        }

        $response = $this->actingAs($staff)->get("/agendas/{$attendance->agenda_id}/presensi/{$attendance->id}/sukses");

        $response->assertStatus(200);
        $response->assertSee('Tanda Terima Presensi Digital');
        $response->assertSee($staff->name);
        $response->assertSee($staff->nip);
        $response->assertSee('Kembali ke Dashboard');
        $response->assertDontSee('Portal Presensi');
    }

    public function test_attendance_rejects_disallowed_image_extension_payload(): void
    {
        $staff = User::where('role', 'staff')->firstOrFail();
        $agenda = Agenda::first();
        $agenda->update(['status' => 'ongoing', 'is_all_units' => true]);

        // Attempt submission with php extension payload
        $maliciousPayload = 'data:image/php;base64,PD9waHAgcGhwaW5mbygpOyA/Pg==';

        $response = $this->actingAs($staff)->post("/agendas/{$agenda->id}/presensi", [
            'selfie_data' => $maliciousPayload,
            'signature_data' => $this->validPngBase64,
        ]);

        $response->assertSessionHasErrors(['selfie_data']);
    }

    public function test_responses_contain_enterprise_security_headers(): void
    {
        $httpResponse = $this->get('/login');

        $httpResponse->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $httpResponse->assertHeader('X-Content-Type-Options', 'nosniff');
        $httpResponse->assertHeader('X-XSS-Protection', '1; mode=block');
        $httpResponse->assertHeaderMissing('Strict-Transport-Security');
        $this->assertStringContainsString("default-src 'self'", $httpResponse->headers->get('Content-Security-Policy'));

        $httpsResponse = $this->get('https://localhost/login');
        $httpsResponse->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_user_can_view_attendance_history_with_search_filter(): void
    {
        $staff = User::where('role', 'staff')->firstOrFail();

        $response = $this->actingAs($staff)->get(route('attendances.history', ['search' => 'Rapat']));

        $response->assertStatus(200);
        $response->assertSee('Riwayat Presensi Rapat');
    }

    public function test_attendance_history_shows_empty_state_when_search_not_found(): void
    {
        $staff = User::where('role', 'staff')->firstOrFail();

        $response = $this->actingAs($staff)->get(route('attendances.history', ['search' => 'NonExistentMeetingKeyword9999']));

        $response->assertStatus(200);
        $response->assertSee('Belum ada catatan kehadiran rapat yang ditemukan.');
        $response->assertSee('Reset Pencarian');
    }

    public function test_administrator_can_check_in_to_any_unit_scoped_meeting(): void
    {
        Storage::fake('public');

        $unitKlb = Unit::where('kode_unit', 'POKJA-KLB')->first();
        $superadmin = User::where('role', 'administrator')->first();

        // Meeting is strictly scoped to KLB unit (Superadmin has unit_id = null)
        $agendaKlb = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Koordinasi Khusus KLB ' . uniqid(),
            'slug' => 'rapat-klb-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat KLB',
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'status' => 'ongoing',
        ]);
        $agendaKlb->units()->sync([$unitKlb->id]);

        // 1. Superadmin can access check-in page without 403
        $pageResponse = $this->actingAs($superadmin)->get("/agendas/{$agendaKlb->id}/presensi");
        $pageResponse->assertStatus(200);
        $pageResponse->assertSee('Formulir Presensi Rapat Kedinasan');

        // 2. Admin agenda detail page shows "Isi Presensi Sekarang"
        $detailResponse = $this->actingAs($superadmin)->get("/admin/agendas/{$agendaKlb->id}");
        $detailResponse->assertStatus(200);
        $detailResponse->assertSee('Isi Presensi Sekarang');
        $detailResponse->assertDontSee('Isi Presensi Saya');

        // 3. Superadmin can submit attendance check-in
        $submitResponse = $this->actingAs($superadmin)->post("/agendas/{$agendaKlb->id}/presensi", [
            'selfie_data' => $this->validJpegBase64,
            'signature_data' => $this->validPngBase64,
        ]);

        $attendance = Attendance::where('agenda_id', $agendaKlb->id)
            ->where('user_id', $superadmin->id)
            ->first();

        $this->assertNotNull($attendance);
        $submitResponse->assertRedirect(route('attendances.success', [$agendaKlb, $attendance]));

        // 4. Admin agenda detail page now shows "Sudah Mengisi Presensi" badge and "Bukti Presensi" button
        $detailAfterResponse = $this->actingAs($superadmin)->get("/admin/agendas/{$agendaKlb->id}");
        $detailAfterResponse->assertStatus(200);
        $detailAfterResponse->assertSee('Sudah Mengisi Presensi');
        $detailAfterResponse->assertSee('Bukti Presensi');
        $detailAfterResponse->assertSee(route('attendances.success', [$agendaKlb, $attendance]), false);
        $detailAfterResponse->assertDontSee('Anda Sudah Hadir');
    }

    public function test_admin_unit_can_view_attendance_badge_of_staff_in_their_unit(): void
    {
        $unitAkm = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $adminAkm = User::where('unit_id', $unitAkm->id)->firstOrFail();
        $adminAkm->update(['role' => 'admin']);
        $staffAkm = User::where('unit_id', $unitAkm->id)->where('id', '!=', $adminAkm->id)->firstOrFail();
        $superadmin = User::where('role', 'administrator')->first();

        // Agenda created by Superadmin
        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Pleno Lembaga ' . uniqid(),
            'slug' => 'rapat-pleno-' . uniqid(),
            'jenis_rapat' => 'pleno',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Aula',
            'waktu_mulai' => now()->subHours(2),
            'waktu_selesai' => now()->addHours(1),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        $attendance = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staffAkm->id,
            'signed_at' => now(),
            'selfie_path' => 'selfies/staff.jpg',
            'signature_path' => 'signatures/staff.png',
        ]);

        // Admin Unit can view digital attendance badge of staff in their unit
        $response = $this->actingAs($adminAkm)->get(route('attendances.success', [$agenda, $attendance]));
        $response->assertStatus(200);
        $response->assertSee('Tanda Terima Presensi Digital');
        $response->assertSee($staffAkm->name);
    }

    public function test_has_user_attended_uses_eager_loaded_relation_without_extra_queries(): void
    {
        $user = User::where('role', 'staff')->first();
        $agenda = Agenda::with('attendances')->first();

        // Enable query log
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $initialQueryCount = count(\Illuminate\Support\Facades\DB::getQueryLog());

        // Call hasUserAttended when attendances is already eager loaded
        $attended = $agenda->hasUserAttended($user);

        // Zero additional queries should be executed because attendances was eager loaded
        $afterQueryCount = count(\Illuminate\Support\Facades\DB::getQueryLog());
        $this->assertEquals($initialQueryCount, $afterQueryCount);
    }

    public function test_attendance_success_receipt_displays_full_device_metadata_without_truncation(): void
    {
        $staff = User::where('role', 'staff')->firstOrFail();
        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Koordinasi Uji Device User Agent ' . uniqid(),
            'tanggal' => now()->toDateString(),
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
            'tempat' => 'Ruang Sidang Utama',
            'status' => 'ongoing',
            'tipe_rapat' => 'offline',
            'created_by' => $staff->id,
        ]);

        $fullUserAgent = 'Mozilla/5.0 (Linux; Android 14; SM-S928B Build/UP1A.231005.007; wv) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.6613.127 Mobile Safari/537.36';

        $attendance = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
            'signed_at' => now(),
            'ip_address' => '192.168.1.105',
            'user_agent' => $fullUserAgent,
            'selfie_path' => 'selfies/test.jpg',
            'signature_path' => 'signatures/test.png',
        ]);

        $this->assertEquals('Google Chrome (Android)', $attendance->device_label);

        $response = $this->actingAs($staff)->get(route('attendances.success', [$agenda, $attendance]));

        $response->assertStatus(200);
        $response->assertSee('Informasi Jaringan');
        $response->assertSee('Google Chrome (Android)');
        $response->assertSee('192.168.1.105');
        $response->assertSee($fullUserAgent);
        $response->assertSee('break-words');
        $response->assertSee('select-all');

        // Cleanup created test entities to preserve pristine state
        $attendance->delete();
        $agenda->delete();
    }

    public function test_web_biometric_streaming_supports_local_and_legacy_public_fallback_with_policy(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $staff = User::where('role', 'staff')->firstOrFail();
        $otherStaff = User::where('role', 'staff')->where('id', '!=', $staff->id)->firstOrFail();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'judul_rapat' => 'Rapat Streaming Media Test ' . uniqid(),
            'slug' => 'rapat-stream-media-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang 1',
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        // 1. Primary private 'local' disk files
        $localSelfie = "attendances/{$agenda->id}/selfies/local_web_selfie.jpg";
        $localSig = "attendances/{$agenda->id}/signatures/local_web_sig.png";
        Storage::disk('local')->put($localSelfie, 'local-web-selfie-bytes');
        Storage::disk('local')->put($localSig, 'local-web-sig-bytes');

        $attendance = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
            'signed_at' => now(),
            'selfie_path' => $localSelfie,
            'signature_path' => $localSig,
        ]);

        $this->actingAs($staff)
            ->get(route('attendances.selfie', $attendance))
            ->assertOk();
        $this->assertEquals('local-web-selfie-bytes', $this->actingAs($staff)->get(route('attendances.selfie', $attendance))->streamedContent());
        $this->assertEquals('local-web-sig-bytes', $this->actingAs($superadmin)->get(route('attendances.signature', $attendance))->streamedContent());

        // Unauthorized unrelated staff must get 403
        $this->actingAs($otherStaff)
            ->get(route('attendances.selfie', $attendance))
            ->assertStatus(403);
        $this->actingAs($otherStaff)
            ->get(route('attendances.signature', $attendance))
            ->assertStatus(403);

        // 2. Legacy 'public' disk fallback for older attendance rows
        $legacySelfie = "attendances/{$agenda->id}/selfies/legacy_selfie.jpg";
        $legacySig = "attendances/{$agenda->id}/signatures/legacy_sig.png";
        Storage::disk('public')->put($legacySelfie, 'legacy-public-selfie-bytes');
        Storage::disk('public')->put($legacySig, 'legacy-public-sig-bytes');

        $attendance->update([
            'selfie_path' => $legacySelfie,
            'signature_path' => $legacySig,
        ]);

        $legacySelfieRes = $this->actingAs($staff)->get(route('attendances.selfie', $attendance));
        $legacySelfieRes->assertOk();
        $this->assertEquals('legacy-public-selfie-bytes', $legacySelfieRes->streamedContent());

        $legacySigRes = $this->actingAs($staff)->get(route('attendances.signature', $attendance));
        $legacySigRes->assertOk();
        $this->assertEquals('legacy-public-sig-bytes', $legacySigRes->streamedContent());
    }

    public function test_admin_and_staff_agenda_detail_pages_have_consistent_attendance_and_minutes_terminology(): void
    {
        $superadmin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $staff = User::where('role', 'staff')->where('is_active', true)->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'pimpinan_id' => $superadmin->id,
            'judul_rapat' => 'Rapat Paritas Terminologi Detail ' . uniqid(),
            'slug' => 'paritas-terminologi-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Utama',
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => now()->addHours(2),
            'target_type' => 'all_units',
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);

        // 1. Before attendance check-in (ongoing): consistent terminology on both admin & staff detail views
        $adminBefore = $this->actingAs($superadmin)->get(route('admin.agendas.show', $agenda));
        $adminBefore->assertOk()
            ->assertSee('Isi Presensi Sekarang')
            ->assertSee('Penyelenggara:')
            ->assertSee('Kelola Notulensi &amp; Foto', false)
            ->assertSee('Notulensi &amp; Kesimpulan Rapat', false)
            ->assertSee('Catatan Jalannya Rapat (Notulensi)')
            ->assertSee('Kesimpulan &amp; Rencana Tindak Lanjut (RTL)', false)
            ->assertSee('Dokumentasi Foto Rapat')
            ->assertSee('0 Berkas')
            ->assertDontSee('Anda Sudah Hadir')
            ->assertDontSee('Isi Presensi Saya');

        $staffBefore = $this->actingAs($staff)->get(route('agendas.show', $agenda));
        $staffBefore->assertOk()
            ->assertSee('Isi Presensi Sekarang')
            ->assertSee('Pemimpin Rapat:')
            ->assertSee('Notulensi &amp; Kesimpulan Rapat', false)
            ->assertSee('Catatan Jalannya Rapat (Notulensi)')
            ->assertSee('Kesimpulan &amp; Rencana Tindak Lanjut (RTL)', false)
            ->assertSee('Dokumentasi Foto Rapat')
            ->assertSee('0 Berkas')
            ->assertDontSee('Anda Sudah Hadir')
            ->assertDontSee('Isi Presensi Saya');

        // 2. After attendance check-in: both admin and staff record attendance
        $adminAtt = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $superadmin->id,
            'signed_at' => now(),
            'selfie_path' => 'attendances/parity_admin_selfie.jpg',
            'signature_path' => 'attendances/parity_admin_sig.png',
        ]);
        $staffAtt = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
            'signed_at' => now(),
            'selfie_path' => 'attendances/parity_staff_selfie.jpg',
            'signature_path' => 'attendances/parity_staff_sig.png',
        ]);

        // Ongoing state after check-in
        $this->actingAs($superadmin)->get(route('admin.agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Sudah Mengisi Presensi')
            ->assertSee('Bukti Presensi')
            ->assertSee(route('attendances.success', [$agenda, $adminAtt]), false)
            ->assertDontSee('Anda Sudah Hadir')
            ->assertDontSee('Isi Presensi Saya');

        $this->actingAs($staff)->get(route('agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Sudah Mengisi Presensi')
            ->assertSee('Bukti Presensi')
            ->assertSee(route('attendances.success', [$agenda, $staffAtt]), false)
            ->assertDontSee('Anda Sudah Hadir')
            ->assertDontSee('Isi Presensi Saya');

        // Completed state after check-in must still show badge + Bukti Presensi button consistently
        $agenda->update(['status' => 'completed']);

        $this->actingAs($superadmin)->get(route('admin.agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Sudah Mengisi Presensi')
            ->assertSee('Bukti Presensi')
            ->assertSee(route('attendances.success', [$agenda, $adminAtt]), false)
            ->assertDontSee('Anda Sudah Hadir');

        $this->actingAs($staff)->get(route('agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Sudah Mengisi Presensi')
            ->assertSee('Bukti Presensi')
            ->assertSee(route('attendances.success', [$agenda, $staffAtt]), false)
            ->assertDontSee('Anda Sudah Hadir');
    }
}

