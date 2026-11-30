<?php

namespace App\Policies;

use App\Models\Agenda;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class AgendaPolicy
{
    /**
     * Determine whether the user can view the admin agenda management index.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAdministrator() || $user->isAdmin();
    }

    /**
     * Determine whether the user can view the specific agenda in admin management.
     */
    public function view(User $user, Agenda $agenda): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        // Designated Notulis, Pimpinan, or Creator can always view the agenda
        if (
            (int) $agenda->created_by === (int) $user->id
            || ($agenda->notulis_id !== null && (int) $agenda->notulis_id === (int) $user->id)
            || ($agenda->pimpinan_id !== null && (int) $agenda->pimpinan_id === (int) $user->id)
        ) {
            return true;
        }

        if ($user->isAdmin()) {
            if ($user->unit_id === null) {
                return false;
            }

            if (($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id || $agenda->is_all_units) {
                return true;
            }

            return $agenda->relationLoaded('units')
                ? $agenda->units->contains('id', (int) $user->unit_id)
                : $agenda->units()->where('units.id', (int) $user->unit_id)->exists();
        }

        // Staff is strictly forbidden from accessing admin agenda management view unless designated
        return false;
    }

    /**
     * Determine whether the user can view public/staff meeting details.
     */
    public function viewStaff(User $user, Agenda $agenda): Response
    {
        // Staff cannot view draft or cancelled agendas (anti-bypass)
        if (in_array($agenda->status, ['draft', 'cancelled'])) {
            return ($user->isAdministrator() || ($user->isAdmin() && (int) $agenda->created_by === (int) $user->id))
                ? Response::allow()
                : Response::deny('Agenda rapat ini berstatus draft atau telah dibatalkan.');
        }

        // Administrator memiliki hak pengawasan penuh atas seluruh agenda rapat
        if ($user->isAdministrator()) {
            return Response::allow();
        }

        // Pembuat agenda, admin unit penyelenggara, serta pimpinan dan notulis yang ditunjuk
        // selalu berhak melihat rincian agenda rapat
        if (
            (int) $agenda->created_by === (int) $user->id
            || ($agenda->pimpinan_id !== null && (int) $agenda->pimpinan_id === (int) $user->id)
            || ($agenda->notulis_id !== null && (int) $agenda->notulis_id === (int) $user->id)
            || ($user->isAdmin() && $user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id)
        ) {
            return Response::allow();
        }

        // Peserta harus terdaftar sebagai sasaran agenda (Pleno / Unit Terpilih / ASN Terpilih)
        if (! $agenda->isUserEligible($user)) {
            return Response::deny('Anda tidak terdaftar sebagai peserta pada agenda rapat ini.');
        }

        // ATURAN KERAHASIAAN RAPAT SELESAI:
        // Jika status rapat telah selesai (completed), peserta biasa hanya diizinkan melihat
        // detail agenda dan notulensi jika terbukti telah mengisi presensi kehadiran.
        if ($agenda->status === 'completed') {
            return $agenda->hasUserAttended($user)
                ? Response::allow()
                : Response::deny('Agenda rapat ini telah selesai dan bersifat rahasia. Akses dokumentasi dan notulensi hanya diberikan kepada peserta yang telah mengisi presensi kehadiran serta pejabat yang ditunjuk.');
        }

        // Untuk sesi mendatang (scheduled) dan sedang berjalan (ongoing), peserta yang eligible
        // diizinkan melihat informasi rapat agar dapat hadir dan melakukan presensi.
        return Response::allow();
    }

    /**
     * Determine whether the user can create agendas.
     */
    public function create(User $user): bool
    {
        return $user->isAdministrator() || $user->isAdmin();
    }

    /**
     * Determine whether the user can update the agenda.
     */
    public function update(User $user, Agenda $agenda): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        // Pemimpin rapat yang ditunjuk (baik admin unit maupun staf) berhak mengelola rapat saat terjadwal / berlangsung
        if ($this->isActiveAppointedLeader($user, $agenda)) {
            return true;
        }

        if ($user->isAdmin()) {
            // Pembuat agenda atau rekan admin dari unit penyelenggara yang sama
            if ((int) $agenda->created_by === (int) $user->id || ($user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user can delete the agenda.
     * Hak tertinggi: Administrator (semua unit).
     * Terbatas: Admin Unit yang berkaitan (pembuat, rekan se-unit penyelenggara, atau unit sasaran non-universal).
     */
    public function delete(User $user, Agenda $agenda): bool
    {
        // 1. Administrator memiliki hak tertinggi untuk menghapus agenda di semua unit
        if ($user->isAdministrator()) {
            return true;
        }

        // 2. Admin Unit hanya dapat menghapus agenda yang berkaitan dengan unit kerjanya
        if ($user->isAdmin()) {
            // Pembuat langsung agenda
            if ((int) $agenda->created_by === (int) $user->id) {
                return true;
            }

            if ($user->unit_id !== null) {
                // Unit penyelenggara sama dengan unit kerja admin
                if (($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id) {
                    return true;
                }

                // Agenda rapat khusus non-universal yang ditujukan untuk unit kerja admin
                if (! $agenda->is_all_units) {
                    $hasUnit = $agenda->relationLoaded('units')
                        ? $agenda->units->contains('id', (int) $user->unit_id)
                        : $agenda->units()->where('units.id', (int) $user->unit_id)->exists();

                    if ($hasUnit) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Determine whether the user can change status of the agenda.
     */
    public function manageStatus(User $user, Agenda $agenda): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        // Pemimpin rapat yang ditunjuk (baik admin unit maupun staf) berhak memulai/mengubah status rapat saat terjadwal / berlangsung
        if ($this->isActiveAppointedLeader($user, $agenda)) {
            return true;
        }

        if ($user->isAdmin()) {
            // Pembuat agenda atau rekan admin dari unit penyelenggara yang sama
            if ((int) $agenda->created_by === (int) $user->id || ($user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user can manage notulensi and documentation.
     */
    public function manageMinutes(User $user, Agenda $agenda): bool
    {
        // Cancelled meetings cannot have their minutes modified
        if ($agenda->status === 'cancelled') {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        // Pembuat agenda atau rekan admin dari unit penyelenggara yang sama selalu berhak mengelola notulensi
        if ((int) $agenda->created_by === (int) $user->id) {
            return true;
        }

        if ($user->isAdmin() && $user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id) {
            return true;
        }

        // Petugas yang ditunjuk (pimpinan atau notulis, baik admin unit maupun staf)
        // hanya berhak mengelola notulensi dan dokumentasi khusus saat rapat berlangsung (ongoing)
        if ($this->isAppointedDuringSession($user, $agenda)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can manage official circular letter / meeting invitation.
     */
    public function manageCircular(User $user, Agenda $agenda): bool
    {
        // Cancelled meetings cannot have their circular letter modified
        if ($agenda->status === 'cancelled') {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        // Pembuat agenda atau rekan admin dari unit penyelenggara yang sama selalu berhak mengelola surat
        if ((int) $agenda->created_by === (int) $user->id) {
            return true;
        }

        if ($user->isAdmin() && $user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can add ad-hoc ASN participants to the agenda.
     */
    public function manageParticipants(User $user, Agenda $agenda): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if (! in_array($agenda->status, ['scheduled', 'ongoing'], true)) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        if ($agenda->pimpinan_id !== null && (int) $agenda->pimpinan_id === (int) $user->id) {
            return true;
        }

        if ($user->isAdmin()) {
            if ((int) $agenda->created_by === (int) $user->id) {
                return true;
            }

            if ($user->unit_id !== null && ($creatorUnitId = $agenda->creatorUnitId()) !== null && (int) $creatorUnitId === (int) $user->unit_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user was appointed as leader or notulis for this agenda.
     */
    private function isAppointed(User $user, Agenda $agenda): bool
    {
        foreach (self::roleColumns() as $column) {
            $appointee = $agenda->getAttribute($column);

            if ($appointee !== null && (int) $appointee === (int) $user->getKey()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user was appointed as the meeting leader while the meeting is scheduled or ongoing.
     *
     * Operational mutation rights (editing details, assigning roles, and starting/closing
     * the meeting via status updates) apply to the appointed leader (`pimpinan_id`), regardless
     * of whether their system role is Admin Unit or Staff, while the agenda is `scheduled` or
     * `ongoing` — never the minute taker (`notulis_id`), whose live-session scope is limited to
     * minutes. Once `completed` or `cancelled`, mutation control ends automatically.
     */
    private function isActiveAppointedLeader(User $user, Agenda $agenda): bool
    {
        if (! in_array($agenda->status, ['scheduled', 'ongoing'], true)) {
            return false;
        }

        foreach (self::leaderColumns() as $column) {
            $appointee = $agenda->getAttribute($column);

            if ($appointee !== null && (int) $appointee === (int) $user->getKey()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user was appointed as leader or minute taker during a live meeting.
     *
     * Both the meeting leader (`pimpinan_id`) and minute taker (`notulis_id`), regardless
     * of whether their system role is Admin Unit or Staff, may record minutes and upload
     * meeting documentation while the session is `ongoing`.
     */
    private function isAppointedDuringSession(User $user, Agenda $agenda): bool
    {
        if ($agenda->status !== 'ongoing') {
            return false;
        }

        foreach (self::roleColumns() as $column) {
            $appointee = $agenda->getAttribute($column);

            if ($appointee !== null && (int) $appointee === (int) $user->getKey()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The agenda's meeting-leader column(s), derived from Agenda::$fillable.
     *
     * @return list<string>
     */
    private static function leaderColumns(): array
    {
        static $columns = null;

        return $columns ??= array_values(array_filter(
            self::roleColumns(),
            static fn (string $field): bool => ! in_array($field, ['created_by', 'notulis_id'], true),
        ));
    }

    /**
     * The agenda's assignable role columns, taken from the model.
     *
     * The meeting-leader column name is visually identical to several near-miss
     * variants, and a policy that compares against the wrong one silently returns
     * false — denying access with no error anywhere. That is not hypothetical: this
     * rule previously existed as three hand-written copies, one of them missing the
     * `_id` suffix and another carrying a look-alike character.
     *
     * Reading the names from Agenda::$fillable means the policy cannot disagree
     * with the schema, and the comparison uses getAttribute() rather than a literal
     * property access for the same reason.
     *
     * @return list<string>
     */
    private static function roleColumns(): array
    {
        static $columns = null;

        return $columns ??= array_values(array_filter(
            (new Agenda)->getFillable(),
            static fn (string $field): bool => str_ends_with($field, '_id'),
        ));
    }
}
