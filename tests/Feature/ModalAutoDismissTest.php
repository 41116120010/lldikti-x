<?php

namespace Tests\Feature;

use App\Models\Agenda;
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
        $response->assertDontSee('id="flash-modal-data"', false);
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

    public function test_success_and_status_flash_messages_render_inline_without_modal(): void
    {
        $successResponse = $this->actingAs($this->superadmin)
            ->withSession(['success' => 'Agenda rapat berhasil dijadwalkan secara resmi.'])
            ->get('/dashboard');

        $successResponse->assertOk();
        $successResponse->assertDontSee('id="flash-modal-data"', false);
        $successResponse->assertSee('bg-emerald-50 border border-emerald-300 text-emerald-950', false);
        $successResponse->assertSee('role="status"', false);
        $successResponse->assertSee('Agenda rapat berhasil dijadwalkan secara resmi.');

        $this->flushSession();
        $statusResponse = $this->actingAs($this->superadmin)
            ->withSession(['status' => 'Konfigurasi rapat berhasil disimpan.'])
            ->get('/dashboard');

        $statusResponse->assertOk();
        $statusResponse->assertDontSee('id="flash-modal-data"', false);
        $statusResponse->assertSee('bg-emerald-50 border border-emerald-300 text-emerald-950', false);
        $statusResponse->assertSee('role="status"', false);
        $statusResponse->assertSee('Konfigurasi rapat berhasil disimpan.');
    }

    public function test_info_and_warning_flash_messages_render_inline_without_modal(): void
    {
        $infoResponse = $this->actingAs($this->superadmin)
            ->withSession(['info' => 'Anda sudah tercatat hadir pada agenda rapat ini.'])
            ->get('/dashboard');

        $infoResponse->assertOk();
        $infoResponse->assertDontSee('id="flash-modal-data"', false);
        $infoResponse->assertSee('bg-blue-50 border border-blue-300 text-blue-950', false);
        $infoResponse->assertSee('role="status"', false);
        $infoResponse->assertSee('Anda sudah tercatat hadir pada agenda rapat ini.');

        $this->flushSession();
        $warningResponse = $this->actingAs($this->superadmin)
            ->withSession(['warning' => 'Waktu pelaksanaan rapat tersisa 15 menit lagi.'])
            ->get('/dashboard');

        $warningResponse->assertOk();
        $warningResponse->assertDontSee('id="flash-modal-data"', false);
        $warningResponse->assertSee('bg-amber-50 border border-amber-300 text-amber-950', false);
        $warningResponse->assertSee('role="alert"', false);
        $warningResponse->assertSee('Waktu pelaksanaan rapat tersisa 15 menit lagi.');
    }

    public function test_error_flash_message_renders_inline_without_modal(): void
    {
        $response = $this->actingAs($this->superadmin)
            ->withSession(['error' => 'Gagal memproses berkas dokumentasi karena gangguan koneksi.'])
            ->get('/dashboard');

        $response->assertOk();
        $response->assertDontSee('id="flash-modal-data"', false);
        $response->assertSee('bg-rose-50 border border-rose-300 text-rose-950', false);
        $response->assertSee('role="alert"', false);
        $response->assertSee('Gagal memproses berkas dokumentasi');
    }

    public function test_validation_errors_in_layouts_app_render_inline_and_deduplicate_identical_session_error(): void
    {
        Auth::login($this->superadmin);
        $viewErrorBag = new ViewErrorBag();
        $viewErrorBag->put('default', new MessageBag(['judul_rapat' => ['Judul rapat wajib diisi.']]));

        $view = $this->view('layouts.app', [
            'errors' => $viewErrorBag,
        ]);

        $view->assertDontSee('id="flash-modal-data"', false);
        $view->assertSee('bg-rose-50 border border-rose-300 text-rose-950', false);
        $view->assertSee('role="alert"', false);
        $view->assertSee('Judul rapat wajib diisi.');

        $dedupResponse = $this->actingAs($this->superadmin)
            ->withSession([
                'error' => 'Judul rapat wajib diisi.',
                'errors' => $viewErrorBag,
            ])
            ->get('/dashboard');

        $dedupResponse->assertOk();
        $dedupResponse->assertDontSee('id="flash-modal-data"', false);
        $dedupResponse->assertSee('Judul rapat wajib diisi.');
        $this->assertSame(
            1,
            substr_count($dedupResponse->getContent(), 'Judul rapat wajib diisi.')
        );
        $this->assertSame(
            1,
            substr_count($dedupResponse->getContent(), 'bg-rose-50 border border-rose-300 text-rose-950')
        );
    }

    public function test_agenda_create_and_edit_render_validation_errors_once_without_global_banner_or_modal(): void
    {
        $createResponse = $this->actingAs($this->superadmin)
            ->followingRedirects()
            ->from('/admin/agendas/create')
            ->post('/admin/agendas', []);

        $createResponse->assertOk();
        $createResponse->assertDontSee('id="flash-modal-data"', false);
        $createResponse->assertDontSee('bg-rose-50 border border-rose-300 text-rose-950', false);
        $createResponse->assertSee('Pemberitahuan Validasi & Deteksi Konflik Jadwal', false);
        $this->assertSame(
            1,
            substr_count($createResponse->getContent(), 'Pemberitahuan Validasi & Deteksi Konflik Jadwal')
        );

        $agenda = Agenda::firstOrFail();

        $editResponse = $this->actingAs($this->superadmin)
            ->followingRedirects()
            ->from("/admin/agendas/{$agenda->id}/edit")
            ->put("/admin/agendas/{$agenda->id}", []);

        $editResponse->assertOk();
        $editResponse->assertDontSee('id="flash-modal-data"', false);
        $editResponse->assertDontSee('bg-rose-50 border border-rose-300 text-rose-950', false);
        $editResponse->assertSee('Pemberitahuan Validasi & Deteksi Konflik Jadwal', false);
        $this->assertSame(
            1,
            substr_count($editResponse->getContent(), 'Pemberitahuan Validasi & Deteksi Konflik Jadwal')
        );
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
