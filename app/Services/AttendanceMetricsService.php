<?php

namespace App\Services;

use App\Models\Agenda;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AttendanceMetricsService
{
    private const CACHE_TTL_SECONDS = 90;

    private const CACHE_VERSION_KEY = 'metrics:attendance:v';

    /**
     * Atomically invalidate all cached attendance metrics across every role/unit scope
     * without invoking Cache::flush() (safe for Redis, database, file, and array stores).
     */
    public static function forgetCache(): void
    {
        try {
            if (! Cache::add(self::CACHE_VERSION_KEY, 2)) {
                Cache::increment(self::CACHE_VERSION_KEY);
            }
        } catch (\Throwable) {
            Cache::forever(self::CACHE_VERSION_KEY, ((int) Cache::get(self::CACHE_VERSION_KEY, 1)) + 1);
        }
    }

    /**
     * Compute consistent attendance compliance metrics across Dashboard, Reports, and User telemetry.
     *
     * @return array{attendance_rate: float, attendance_rate_label: string, attendance_rate_subtext: string}
     */
    public static function forDashboardOrReport(User $user): array
    {
        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);

        if ($user->isAdministrator()) {
            return Cache::remember(
                "metrics:attendance:v{$version}:admin",
                self::CACHE_TTL_SECONDS,
                static fn (): array => self::forAdministrator()
            );
        }

        if ($user->isAdmin()) {
            $unitKey = $user->unit_id !== null ? (string) ((int) $user->unit_id) : 'none';

            return Cache::remember(
                "metrics:attendance:v{$version}:unit:{$unitKey}",
                self::CACHE_TTL_SECONDS,
                static fn (): array => self::forUnitAdmin($user)
            );
        }

        return Cache::remember(
            "metrics:attendance:v{$version}:staff:{$user->id}",
            self::CACHE_TTL_SECONDS,
            static fn (): array => self::forStaff($user)
        );
    }

    /**
     * @return array{attendance_rate: float, attendance_rate_label: string, attendance_rate_subtext: string}
     */
    private static function forAdministrator(): array
    {
        $totalActiveUsers = User::where('is_active', true)->count();
        $completedCount = Agenda::where('status', 'completed')->count();

        if ($completedCount === 0 || $totalActiveUsers === 0) {
            return [
                'attendance_rate' => 100.0,
                'attendance_rate_label' => '100%',
                'attendance_rate_subtext' => 'Belum ada rapat dinas selesai',
            ];
        }

        // 1. Pleno / all_units completed agendas
        $allUnitsCount = Agenda::where('status', 'completed')
            ->where(function ($q) {
                $q->where('target_type', 'all_units')
                    ->orWhere('is_all_units', true);
            })
            ->count();

        // 2. Selected-users completed agendas: count distinct active (agenda_id, user_id) pairs in SQL
        $selectedUserPivot = DB::table('agenda_users')
            ->join('agendas', 'agendas.id', '=', 'agenda_users.agenda_id')
            ->where('agendas.status', 'completed')
            ->where('agendas.target_type', 'selected_users')
            ->where('agendas.is_all_units', false)
            ->select('agenda_users.agenda_id', 'agenda_users.user_id');

        $selectedUserPimpinan = DB::table('agendas')
            ->where('status', 'completed')
            ->where('target_type', 'selected_users')
            ->where('is_all_units', false)
            ->whereRaw('COALESCE(pimpinan_id, created_by) IS NOT NULL')
            ->selectRaw('id AS agenda_id, COALESCE(pimpinan_id, created_by) AS user_id');

        $selectedUserNotulis = DB::table('agendas')
            ->where('status', 'completed')
            ->where('target_type', 'selected_users')
            ->where('is_all_units', false)
            ->whereRaw('COALESCE(notulis_id, created_by) IS NOT NULL')
            ->selectRaw('id AS agenda_id, COALESCE(notulis_id, created_by) AS user_id');

        $selectedUserExpected = (int) DB::query()
            ->fromSub(
                DB::query()
                    ->fromSub(
                        $selectedUserPivot->unionAll($selectedUserPimpinan)->unionAll($selectedUserNotulis),
                        'su_invited'
                    )
                    ->join('users', 'users.id', '=', 'su_invited.user_id')
                    ->where('users.is_active', true)
                    ->select('su_invited.agenda_id', 'users.id')
                    ->distinct(),
                'su_dedup'
            )
            ->count();

        // 3. Selected-units completed agendas: count distinct active (agenda_id, user_id) pairs in SQL
        $selectedUnitFilter = static function ($query): void {
            $query->where('agendas.status', 'completed')
                ->where('agendas.is_all_units', false)
                ->where(function ($tq) {
                    $tq->whereNull('agendas.target_type')
                        ->orWhere('agendas.target_type', 'selected_units');
                });
        };

        $unitUsersSub = DB::table('agenda_units')
            ->join('agendas', 'agendas.id', '=', 'agenda_units.agenda_id')
            ->join('users', 'users.unit_id', '=', 'agenda_units.unit_id')
            ->where($selectedUnitFilter)
            ->where('users.is_active', true)
            ->selectRaw('agenda_units.agenda_id, users.id AS user_id');

        $unitExtraSub = DB::table('agenda_users')
            ->join('agendas', 'agendas.id', '=', 'agenda_users.agenda_id')
            ->where($selectedUnitFilter)
            ->select('agenda_users.agenda_id', 'agenda_users.user_id');

        $unitPimpinanSub = DB::table('agendas')
            ->where($selectedUnitFilter)
            ->whereRaw('COALESCE(agendas.pimpinan_id, agendas.created_by) IS NOT NULL')
            ->selectRaw('agendas.id AS agenda_id, COALESCE(agendas.pimpinan_id, agendas.created_by) AS user_id');

        $unitNotulisSub = DB::table('agendas')
            ->where($selectedUnitFilter)
            ->whereRaw('COALESCE(agendas.notulis_id, agendas.created_by) IS NOT NULL')
            ->selectRaw('agendas.id AS agenda_id, COALESCE(agendas.notulis_id, agendas.created_by) AS user_id');

        $selectedUnitExpected = (int) DB::query()
            ->fromSub(
                DB::query()
                    ->fromSub(
                        $unitUsersSub
                            ->unionAll($unitExtraSub)
                            ->unionAll($unitPimpinanSub)
                            ->unionAll($unitNotulisSub),
                        'unit_invited'
                    )
                    ->join('users', 'users.id', '=', 'unit_invited.user_id')
                    ->where('users.is_active', true)
                    ->select('unit_invited.agenda_id', 'users.id')
                    ->distinct(),
                'unit_dedup'
            )
            ->count();

        $expected = ($allUnitsCount * $totalActiveUsers) + $selectedUserExpected + $selectedUnitExpected;

        $completedAttendances = (int) DB::table('attendances')
            ->join('agendas', 'agendas.id', '=', 'attendances.agenda_id')
            ->join('users', 'users.id', '=', 'attendances.user_id')
            ->where('agendas.status', 'completed')
            ->where('users.is_active', true)
            ->count();

        $rate = $expected <= 0
            ? 100.0
            : round(min(($completedAttendances / $expected) * 100, 100.0), 1);

        return [
            'attendance_rate' => $rate,
            'attendance_rate_label' => "{$rate}%",
            'attendance_rate_subtext' => "Rata-rata Seluruh ASN ({$completedCount} Rapat)",
        ];
    }

    /**
     * @return array{attendance_rate: float, attendance_rate_label: string, attendance_rate_subtext: string}
     */
    private static function forUnitAdmin(User $user): array
    {
        $unitId = $user->unit_id;
        $activeUnitUsersCount = $unitId
            ? User::forUnit($unitId)->where('is_active', true)->count()
            : 0;

        if ($activeUnitUsersCount === 0 || $unitId === null) {
            $hasCompleted = Agenda::where('status', 'completed')->exists();

            return [
                'attendance_rate' => 100.0,
                'attendance_rate_label' => '100%',
                'attendance_rate_subtext' => $hasCompleted
                    ? 'Kehadiran Unit (0 Pegawai)'
                    : 'Belum ada rapat dinas selesai',
            ];
        }

        // Subquery of completed agendas where at least one active member of this unit is eligible
        $unitActiveSub = fn () => DB::table('users')
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->select('id');

        $eligibleAgendasSub = DB::table('agendas')
            ->where('status', 'completed')
            ->where(function ($q) use ($unitId, $unitActiveSub) {
                $q->where('is_all_units', true)
                    ->orWhere('target_type', 'all_units')
                    ->orWhereExists(function ($sq) use ($unitId) {
                        $sq->selectRaw('1')
                            ->from('agenda_units')
                            ->whereColumn('agenda_units.agenda_id', 'agendas.id')
                            ->where('agenda_units.unit_id', $unitId);
                    })
                    ->orWhereIn('pimpinan_id', $unitActiveSub())
                    ->orWhere(function ($fpq) use ($unitActiveSub) {
                        $fpq->whereNull('pimpinan_id')
                            ->whereIn('created_by', $unitActiveSub());
                    })
                    ->orWhereIn('notulis_id', $unitActiveSub())
                    ->orWhere(function ($fnq) use ($unitActiveSub) {
                        $fnq->whereNull('notulis_id')
                            ->whereIn('created_by', $unitActiveSub());
                    })
                    ->orWhereExists(function ($sq) use ($unitId) {
                        $sq->selectRaw('1')
                            ->from('agenda_users')
                            ->join('users', 'users.id', '=', 'agenda_users.user_id')
                            ->whereColumn('agenda_users.agenda_id', 'agendas.id')
                            ->where('users.unit_id', $unitId)
                            ->where('users.is_active', true);
                    });
            })
            ->select('id');

        $hasUnitCompleted = (clone $eligibleAgendasSub)->exists();
        if (! $hasUnitCompleted) {
            return [
                'attendance_rate' => 100.0,
                'attendance_rate_label' => '100%',
                'attendance_rate_subtext' => 'Belum ada rapat dinas selesai',
            ];
        }

        // 1. Completed agendas where the ENTIRE unit is eligible (all_units OR selected_units containing $unitId)
        $fullUnitAgendaCount = DB::table('agendas')
            ->where('status', 'completed')
            ->where(function ($q) use ($unitId) {
                $q->where('is_all_units', true)
                    ->orWhere('target_type', 'all_units')
                    ->orWhere(function ($uq) use ($unitId) {
                        $uq->where(function ($tq) {
                            $tq->whereNull('target_type')
                                ->orWhere('target_type', 'selected_units');
                        })->whereExists(function ($sq) use ($unitId) {
                            $sq->selectRaw('1')
                                ->from('agenda_units')
                                ->whereColumn('agenda_units.agenda_id', 'agendas.id')
                                ->where('agenda_units.unit_id', $unitId);
                        });
                    });
            })
            ->count();

        // 2. Completed agendas where only SPECIFIC active members of this unit are eligible
        $partialAgendaCondition = static function ($query) use ($unitId): void {
            $query->where('agendas.status', 'completed')
                ->where('agendas.is_all_units', false)
                ->where(function ($tq) {
                    $tq->whereNull('agendas.target_type')
                        ->orWhere('agendas.target_type', '!=', 'all_units');
                })
                ->where(function ($nq) use ($unitId) {
                    $nq->where('agendas.target_type', 'selected_users')
                        ->orWhereNotExists(function ($sq) use ($unitId) {
                            $sq->selectRaw('1')
                                ->from('agenda_units')
                                ->whereColumn('agenda_units.agenda_id', 'agendas.id')
                                ->where('agenda_units.unit_id', $unitId);
                        });
                });
        };

        $partialInvited = DB::table('agenda_users')
            ->join('agendas', 'agendas.id', '=', 'agenda_users.agenda_id')
            ->where($partialAgendaCondition)
            ->select('agenda_users.agenda_id', 'agenda_users.user_id');

        $partialPimpinan = DB::table('agendas')
            ->where($partialAgendaCondition)
            ->whereRaw('COALESCE(agendas.pimpinan_id, agendas.created_by) IS NOT NULL')
            ->selectRaw('agendas.id AS agenda_id, COALESCE(agendas.pimpinan_id, agendas.created_by) AS user_id');

        $partialNotulis = DB::table('agendas')
            ->where($partialAgendaCondition)
            ->whereRaw('COALESCE(agendas.notulis_id, agendas.created_by) IS NOT NULL')
            ->selectRaw('agendas.id AS agenda_id, COALESCE(agendas.notulis_id, agendas.created_by) AS user_id');

        $partialExpected = (int) DB::query()
            ->fromSub(
                DB::query()
                    ->fromSub(
                        $partialInvited->unionAll($partialPimpinan)->unionAll($partialNotulis),
                        'unit_partial'
                    )
                    ->join('users', 'users.id', '=', 'unit_partial.user_id')
                    ->where('users.unit_id', $unitId)
                    ->where('users.is_active', true)
                    ->select('unit_partial.agenda_id', 'users.id')
                    ->distinct(),
                'unit_partial_dedup'
            )
            ->count();

        $expected = ($fullUnitAgendaCount * $activeUnitUsersCount) + $partialExpected;

        $unitCompletedAttendances = (int) DB::table('attendances')
            ->join('users', 'users.id', '=', 'attendances.user_id')
            ->where('users.unit_id', $unitId)
            ->where('users.is_active', true)
            ->whereIn('attendances.agenda_id', $eligibleAgendasSub)
            ->count();

        $rate = $expected <= 0
            ? 100.0
            : round(min(($unitCompletedAttendances / $expected) * 100, 100.0), 1);

        return [
            'attendance_rate' => $rate,
            'attendance_rate_label' => "{$rate}%",
            'attendance_rate_subtext' => "Kehadiran Unit ({$activeUnitUsersCount} Pegawai)",
        ];
    }

    /**
     * @return array{attendance_rate: float, attendance_rate_label: string, attendance_rate_subtext: string}
     */
    private static function forStaff(User $user): array
    {
        $eligibleBaseQuery = Agenda::whereUserEligible($user)
            ->where('status', 'completed');

        $eligibleCount = (clone $eligibleBaseQuery)->count();
        if ($eligibleCount === 0) {
            return [
                'attendance_rate' => 100.0,
                'attendance_rate_label' => '100%',
                'attendance_rate_subtext' => 'Belum ada rapat dinas selesai',
            ];
        }

        $attendedCount = Attendance::where('user_id', $user->id)
            ->whereIn('agenda_id', (clone $eligibleBaseQuery)->select('agendas.id'))
            ->count();

        $rate = round(min(($attendedCount / $eligibleCount) * 100, 100.0), 1);

        return [
            'attendance_rate' => $rate,
            'attendance_rate_label' => "{$rate}%",
            'attendance_rate_subtext' => "Dari {$eligibleCount} Rapat Selesai",
        ];
    }
}
