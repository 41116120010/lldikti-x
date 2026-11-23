<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\UnitService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PreLaunchSecurityAndRedisTest extends TestCase
{
    use DatabaseTransactions;

    private static int $sequence = 1000;

    private function createUser(array $attributes = []): User
    {
        self::$sequence++;
        $nip = '19950101202001' . str_pad((string) (self::$sequence % 10000), 4, '0', STR_PAD_LEFT);
        $suffix = self::$sequence . '_' . substr(uniqid(), -5);

        return User::factory()->create(array_merge([
            'nip' => $nip,
            'username' => 'prelaunch_' . $suffix,
            'is_active' => true,
            'session_version' => 1,
        ], $attributes));
    }

    public function test_staff_cannot_self_escalate_and_admin_unit_cannot_modify_own_role_unit_or_active_state(): void
    {
        $unitA = Unit::where('is_active', true)->firstOrFail();
        $unitB = Unit::where('is_active', true)->where('id', '!=', $unitA->id)->firstOrFail();

        $staff = $this->createUser([
            'role' => 'staff',
            'unit_id' => $unitA->id,
            'is_active' => true,
        ]);

        // Web self-update must deny staff (no self-update backdoor in UserPolicy::update)
        $this->actingAs($staff)
            ->put(route('admin.users.update', $staff), [
                'name' => 'Hacked Staff',
                'username' => $staff->username,
                'role' => 'administrator',
                'unit_id' => $unitB->id,
                'is_active' => '1',
            ])
            ->assertStatus(403);

        // API self-update must deny staff
        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/v1/users/{$staff->id}", [
                'name' => 'Hacked Staff',
                'username' => $staff->username,
                'role' => 'administrator',
                'unit_id' => $unitB->id,
                'is_active' => true,
            ])
            ->assertStatus(403);

        $this->assertTrue($staff->fresh()->isStaff());

        // Admin Unit cannot change own role, unit_id, or deactivate self
        $adminUnit = $this->createUser([
            'role' => 'admin',
            'unit_id' => $unitA->id,
            'is_active' => true,
        ]);

        $this->actingAs($adminUnit)
            ->put(route('admin.users.update', $adminUnit), [
                'name' => $adminUnit->name,
                'username' => $adminUnit->username,
                'role' => 'administrator',
                'unit_id' => $unitB->id,
                'is_active' => '0',
            ])
            ->assertSessionHasErrors(['role', 'unit_id', 'is_active']);

        $this->actingAs($adminUnit, 'sanctum')
            ->putJson("/api/v1/users/{$adminUnit->id}", [
                'name' => $adminUnit->name,
                'username' => $adminUnit->username,
                'role' => 'administrator',
                'unit_id' => $unitB->id,
                'is_active' => false,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role', 'unit_id', 'is_active']);

        $adminUnit->refresh();
        $this->assertTrue($adminUnit->isAdmin());
        $this->assertSame($unitA->id, $adminUnit->unit_id);
        $this->assertTrue($adminUnit->is_active);

        // Partial API PUT without is_active must NOT reactivate an inactive target user
        $inactiveStaff = $this->createUser([
            'role' => 'staff',
            'unit_id' => $unitA->id,
            'is_active' => false,
        ]);

        $this->actingAs($adminUnit, 'sanctum')
            ->putJson("/api/v1/users/{$inactiveStaff->id}", [
                'name' => 'Updated Inactive Staff',
            ])
            ->assertOk();

        $inactiveStaff->refresh();
        $this->assertSame('Updated Inactive Staff', $inactiveStaff->name);
        $this->assertFalse($inactiveStaff->is_active);
    }

    public function test_rbac_guards_block_staff_from_units_list_unscoped_candidates_and_inactive_role_assignments(): void
    {
        $unit = Unit::where('is_active', true)->firstOrFail();
        $superadmin = User::where('role', 'administrator')->firstOrFail();

        $pimpinanStaff = $this->createUser([
            'role' => 'staff',
            'unit_id' => $unit->id,
            'is_active' => true,
        ]);

        $inactiveCandidate = $this->createUser([
            'role' => 'staff',
            'unit_id' => $unit->id,
            'is_active' => false,
        ]);

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat RBAC Guard ' . uniqid(),
            'slug' => 'RPT-' . uniqid(),
            'jenis_rapat' => 'rapat_internal',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat 1',
            'waktu_mulai' => now()->subMinutes(10),
            'waktu_selesai' => now()->addHours(2),
            'status' => 'ongoing',
            'is_all_units' => true,
            'created_by' => $superadmin->id,
            'pimpinan_id' => $pimpinanStaff->id,
            'notulis_id' => $superadmin->id,
        ]);

        // Staff blocked on GET /api/v1/units
        $this->actingAs($pimpinanStaff, 'sanctum')
            ->getJson('/api/v1/units')
            ->assertStatus(403);

        // Administrator allowed on GET /api/v1/units
        $this->actingAs($superadmin, 'sanctum')
            ->getJson('/api/v1/units')
            ->assertOk();

        // Active staff pimpinan cannot list global candidates without agenda_id
        $this->actingAs($pimpinanStaff, 'sanctum')
            ->getJson('/api/v1/users/candidates')
            ->assertStatus(403);

        // Inactive user cannot be assigned as pimpinan/notulis or notulen signer3
        $this->actingAs($superadmin)
            ->patch(route('admin.agendas.update-roles', $agenda), [
                'pimpinan_id' => $inactiveCandidate->id,
                'notulis_id' => $superadmin->id,
            ])
            ->assertSessionHasErrors('pimpinan_id');

        $this->actingAs($superadmin)
            ->put(route('admin.agendas.update-notulen', $agenda), [
                'notulen_teks' => '<p>Hasil rapat</p>',
                'signer3_user_id' => $inactiveCandidate->id,
            ])
            ->assertSessionHasErrors('signer3_user_id');
    }

    public function test_forgot_password_anti_enumeration_returns_identical_neutral_response(): void
    {
        Notification::fake();

        $activeUser = $this->createUser([
            'is_active' => true,
            'email' => 'active.' . uniqid() . '@lldiktiwilayahx.kemdiktisaintek.go.id',
        ]);
        $inactiveUser = $this->createUser([
            'is_active' => false,
            'email' => 'inactive.' . uniqid() . '@lldiktiwilayahx.kemdiktisaintek.go.id',
        ]);

        // Web responses must be identical neutral flash without errors
        $webActive = $this->post(route('password.email'), ['identity' => $activeUser->username]);
        $webInactive = $this->post(route('password.email'), ['identity' => $inactiveUser->username]);
        $webUnknown = $this->post(route('password.email'), ['identity' => 'nonexistent_' . uniqid()]);

        $webActive->assertSessionHas('status')->assertSessionHasNoErrors();
        $webInactive->assertSessionHas('status')->assertSessionHasNoErrors();
        $webUnknown->assertSessionHas('status')->assertSessionHasNoErrors();

        $this->assertSame(
            $webActive->getSession()->get('status'),
            $webInactive->getSession()->get('status')
        );
        $this->assertSame(
            $webActive->getSession()->get('status'),
            $webUnknown->getSession()->get('status')
        );

        Notification::assertSentToTimes($activeUser, ResetPasswordNotification::class, 1);
        Notification::assertNotSentTo($inactiveUser, ResetPasswordNotification::class);

        // API responses must return 200 identical neutral JSON without masked_email
        $apiActive = $this->postJson('/api/v1/auth/forgot-password', ['identity' => $activeUser->nip]);
        $apiInactive = $this->postJson('/api/v1/auth/forgot-password', ['identity' => $inactiveUser->nip]);
        $apiUnknown = $this->postJson('/api/v1/auth/forgot-password', ['identity' => '999999999999999999']);

        $apiActive->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('data.masked_email');
        $apiInactive->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('data.masked_email');
        $apiUnknown->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('data.masked_email');

        $this->assertSame($apiActive->json('message'), $apiInactive->json('message'));
        $this->assertSame($apiActive->json('message'), $apiUnknown->json('message'));
        Notification::assertNotSentTo($inactiveUser, ResetPasswordNotification::class);
    }

    public function test_session_version_invalidates_existing_web_session_with_non_database_driver(): void
    {
        config(['session.driver' => 'array']);

        $unit = Unit::where('is_active', true)->firstOrFail();
        $user = $this->createUser([
            'role' => 'staff',
            'unit_id' => $unit->id,
            'is_active' => true,
            'password' => Hash::make('Rahasia123!'),
            'session_version' => 1,
        ]);

        // Login session matches version 1
        $this->withSession(['auth_session_version' => 1])
            ->actingAs($user)
            ->get('/dashboard')
            ->assertOk();

        // API password change bumps session_version even when web session driver is non-database (array/redis)
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'Rahasia123!',
                'password' => 'RahasiaBaru123!',
                'password_confirmation' => 'RahasiaBaru123!',
            ])
            ->assertOk();

        $user->refresh();
        $this->assertGreaterThan(1, $user->session_version);

        // Stale web session still holding auth_session_version=1 is forced out
        $this->withSession(['auth_session_version' => 1])
            ->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertGuest('web');
    }

    public function test_unit_active_cache_is_populated_and_invalidated_on_mutations(): void
    {
        Cache::forget(Unit::ACTIVE_CACHE_KEY);
        $this->assertFalse(Cache::has(Unit::ACTIVE_CACHE_KEY));

        $cached = Unit::cachedActive();
        $this->assertNotEmpty($cached);
        $this->assertTrue(Cache::has(Unit::ACTIVE_CACHE_KEY));

        $service = app(UnitService::class);

        $unit = $service->createUnit([
            'nama_unit' => 'Pokja Cache Test ' . uniqid(),
            'kode_unit' => 'PCT-' . strtoupper(substr(uniqid(), -5)),
        ], true);
        $this->assertFalse(Cache::has(Unit::ACTIVE_CACHE_KEY));

        Unit::cachedActive();
        $this->assertTrue(Cache::has(Unit::ACTIVE_CACHE_KEY));

        $service->updateUnit($unit, [
            'nama_unit' => 'Pokja Cache Updated ' . uniqid(),
            'kode_unit' => $unit->kode_unit,
        ], true);
        $this->assertFalse(Cache::has(Unit::ACTIVE_CACHE_KEY));

        Unit::cachedActive();
        $this->assertTrue(Cache::has(Unit::ACTIVE_CACHE_KEY));

        $service->toggleStatus($unit);
        $this->assertFalse(Cache::has(Unit::ACTIVE_CACHE_KEY));

        Unit::cachedActive();
        $this->assertTrue(Cache::has(Unit::ACTIVE_CACHE_KEY));

        $service->deleteUnit($unit);
        $this->assertFalse(Cache::has(Unit::ACTIVE_CACHE_KEY));
    }

    public function test_unit_cached_active_survives_serializing_file_cache_with_serializable_classes_disabled(): void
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
        Cache::forget(Unit::ACTIVE_CACHE_KEY);

        try {
            // 1. Cache miss + cache hit on serializing file store with serializable_classes=false
            $firstCall = Unit::cachedActive();
            $secondCall = Unit::cachedActive();

            $this->assertInstanceOf(\Illuminate\Database\Eloquent\Collection::class, $firstCall);
            $this->assertInstanceOf(\Illuminate\Database\Eloquent\Collection::class, $secondCall);
            $this->assertNotEmpty($secondCall);
            $this->assertInstanceOf(Unit::class, $secondCall->first());
            $this->assertTrue($secondCall->first()->exists);
            $this->assertIsBool($secondCall->first()->is_active);
            $this->assertSame(
                $firstCall->pluck('id')->all(),
                $secondCall->pluck('id')->all()
            );

            // 2. Self-healing when legacy Eloquent Collection object (__PHP_Incomplete_Class) is in cache
            Cache::put(Unit::ACTIVE_CACHE_KEY, Unit::active()->orderBy('nama_unit')->get(), 3600);
            $healedFromObject = Unit::cachedActive();
            $this->assertNotEmpty($healedFromObject);
            $this->assertInstanceOf(Unit::class, $healedFromObject->first());
            $this->assertIsArray(Cache::get(Unit::ACTIVE_CACHE_KEY));

            // 3. Self-healing when non-array garbage value is in cache
            Cache::put(Unit::ACTIVE_CACHE_KEY, 'corrupted-payload', 3600);
            $healedFromString = Unit::cachedActive();
            $this->assertNotEmpty($healedFromString);
            $this->assertInstanceOf(Unit::class, $healedFromString->first());
            $this->assertIsArray(Cache::get(Unit::ACTIVE_CACHE_KEY));

            // 4. Two consecutive requests (warm + cached hit) to endpoints using Unit::cachedActive()
            Cache::forget(Unit::ACTIVE_CACHE_KEY);
            $this->actingAs($superadmin)->get('/admin/agendas')->assertOk();
            $this->actingAs($superadmin)->get('/admin/agendas')->assertOk();

            $this->actingAs($superadmin)->get('/admin/reports')->assertOk();
            $this->actingAs($superadmin)->get('/admin/reports')->assertOk();

            $this->actingAs($superadmin, 'sanctum')->getJson('/api/v1/users')->assertOk();
            $this->actingAs($superadmin, 'sanctum')->getJson('/api/v1/users')->assertOk();
        } finally {
            Cache::forget(Unit::ACTIVE_CACHE_KEY);
            config([
                'cache.default' => $originalDefault,
                'cache.serializable_classes' => $originalSerializable,
            ]);
            Cache::forgetDriver(['file']);
            Cache::setDefaultDriver($originalDefault);
        }
    }

    public function test_attendance_policy_blocks_uninvited_admin_unit_from_viewing_staff_biometrics_on_selected_users_agenda(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $units = Unit::where('is_active', true)->take(2)->get();
        $this->assertCount(2, $units);
        [$unitA, $unitB] = [$units[0], $units[1]];

        $creatorA = $this->createUser(['role' => 'admin', 'unit_id' => $unitA->id, 'is_active' => true]);
        $uninvitedAdminB = $this->createUser(['role' => 'admin', 'unit_id' => $unitB->id, 'is_active' => true]);
        $invitedStaffB = $this->createUser(['role' => 'staff', 'unit_id' => $unitB->id, 'is_active' => true]);

        $agenda = Agenda::create([
            'judul_rapat' => 'Rapat Tertutup Biometrik ' . uniqid(),
            'slug' => 'RPT-' . uniqid(),
            'jenis_rapat' => 'rapat_internal',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat A',
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => now()->addHours(2),
            'status' => 'ongoing',
            'is_all_units' => false,
            'target_type' => 'selected_users',
            'created_by' => $creatorA->id,
            'pimpinan_id' => $creatorA->id,
            'notulis_id' => $creatorA->id,
        ]);

        $agenda->invitedUsers()->attach($invitedStaffB->id);

        $selfiePath = "attendances/{$agenda->id}/selfies/unit_b_staff.jpg";
        $sigPath = "attendances/{$agenda->id}/signatures/unit_b_staff.png";
        Storage::disk('local')->put($selfiePath, 'selfie-bytes');
        Storage::disk('public')->put($selfiePath, 'selfie-bytes');
        Storage::disk('local')->put($sigPath, 'sig-bytes');
        Storage::disk('public')->put($sigPath, 'sig-bytes');

        $attendance = Attendance::create([
            'agenda_id' => $agenda->id,
            'user_id' => $invitedStaffB->id,
            'selfie_path' => $selfiePath,
            'signature_path' => $sigPath,
            'signed_at' => now()->subMinutes(5),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);

        $this->assertFalse(Gate::forUser($uninvitedAdminB)->allows('view', $attendance));
        $this->actingAs($uninvitedAdminB)
            ->get(route('attendances.selfie', $attendance))
            ->assertStatus(403);
        $this->actingAs($uninvitedAdminB, 'sanctum')
            ->get("/api/v1/attendances/{$attendance->id}/selfie")
            ->assertStatus(403);

        $this->assertTrue(Gate::forUser($invitedStaffB)->allows('view', $attendance));
        $this->assertTrue(Gate::forUser($creatorA)->allows('view', $attendance));
    }
}
