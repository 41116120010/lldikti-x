<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApiNotulenEditorTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private User $notulis;

    private User $ordinaryStaff;

    private Agenda $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        $unit = Unit::first();

        $this->admin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();

        $this->notulis = User::create([
            'unit_id' => $unit?->id,
            'name' => 'Notulis Mobile Test',
            'username' => 'notulis_mob_'.uniqid(),
            'email' => 'notulis_mob_'.uniqid().'@lldikti.test',
            'nip' => '199101012018012001',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->ordinaryStaff = User::create([
            'unit_id' => $unit?->id,
            'name' => 'Staff Biasa Mobile Test',
            'username' => 'staff_mob_'.uniqid(),
            'email' => 'staff_mob_'.uniqid().'@lldikti.test',
            'nip' => '199202022019011002',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->agenda = Agenda::create([
            'unit_id' => $unit?->id,
            'created_by' => $this->admin->id,
            'pimpinan_id' => $this->admin->id,
            'notulis_id' => $this->notulis->id,
            'judul_rapat' => 'Rapat Pengujian Editor Mobile API',
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat A',
            'waktu_mulai' => now()->subHour(),
            'waktu_selesai' => now()->addHour(),
            'is_all_units' => true,
            'target_type' => 'all_units',
            'status' => 'ongoing',
            'notulensi' => '<p>Catatan tersimpan sebelumnya.</p>',
            'kesimpulan' => '<p>Kesimpulan awal.</p>',
        ]);
    }

    public function test_authorized_notulis_can_upload_inline_image_via_api(): void
    {
        Storage::fake('public');

        $image = UploadedFile::fake()->image('diagram.jpg', 800, 600);

        $response = $this->actingAs($this->notulis, 'sanctum')
            ->postJson("/api/v1/agendas/{$this->agenda->id}/notulen-images", [
                'image' => $image,
                'alt' => 'Diagram Alur Rapat',
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => ['url', 'path', 'alt', 'width', 'height'],
            ]);

        $path = $response->json('data.path');
        $url = $response->json('data.url');

        $this->assertNotEmpty($path);
        $this->assertStringStartsWith("/storage/agendas/{$this->agenda->id}/notulen_images/", (string) $url);
        Storage::disk('public')->assertExists((string) $path);
    }

    public function test_unauthorized_staff_cannot_upload_inline_image_via_api(): void
    {
        Storage::fake('public');

        $image = UploadedFile::fake()->image('forbidden.png', 200, 200);

        $response = $this->actingAs($this->ordinaryStaff, 'sanctum')
            ->postJson("/api/v1/agendas/{$this->agenda->id}/notulen-images", [
                'image' => $image,
            ]);

        $response->assertForbidden();
    }

    public function test_inline_image_upload_rejects_svg_payload_via_api(): void
    {
        Storage::fake('public');

        $svg = UploadedFile::fake()->createWithContent(
            'xss.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/agendas/{$this->agenda->id}/notulen-images", [
                'image' => $svg,
            ]);

        $response->assertStatus(422);
    }

    public function test_authorized_notulis_can_render_draft_a4_preview_html_without_mutating_database(): void
    {
        $response = $this->actingAs($this->notulis, 'sanctum')
            ->postJson("/api/v1/agendas/{$this->agenda->id}/notulen/preview-html", [
                'notulensi' => '<p>Draf <strong>notulensi baru</strong> dari mobile.</p><script>alert(1)</script>',
                'kesimpulan' => '<p>Draf kesimpulan sementara.</p>',
                'report_config' => [
                    'document_title' => 'BERITA ACARA UJI PRATINJAU',
                    'show_kop' => true,
                    'show_attendees' => true,
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $html = (string) $response->json('data.html');

        $this->assertStringContainsString('BERITA ACARA UJI PRATINJAU', $html);
        $this->assertStringContainsString('Draf <strong>notulensi baru</strong> dari mobile.', $html);
        $this->assertStringContainsString('Draf kesimpulan sementara.', $html);
        $this->assertStringContainsString('II. DAFTAR KEHADIRAN PESERTA', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // Database must remain untouched by preview requests.
        $fresh = $this->agenda->fresh();
        $this->assertSame('<p>Catatan tersimpan sebelumnya.</p>', $fresh->getRawOriginal('notulensi'));
        $this->assertSame('<p>Kesimpulan awal.</p>', $fresh->getRawOriginal('kesimpulan'));
    }

    public function test_unauthorized_staff_cannot_preview_notulen_html(): void
    {
        $response = $this->actingAs($this->ordinaryStaff, 'sanctum')
            ->postJson("/api/v1/agendas/{$this->agenda->id}/notulen/preview-html", [
                'notulensi' => '<p>Percobaan akses.</p>',
            ]);

        $response->assertForbidden();
    }

    public function test_mobile_api_update_notulen_persists_html_and_report_config(): void
    {
        $response = $this->actingAs($this->notulis, 'sanctum')
            ->putJson("/api/v1/agendas/{$this->agenda->id}/notulen", [
                'notulensi' => '<h2>Pembahasan</h2><p>Isi lengkap dengan <u>garis bawah</u>.</p>',
                'kesimpulan' => '<ol><li>Keputusan pertama</li></ol>',
                'has_document_config' => true,
                'document_title' => 'BERITA ACARA MOBILE HYBRID',
                'show_footer_note' => true,
                'footer_note' => 'Catatan resmi dari mobile',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $fresh = $this->agenda->fresh();
        $this->assertStringContainsString('<u>garis bawah</u>', (string) $fresh->notulensi);
        $this->assertSame('BERITA ACARA MOBILE HYBRID', $fresh->resolved_report_config['document_title']);
        $this->assertTrue((bool) $fresh->resolved_report_config['show_footer_note']);
        $this->assertSame('Catatan resmi dari mobile', $fresh->resolved_report_config['footer_note']);
    }

    public function test_image_only_kesimpulan_and_notulensi_preserve_img_in_detail_api_response(): void
    {
        $imgPath = "/storage/agendas/{$this->agenda->id}/notulen_images/sample_chart.jpg";

        $this->actingAs($this->notulis, 'sanctum')
            ->putJson("/api/v1/agendas/{$this->agenda->id}/notulen", [
                'notulensi' => '<p><img src="'.$imgPath.'" alt="Grafik Utama"></p>',
                'kesimpulan' => '<ul><li><img src="'.$imgPath.'" alt="Bagan Kesimpulan"></li></ul>',
            ])
            ->assertOk();

        $detail = $this->actingAs($this->notulis, 'sanctum')
            ->getJson("/api/v1/agendas/{$this->agenda->id}");

        $detail->assertOk()
            ->assertJsonPath('data.has_notulensi', true);

        $this->assertStringContainsString('<img', (string) $detail->json('data.notulensi_html'));
        $this->assertStringContainsString('<img', (string) $detail->json('data.kesimpulan_html'));
        $this->assertStringContainsString($imgPath, (string) $detail->json('data.kesimpulan_html'));
    }
}
