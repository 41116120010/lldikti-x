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

        $this->superadmin = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();
        $this->hostUnitAdmin = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-AKM'))->firstOrFail();
        $this->hostUnitAdmin->update(['role' => 'admin', 'is_active' => true]);
        $this->otherUnitAdmin = User::whereHas('unit', fn($q) => $q->where('kode_unit', 'POKJA-KLB'))->firstOrFail();
        $this->otherUnitAdmin->update(['role' => 'admin', 'is_active' => true]);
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
            $showRes->assertSee('Kelola Notulensi &amp; Foto', false);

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

    public function test_staff_appointed_as_pimpinan_on_all_units_agenda_can_manage_scheduled_and_ongoing_meeting_across_web_and_api(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $unit = Unit::where('is_active', true)->firstOrFail();
        $staffUsers = User::where('role', 'staff')->where('is_active', true)->take(2)->get();
        $staffLeader = $staffUsers[0] ?? User::factory()->create(['role' => 'staff', 'unit_id' => $unit->id, 'is_active' => true]);
        $staffNotulis = $staffUsers[1] ?? User::factory()->create(['role' => 'staff', 'unit_id' => $unit->id, 'is_active' => true]);

        $agenda = Agenda::create([
            'created_by' => $this->superadmin->id,
            'pimpinan_id' => $staffLeader->id,
            'notulis_id' => $staffNotulis->id,
            'judul_rapat' => 'Rapat Pleno Dipimpin Staf ' . uniqid(),
            'slug' => 'pleno-staf-' . uniqid(),
            'jenis_rapat' => 'pleno',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/pleno-staf',
            'waktu_mulai' => now()->addMinutes(5),
            'waktu_selesai' => now()->addHours(2),
            'target_type' => 'all_units',
            'is_all_units' => true,
            'status' => 'scheduled',
        ]);

        // 1. Scheduled stage: Staff Pimpinan sees management workspace (/admin/agendas/{id}), safe Dashboard back link,
        //    and operational buttons (Edit, Mulai Rapat, Tugaskan Peran)
        $showRes = $this->actingAs($staffLeader)->get(route('admin.agendas.show', $agenda));
        $showRes->assertOk();
        $showRes->assertSee('Kembali ke Dashboard');
        $showRes->assertSee('href="'.route('dashboard').'"', false);
        $showRes->assertDontSee('href="'.route('admin.agendas.index').'"', false);
        $showRes->assertSee('Pemimpin Rapat');
        $showRes->assertDontSee('Pemimpin Rapat Bertugas');
        $showRes->assertSee('Edit Agenda');
        $showRes->assertSee('Mulai Rapat');
        $showRes->assertSee('Tugaskan Peran');

        // 2. Staff Pimpinan can open Edit page and save edits on all_units agenda without corrupting target_type
        //    and without bypassing manageCircular via surat_edaran upload
        $editRes = $this->actingAs($staffLeader)->get(route('admin.agendas.edit', $agenda));
        $editRes->assertOk();
        $editRes->assertSee('Terbuka untuk Seluruh Unit Kerja (Pleno / Universal)');
        $editRes->assertSee('Dokumen surat undangan/edaran hanya dapat diubah oleh Administrator atau Admin Unit penyelenggara.');

        $updatedTitle = 'Rapat Pleno Dipimpin Staf Revisi ' . uniqid();
        $this->actingAs($staffLeader)->put(route('admin.agendas.update', $agenda), [
            'judul_rapat' => $updatedTitle,
            'jenis_rapat' => 'pleno',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/pleno-staf-rev',
            'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
            'waktu_selesai' => $agenda->waktu_selesai->format('Y-m-d\TH:i'),
            'target_type' => 'all_units',
            'pimpinan_id' => $staffLeader->id,
            'notulis_id' => $staffNotulis->id,
            'status' => 'scheduled',
            'allow_schedule_overlap' => true,
            'surat_edaran_type' => 'upload',
            'surat_edaran' => \Illuminate\Http\UploadedFile::fake()->create('ilegal.pdf', 50, 'application/pdf'),
        ])->assertRedirect(route('admin.agendas.show', $agenda));

        $agenda->refresh();
        $this->assertSame($updatedTitle, $agenda->judul_rapat);
        $this->assertSame('all_units', $agenda->target_type);
        $this->assertTrue((bool) $agenda->is_all_units);
        $this->assertNull($agenda->surat_edaran_path, 'Pimpinan non-penyelenggara tidak boleh mengunggah surat edaran lewat endpoint update.');

        // 3. Candidate pickers (Web & API) allow Staff Pimpinan with agenda_id
        $this->actingAs($staffLeader)
            ->getJson(route('admin.agendas.candidates', ['agenda_id' => $agenda->id]))
            ->assertOk();
        $this->actingAs($staffLeader, 'sanctum')
            ->getJson("/api/v1/users/candidates?agenda_id={$agenda->id}")
            ->assertOk();

        // 4. Staff Pimpinan can start the meeting (scheduled -> ongoing)
        $this->actingAs($staffLeader)
            ->patch(route('admin.agendas.update-status', $agenda), ['status' => 'ongoing'])
            ->assertSessionHas('success');
        $agenda->refresh();
        $this->assertSame('ongoing', $agenda->status);

        // 5. While ongoing, both Staff Pimpinan and Staff Notulis have back-links pointing consistently to /admin/agendas/{id}
        $notulenLeaderRes = $this->actingAs($staffLeader)->get(route('admin.agendas.notulen', $agenda));
        $notulenLeaderRes->assertOk();
        $notulenLeaderRes->assertSee('href="'.route('admin.agendas.show', $agenda).'"', false);

        $notulisShowRes = $this->actingAs($staffNotulis)->get(route('admin.agendas.show', $agenda));
        $notulisShowRes->assertOk();
        $notulisShowRes->assertSee('Kembali ke Dashboard');
        $notulisShowRes->assertSee('Notulis Rapat');
        $notulisShowRes->assertDontSee('Notulis Rapat Bertugas');
        $notulisShowRes->assertDontSee('Edit Agenda');
        $notulisShowRes->assertDontSee('Tutup Rapat &amp; Selesaikan', false);

        $notulenStaffRes = $this->actingAs($staffNotulis)->get(route('admin.agendas.notulen', $agenda));
        $notulenStaffRes->assertOk();
        $notulenStaffRes->assertSee('href="'.route('admin.agendas.show', $agenda).'"', false);

        $this->actingAs($staffNotulis)->put(route('admin.agendas.update-notulen', $agenda), [
            'notulensi' => '<p>Notulensi resmi dicatat selama sesi berlangsung.</p>',
            'kesimpulan' => '<p>RTL disepakati bersama.</p>',
        ])->assertRedirect(route('admin.agendas.show', $agenda));

        // 6. Staff Pimpinan still CANNOT delete or manage circular
        $this->actingAs($staffLeader)->delete(route('admin.agendas.destroy', $agenda))->assertStatus(403);
        $this->actingAs($staffLeader)->get(route('admin.agendas.surat-edaran', $agenda))->assertStatus(403);

        // 7. Unappointed Admin Unit stays read-only on all_units agenda (Web & API)
        $this->assertTrue($this->otherUnitAdmin->can('view', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('update', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('manageStatus', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('manageMinutes', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('manageCircular', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('manageParticipants', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('delete', $agenda));

        Sanctum::actingAs($this->otherUnitAdmin);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_view_admin', true)
            ->assertJsonPath('data.permissions.can_update', false)
            ->assertJsonPath('data.permissions.can_manage_status', false)
            ->assertJsonPath('data.permissions.can_manage_minutes', false)
            ->assertJsonPath('data.permissions.can_manage_circular', false)
            ->assertJsonPath('data.permissions.can_manage_participants', false)
            ->assertJsonPath('data.permissions.can_delete', false);

        // 8. Staff Pimpinan closes meeting via API; afterwards all mutation permissions lock back to read-only
        Sanctum::actingAs($staffLeader);
        $this->patchJson("/api/v1/agendas/{$agenda->id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'completed');

        $agenda->refresh();
        $this->assertTrue($staffLeader->can('view', $agenda));
        $this->assertFalse($staffLeader->can('update', $agenda));
        $this->assertFalse($staffLeader->can('manageStatus', $agenda));
        $this->assertFalse($staffLeader->can('manageMinutes', $agenda));
        $this->assertFalse($staffLeader->can('manageParticipants', $agenda));

        $this->actingAs($staffLeader)->get(route('admin.agendas.edit', $agenda))->assertStatus(403);
        $this->actingAs($staffLeader)->patch(route('admin.agendas.update-roles', $agenda), [
            'pimpinan_id' => $staffLeader->id,
        ])->assertStatus(403);
        $this->actingAs($staffLeader)->get(route('admin.agendas.notulen', $agenda))->assertStatus(403);
    }

    public function test_api_permissions_expose_can_edit_target_scope_only_to_organizers(): void
    {
        $unitHost = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $unitOther = Unit::where('kode_unit', 'POKJA-KLB')->firstOrFail();
        $staffLeader = User::where('role', 'staff')->where('is_active', true)->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $this->hostUnitAdmin->id,
            'pimpinan_id' => $staffLeader->id,
            'judul_rapat' => 'Rapat Uji Can Edit Target Scope ' . uniqid(),
            'slug' => 'uji-scope-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/uji-scope',
            'waktu_mulai' => now()->addMinutes(5),
            'waktu_selesai' => now()->addHours(2),
            'target_type' => 'selected_units',
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $agenda->units()->sync([$unitHost->id, $unitOther->id]);

        Sanctum::actingAs($this->superadmin);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_edit_target_scope', true);

        Sanctum::actingAs($this->hostUnitAdmin);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_edit_target_scope', true);

        Sanctum::actingAs($staffLeader);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_update', true)
            ->assertJsonPath('data.permissions.can_edit_target_scope', false);

        // Cross-unit appointed admin leader also gets can_edit_target_scope = false
        $agenda->update(['pimpinan_id' => $this->otherUnitAdmin->id]);
        Sanctum::actingAs($this->otherUnitAdmin);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_update', true)
            ->assertJsonPath('data.permissions.can_edit_target_scope', false);
    }

    public function test_non_organizer_appointed_leader_partial_api_put_preserves_scope_invited_users_and_roles_across_all_target_modes(): void
    {
        $unitA = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $unitB = Unit::where('kode_unit', 'POKJA-KLB')->firstOrFail();
        $staffUsers = User::where('role', 'staff')->where('is_active', true)->take(3)->get();
        $staffLeader = $staffUsers[0];
        $staffNotulis = $staffUsers[1];
        $invitedStaff = $staffUsers[2];

        $modes = [
            'all_units' => [
                'leader' => $staffLeader,
                'target_type' => 'all_units',
                'is_all_units' => true,
                'units' => [$unitA->id, $unitB->id],
                'users' => [],
            ],
            'selected_units' => [
                'leader' => $this->otherUnitAdmin,
                'target_type' => 'selected_units',
                'is_all_units' => false,
                'units' => [$unitA->id],
                'users' => [],
            ],
            'selected_users' => [
                'leader' => $staffLeader,
                'target_type' => 'selected_users',
                'is_all_units' => false,
                'units' => [],
                'users' => [$invitedStaff->id, $staffNotulis->id],
            ],
        ];

        $dayOffset = 1;
        foreach ($modes as $mode => $cfg) {
            $start = now()->addDays($dayOffset++)->setTime(9, 0);
            $agenda = Agenda::create([
                'created_by' => $this->superadmin->id,
                'pimpinan_id' => $cfg['leader']->id,
                'notulis_id' => $staffNotulis->id,
                'judul_rapat' => "Rapat Partial PUT {$mode} " . uniqid(),
                'slug' => "partial-put-{$mode}-" . uniqid(),
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'online',
                'link_meeting' => "https://meet.google.com/partial-{$mode}",
                'waktu_mulai' => $start,
                'waktu_selesai' => $start->copy()->addHours(2),
                'target_type' => $cfg['target_type'],
                'is_all_units' => $cfg['is_all_units'],
                'status' => 'scheduled',
            ]);
            if ($cfg['units'] !== []) {
                $agenda->units()->sync($cfg['units']);
            }
            if ($cfg['users'] !== []) {
                $agenda->invitedUsers()->sync($cfg['users']);
            }

            $newTitle = "Rapat Partial PUT {$mode} Revisi " . uniqid();

            Sanctum::actingAs($cfg['leader']);
            $this->putJson("/api/v1/agendas/{$agenda->id}", [
                'judul_rapat' => $newTitle,
                'jenis_rapat' => 'koordinasi',
                'tipe_rapat' => 'online',
                'link_meeting' => "https://meet.google.com/partial-{$mode}-rev",
                'waktu_mulai' => $agenda->waktu_mulai->format('Y-m-d\TH:i'),
                'waktu_selesai' => $agenda->waktu_selesai->format('Y-m-d\TH:i'),
            ])
                ->assertOk()
                ->assertJsonPath('data.judul_rapat', $newTitle)
                ->assertJsonPath('data.target_type', $cfg['target_type'])
                ->assertJsonPath('data.is_all_units', $cfg['is_all_units'])
                ->assertJsonPath('data.pimpinan.id', $cfg['leader']->id)
                ->assertJsonPath('data.notulis.id', $staffNotulis->id);

            $agenda->refresh();
            $this->assertSame($cfg['target_type'], $agenda->target_type);
            $this->assertSame($cfg['is_all_units'], (bool) $agenda->is_all_units);
            $this->assertSame((int) $cfg['leader']->id, (int) $agenda->pimpinan_id);
            $this->assertSame((int) $staffNotulis->id, (int) $agenda->notulis_id);

            if ($mode === 'selected_units') {
                $this->assertEqualsCanonicalizing($cfg['units'], $agenda->units()->pluck('units.id')->all());
            } elseif ($mode === 'selected_users') {
                $this->assertEqualsCanonicalizing($cfg['users'], $agenda->invitedUsers()->pluck('users.id')->all());
            }
        }
    }

    public function test_participant_unit_admin_cannot_delete_selected_units_agenda_on_web_or_api(): void
    {
        $unitHost = Unit::where('kode_unit', 'POKJA-AKM')->firstOrFail();
        $unitParticipant = Unit::where('kode_unit', 'POKJA-KLB')->firstOrFail();

        $agenda = Agenda::create([
            'created_by' => $this->hostUnitAdmin->id,
            'judul_rapat' => 'Rapat Unit Partisipan ReadOnly ' . uniqid(),
            'slug' => 'participant-readonly-' . uniqid(),
            'jenis_rapat' => 'koordinasi',
            'tipe_rapat' => 'online',
            'link_meeting' => 'https://meet.google.com/participant-readonly',
            'waktu_mulai' => now()->addHours(2),
            'waktu_selesai' => now()->addHours(4),
            'target_type' => 'selected_units',
            'is_all_units' => false,
            'status' => 'scheduled',
        ]);
        $agenda->units()->sync([$unitHost->id, $unitParticipant->id]);

        $this->assertTrue($this->otherUnitAdmin->can('view', $agenda));
        $this->assertFalse($this->otherUnitAdmin->can('delete', $agenda));

        $this->actingAs($this->otherUnitAdmin)
            ->get(route('admin.agendas.show', $agenda))
            ->assertOk()
            ->assertSee('Mode Pemantauan (Unit Partisipan)')
            ->assertDontSee('Hapus Agenda');

        $this->actingAs($this->otherUnitAdmin)
            ->delete(route('admin.agendas.destroy', $agenda))
            ->assertStatus(403);

        Sanctum::actingAs($this->otherUnitAdmin);
        $this->getJson("/api/v1/agendas/{$agenda->id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_view_admin', true)
            ->assertJsonPath('data.permissions.can_delete', false)
            ->assertJsonPath('data.permissions.can_edit_target_scope', false);

        $this->deleteJson("/api/v1/agendas/{$agenda->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('agendas', ['id' => $agenda->id]);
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
