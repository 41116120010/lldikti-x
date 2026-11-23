<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class ModalAutoDismissTest extends TestCase
{
    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superadmin = User::where('role', 'administrator')->firstOrFail();
    }

    public function test_authenticated_layout_contains_modal_timer_track_and_bar(): void
    {
        $response = $this->actingAs($this->superadmin)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('id="app-modal"', false);
        $response->assertSee('id="modal-timer-track"', false);
        $response->assertSee('id="modal-timer-bar"', false);
        $response->assertSee('modal-timer-track hidden', false);
    }

    public function test_guest_pages_and_layout_do_not_render_popup_modal(): void
    {
        $loginResponse = $this->get('/login');
        $loginResponse->assertOk();
        $loginResponse->assertDontSee('id="app-modal"', false);
        $loginResponse->assertDontSee('id="flash-modal-data"', false);
        $loginResponse->assertDontSee('id="modal-timer-track"', false);
        $loginResponse->assertDontSee('id="modal-timer-bar"', false);

        $forgotResponse = $this->get('/forgot-password');
        $forgotResponse->assertOk();
        $forgotResponse->assertDontSee('id="app-modal"', false);
        $forgotResponse->assertDontSee('id="flash-modal-data"', false);

        $guestView = $this->view('layouts.guest', [
            'errors' => new ViewErrorBag(),
        ]);
        $guestView->assertDontSee('id="app-modal"', false);
        $guestView->assertDontSee('id="flash-modal-data"', false);
    }

    public function test_success_flash_message_includes_auto_close_attribute(): void
    {
        $response = $this->actingAs($this->superadmin)
            ->withSession(['success' => 'Agenda rapat berhasil dijadwalkan secara resmi.'])
            ->get('/dashboard');

        $response->assertOk();
        $response->assertSee('id="flash-modal-data"', false);
        $response->assertSee('data-type="success"', false);
        $response->assertSee('data-auto-close="true"', false);
        $response->assertSee('Agenda rapat berhasil dijadwalkan secara resmi.', false);
    }

    public function test_error_flash_message_includes_auto_close_attribute(): void
    {
        $response = $this->actingAs($this->superadmin)
            ->withSession(['error' => 'Gagal memproses berkas dokumentasi karena gangguan koneksi.'])
            ->get('/dashboard');

        $response->assertOk();
        $response->assertSee('id="flash-modal-data"', false);
        $response->assertSee('data-type="error"', false);
        $response->assertSee('data-auto-close="true"', false);
        $response->assertSee('Gagal memproses berkas dokumentasi', false);
    }

    public function test_warning_flash_message_includes_auto_close_attribute(): void
    {
        $response = $this->actingAs($this->superadmin)
            ->withSession(['warning' => 'Waktu pelaksanaan rapat tersisa 15 menit lagi.'])
            ->get('/dashboard');

        $response->assertOk();
        $response->assertSee('id="flash-modal-data"', false);
        $response->assertSee('data-type="warning"', false);
        $response->assertSee('data-auto-close="true"', false);
        $response->assertSee('Waktu pelaksanaan rapat tersisa 15 menit lagi.', false);
    }

    public function test_validation_errors_in_view_render_auto_close_flash_data(): void
    {
        Auth::login($this->superadmin);
        $viewErrorBag = new ViewErrorBag();
        $viewErrorBag->put('default', new MessageBag(['judul_rapat' => ['Judul rapat wajib diisi.']]));

        $view = $this->view('layouts.app', [
            'errors' => $viewErrorBag,
        ]);

        $view->assertSee('id="flash-modal-data"', false);
        $view->assertSee('data-type="warning"', false);
        $view->assertSee('data-auto-close="true"', false);
        $view->assertSee('Judul rapat wajib diisi.', false);
    }

    public function test_guest_layout_does_not_render_flash_modal_data_on_validation_errors(): void
    {
        $viewErrorBag = new ViewErrorBag();
        $viewErrorBag->put('default', new MessageBag(['login' => ['Kredensial tidak valid.']]));

        $view = $this->view('layouts.guest', [
            'errors' => $viewErrorBag,
        ]);

        $view->assertDontSee('id="flash-modal-data"', false);
        $view->assertDontSee('id="app-modal"', false);
    }

    public function test_login_page_renders_flash_and_validation_messages_inline_without_modal(): void
    {
        $successResponse = $this->withSession(['success' => 'Kata sandi berhasil diperbarui.'])
            ->get('/login');
        $successResponse->assertOk();
        $successResponse->assertDontSee('id="flash-modal-data"', false);
        $successResponse->assertDontSee('id="app-modal"', false);
        $successResponse->assertSee('auth-alert auth-alert-success', false);
        $successResponse->assertSee('Kata sandi berhasil diperbarui.');

        $this->flushSession();
        $statusResponse = $this->withSession(['status' => 'Tautan pemulihan telah dikirim.'])
            ->get('/login');
        $statusResponse->assertOk();
        $statusResponse->assertDontSee('id="flash-modal-data"', false);
        $statusResponse->assertSee('auth-alert auth-alert-success', false);
        $statusResponse->assertSee('Tautan pemulihan telah dikirim.');

        $this->flushSession();
        $infoResponse = $this->withSession(['info' => 'Anda telah keluar dari sesi aplikasi.'])
            ->get('/login');
        $infoResponse->assertOk();
        $infoResponse->assertDontSee('id="flash-modal-data"', false);
        $infoResponse->assertSee('auth-alert bg-blue-50 border-blue-200 text-blue-800', false);
        $infoResponse->assertSee('Anda telah keluar dari sesi aplikasi.');

        $this->flushSession();
        $warningResponse = $this->withSession(['warning' => 'Sesi login Anda telah kedaluwarsa. Silakan masuk kembali.'])
            ->get('/login');
        $warningResponse->assertOk();
        $warningResponse->assertDontSee('id="flash-modal-data"', false);
        $warningResponse->assertSee('auth-alert bg-amber-50 border-amber-200 text-amber-800', false);
        $warningResponse->assertSee('Sesi login Anda telah kedaluwarsa.');

        $this->flushSession();
        $errorResponse = $this->withSession(['error' => 'Terjadi gangguan autentikasi sementara.'])
            ->get('/login');
        $errorResponse->assertOk();
        $errorResponse->assertDontSee('id="flash-modal-data"', false);
        $errorResponse->assertSee('class="auth-alert flex items-start gap-2 mb-4" role="alert"', false);
        $errorResponse->assertSee('Terjadi gangguan autentikasi sementara.');

        $this->flushSession();
        $validationResponse = $this->followingRedirects()
            ->from('/login')
            ->post('/login', [
                'login' => 'pengguna_tidak_ada_999',
                'password' => 'SalahTotal123!',
            ]);
        $validationResponse->assertOk();
        $validationResponse->assertDontSee('id="flash-modal-data"', false);
        $validationResponse->assertDontSee('id="app-modal"', false);
        $validationResponse->assertSee('class="auth-alert flex items-start gap-2 mb-4" role="alert"', false);
        $validationResponse->assertSee('Kredensial');
    }

    public function test_login_page_deduplicates_identical_session_error_and_validation_error(): void
    {
        $inactiveUser = User::where('role', 'staff')->firstOrFail();
        $inactiveUser->forceFill(['is_active' => false])->save();

        $duplicateMessage = 'Akun Anda berstatus non-aktif. Silakan hubungi Administrator Kepegawaian LLDIKTI Wilayah X.';

        $response = $this->followingRedirects()
            ->actingAs($inactiveUser)
            ->get('/dashboard');

        $response->assertOk();
        $response->assertDontSee('id="flash-modal-data"', false);
        $response->assertDontSee('id="app-modal"', false);
        $response->assertSee($duplicateMessage);
        $this->assertSame(
            1,
            substr_count($response->getContent(), 'class="auth-alert flex items-start gap-2 mb-4" role="alert"')
        );
    }

    public function test_forgot_and_reset_password_render_alerts_inline_without_modal(): void
    {
        $forgotResponse = $this->withSession([
            'warning' => 'Permintaan pemulihan dibatasi sementara.',
            'error' => 'Gagal menghubungi layanan email.',
        ])->get('/forgot-password');

        $forgotResponse->assertOk();
        $forgotResponse->assertDontSee('id="flash-modal-data"', false);
        $forgotResponse->assertDontSee('id="app-modal"', false);
        $forgotResponse->assertSee('auth-alert bg-amber-50 border-amber-200 text-amber-800', false);
        $forgotResponse->assertSee('Permintaan pemulihan dibatasi sementara.');
        $forgotResponse->assertSee('Gagal menghubungi layanan email.');

        $this->flushSession();
        $resetResponse = $this->withSession([
            'status' => 'Silakan tentukan kata sandi baru Anda.',
            'warning' => 'Tautan akan kedaluwarsa dalam 60 menit.',
            'error' => 'Token pemulihan tidak dikenali.',
        ])->get('/reset-password/test-token-value?email=pegawai@lldikti10.go.id');

        $resetResponse->assertOk();
        $resetResponse->assertDontSee('id="flash-modal-data"', false);
        $resetResponse->assertDontSee('id="app-modal"', false);
        $resetResponse->assertSee('auth-alert auth-alert-success', false);
        $resetResponse->assertSee('Silakan tentukan kata sandi baru Anda.');
        $resetResponse->assertSee('auth-alert bg-amber-50 border-amber-200 text-amber-800', false);
        $resetResponse->assertSee('Tautan akan kedaluwarsa dalam 60 menit.');
        $resetResponse->assertSee('Token pemulihan tidak dikenali.');
    }

    public function test_login_redirect_does_not_flash_welcome_modal(): void
    {
        $user = $this->superadmin;
        $user->forceFill(['password' => bcrypt('LoginClean123!')])->save();

        $loginResponse = $this->post('/login', [
            'login' => $user->username,
            'password' => 'LoginClean123!',
        ]);

        $loginResponse->assertRedirect('/dashboard');
        $loginResponse->assertSessionMissing('success');

        $dashboardResponse = $this->get('/dashboard');
        $dashboardResponse->assertOk();
        $dashboardResponse->assertDontSee('id="flash-modal-data"', false);
        $dashboardResponse->assertDontSee('Selamat datang kembali');
    }
}
