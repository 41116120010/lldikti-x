<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::where('is_active', true)->whereNotNull('email')->firstOrFail();
    }

    public function test_forgot_password_screen_can_be_rendered(): void
    {
        $response = $this->get(route('password.request'));

        $response->assertStatus(200);
        $response->assertSee('Lupa Kata Sandi?');
        $response->assertSee('NIP, Username, atau Email Kedinasan');
        $response->assertSee('Kirim Tautan Atur Ulang');
    }

    public function test_reset_link_can_be_requested_using_email(): void
    {
        Notification::fake();

        $response = $this->post(route('password.email'), [
            'identity' => $this->user->email,
        ]);

        $response->assertSessionHas('status');
        Notification::assertSentTo($this->user, ResetPasswordNotification::class);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->user->id,
            'activity_type' => 'AUTH_FORGOT_PASSWORD_REQUEST',
        ]);
    }

    public function test_reset_link_can_be_requested_using_nip_including_spaces(): void
    {
        Notification::fake();

        $spacedNip = substr($this->user->nip, 0, 8) . ' ' . substr($this->user->nip, 8, 6) . ' ' . substr($this->user->nip, 14);

        $response = $this->post(route('password.email'), [
            'identity' => $spacedNip,
        ]);

        $response->assertSessionHas('status');
        Notification::assertSentTo($this->user, ResetPasswordNotification::class);
    }

    public function test_reset_link_can_be_requested_using_case_insensitive_username_and_email(): void
    {
        Notification::fake();

        $response = $this->post(route('password.email'), [
            'identity' => strtoupper($this->user->username),
        ]);

        $response->assertSessionHas('status');
        Notification::assertSentTo($this->user, ResetPasswordNotification::class);
    }

    public function test_reset_link_for_inactive_user_returns_neutral_status_without_sending_mail(): void
    {
        Notification::fake();

        $inactiveUser = User::factory()->create([
            'is_active' => false,
            'email' => 'nonaktif@lldiktiwilayahx.kemdiktisaintek.go.id',
            'username' => 'nonaktif_user',
            'nip' => '199901012020011999',
        ]);

        $response = $this->post(route('password.email'), [
            'identity' => $inactiveUser->nip,
        ]);

        $response->assertSessionHas('status');
        $response->assertSessionHasNoErrors();
        Notification::assertNothingSent();
    }

    public function test_reset_link_request_for_unknown_user_returns_neutral_status_without_enumeration(): void
    {
        Notification::fake();

        $response = $this->post(route('password.email'), [
            'identity' => 'unknown_nonexistent_user@gmail.com',
        ]);

        $response->assertSessionHas('status');
        $response->assertSessionHasNoErrors();
        Notification::assertNothingSent();
    }

    public function test_brevo_http_api_v3_transport_dispatches_to_brevo_endpoint(): void
    {
        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<test-id@brevo.com>'], 201),
        ]);

        config([
            'mail.default' => 'brevo',
            'mail.mailers.brevo.api_key' => 'xkeysib-test-api-key-1234567890',
            'mail.from.address' => 'noreply@lldiktiwilayahx.kemdiktisaintek.go.id',
            'mail.from.name' => 'SIPERAPAT LLDIKTI Wilayah X',
        ]);

        $response = $this->post(route('password.email'), [
            'identity' => $this->user->username,
        ]);

        $response->assertSessionHas('status');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'xkeysib-test-api-key-1234567890')
                && ($request['to'][0]['email'] ?? null) === $this->user->email
                && str_contains($request['subject'] ?? '', '[SIPERAPAT]');
        });
    }

    public function test_mail_test_artisan_command_executes_successfully(): void
    {
        $this->artisan('mail:test', ['email' => 'uji@lldiktiwilayahx.kemdiktisaintek.go.id'])
            ->assertExitCode(0);
    }

    public function test_smtp_port_465_configuration_forces_smtps_scheme(): void
    {
        $repo = \Illuminate\Support\Env::getRepository();
        $origPort = $repo->get('MAIL_PORT');
        $origEnc = $repo->get('MAIL_ENCRYPTION');
        $origScheme = $repo->get('MAIL_SCHEME');

        try {
            $repo->set('MAIL_PORT', '465');
            $repo->set('MAIL_ENCRYPTION', 'tls');
            $repo->clear('MAIL_SCHEME');

            $config = require config_path('mail.php');

            $this->assertEquals(465, $config['mailers']['smtp']['port']);
            $this->assertEquals('smtps', $config['mailers']['smtp']['scheme']);
        } finally {
            $origPort !== null ? $repo->set('MAIL_PORT', $origPort) : $repo->clear('MAIL_PORT');
            $origEnc !== null ? $repo->set('MAIL_ENCRYPTION', $origEnc) : $repo->clear('MAIL_ENCRYPTION');
            $origScheme !== null ? $repo->set('MAIL_SCHEME', $origScheme) : $repo->clear('MAIL_SCHEME');
        }
    }

    public function test_smtp_port_587_configuration_resolves_to_smtp_scheme(): void
    {
        $repo = \Illuminate\Support\Env::getRepository();
        $origPort = $repo->get('MAIL_PORT');
        $origEnc = $repo->get('MAIL_ENCRYPTION');
        $origScheme = $repo->get('MAIL_SCHEME');

        try {
            $repo->set('MAIL_PORT', '587');
            $repo->set('MAIL_ENCRYPTION', 'tls');
            $repo->clear('MAIL_SCHEME');

            $config = require config_path('mail.php');

            $this->assertEquals(587, $config['mailers']['smtp']['port']);
            $this->assertEquals('smtp', $config['mailers']['smtp']['scheme']);
        } finally {
            $origPort !== null ? $repo->set('MAIL_PORT', $origPort) : $repo->clear('MAIL_PORT');
            $origEnc !== null ? $repo->set('MAIL_ENCRYPTION', $origEnc) : $repo->clear('MAIL_ENCRYPTION');
            $origScheme !== null ? $repo->set('MAIL_SCHEME', $origScheme) : $repo->clear('MAIL_SCHEME');
        }
    }

    public function test_mail_test_artisan_command_with_smtp_displays_socket_probe(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.username' => 'test-user',
        ]);

        $this->artisan('mail:test', ['email' => 'uji@lldiktiwilayahx.kemdiktisaintek.go.id'])
            ->expectsOutputToContain('SMTP Host       : 127.0.0.1:465 (scheme: smtps)')
            ->expectsOutputToContain('Socket Probe    : Menghubungi ssl://127.0.0.1:465 (timeout 5s)...');
    }

    public function test_reset_password_screen_can_be_rendered_with_token(): void
    {
        $response = $this->get(route('password.reset', [
            'token' => 'sample-valid-token-12345',
            'email' => $this->user->email,
        ]));

        $response->assertStatus(200);
        $response->assertSee('Atur Ulang Kata Sandi');
        $response->assertSee('Kata Sandi Baru');
        $response->assertSee('Konfirmasi Kata Sandi Baru');
        $response->assertSee($this->user->email);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $token = Password::broker()->createToken($this->user);

        $response = $this->post(route('password.update'), [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'NewSecurePassword123!',
            'password_confirmation' => 'NewSecurePassword123!',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('success');

        $this->assertTrue(Hash::check('NewSecurePassword123!', $this->user->fresh()->password));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->user->id,
            'activity_type' => 'AUTH_PASSWORD_RESET',
        ]);
    }

    public function test_sanctum_tokens_and_web_sessions_are_revoked_upon_password_reset(): void
    {
        $this->user->createToken('Mobile App Device');
        $this->assertEquals(1, $this->user->tokens()->count());

        if (\Illuminate\Support\Facades\Schema::hasTable(config('session.table', 'sessions'))) {
            config(['session.driver' => 'database']);
            \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))->insert([
                'id' => 'dummy_session_id_123',
                'user_id' => $this->user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit Browser',
                'payload' => 'dummy_payload',
                'last_activity' => time(),
            ]);
            $this->assertEquals(1, \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))->where('user_id', $this->user->id)->count());
        }

        $token = Password::broker()->createToken($this->user);

        $response = $this->post(route('password.update'), [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'BrandNewPassword789!',
            'password_confirmation' => 'BrandNewPassword789!',
        ]);

        $response->assertRedirect(route('login'));
        $this->assertEquals(0, $this->user->fresh()->tokens()->count());

        if (\Illuminate\Support\Facades\Schema::hasTable(config('session.table', 'sessions'))) {
            $this->assertEquals(0, \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))->where('user_id', $this->user->id)->count());
        }
    }

    public function test_password_reset_rejects_weak_passwords(): void
    {
        $token = Password::broker()->createToken($this->user);

        $response = $this->post(route('password.update'), [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'weakpassword',
            'password_confirmation' => 'weakpassword',
        ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_user_can_authenticate_with_new_password_after_reset(): void
    {
        $token = Password::broker()->createToken($this->user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'FreshCivilServantPass123!',
            'password_confirmation' => 'FreshCivilServantPass123!',
        ]);

        $loginResponse = $this->post(route('login.attempt'), [
            'login' => $this->user->username,
            'password' => 'FreshCivilServantPass123!',
        ]);

        $this->assertAuthenticatedAs($this->user);
        $loginResponse->assertRedirect(route('dashboard'));
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token-string',
            'email' => $this->user->email,
            'password' => 'SomeValidPassword123!',
            'password_confirmation' => 'SomeValidPassword123!',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_login_page_contains_direct_link_to_password_request(): void
    {
        $response = $this->get(route('login'));

        $response->assertStatus(200);
        $response->assertSee(route('password.request'));
    }
}
