<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\Unit;
use App\Models\User;
use App\Services\AgendaService;
use App\Services\AttendanceMetricsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SelectedUsersOpsiATest extends TestCase
{
    private function makeUser(string $role, ?int $unitId, bool $isActive = true, array $overrides = []): User
    {
        $suffix = str_pad((string) mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);

        return User::factory()->create(array_merge([
            'role' => $role,
            'unit_id' => $unitId,
            'is_active' => $isActive,
            'username' => 'opsia_' . uniqid(),
            'nip' => '19900101' . $suffix,
        ], $overrides));
    }

    private function makeValidSelfie(): UploadedFile
    {
        return UploadedFile::fake()->image('selfie.jpg', 320, 400);
    }

    private function tinySignatureBase64(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return 'data:image/png;base64,' . base64_encode($png);
    }

    public function test_creator_with_default_null_roles_is_eligible_can_checkin_and_is_counted_once(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $unit = Unit::where('is_active', true)->firstOrFail();
        $creator = $this->makeUser('admin', $unit->id);
        $invitee = $this->makeUser('staff', $unit->id);

        // Creator leaves pimpinan_id & notulis_id null and omits self from user_ids
        $agenda = Agenda::create([
            'created_by' => $creator->id,
            'pimpinan_id' => null,
            'notulis_id' => null,
            'judul_rapat' => 'Opsi A Default Creator Eligible ' . uniqid(),
            'slug' => 'opsi-a-default-creator-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/998877',
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'ongoing',
        ]);
        $agenda->invitedUsers()->sync([$invitee->id]);

        $fresh = $agenda->fresh(['invitedUsers']);
        $this->assertTrue($fresh->isUserEligible($creator));
        $this->assertTrue($fresh->isUserEligible($invitee));
        // Counted once despite being both effective pimpinan and effective notulis
        $this->assertSame(2, $fresh->total_invited);

        // Preload path matches single-model accessor
        Agenda::preloadTotalInvited(collect([$fresh]));
        $this->assertSame(2, $fresh->total_invited);

        // Creator can open check-in form and submit check-in
        $this->actingAs($creator)
            ->get(route('attendances.create', $fresh))
            ->assertOk();

        $checkInRes = $this->actingAs($creator)
            ->post(route('attendances.store', $fresh), [
                'selfie_file' => $this->makeValidSelfie(),
                'signature_data' => $this->tinySignatureBase64(),
            ]);
        $checkInRes->assertSessionHasNoErrors();
        $checkInRes->assertRedirect();

        $afterCheckin = $agenda->fresh(['invitedUsers']);
        $this->assertSame(1, $afterCheckin->invitedAttendedCount());
        $this->assertSame(1, $afterCheckin->unattended_count);
        $this->assertSame(50.0, $afterCheckin->participation_rate);
    }

    public function test_creator_who_delegates_both_roles_and_excludes_self_is_ineligible_across_web_and_api(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $units = Unit::where('is_active', true)->take(2)->get();
        $unitA = $units->firstOrFail();
        $unitB = $units->last() ?? $unitA;

        $creator = $this->makeUser('admin', $unitA->id);
        $pimpinan = $this->makeUser('staff', $unitB->id);
        $notulis = $this->makeUser('staff', $unitB->id);
        $invitee = $this->makeUser('staff', $unitB->id);

        $agenda = Agenda::create([
            'created_by' => $creator->id,
            'pimpinan_id' => $pimpinan->id,
            'notulis_id' => $notulis->id,
            'judul_rapat' => 'Opsi A Delegated Creator Ineligible ' . uniqid(),
            'slug' => 'opsi-a-delegated-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Khusus ' . uniqid(),
            'waktu_mulai' => now()->subMinutes(5),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'ongoing',
        ]);
        $agenda->invitedUsers()->sync([$invitee->id]);

        $fresh = $agenda->fresh(['invitedUsers']);
        $this->assertFalse($fresh->isUserEligible($creator));
        $this->assertSame(3, $fresh->total_invited);

        // Web show, dashboard, and attendance portal hide check-in CTAs for ineligible creator
        $showRes = $this->actingAs($creator)->get(route('admin.agendas.show', $fresh));
        $showRes->assertOk();
        $showRes->assertDontSee('Isi Presensi Sekarang');
        $showRes->assertDontSee('Isi Presensi Saya');
        $showRes->assertSee('0 / 3');
        $showRes->assertSee('Belum Hadir: 3');
        $showRes->assertDontSee('Absen: 0');
        // target_participants_panel shows effective pimpinan & notulis pills
        $showRes->assertSee('Pemimpin Rapat');
        $showRes->assertSee('Notulis');

        $staffShowRes = $this->actingAs($creator)->get(route('agendas.show', $fresh));
        $staffShowRes->assertOk();
        $staffShowRes->assertDontSee('Isi Presensi Sekarang');
        $staffShowRes->assertSee('Anda bukan peserta wajib hadir pada agenda rapat ini.');

        $dashRes = $this->actingAs($creator)->get(route('dashboard'));
        $dashRes->assertOk();
        $dashRes->assertDontSee(route('attendances.create', $fresh));
        $dashRes->assertSee('Bukan peserta undangan');

        $portalRes = $this->actingAs($creator)->get(route('attendances.portal'));
        $portalRes->assertOk();
        $portalRes->assertDontSee(route('attendances.create', $fresh));
        $portalRes->assertSee('Bukan peserta undangan');

        // Direct Web check-in GET & POST return 403
        $this->actingAs($creator)->get(route('attendances.create', $fresh))->assertStatus(403);
        $this->actingAs($creator)->post(route('attendances.store', $fresh), [
            'selfie_file' => $this->makeValidSelfie(),
            'signature_data' => $this->tinySignatureBase64(),
        ])->assertStatus(403);

        // API portal & check-in also deny
        Sanctum::actingAs($creator);
        $this->getJson("/api/v1/agendas/{$fresh->id}/attendance-portal")
            ->assertOk()
            ->assertJsonPath('data.is_eligible', false);

        $this->postJson("/api/v1/agendas/{$fresh->id}/attendances", [
            'selfie' => $this->makeValidSelfie(),
            'signature_data' => $this->tinySignatureBase64(),
        ])->assertStatus(403);
    }

    public function test_unattended_count_and_rate_stay_consistent_if_uninvited_attendance_exists(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $superadmin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $pimpinan = $this->makeUser('staff', $unit->id);
        $notulis = $this->makeUser('staff', $unit->id);
        $invitee = $this->makeUser('staff', $unit->id);

        $agenda = Agenda::create([
            'created_by' => $superadmin->id,
            'pimpinan_id' => $pimpinan->id,
            'notulis_id' => $notulis->id,
            'judul_rapat' => 'Konsistensi Uninvited Attendance ' . uniqid(),
            'slug' => 'konsistensi-uninvited-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/abc-defg-hij',
            'waktu_mulai' => now()->subHours(2),
            'waktu_selesai' => now()->subHour(),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'completed',
        ]);
        $agenda->invitedUsers()->sync([$invitee->id]);

        // Uninvited superadmin (e.g. legacy row or prior target edit) + 1 invited attendee
        Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $superadmin->id,
            'signed_at' => now()->subHours(2),
            'selfie_path' => 'selfies/admin.jpg',
            'signature_path' => 'signatures/admin.png',
        ]);
        Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $invitee->id,
            'signed_at' => now()->subHours(2),
            'selfie_path' => 'selfies/invitee.jpg',
            'signature_path' => 'signatures/invitee.png',
        ]);

        // 3 invited (pimpinan, notulis, invitee); only 1 invited user attended => unattended = 2, rate = 33.3%
        $fresh = $agenda->fresh(['invitedUsers']);
        $this->assertSame(3, $fresh->total_invited);
        $this->assertSame(1, $fresh->invitedAttendedCount());
        $this->assertSame(2, $fresh->unattended_count);
        $this->assertSame(33.3, $fresh->participation_rate);

        // Preloaded path must produce identical numbers
        $preloaded = Agenda::withCount('attendances')->findOrFail($agenda->id);
        Agenda::preloadTotalInvited(collect([$preloaded]));
        $this->assertSame(3, $preloaded->total_invited);
        $this->assertSame(1, $preloaded->invitedAttendedCount());
        $this->assertSame(2, $preloaded->unattended_count);
        $this->assertSame(33.3, $preloaded->participation_rate);

        // API unattended endpoint lists pimpinan and notulis (2 users), not superadmin
        Sanctum::actingAs($superadmin);
        $unattendedRes = $this->getJson("/api/v1/agendas/{$agenda->id}/attendances?status=unattended");
        $unattendedRes->assertOk();
        $unattendedIds = collect($unattendedRes->json('data'))->pluck('user_id')->all();
        sort($unattendedIds);
        $expectedUnattendedIds = [$pimpinan->id, $notulis->id];
        sort($expectedUnattendedIds);
        $this->assertSame($expectedUnattendedIds, $unattendedIds);
    }

    public function test_switching_selected_users_to_selected_units_clears_invited_users_while_selected_units_keeps_adhoc(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $admin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $userA = $this->makeUser('staff', $unit->id);
        $userB = $this->makeUser('staff', $unit->id);

        $agenda = Agenda::create([
            'created_by' => $admin->id,
            'pimpinan_id' => $admin->id,
            'notulis_id' => $admin->id,
            'judul_rapat' => 'Switch Target Test ' . uniqid(),
            'slug' => 'switch-target-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/112233',
            'waktu_mulai' => now()->addDays(2)->setTime(9, 0),
            'waktu_selesai' => now()->addDays(2)->setTime(11, 0),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'scheduled',
        ]);
        $agenda->invitedUsers()->sync([$userA->id]);

        // Switch selected_users -> selected_units via PUT
        $this->actingAs($admin)->put(route('admin.agendas.update', $agenda), [
            'judul_rapat' => $agenda->judul_rapat,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/112233',
            'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
            'waktu_selesai' => $agenda->waktu_selesai->format('Y-m-d\TH:i'),
            'pimpinan_id' => $admin->id,
            'notulis_id' => $admin->id,
            'target_type' => 'selected_units',
            'unit_ids' => [$unit->id],
            'status' => 'scheduled',
        ])->assertRedirect();

        $agenda->refresh();
        $this->assertSame('selected_units', $agenda->target_type);
        $this->assertCount(0, $agenda->invitedUsers()->get());

        // Add ad-hoc participant while on selected_units, then edit agenda title keeping selected_units
        $agenda->invitedUsers()->sync([$userB->id]);

        $this->actingAs($admin)->put(route('admin.agendas.update', $agenda), [
            'judul_rapat' => $agenda->judul_rapat . ' Updated',
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/112233',
            'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
            'waktu_selesai' => $agenda->waktu_selesai->format('Y-m-d\TH:i'),
            'pimpinan_id' => $admin->id,
            'notulis_id' => $admin->id,
            'target_type' => 'selected_units',
            'unit_ids' => [$unit->id],
            'status' => 'scheduled',
        ])->assertRedirect();

        $this->assertSame([$userB->id], $agenda->fresh()->invitedUsers()->pluck('users.id')->all());
    }

    public function test_inactive_users_are_rejected_in_store_and_update_requests(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $admin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $activeUser = $this->makeUser('staff', $unit->id, true);
        $inactiveUser = $this->makeUser('staff', $unit->id, false);

        $basePayload = [
            'judul_rapat' => 'Reject Inactive User ' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/445566',
            'waktu_mulai' => now()->addDays(3)->setTime(10, 0)->format('Y-m-d\TH:i'),
            'waktu_selesai' => now()->addDays(3)->setTime(12, 0)->format('Y-m-d\TH:i'),
            'target_type' => 'selected_users',
            'user_ids' => [$inactiveUser->id],
            'pimpinan_id' => $inactiveUser->id,
            'notulis_id' => $inactiveUser->id,
            'status' => 'scheduled',
        ];

        $this->actingAs($admin)
            ->post(route('admin.agendas.store'), $basePayload)
            ->assertSessionHasErrors(['user_ids.0', 'pimpinan_id', 'notulis_id']);

        $agenda = Agenda::create([
            'created_by' => $admin->id,
            'judul_rapat' => 'Existing Active Agenda ' . uniqid(),
            'slug' => 'existing-active-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/445566',
            'waktu_mulai' => now()->addDays(4)->setTime(10, 0),
            'waktu_selesai' => now()->addDays(4)->setTime(12, 0),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'scheduled',
        ]);
        $agenda->invitedUsers()->sync([$activeUser->id]);

        $this->actingAs($admin)
            ->put(route('admin.agendas.update', $agenda), $basePayload)
            ->assertSessionHasErrors(['user_ids.0', 'pimpinan_id', 'notulis_id']);
    }

    public function test_my_history_and_metrics_service_match_opsi_a_eligibility(): void
    {
        $units = Unit::where('is_active', true)->take(2)->get();
        $unitA = $units->firstOrFail();
        $unitB = $units->last() ?? $unitA;

        $adminUnitA = $this->makeUser('admin', $unitA->id);
        $staffUnitA = $this->makeUser('staff', $unitA->id);
        $otherCreator = $this->makeUser('admin', $unitB->id);

        // 1. Selected-users agenda created by adminUnitA (delegated to otherCreator, staffUnitA NOT invited)
        // Must NOT count as eligible for staffUnitA in myHistory or AttendanceMetricsService
        $uninvitedSelected = Agenda::create([
            'created_by' => $adminUnitA->id,
            'pimpinan_id' => $otherCreator->id,
            'notulis_id' => $otherCreator->id,
            'judul_rapat' => 'Unit A Selected Users Excluding Staff ' . uniqid(),
            'slug' => 'unit-a-excl-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/1',
            'waktu_mulai' => now()->subDays(3),
            'waktu_selesai' => now()->subDays(3)->addHour(),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'completed',
        ]);
        $uninvitedSelected->invitedUsers()->sync([$otherCreator->id]);

        // 2. Selected-units agenda for unitB ONLY, with staffUnitA invited ad-hoc
        // MUST count for staffUnitA in myHistory and AttendanceMetricsService::forStaff
        $adhocSelectedUnits = Agenda::create([
            'created_by' => $otherCreator->id,
            'pimpinan_id' => $otherCreator->id,
            'notulis_id' => $otherCreator->id,
            'judul_rapat' => 'Unit B Selected Units Adhoc StaffA ' . uniqid(),
            'slug' => 'unit-b-adhoc-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/2',
            'waktu_mulai' => now()->subDays(2),
            'waktu_selesai' => now()->subDays(2)->addHour(),
            'is_all_units' => false,
            'target_type' => 'selected_units',
            'status' => 'completed',
        ]);
        $adhocSelectedUnits->units()->sync([$unitB->id]);
        $adhocSelectedUnits->invitedUsers()->sync([$staffUnitA->id]);

        $expectedEligibleIds = Agenda::whereUserEligible($staffUnitA)
            ->where('status', 'completed')
            ->pluck('id')
            ->all();

        $this->assertNotContains($uninvitedSelected->id, $expectedEligibleIds);
        $this->assertContains($adhocSelectedUnits->id, $expectedEligibleIds);

        Sanctum::actingAs($staffUnitA);
        $historyRes = $this->getJson('/api/v1/attendances/my-history');
        $historyRes->assertOk();
        $this->assertSame(count($expectedEligibleIds), $historyRes->json('summary.total_eligible_agendas'));

        // Make staffUnitA attend adhocSelectedUnits and check forStaff rate matches expected fraction
        Attendance::create([
            'agenda_id' => $adhocSelectedUnits->id,
            'user_id' => $staffUnitA->id,
            'signed_at' => now()->subDays(2),
            'selfie_path' => 'selfies/staff_a.jpg',
            'signature_path' => 'signatures/staff_a.png',
        ]);

        $metrics = AttendanceMetricsService::forDashboardOrReport($staffUnitA);
        $attendedEligibleCount = Attendance::where('user_id', $staffUnitA->id)
            ->whereIn('agenda_id', $expectedEligibleIds)
            ->count();
        $expectedRate = round(min(($attendedEligibleCount / count($expectedEligibleIds)) * 100, 100.0), 1);
        $this->assertSame($expectedRate, $metrics['attendance_rate']);
    }

    public function test_create_view_defaults_creator_checkbox_checked_and_shows_anda_badge(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $admin = $this->makeUser('admin', $unit->id, true, ['name' => 'Zzz Pembuat Rapat Test']);

        $response = $this->actingAs($admin)->get(route('admin.agendas.create'));
        $response->assertOk();
        $response->assertSee('Zzz Pembuat Rapat Test');
        $response->assertSee('Anda');
        $response->assertSee('value="' . $admin->id . '"', false);
        $this->assertMatchesRegularExpression('/value="' . $admin->id . '"\s+checked/', $response->getContent());
    }

    public function test_add_participants_invalidates_cached_digital_surat_edaran_pdf(): void
    {
        Storage::fake('public');

        $unit = Unit::where('is_active', true)->firstOrFail();
        $admin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $staff = $this->makeUser('staff', $unit->id);

        $agenda = Agenda::create([
            'created_by' => $admin->id,
            'pimpinan_id' => $admin->id,
            'notulis_id' => $admin->id,
            'judul_rapat' => 'Digital SE Cache Invalidation ' . uniqid(),
            'slug' => 'digital-se-cache-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/778899',
            'waktu_mulai' => now()->addDays(2),
            'waktu_selesai' => now()->addDays(2)->addHours(2),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'surat_edaran_type' => 'digital',
            'surat_edaran_path' => null,
            'status' => 'scheduled',
        ]);

        $cachedPath = "surat_edaran/surat_digital_{$agenda->id}.pdf";
        $agenda->update(['surat_edaran_path' => $cachedPath]);
        Storage::disk('public')->put($cachedPath, 'stale-pdf-bytes');

        app(AgendaService::class)->addParticipants($agenda, [$staff->id], $admin);

        $this->assertFalse(Storage::disk('public')->exists($cachedPath));
    }

    public function test_detail_endpoints_and_report_view_keep_exact_counts_when_partial_attendances_loaded(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $creator = $this->makeUser('admin', $unit->id);
        $pimpinan = $this->makeUser('staff', $unit->id);
        $notulis = $this->makeUser('staff', $unit->id);
        $invitee = $this->makeUser('staff', $unit->id);

        $agenda = Agenda::create([
            'created_by' => $creator->id,
            'pimpinan_id' => $pimpinan->id,
            'notulis_id' => $notulis->id,
            'judul_rapat' => 'Partial Attendances Relation Regression ' . uniqid(),
            'slug' => 'partial-attendances-' . uniqid(),
            'jenis_rapat' => 'terbatas',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://zoom.us/j/654321',
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'status' => 'ongoing',
        ]);
        $agenda->invitedUsers()->sync([$invitee->id]);

        // Invitee (neither pimpinan, notulis, nor current user) checks in
        Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $invitee->id,
            'signed_at' => now(),
            'selfie_path' => 'selfies/invitee_partial.jpg',
            'signature_path' => 'signatures/invitee_partial.png',
        ]);

        // Admin Web show sets partial attendances relation (only pimpinan & notulis)
        $webShow = $this->actingAs($creator)->get(route('admin.agendas.show', $agenda));
        $webShow->assertOk();
        $webShow->assertSee('1 / 3');
        $webShow->assertSee('Hadir: 1');
        $webShow->assertSee('Belum Hadir: 2');

        // Report show renders effective pimpinan & notulis in selected_users participant panel
        $reportShow = $this->actingAs($creator)->get(route('admin.reports.show', $agenda));
        $reportShow->assertOk();
        $reportShow->assertSee('3 Pegawai');
        $reportShow->assertSee('Pemimpin Rapat');
        $reportShow->assertSee('Notulis');

        // API v1 AgendaController::show loads attendances constrained to current user ($creator)
        Sanctum::actingAs($creator);
        $apiShow = $this->getJson("/api/v1/agendas/{$agenda->id}");
        $apiShow->assertOk()
            ->assertJsonPath('data.total_invited', 3)
            ->assertJsonPath('data.total_attended', 1)
            ->assertJsonPath('data.unattended_count', 2)
            ->assertJsonPath('data.participation_rate', 33.3);
    }
}
