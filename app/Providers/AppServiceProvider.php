<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        date_default_timezone_set(config('app.timezone', 'Asia/Jakarta'));
        \Carbon\Carbon::setLocale(config('app.locale', 'id'));

        Paginator::defaultView('vendor.pagination.custom');
        Paginator::defaultSimpleView('vendor.pagination.custom');

        Password::defaults(function () {
            return Password::min(8)
                ->letters()
                ->mixedCase()
                ->numbers();
        });

        $trustedProxies = config('app.trusted_proxies', '127.0.0.1,::1');
        TrustProxies::at((is_string($trustedProxies) || is_array($trustedProxies)) && $trustedProxies !== '' && $trustedProxies !== []
            ? $trustedProxies
            : ['127.0.0.1', '::1']);

        $this->configureBrevoTransport();
        $this->configureRateLimiting();
        $this->registerStrictnessGuards();
    }

    /**
     * Register native Brevo HTTP API v3 transport (https://api.brevo.com/v3/smtp/email).
     *
     * ponytail: zero-dependency Symfony Mailer transport over HTTPS port 443 so
     * production servers that block outbound SMTP port 587/465 or configure a
     * Brevo v3 API key (xkeysib-...) can deliver transactional emails directly.
     */
    private function configureBrevoTransport(): void
    {
        Mail::extend('brevo', function (array $config = []) {
            $apiKey = trim((string) ($config['api_key'] ?? config('mail.mailers.brevo.api_key') ?? ''));

            return new class($apiKey) extends AbstractTransport
            {
                public function __construct(private readonly string $apiKey)
                {
                    parent::__construct();
                }

                protected function doSend(SentMessage $message): void
                {
                    if ($this->apiKey === '') {
                        throw new TransportException('Brevo API Key (BREVO_API_KEY / MAIL_PASSWORD) belum dikonfigurasi.');
                    }

                    $email = MessageConverter::toEmail($message->getOriginalMessage());
                    $sender = $email->getFrom()[0] ?? null;

                    $payload = [
                        'sender' => [
                            'email' => $sender?->getAddress() ?: (string) config('mail.from.address'),
                            'name' => $sender?->getName() ?: (string) config('mail.from.name', 'SIPERAPAT LLDIKTI Wilayah X'),
                        ],
                        'to' => array_values(array_map(fn (Address $addr) => array_filter([
                            'email' => $addr->getAddress(),
                            'name' => $addr->getName() !== '' ? $addr->getName() : null,
                        ]), $email->getTo())),
                        'subject' => (string) ($email->getSubject() ?? ''),
                    ];

                    if ($html = $email->getHtmlBody()) {
                        $payload['htmlContent'] = is_resource($html) ? (string) stream_get_contents($html) : (string) $html;
                    }

                    if ($text = $email->getTextBody()) {
                        $payload['textContent'] = is_resource($text) ? (string) stream_get_contents($text) : (string) $text;
                    }

                    $response = Http::timeout(15)
                        ->withHeaders([
                            'accept' => 'application/json',
                            'api-key' => $this->apiKey,
                            'content-type' => 'application/json',
                        ])
                        ->post('https://api.brevo.com/v3/smtp/email', $payload);

                    if ($response->failed()) {
                        throw new TransportException(
                            sprintf('Brevo HTTP API error (%d): %s', $response->status(), $response->body()),
                            $response->status()
                        );
                    }
                }

                public function __toString(): string
                {
                    return 'brevo+api://api.brevo.com';
                }
            };
        });
    }

    /**
     * Configure named rate limiters for API and critical endpoints.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $identifier = Str::lower(trim((string) (
                $request->input('login')
                ?? $request->input('username')
                ?? $request->input('nip')
                ?? $request->input('identity')
                ?? ''
            )));

            return [
                Limit::perMinute(5)->by($identifier . '|' . $request->ip()),
                Limit::perMinute(45)->by($request->ip()),
            ];
        });

        RateLimiter::for('forgot-password', function (Request $request) {
            $identifier = Str::lower(trim((string) (
                $request->input('identity')
                ?? $request->input('email')
                ?? $request->input('nip')
                ?? $request->input('username')
                ?? ''
            )));

            return [
                Limit::perMinute(5)->by($identifier . '|' . $request->ip()),
                Limit::perMinute(30)->by($request->ip()),
            ];
        });

        RateLimiter::for('attendance', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('export', function (Request $request) {
            return Limit::perMinute(15)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('password', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });
    }

    /**
     * Development-time correctness guards, off by default.
     *
     * These are deliberately opt-in rather than always-on. The feature suite is
     * still seed-coupled (it depends on pre-existing rows rather than on
     * migration-isolated factories), so turning these on unconditionally would
     * surface failures in tests that are exercising seed data, not these rules.
     * Enable with SIPERAPAT_STRICT_QUERIES=1 in .env.testing once the suite has
     * been migrated to RefreshDatabase + factories (AUDIT_CODEBASE.md §2.23).
     */
    private function registerStrictnessGuards(): void
    {
        // environment() is part of the Application contract; isProduction() is not.
        if ($this->app->environment('production')) {
            return;
        }

        $strict = (bool) config('app.strict_queries', false);

        if (! $strict) {
            return;
        }

        // Turns an accidental relation access on an unloaded model into an
        // exception, so an N+1 fails the test that introduced it.
        Model::preventLazyLoading(true);

        // Silently dropped attributes usually mean a column rename went unnoticed.
        Model::preventSilentlyDiscardingAttributes(true);

        // A misspelled attribute returns null instead of erroring, which is how a
        // policy check on a non-existent column quietly denied access rather than
        // failing loudly. Reading a real column is unaffected; only typos throw.
        Model::preventAccessingMissingAttributes(true);
    }
}
