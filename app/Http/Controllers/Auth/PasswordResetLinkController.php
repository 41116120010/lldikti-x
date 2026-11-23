<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    private const NEUTRAL_STATUS_MESSAGE = 'Jika identitas yang Anda masukkan terdaftar dan aktif pada sistem, tautan atur ulang kata sandi telah dikirimkan ke email kedinasan Anda. Silakan periksa kotak masuk atau folder spam.';

    /**
     * Handle an incoming password reset link request.
     */
    public function store(ForgotPasswordRequest $request): RedirectResponse
    {
        $identity = trim((string) $request->validated('identity'));
        $user = User::findByMultiIdentifier($identity, includeEmail: true);

        if (! $user || ! $user->is_active || empty($user->email)) {
            return back()->with('status', self::NEUTRAL_STATUS_MESSAGE);
        }

        // Guard against stale config:cache where MAIL_MAILER is still 'log' in production
        $activeMailer = (string) config('mail.default', 'log');
        if (app()->environment('production') && in_array($activeMailer, ['log', 'array'], true)) {
            Log::warning('Pengiriman email lupa kata sandi tertahan karena MAIL_MAILER masih bernilai log/array di production. Pastikan menjalankan php artisan config:cache setelah mengubah .env.', [
                'mailer' => $activeMailer,
                'user_id' => $user->id,
            ]);

            return back()->withInput($request->only('identity'))->withErrors([
                'identity' => 'Konfigurasi pengiriman email server masih dalam mode log (belum disegarkan). Silakan jalankan perintah "./deploy.sh" atau "php artisan config:cache" di server.',
            ]);
        }

        // Create reset token and dispatch notification via Brevo (SMTP / HTTP API)
        $token = Password::broker()->createToken($user);

        try {
            $user->sendPasswordResetNotification($token);
        } catch (\Throwable $e) {
            Log::error('Gagal mengirimkan email reset kata sandi melalui Brevo: '.$e->getMessage(), [
                'mailer' => $activeMailer,
                'host' => config('mail.mailers.smtp.host'),
                'port' => config('mail.mailers.smtp.port'),
                'scheme' => config('mail.mailers.smtp.scheme'),
                'from' => config('mail.from.address'),
                'recipient' => $user->email,
                'exception' => get_class($e),
            ]);

            return back()->withInput($request->only('identity'))->withErrors([
                'identity' => 'Gagal menghubungi layanan pengiriman email kedinasan. Pastikan kredensial Brevo dan alamat email pengirim (MAIL_FROM_ADDRESS) telah terverifikasi.',
            ]);
        }

        // Audit logging
        ActivityLogger::log(
            'AUTH_FORGOT_PASSWORD_REQUEST',
            'Mengajukan permintaan tautan atur ulang kata sandi akun.',
            User::class,
            $user->id,
            [
                'identifier_used' => $identity,
                'mailer' => $activeMailer,
            ],
            $user
        );

        return back()->with('status', self::NEUTRAL_STATUS_MESSAGE);
    }
}
