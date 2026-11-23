<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\User;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PreLaunchBladeHardeningTest extends TestCase
{
    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superadmin = User::where('role', 'administrator')->firstOrFail();
    }

    public function test_custom_error_pages_render_indonesian_govtech_ui_without_exception(): void
    {
        $cases = [
            'errors.403' => ['KODE ERROR 403', 'Akses Dibatasi'],
            'errors.404' => ['KODE ERROR 404', 'Halaman Tidak Ditemukan'],
            'errors.419' => ['KODE ERROR 419', 'Sesi Formulir Kedaluwarsa'],
            'errors.429' => ['KODE ERROR 429', 'Terlalu Banyak Permintaan'],
            'errors.500' => ['KODE ERROR 500', 'Kendala Sistem Internal'],
        ];

        foreach ($cases as $viewName => [$badgeText, $headingText]) {
            $view = $this->view($viewName, [
                'exception' => new HttpException(403, ''),
            ]);

            $view->assertSee($badgeText);
            $view->assertSee($headingText);
            $view->assertSee('min-h-[44px]', false);
            $view->assertSee('<svg', false);
        }
    }

    public function test_error_views_guard_vite_manifest_existence(): void
    {
        foreach (['403', '404', '419', '429', '500'] as $code) {
            $source = file_get_contents(resource_path("views/errors/{$code}.blade.php"));
            $this->assertNotFalse($source);
            $this->assertStringContainsString("file_exists(public_path('build/manifest.json'))", $source);
            $this->assertStringContainsString('<style>', $source);
        }
    }

    public function test_guest_layout_loads_google_fonts_non_blocking(): void
    {
        $response = $this->get('/login');
        $response->assertOk();
        $response->assertSee('media="print" onload="this.media=\'all\'"', false);
        $response->assertSee('<noscript>', false);

        $guestView = $this->view('layouts.guest', [
            'errors' => new ViewErrorBag(),
        ]);
        $guestView->assertSee('media="print" onload="this.media=\'all\'"', false);
    }

    public function test_surat_edaran_workstation_sanitizes_xss_payloads_from_db_and_old_input(): void
    {
        $agenda = Agenda::create([
            'created_by' => $this->superadmin->id,
            'judul_rapat' => 'Rapat Uji Sanitasi Surat Edaran ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Uji Sanitasi',
            'waktu_mulai' => now()->addDay(),
            'status' => 'scheduled',
            'is_all_units' => true,
            'target_type' => 'all_units',
            'surat_edaran_type' => 'digital',
            'surat_edaran_content' => '<p>Isi Resmi DB</p><script>alert("db_body")</script><img src="x" onerror="alert(1)">',
            'surat_edaran_config' => [
                'pembuka' => '<p>Pembuka DB</p><script>alert("db_pembuka")</script>',
                'catatan' => '<p>Catatan DB</p><a href="javascript:alert(2)">klik</a>',
                'penutup' => '<p>Penutup DB</p><img src="x" onerror="alert(3)">',
                'lampiran_content' => '<p>Lampiran DB</p><script>alert("db_lampiran")</script>',
            ],
        ]);

        // 1. Verify stored DB payloads are sanitized on workstation render
        $dbResponse = $this->actingAs($this->superadmin)
            ->get(route('admin.agendas.surat-edaran', $agenda));

        $dbResponse->assertOk();
        $dbResponse->assertSee('Isi Resmi DB');
        $dbResponse->assertSee('Pembuka DB');
        $dbResponse->assertSee('Catatan DB');
        $dbResponse->assertSee('Penutup DB');
        $dbResponse->assertSee('Lampiran DB');
        $dbResponse->assertDontSee('<script>alert("db_body")</script>', false);
        $dbResponse->assertDontSee('<script>alert("db_pembuka")</script>', false);
        $dbResponse->assertDontSee('<script>alert("db_lampiran")</script>', false);
        $dbResponse->assertDontSee('onerror="alert(', false);
        $dbResponse->assertDontSee('javascript:alert(2)', false);

        // 2. Verify reflected old() input payloads (after validation bounce) are also sanitized
        $oldResponse = $this->actingAs($this->superadmin)
            ->withSession([
                '_old_input' => [
                    'pembuka' => '<p>Pembuka Old</p><script>alert("old_pembuka")</script>',
                    'surat_edaran_content' => '<p>Isi Old</p><img src="x" onerror="alert(99)">',
                    'catatan' => '<p>Catatan Old</p><script>alert("old_catatan")</script>',
                    'penutup' => '<p>Penutup Old</p><a href="javascript:alert(88)">tautan</a>',
                    'lampiran_content' => '<p>Lampiran Old</p><script>alert("old_lampiran")</script>',
                ],
            ])
            ->get(route('admin.agendas.surat-edaran', $agenda));

        $oldResponse->assertOk();
        $oldResponse->assertSee('Pembuka Old');
        $oldResponse->assertSee('Isi Old');
        $oldResponse->assertSee('Catatan Old');
        $oldResponse->assertSee('Penutup Old');
        $oldResponse->assertSee('Lampiran Old');
        $oldResponse->assertDontSee('<script>alert("old_pembuka")</script>', false);
        $oldResponse->assertDontSee('<script>alert("old_catatan")</script>', false);
        $oldResponse->assertDontSee('<script>alert("old_lampiran")</script>', false);
        $oldResponse->assertDontSee('onerror="alert(99)"', false);
        $oldResponse->assertDontSee('javascript:alert(88)', false);
    }
}
