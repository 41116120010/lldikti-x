<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\Unit;
use App\Models\User;
use App\Services\AgendaService;
use App\Services\AttendanceMetricsService;
use App\Services\AttendanceService;
use App\Services\SuratEdaranService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PreLaunchPerformanceAndConcurrencyTest extends TestCase
{
    use DatabaseTransactions;

    private function tinyPngDataUri(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    }

    private function makeUser(int $unitId, UserRole $role, bool $isActive = true): User
    {
        $suffix = (string) mt_rand(10000000, 99999999);

        return User::factory()->create([
            'unit_id' => $unitId,
            'role' => $role,
            'is_active' => $isActive,
            'nip' => '1990010120' . $suffix,
            'username' => 'perf_test_' . $suffix . '_' . mt_rand(100, 999),
        ]);
    }

    public function test_p1_1_api_update_surat_edaran_rejects_cross_unit_appointed_pimpinan(): void
    {
        Storage::fake('public');

        $units = Unit::active()->orderBy('id')->take(2)->get();
        $this->assertGreaterThanOrEqual(2, $units->count());

        $organizer = $this->makeUser($units[0]->id, UserRole::Admin);
        $crossUnitPimpinan = $this->makeUser($units[1]->id, UserRole::Admin);

        $agenda = Agenda::factory()->create([
            'created_by' => $organizer->id,
            'pimpinan_id' => $crossUnitPimpinan->id,
            'status' => 'ongoing',
            'is_all_units' => true,
            'target_type' => 'all_units',
        ]);

        $pdf = UploadedFile::fake()->create('edaran.pdf', 100, 'application/pdf');

        // Cross-unit appointed leader has `update` during ongoing, NOT `manageCircular`
        $this->actingAs($crossUnitPimpinan, 'sanctum')
            ->postJson("/api/v1/agendas/{$agenda->id}/surat-edaran", [
                'surat_edaran' => $pdf,
            ])
            ->assertForbidden();

        // Organizer admin IS allowed to upload circular letter
        $this->actingAs($organizer, 'sanctum')
            ->postJson("/api/v1/agendas/{$agenda->id}/surat-edaran", [
                'surat_edaran' => $pdf,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_p1_3_dashboard_hides_confidential_draft_cancelled_and_unattended_completed_agendas_from_staff(): void
    {
        $unit = Unit::active()->firstOrFail();
        $admin = $this->makeUser($unit->id, UserRole::Admin);
        $staff = $this->makeUser($unit->id, UserRole::Staff);

        // Baseline accessible counts for this fresh staff user
        $baselineRes = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();
        $baseTotal = (int) $baselineRes->json('data.stats.total_agendas');
        $baseCompleted = (int) $baselineRes->json('data.stats.completed_agendas');

        // Create 3 confidential meetings targeting the staff's unit: draft, cancelled, unattended completed
        foreach (['draft', 'cancelled', 'completed'] as $status) {
            $hidden = Agenda::factory()->create([
                'created_by' => $admin->id,
                'status' => $status,
                'is_all_units' => false,
                'target_type' => 'selected_units',
            ]);
            $hidden->units()->sync([$unit->id]);
        }

        // Create 1 completed meeting that staff ACTUALLY attended
        $attendedCompleted = Agenda::factory()->create([
            'created_by' => $admin->id,
            'status' => 'completed',
            'is_all_units' => false,
            'target_type' => 'selected_units',
        ]);
        $attendedCompleted->units()->sync([$unit->id]);
        Attendance::create([
            'agenda_id' => $attendedCompleted->id,
            'user_id' => $staff->id,
            'signed_at' => now()->subHour(),
            'selfie_path' => 'attendances/test/selfie.png',
            'signature_path' => 'attendances/test/sig.png',
        ]);

        // API Dashboard must increase by exactly +1 (only the attended completed agenda)
        $afterApi = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();
        $this->assertSame($baseTotal + 1, (int) $afterApi->json('data.stats.total_agendas'));
        $this->assertSame($baseCompleted + 1, (int) $afterApi->json('data.stats.completed_agendas'));

        // Web Dashboard must agree with API Dashboard stats
        $webRes = $this->actingAs($staff)
            ->get('/dashboard')
            ->assertOk();
        $webStats = $webRes->viewData('stats');
        $this->assertSame($baseTotal + 1, (int) $webStats['total_agendas']);
        $this->assertSame($baseCompleted + 1, (int) $webStats['completed_agendas']);
    }

    public function test_p1_6_api_endpoints_pass_with_prevent_lazy_loading_and_lightweight_list_payload(): void
    {
        $unit = Unit::active()->firstOrFail();
        $admin = $this->makeUser($unit->id, UserRole::Admin);
        $pimpinan = $this->makeUser($unit->id, UserRole::Staff);
        $notulis = $this->makeUser($unit->id, UserRole::Staff);

        $ongoing = Agenda::factory()->create([
            'created_by' => $admin->id,
            'pimpinan_id' => $pimpinan->id,
            'notulis_id' => $notulis->id,
            'status' => 'ongoing',
            'is_all_units' => false,
            'target_type' => 'selected_units',
            'notulensi' => '<p>Catatan rapat penting untuk pengujian payload.</p>',
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
        ]);
        $ongoing->units()->sync([$unit->id]);

        $scheduled = Agenda::factory()->create([
            'created_by' => $admin->id,
            'pimpinan_id' => $pimpinan->id,
            'notulis_id' => $notulis->id,
            'status' => 'scheduled',
            'is_all_units' => false,
            'target_type' => 'selected_units',
            'waktu_mulai' => now()->addDays(2),
            'waktu_selesai' => now()->addDays(2)->addHours(2),
        ]);
        $scheduled->units()->sync([$unit->id]);

        foreach ([$admin, $pimpinan, $notulis] as $attendee) {
            Attendance::create([
                'agenda_id' => $ongoing->id,
                'user_id' => $attendee->id,
                'signed_at' => now()->subMinutes(5),
                'selfie_path' => 'attendances/test/selfie.png',
                'signature_path' => 'attendances/test/sig.png',
            ]);
        }

        Model::preventLazyLoading(true);
        try {
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/dashboard')
                ->assertOk();

            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/attendances/portal')
                ->assertOk();

            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/attendances/my-history')
                ->assertOk();

            $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v1/agendas/{$ongoing->id}/notulen")
                ->assertOk();

            $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v1/agendas/{$ongoing->id}/attendances")
                ->assertOk();

            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/reports/summary')
                ->assertOk();

            // List payload omits heavy LONGTEXT notulensi_html/raw while preserving has_notulensi
            $listRes = $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/agendas')
                ->assertOk();
            $firstAgenda = collect($listRes->json('data'))->firstWhere('id', $ongoing->id);
            $this->assertNotNull($firstAgenda);
            $this->assertTrue($firstAgenda['has_notulensi']);
            $this->assertArrayNotHasKey('notulensi_raw', $firstAgenda);
            $this->assertArrayNotHasKey('notulensi_html', $firstAgenda);

            // Collection /api/v1/users?with_stats=1 must NOT run per-user stats amplification
            $usersRes = $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/users?with_stats=1')
                ->assertOk();
            $firstUser = $usersRes->json('data.0');
            $this->assertIsArray($firstUser);
            $this->assertArrayNotHasKey('attendance_stats', $firstUser);
            $this->assertArrayNotHasKey('security', $firstUser);
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_p1_10_attendance_metrics_cache_invalidates_on_checkin_and_status_completion(): void
    {
        Storage::fake('local');
        AttendanceMetricsService::forgetCache();

        $unit = Unit::active()->firstOrFail();
        $staff = $this->makeUser($unit->id, UserRole::Staff);

        // Populate cache for staff
        $before = AttendanceMetricsService::forDashboardOrReport($staff);
        $v1 = (int) Cache::get('metrics:attendance:v', 1);

        $agenda = Agenda::factory()->create([
            'created_by' => $staff->id,
            'status' => 'ongoing',
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'waktu_mulai' => now()->subMinutes(5),
            'waktu_selesai' => now()->addHours(1),
        ]);
        $agenda->invitedUsers()->sync([$staff->id]);

        /** @var AttendanceService $attendanceService */
        $attendanceService = app(AttendanceService::class);
        $result = $attendanceService->recordAttendance($agenda, $staff, [
            'selfie_data' => $this->tinyPngDataUri(),
            'signature_data' => $this->tinyPngDataUri(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);
        $this->assertFalse($result['is_duplicate']);

        $v2 = (int) Cache::get('metrics:attendance:v', 1);
        $this->assertGreaterThan($v1, $v2);

        /** @var AgendaService $agendaService */
        $agendaService = app(AgendaService::class);
        $agendaService->updateStatus($agenda, 'completed', $staff);

        $v3 = (int) Cache::get('metrics:attendance:v', 1);
        $this->assertGreaterThan($v2, $v3);

        $after = AttendanceMetricsService::forDashboardOrReport($staff);
        $this->assertIsFloat($before['attendance_rate']);
        $this->assertIsFloat($after['attendance_rate']);
    }

    public function test_p0_4_and_p0_5_concurrency_guards_and_compact_audit_properties(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $unit = Unit::active()->firstOrFail();
        $admin = $this->makeUser($unit->id, UserRole::Admin);
        $staff = $this->makeUser($unit->id, UserRole::Staff);

        // 1. Check-in on an agenda that was closed in DB while stale model still thinks it is ongoing
        $agenda = Agenda::factory()->create([
            'created_by' => $admin->id,
            'status' => 'ongoing',
            'is_all_units' => true,
            'target_type' => 'all_units',
            'notulensi' => '<p>'.str_repeat('LONGTEXT-PAYLOAD ', 50).'</p>',
            'waktu_mulai' => now()->addHour(),
            'waktu_selesai' => now()->addHours(2),
        ]);

        $staleAgenda = Agenda::findOrFail($agenda->id);
        Agenda::whereKey($agenda->id)->update(['status' => 'completed']);

        /** @var AttendanceService $attendanceService */
        $attendanceService = app(AttendanceService::class);
        $threwClosedError = false;
        try {
            $attendanceService->recordAttendance($staleAgenda, $staff, [
                'selfie_data' => $this->tinyPngDataUri(),
                'signature_data' => $this->tinyPngDataUri(),
            ]);
        } catch (\DomainException $e) {
            $threwClosedError = true;
        }
        $this->assertTrue($threwClosedError, 'Check-in must reject stale ongoing model once DB row is closed.');
        $this->assertSame([], Storage::disk('local')->allFiles("attendances/{$agenda->id}"), 'Orphan biometric files must be cleaned up on rejection.');

        // 2. deleteAgenda() blocks deletion when attendance exists
        Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $staff->id,
            'signed_at' => now(),
            'selfie_path' => 'attendances/test/selfie.png',
            'signature_path' => 'attendances/test/sig.png',
        ]);

        /** @var AgendaService $agendaService */
        $agendaService = app(AgendaService::class);
        $this->expectException(\DomainException::class);
        $agendaService->deleteAgenda($agenda->fresh(), $admin);
    }

    public function test_p2_and_p3_update_agenda_audit_omits_longtext_and_pdf_sanitizes_html_at_read_time(): void
    {
        Storage::fake('public');

        $unit = Unit::active()->firstOrFail();
        $admin = $this->makeUser($unit->id, UserRole::Admin);

        $agenda = Agenda::factory()->create([
            'created_by' => $admin->id,
            'status' => 'draft',
            'tipe_rapat' => 'online',
            'is_all_units' => true,
            'target_type' => 'all_units',
            'notulensi' => '<p>Rahasia panjang notulensi</p>',
            'surat_edaran_type' => 'digital',
            'surat_edaran_content' => '<p>Aman</p><script>alert("xss")</script>',
            'waktu_mulai' => now()->addDays(3),
            'waktu_selesai' => now()->addDays(3)->addHours(2),
        ]);

        // Read-time XSS fallback sanitization in SuratEdaranService::renderHtml()
        /** @var SuratEdaranService $suratService */
        $suratService = app(SuratEdaranService::class);
        $rendered = $suratService->renderHtml($agenda);
        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringContainsString('Aman', $rendered);

        // updateAgenda() logs compact metadata only (no LONGTEXT notulensi/surat_edaran_content bloat)
        $this->actingAs($admin);
        /** @var AgendaService $agendaService */
        $agendaService = app(AgendaService::class);
        $agendaService->updateAgenda(
            agenda: $agenda,
            actor: $admin,
            validated: [
                'judul_rapat' => 'Rapat Audit Terkendali',
                'jenis_rapat' => 'Rapat Koordinasi',
                'tipe_rapat' => 'online',
                'link_meeting' => 'https://meet.example.com/audit',
                'waktu_mulai' => now()->addDays(4)->format('Y-m-d H:i:s'),
                'waktu_selesai' => now()->addDays(4)->addHours(2)->format('Y-m-d H:i:s'),
                'status' => 'draft',
                'target_type' => 'all_units',
                'surat_edaran_type' => 'upload',
            ],
            isAllUnits: true,
        );

        $log = ActivityLog::where('activity_type', 'UPDATE_AGENDA')
            ->where('target_id', $agenda->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertArrayNotHasKey('notulensi', $log->properties['old'] ?? []);
        $this->assertArrayNotHasKey('notulensi', $log->properties['new'] ?? []);
        $this->assertArrayNotHasKey('surat_edaran_content', $log->properties['new'] ?? []);

        // Sargable ActivityLog::forCategory('agenda') matches UPDATE_AGENDA
        $this->assertTrue(
            ActivityLog::forCategory(ActivityLog::CATEGORY_AGENDA)->whereKey($log->id)->exists()
        );
    }

    public function test_attendance_metrics_cache_survives_serializing_file_store_with_serializable_classes_disabled(): void
    {
        $originalDefault = config('cache.default');
        $originalSerializable = config('cache.serializable_classes');
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        config([
            'cache.default' => 'file',
            'cache.serializable_classes' => false,
        ]);
        Cache::forgetDriver(['file']);
        Cache::setDefaultDriver('file');
        AttendanceMetricsService::forgetCache();

        try {
            $missResult = AttendanceMetricsService::forDashboardOrReport($superadmin);
            $hitResult = AttendanceMetricsService::forDashboardOrReport($superadmin);

            $this->assertIsArray($missResult);
            $this->assertSame($missResult, $hitResult);
            $this->assertArrayHasKey('attendance_rate', $hitResult);
            $this->assertArrayHasKey('attendance_rate_label', $hitResult);
            $this->assertArrayHasKey('attendance_rate_subtext', $hitResult);
        } finally {
            $version = (int) Cache::get('metrics:attendance:v', 1);
            Cache::forget("metrics:attendance:v{$version}:admin");
            Cache::forget('metrics:attendance:v');
            config([
                'cache.default' => $originalDefault,
                'cache.serializable_classes' => $originalSerializable,
            ]);
            Cache::forgetDriver(['file']);
            Cache::setDefaultDriver($originalDefault);
        }
    }
}
