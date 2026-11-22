<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Pins the "appointed during a live meeting" authorisation rules.
 *
 * An admin unit who is neither the organiser nor a colleague from the hosting unit
 * gets operational control (updating the meeting and changing its status) over a live
 * meeting only when named as the meeting leader (`pimpinan_id`). Being appointed as
 * minute taker (`notulis_id`) grants live-session minutes management (`manageMinutes`)
 * and read access (`view`), never status closing or agenda editing.
 *
 * The leader column is read from Agenda::$fillable, the same single source of truth
 * UpdateRolesRequest and AgendaPolicy use, so the column name cannot drift.
 */
class AppointedAdminAuthorisationTest extends TestCase
{
    use DatabaseTransactions;

    private User $superadmin;

    private User $hostUnitAdmin;

    private User $otherUnitAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superadmin = User::where('role', 'administrator')->firstOrFail();
        $this->hostUnitAdmin = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-AKM'))->firstOrFail();
        $this->hostUnitAdmin->update(['role' => 'admin']);
        $this->otherUnitAdmin = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-KLB'))->firstOrFail();
        $this->otherUnitAdmin->update(['role' => 'admin']);
    }

    public function test_the_meeting_organiser_always_regains_full_control(): void
    {
        $agenda = $this->makeLiveMeeting();

        $this->assertTrue(
            $this->superadmin->can('update', $agenda),
            'The superadmin who created the meeting must always be able to update it.'
        );
    }

    public function test_an_appointed_admin_unit_may_manage_a_live_meeting(): void
    {
        $agenda = $this->makeLiveMeeting();

        // Appoint the hosting admin as meeting leader, then exercise all three
        // permissions they should now hold.
        $this->actingAs($this->superadmin)
            ->patch("/admin/agendas/{$agenda->id}/roles", [
                self::leaderColumn() => $this->hostUnitAdmin->id,
                'notulis_id' => null,
            ])
            ->assertSessionHas('success');

        $agenda->refresh();

        $this->assertSame(
            (int) $this->hostUnitAdmin->id,
            (int) $agenda->getAttribute(self::leaderColumn()),
            'The role endpoint must actually persist the appointment.'
        );

        $this->assertTrue(
            $this->hostUnitAdmin->can('update', $agenda),
            'An appointed leader must be able to update the meeting.'
        );
        $this->assertTrue(
            $this->hostUnitAdmin->can('manageStatus', $agenda),
            'An appointed leader must be able to change the meeting status.'
        );
        $this->assertTrue(
            $this->hostUnitAdmin->can('manageMinutes', $agenda),
            'An appointed leader must be able to maintain the minutes.'
        );
    }

    public function test_an_admin_unit_who_is_not_appointed_has_no_control(): void
    {
        $agenda = $this->makeLiveMeeting();

        $this->assertFalse(
            $this->otherUnitAdmin->can('update', $agenda),
            'An unappointed admin unit must not be able to update the meeting.'
        );
        $this->assertFalse(
            $this->otherUnitAdmin->can('manageStatus', $agenda),
            'An unappointed admin unit must not be able to change the meeting status.'
        );
    }

    public function test_appointment_only_holds_while_the_meeting_is_live(): void
    {
        $agenda = $this->makeLiveMeeting(leaderId: $this->hostUnitAdmin->id);
        $agenda->update(['status' => 'completed']);
        $agenda->refresh();

        $this->assertFalse(
            $this->hostUnitAdmin->can('manageStatus', $agenda),
            'Once the meeting is over, the temporary appointment must no longer grant status control.'
        );
    }

    public function test_appointed_admin_unit_notulis_cannot_close_or_edit_live_meeting_on_selected_users_or_selected_units(): void
    {
        $unitA = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $unitB = Unit::where('kode_unit', 'POKJA-KLB')->firstOrFail();
        $pimpinanAdmin = $this->hostUnitAdmin;
        $notulisAdmin = $this->otherUnitAdmin;

        foreach (['selected_users', 'selected_units'] as $targetType) {
            $agenda = Agenda::create([
                'created_by' => $this->superadmin->id,
                'pimpinan_id' => $pimpinanAdmin->id,
                'notulis_id' => $notulisAdmin->id,
                'judul_rapat' => "Rapat Uji Notulis {$targetType} " . uniqid(),
                'slug' => "uji-notulis-{$targetType}-" . uniqid(),
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'online',
                'link_meeting' => 'https://zoom.us/j/987654',
                'waktu_mulai' => now()->subMinutes(10),
                'waktu_selesai' => now()->addHours(2),
                'is_all_units' => false,
                'target_type' => $targetType,
                'status' => 'ongoing',
            ]);

            if ($targetType === 'selected_users') {
                $agenda->invitedUsers()->sync([$pimpinanAdmin->id, $notulisAdmin->id]);
            } else {
                // Target only unitA so $notulisAdmin (unitB) holds strictly the cross-unit notulis role
                $agenda->units()->sync([$unitA->id]);
            }

            // Policy assertions for Admin Unit Notulis during ongoing
            $this->assertTrue($notulisAdmin->can('view', $agenda));
            $this->assertTrue($notulisAdmin->can('manageMinutes', $agenda));
            $this->assertFalse($notulisAdmin->can('manageStatus', $agenda));
            $this->assertFalse($notulisAdmin->can('update', $agenda));
            $this->assertFalse($notulisAdmin->can('manageParticipants', $agenda));
            $this->assertFalse($notulisAdmin->can('manageCircular', $agenda));
            $this->assertFalse($notulisAdmin->can('delete', $agenda));

            // Web detail view hides operational close/edit controls for Notulis
            $showRes = $this->actingAs($notulisAdmin)->get(route('admin.agendas.show', $agenda));
            $showRes->assertOk();
            $showRes->assertDontSee('Tutup Rapat &amp; Selesaikan', false);
            $showRes->assertDontSee('Tugaskan Peran');
            $showRes->assertDontSee('Edit Agenda');
            $showRes->assertSee('Notulensi & Foto', false);

            // Web minutes allowed; Web edit/update/status/roles/delete forbidden
            $this->actingAs($notulisAdmin)->get(route('admin.agendas.notulen', $agenda))->assertOk();
            $this->actingAs($notulisAdmin)->get(route('admin.agendas.edit', $agenda))->assertStatus(403);
            $this->actingAs($notulisAdmin)->put(route('admin.agendas.update', $agenda), [
                'judul_rapat' => 'Percobaan Ubah Notulis',
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'online',
                'link_meeting' => 'https://zoom.us/j/987654',
                'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
                'target_type' => $targetType,
                'unit_ids' => $targetType === 'selected_units' ? [$unitA->id] : [],
                'user_ids' => $targetType === 'selected_users' ? [$notulisAdmin->id] : [],
            ])->assertStatus(403);
            $this->actingAs($notulisAdmin)->patch(route('admin.agendas.update-status', $agenda), [
                'status' => 'completed',
            ])->assertStatus(403);
            $this->actingAs($notulisAdmin)->patch(route('admin.agendas.update-roles', $agenda), [
                'pimpinan_id' => $notulisAdmin->id,
                'notulis_id' => $notulisAdmin->id,
            ])->assertStatus(403);
            $this->actingAs($notulisAdmin)->delete(route('admin.agendas.destroy', $agenda))->assertStatus(403);

            // API permissions & endpoints match policy
            Sanctum::actingAs($notulisAdmin);
            $this->getJson("/api/v1/agendas/{$agenda->id}")
                ->assertOk()
                ->assertJsonPath('data.permissions.can_manage_status', false)
                ->assertJsonPath('data.permissions.can_update', false)
                ->assertJsonPath('data.permissions.can_manage_participants', false)
                ->assertJsonPath('data.permissions.can_manage_minutes', true);

            $this->patchJson("/api/v1/agendas/{$agenda->id}/status", ['status' => 'completed'])
                ->assertStatus(403);
            $this->patchJson("/api/v1/agendas/{$agenda->id}/roles", [
                'pimpinan_id' => $notulisAdmin->id,
                'notulis_id' => $notulisAdmin->id,
            ])->assertStatus(403);

            // Appointed Leader (Pimpinan Rapat) CAN still edit & close the meeting while ongoing
            $this->assertTrue($pimpinanAdmin->can('manageStatus', $agenda));
            $this->assertTrue($pimpinanAdmin->can('update', $agenda));

            Sanctum::actingAs($pimpinanAdmin);
            $this->patchJson("/api/v1/agendas/{$agenda->id}/status", ['status' => 'completed'])
                ->assertOk()
                ->assertJsonPath('data.status.value', 'completed');
        }
    }

    /**
     * A live, universal meeting owned by the superadmin, so the only thing granting
     * an admin unit access is the appointment under test.
     */
    private function makeLiveMeeting(?int $leaderId = null): Agenda
    {
        return Agenda::create([
            'created_by' => $this->superadmin->id,
            self::leaderColumn() => $leaderId,
            'notulis_id' => null,
            'judul_rapat' => 'Rapat Uji Penugasan Peran ' . uniqid(),
            'slug' => 'uji-penugasan-' . uniqid(),
            'jenis_rapat' => 'Rapat Koordinasi',
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Uji Peran',
            'waktu_mulai' => now(),
            'waktu_selesai' => now()->addHours(2),
            'is_all_units' => true,
            'status' => 'ongoing',
        ]);
    }

    /**
     * The meeting-leader column, read from the model instead of typed out.
     *
     * @throws RuntimeException when the schema no longer matches the assumption
     */
    private static function leaderColumn(): string
    {
        static $column = null;

        if ($column !== null) {
            return $column;
        }

        $candidates = array_values(array_filter(
            (new Agenda)->getFillable(),
            static fn (string $field): bool => str_ends_with($field, '_id')
                && ! in_array($field, ['created_by', 'notulis_id'], true),
        ));

        if (count($candidates) !== 1) {
            throw new RuntimeException(
                'Expected exactly one meeting-leader column on Agenda, found: '.implode(', ', $candidates)
            );
        }

        return $column = $candidates[0];
    }
}
