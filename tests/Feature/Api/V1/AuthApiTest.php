<?php

namespace Tests\Feature\Api\V1;

use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_user_can_login_with_valid_nip_and_receives_bearer_token(): void
    {
        $user = User::where('is_active', true)->whereNotNull('nip')->first();
        $this->assertNotNull($user);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->nip,
            'password' => 'Password123!',
            'device_name' => 'Redmi Note 12',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', $user->name);

        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_user_can_login_with_valid_username_and_receives_bearer_token(): void
    {
        $user = User::where('is_active', true)->whereNotNull('username')->first();
        $this->assertNotNull($user);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->username,
            'password' => 'Password123!',
            'device_name' => 'Pixel 7',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_user_can_login_with_case_insensitive_username(): void
    {
        $user = User::where('is_active', true)->whereNotNull('username')->first();
        $this->assertNotNull($user);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => strtoupper($user->username),
            'password' => 'Password123!',
            'device_name' => 'Pixel 7',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_user_cannot_login_with_wrong_password(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->username ?? $user->nip,
            'password' => 'wrong-password-123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password'])
            ->assertJsonPath('errors.password.0', 'Kata sandi yang Anda masukkan tidak sesuai. Silakan periksa kembali kata sandi Anda.');
    }

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        // Temporarily deactivate user
        $user->update(['is_active' => false]);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->username ?? $user->nip,
            'password' => 'Password123!',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['identifier'])
            ->assertJsonPath('errors.identifier.0', 'Akun pegawai berstatus non-aktif. Silakan hubungi Administrator atau Subbag Kepegawaian (HKTL).');
    }

    public function test_non_existent_user_cannot_login(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'unknown_user_123',
            'password' => 'password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['identifier'])
            ->assertJsonPath('errors.identifier.0', 'Username atau NIP tidak terdaftar dalam sistem.');
    }

    public function test_non_existent_nip_cannot_login(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => '199912312025011099',
            'password' => 'password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['identifier'])
            ->assertJsonPath('errors.identifier.0', 'Nomor Induk Pegawai (NIP) tidak terdaftar dalam data kepegawaian sistem.');
    }

    public function test_authenticated_user_can_access_me_profile(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        $token = $user->createToken('Test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.name', $user->name);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
    }

    public function test_user_can_logout_and_revoke_token(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        $token = $user->createToken('Mobile')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout');

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->app['auth']->forgetGuards();

        // Token should now be invalid
        $retry = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $retry->assertStatus(401);
    }

    public function test_user_can_update_profile_via_api(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'name' => 'Nama Pengguna Terupdate',
                'email' => $user->email,
                'phone' => '081234567890',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Nama Pengguna Terupdate')
            ->assertJsonPath('data.phone', '081234567890');

        $this->assertEquals('Nama Pengguna Terupdate', $user->fresh()->name);
    }

    public function test_user_can_change_password_and_old_tokens_are_revoked(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        // Set a known initial password
        $user->update(['password' => bcrypt('OldPassword123!')]);

        // Create an active token for this user
        $oldToken = $user->createToken('MobileDevice')->plainTextToken;
        $this->assertEquals(1, $user->tokens()->count());

        $response = $this->withHeader('Authorization', "Bearer {$oldToken}")
            ->putJson('/api/v1/profile', [
                'name' => $user->name,
                'email' => $user->email,
                'current_password' => 'OldPassword123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        // All active tokens must be revoked
        $this->assertEquals(0, $user->tokens()->count());

        // Old token must now be rejected
        $this->app['auth']->forgetGuards();
        $retry = $this->withHeader('Authorization', "Bearer {$oldToken}")
            ->getJson('/api/v1/auth/me');

        $retry->assertStatus(401);
    }

    public function test_user_can_view_personal_activity_logs_with_category_filter_and_summary(): void
    {
        $user = User::where('is_active', true)->first();
        $this->assertNotNull($user);

        ActivityLog::create([
            'user_id' => $user->id,
            'activity_type' => 'AUTH_LOGIN',
            'description' => 'Login aktivitas pribadi.',
            'created_at' => now(),
        ]);

        ActivityLog::create([
            'user_id' => $user->id,
            'activity_type' => 'RECORD_ATTENDANCE',
            'description' => 'Presensi aktivitas pribadi.',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/profile/logs');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    '*' => [
                        'id',
                        'activity_type',
                        'category' => [
                            'value',
                            'label',
                        ],
                        'description',
                    ],
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
                'summary' => [
                    'total_logs',
                    'auth_success',
                    'incident_count',
                    'today_count',
                    'categories' => [
                        'login',
                        'agenda',
                        'presensi',
                        'user',
                    ],
                ],
            ]);

        // Filter personal logs by category
        $filterResponse = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/profile/logs?category=presensi');

        $filterResponse->assertOk()
            ->assertJsonPath('success', true);

        $filterData = $filterResponse->json('data');
        $this->assertNotEmpty($filterData);
        foreach ($filterData as $item) {
            $this->assertEquals('presensi', $item['category']['value']);
        }
    }

    public function test_user_can_request_password_reset_via_api_with_nip_username_or_email(): void
    {
        Notification::fake();

        $user = User::where('is_active', true)->whereNotNull('nip')->whereNotNull('email')->first();
        $this->assertNotNull($user);

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'identity' => $user->nip,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
            ])
            ->assertJsonMissingPath('data.masked_email');

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_user_can_reset_password_via_api_and_active_tokens_are_revoked(): void
    {
        $user = User::where('is_active', true)->whereNotNull('email')->first();
        $this->assertNotNull($user);

        $user->tokens()->delete();
        $oldToken = $user->createToken('AndroidDevice')->plainTextToken;
        $this->assertEquals(1, $user->tokens()->count());

        if (Schema::hasTable(config('session.table', 'sessions'))) {
            config(['session.driver' => 'database']);
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            DB::table(config('session.table', 'sessions'))->insert([
                'id' => 'dummy_api_session_456',
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Mobile API Test',
                'payload' => 'payload',
                'last_activity' => time(),
            ]);
            $this->assertEquals(1, DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->count());
        }

        $resetToken = Password::broker()->createToken($user);

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'ResetPass99!',
            'password_confirmation' => 'ResetPass99!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('ResetPass99!', $user->fresh()->password));
        $this->assertEquals(0, $user->tokens()->count());

        if (Schema::hasTable(config('session.table', 'sessions'))) {
            $this->assertEquals(0, DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->count());
        }
    }

    public function test_reset_password_via_api_rejects_weak_password(): void
    {
        $user = User::where('is_active', true)->whereNotNull('email')->first();
        $this->assertNotNull($user);

        $resetToken = Password::broker()->createToken($user);

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'weakpassword',
            'password_confirmation' => 'weakpassword',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }
}
