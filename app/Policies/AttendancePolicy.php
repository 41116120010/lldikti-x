<?php

namespace App\Policies;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\User;

class AttendancePolicy
{
    /**
     * Determine whether the user can view attendances list.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view a specific attendance record.
     */
    public function view(User $user, Attendance $attendance): bool
    {
        if ((int) $user->id === (int) $attendance->user_id) {
            return true;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        $agenda = $attendance->fetchAgenda();

        if ($agenda !== null && $agenda->pimpinan_id !== null && (int) $agenda->pimpinan_id === (int) $user->id) {
            return true;
        }

        if ($user->isAdmin()) {
            if ($agenda === null) {
                return false;
            }

            $creatorUnitId = $agenda->creatorUnitId();

            if (
                (int) $agenda->created_by === (int) $user->id
                || ($user->unit_id !== null && $creatorUnitId !== null && (int) $creatorUnitId === (int) $user->unit_id)
                || $agenda->is_all_units
            ) {
                return true;
            }

            if ($user->unit_id !== null) {
                return $agenda->relationLoaded('units')
                    ? $agenda->units->contains('id', (int) $user->unit_id)
                    : $agenda->units()->where('units.id', (int) $user->unit_id)->exists();
            }
        }

        return false;
    }

    /**
     * Determine whether the user can check in to an agenda.
     */
    public function checkIn(User $user, Agenda $agenda): bool
    {
        if (! $user->is_active) {
            return false;
        }

        // 1. Agenda must be ongoing
        if ($agenda->status !== 'ongoing') {
            return false;
        }

        // 2. Waktu pelaksanaan rapat belum melewati batas akhir efektif (termasuk toleransi 15 menit)
        if (now()->gt($agenda->effective_end_at)) {
            return false;
        }

        // 3. User must be eligible based on unit/role/invitation
        if (! $agenda->isUserEligible($user)) {
            return false;
        }

        // 4. User must not have checked in yet
        if ($agenda->hasUserAttended($user)) {
            return false;
        }

        return true;
    }
}
