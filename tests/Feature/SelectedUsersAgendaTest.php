<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SelectedUsersAgendaTest extends TestCase
{
    public function test_admin_can_create_agenda_targeted_to_selected_users(): void
    {
        $admin = User::where('role', 'administrator')->where('is_active', true)->first();
        $staffMembers = User::where('role', 'staff')->where('is_active', true)->take(2)->get();

        if ($staffMembers->count() < 2) {
            $this->markTestSkipped('Dibutuhkan minimal 2 akun staf untuk pengujian.');
        }

        $staff1 = $staffMembers[0];
        $staff2 = $staffMembers[1];
        $uniqueTitle = 'Rapat Koordinasi Khusus ASN ' . uniqid();

        $response = $this->actingAs($admin)->post('/admin/agendas', [
            'judul_rapat' => $uniqueTitle,
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/xyz-abcd-efg',
            'waktu_mulai' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'waktu_selesai' => now()->addDays(3)->addHours(2)->format('Y-m-d H:i:s'),
            'target_type' => 'selected_users',
            'user_ids' => [$staff1->id, $staff2->id],
            'status' => 'scheduled',
        ]);

        $agenda = Agenda::where('judul_rapat', $uniqueTitle)->first();
        $this->assertNotNull($agenda);
        $this->assertEquals('selected_users', $agenda->target_type);
        $this->assertFalse((bool) $agenda->is_all_units);

        $response->assertRedirect("/admin/agendas/{$agenda->id}");

        $this->assertDatabaseHas('agenda_users', [
            'agenda_id' => $agenda->id,
            'user_id' => $staff1->id,
        ]);
        $this->assertDatabaseHas('agenda_users', [
            'agenda_id' => $agenda->id,
            'user_id' => $staff2->id,
        ]);

        $this->assertTrue($agenda->isUserEligible($staff1));
        $this->assertTrue($agenda->isUserEligible($staff2));
    }

    public function test_creation_fails_when_selected_users_has_empty_user_ids(): void
    {
        $admin = User::where('role', 'administrator')->first();

        $response = $this->actingAs($admin)->post('/admin/agendas', [
            'judul_rapat' => 'Rapat Tanpa Peserta ' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/xyz-abcd-efg',
            'waktu_mulai' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'target_type' => 'selected_users',
            // intentionally omitted user_ids
        ]);

        $response->assertSessionHasErrors('user_ids');
    }

    public function test_visibility_scoping_for_selected_users_agenda(): void
    {
        $admin = User::where('role', 'administrator')->where('is_active', true)->first();
        $staffMembers = User::where('role', 'staff')->where('is_active', true)->take(3)->get();

        if ($staffMembers->count() < 3) {
            $this->markTestSkipped('Dibutuhkan minimal 3 akun staf untuk pengujian visibilitas.');
        }

        $invitedStaff = $staffMembers[0];
        $uninvitedStaff = $staffMembers[1];

        $uniqueTitle = 'Rapat Terbatas ASN ' . uniqid();

        $agenda = Agenda::create([
            'created_by' => $admin->id,
            'judul_rapat' => $uniqueTitle,
            'slug' => 'rapat-terbatas-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/test-meet',
            'waktu_mulai' => now()->addDay(),
            'waktu_selesai' => now()->addDay()->addHour(),
            'target_type' => 'selected_users',
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);

        $agenda->invitedUsers()->sync([$invitedStaff->id]);

        // Verifikasi visibleTo scope
        $visibleToInvited = Agenda::visibleTo($invitedStaff)->where('id', $agenda->id)->exists();
        $visibleToUninvited = Agenda::visibleTo($uninvitedStaff)->where('id', $agenda->id)->exists();

        $this->assertTrue($visibleToInvited, 'Agenda harus terlihat oleh ASN yang diundang.');
        $this->assertFalse($visibleToUninvited, 'Agenda tidak boleh terlihat oleh ASN yang tidak diundang.');
    }

    public function test_cross_unit_admin_invited_to_selected_users_agenda_can_check_in_and_view_detail_on_web_and_api(): void
    {
        Storage::fake('local');

        $units = Unit::take(2)->get();
        $this->assertCount(2, $units);
        [$unitA, $unitB] = [$units[0], $units[1]];

        $creatorAdminA = User::factory()->create([
            'role' => 'admin',
            'unit_id' => $unitA->id,
            'is_active' => true,
            'username' => 'creator_sel_admin_' . uniqid(),
            'nip' => '19870501' . str_pad((string) mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT),
        ]);
        $invitedAdminB = User::factory()->create([
            'role' => 'admin',
            'unit_id' => $unitB->id,
            'is_active' => true,
            'username' => 'invited_sel_admin_' . uniqid(),
            'nip' => '19880501' . str_pad((string) mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT),
        ]);

        $agenda = Agenda::create([
            'created_by' => $creatorAdminA->id,
            'judul_rapat' => 'Rapat ASN Tertentu Admin Unit B ' . uniqid(),
            'slug' => 'rapat-asn-adminb-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Rapat Terbatas',
            'waktu_mulai' => now()->subMinutes(15),
            'waktu_selesai' => now()->addHours(2),
            'target_type' => 'selected_users',
            'is_all_units' => false,
            'status' => 'ongoing',
        ]);
        $agenda->invitedUsers()->sync([$invitedAdminB->id]);

        // 1. Invited Admin Unit B successfully checks in via REST API
        $checkInRes = $this->actingAs($invitedAdminB, 'sanctum')
            ->post("/api/v1/agendas/{$agenda->id}/attendances", [
                'selfie_file' => UploadedFile::fake()->image('selfie.jpg', 300, 300),
                'signature_file' => UploadedFile::fake()->image('signature.png', 200, 100),
            ], ['Accept' => 'application/json']);

        $checkInRes->assertStatus(201)->assertJsonPath('success', true);

        $attendance = Attendance::where('agenda_id', $agenda->id)
            ->where('user_id', $invitedAdminB->id)
            ->firstOrFail();

        // 2. Web receipt points to participant detail route (agendas.show), NOT admin.agendas.show
        $receiptRes = $this->actingAs($invitedAdminB)
            ->get(route('attendances.success', [$agenda, $attendance]));
        $receiptRes->assertOk();
        $receiptRes->assertSee(route('agendas.show', $agenda), false);
        $receiptRes->assertDontSee(route('admin.agendas.show', $agenda), false);

        // 3. Web portal & agendas index also point to agendas.show and show badge Peserta Undangan
        $this->actingAs($invitedAdminB)
            ->get(route('attendances.portal'))
            ->assertOk()
            ->assertSee(route('agendas.show', $agenda), false);

        $this->actingAs($invitedAdminB)
            ->get(route('admin.agendas.index'))
            ->assertOk()
            ->assertSee('Peserta Undangan', false)
            ->assertSee(route('agendas.show', $agenda), false);

        // 4. Direct visit to both agendas.show and admin.agendas.show succeeds (200) via participant view
        $this->actingAs($invitedAdminB)
            ->get(route('agendas.show', $agenda))
            ->assertOk()
            ->assertSee($agenda->judul_rapat);

        $this->actingAs($invitedAdminB)
            ->get(route('admin.agendas.show', $agenda))
            ->assertOk()
            ->assertSee($agenda->judul_rapat);

        // 5. API v1 detail succeeds with can_view_admin=false, while admin attendances & report recap remain 403
        $apiDetail = $this->actingAs($invitedAdminB, 'sanctum')
            ->getJson("/api/v1/agendas/{$agenda->id}");
        $apiDetail->assertOk()
            ->assertJsonPath('data.permissions.can_view_admin', false)
            ->assertJsonPath('data.permissions.can_export', false);

        $this->actingAs($invitedAdminB, 'sanctum')
            ->getJson("/api/v1/agendas/{$agenda->id}/attendances")
            ->assertStatus(403);

        $this->actingAs($invitedAdminB)
            ->get(route('admin.reports.show', $agenda))
            ->assertStatus(403);
    }
}
