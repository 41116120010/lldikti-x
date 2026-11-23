<?php

namespace App\Services;

use App\Models\Agenda;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AgendaConflictService
{
    /**
     * Toleransi waktu lampau untuk input agenda baru (dalam menit).
     */
    public const PAST_TOLERANCE_MINUTES = 15;

    /**
     * Berapa lama menunggu mutex ruangan sebelum menyerah (detik).
     */
    private const LOCK_TIMEOUT_SECONDS = 5;

    /**
     * Jalankan callback di bawah mutex ruangan, lalu validasi konflik di dalamnya.
     *
     * Validasi konflik normally berjalan di FormRequest, yaitu SEBELUM controller
     * membuka transaksi. Dua admin yang menyimpan jadwal ruang yang sama dalam
     * milidetik yang sama bisa keduanya lolos validasi lalu keduanya insert — ruang
     * ter-booking ganda. Mengulang pengecekan di dalam transaksi sambil memegang
     * advisory lock menutup celah check-then-act tersebut.
     *
     * Lock diambil per nama ruang, jadi ruang yang berbeda tidak saling menunggu.
     *
     * @template T
     * @param  array  $data  Input agenda.
     * @param  int|null  $ignoreAgendaId  Agenda yang dikecualikan saat update.
     * @param  User|null  $user  Pengguna yang melakukan aksi.
     * @param  callable(): T  $callback  Operasi penulisan yang harus terlindungi.
     * @return T
     */
    public static function runUnderRoomLock(array $data, ?int $ignoreAgendaId, ?User $user, callable $callback): mixed
    {
        $room = $data['lokasi_ruang'] ?? null;
        $tipeRapat = $data['tipe_rapat'] ?? null;

        // Only physical rooms need the mutex; online meetings share no resource.
        if (! in_array($tipeRapat, ['offline', 'hybrid'], true) || blank($room)) {
            $result = self::checkConflicts($data, $ignoreAgendaId, $user);
            if ($result['has_conflicts']) {
                throw ValidationException::withMessages($result['errors']);
            }

            return $callback();
        }

        $lockName = self::roomLockName($room);
        $driver = DB::connection()->getDriverName();

        // On PostgreSQL, use transaction-scoped pg_advisory_xact_lock with a bounded
        // SET LOCAL lock_timeout so the lock is auto-released on commit/rollback and
        // remains safe under PgBouncer transaction pooling.
        if ($driver === 'pgsql') {
            return DB::transaction(function () use ($lockName, $data, $ignoreAgendaId, $user, $callback) {
                try {
                    DB::statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT_SECONDS."s'");
                    DB::select('SELECT pg_advisory_xact_lock(CAST(hashtext(CAST(? AS text)) AS bigint))', [$lockName]);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Gagal mengambil pg_advisory_xact_lock ruangan di PostgreSQL', [
                        'lock' => $lockName,
                        'error' => $e->getMessage(),
                    ]);

                    throw new \DomainException('Ruang sedang diakses oleh proses lain. Silakan coba kembali beberapa saat lagi.');
                }

                $result = self::checkConflicts($data, $ignoreAgendaId, $user);
                if ($result['has_conflicts']) {
                    throw ValidationException::withMessages($result['errors']);
                }

                return $callback();
            });
        }

        $usesSessionLock = self::acquireRoomLock($lockName);

        try {
            $result = self::checkConflicts($data, $ignoreAgendaId, $user);
            if ($result['has_conflicts']) {
                throw ValidationException::withMessages($result['errors']);
            }

            return $callback();
        } finally {
            if ($usesSessionLock) {
                self::releaseRoomLock($lockName);
            }
        }
    }

    /**
     * Nama mutex untuk sebuah ruangan. Dihash agar bebas dari panjang & karakter
     * nama ruangan (GET_LOCK membatasi 64 karakter).
     */
    private static function roomLockName(string $room): string
    {
        return 'siperapat:room:' . md5(Agenda::normalizeRoom($room) ?? '');
    }

    /**
     * Ambil advisory lock untuk MySQL/MariaDB. Mengembalikan true bila lock bersifat
     * session-level dan harus dilepas manual, false untuk driver tanpa advisory lock (SQLite).
     *
     * @throws \DomainException Jika lock ruangan gagal diperoleh atau timeout.
     */
    private static function acquireRoomLock(string $lockName): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            return false;
        }

        try {
            $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, self::LOCK_TIMEOUT_SECONDS]);

            if (! $row || (int) $row->acquired !== 1) {
                throw new \DomainException('Ruang sedang diakses oleh proses lain. Silakan coba kembali beberapa saat lagi.');
            }

            return true;
        } catch (\DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Gagal mengambil GET_LOCK ruangan di MySQL/MariaDB', [
                'lock' => $lockName,
                'error' => $e->getMessage(),
            ]);

            throw new \DomainException('Ruang sedang diakses oleh proses lain. Silakan coba kembali beberapa saat lagi.');
        }
    }

    /**
     * Lepas session-level advisory lock (MySQL/MariaDB). Best-effort: bila koneksi sudah
     * hilang, server database akan membersihkannya otomatis saat koneksi ditutup.
     */
    private static function releaseRoomLock(string $lockName): void
    {
        $driver = DB::connection()->getDriverName();

        try {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            }
        } catch (\Throwable) {
            // Lock yang bocor akan dilepas otomatis ketika koneksi database ditutup.
        }
    }

    /**
     * Check all potential conflicts for agenda creation or update.
     *
     * Hard conflicts (past start time for new scheduled agenda, physical room collision)
     * are always enforced. Soft conflicts (unit schedule, ongoing unit meeting, personnel
     * double-booking) are skipped when $allowScheduleOverlap or $data['allow_schedule_overlap']
     * is truthy.
     *
     * @param  array  $data  Validated or raw input data
     * @param  int|null  $ignoreAgendaId  Agenda ID to exclude when updating
     * @param  User|null  $user  The user performing the action
     * @return array{has_conflicts: bool, errors: array<string, array<string>>, hard_conflict_fields: list<string>, can_override_overlap: bool}
     */
    public static function checkConflicts(
        array $data,
        ?int $ignoreAgendaId = null,
        ?User $user = null,
        bool $allowScheduleOverlap = false,
    ): array {
        $errors = [];
        $hardConflictFields = [];

        if (empty($data['waktu_mulai'])) {
            return [
                'has_conflicts' => false,
                'errors' => [],
                'hard_conflict_fields' => [],
                'can_override_overlap' => false,
            ];
        }

        try {
            $mulai = Carbon::parse($data['waktu_mulai']);
        } catch (\Throwable) {
            return [
                'has_conflicts' => false,
                'errors' => [],
                'hard_conflict_fields' => [],
                'can_override_overlap' => false,
            ];
        }

        $selesai = null;
        if (!empty($data['waktu_selesai'])) {
            try {
                $selesai = Carbon::parse($data['waktu_selesai']);
            } catch (\Throwable) {
                $selesai = null;
            }
        }
        $status = $data['status'] ?? 'scheduled';
        $tipeRapat = $data['tipe_rapat'] ?? 'offline';
        $ruangan = isset($data['lokasi_ruang']) ? trim((string) $data['lokasi_ruang']) : null;
        $pimpinanId = !empty($data['pimpinan_id']) ? (int) $data['pimpinan_id'] : null;
        $notulisId = !empty($data['notulis_id']) ? (int) $data['notulis_id'] : null;
        $isAllUnits = isset($data['target_type'])
            ? ($data['target_type'] === 'all_units')
            : (isset($data['is_all_units']) ? (bool) $data['is_all_units'] : true);
        $unitIds = $data['unit_ids'] ?? [];
        $allowOverlap = $allowScheduleOverlap
            || filter_var($data['allow_schedule_overlap'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // HARD CONFLICT 1: Pencegahan Waktu Mulai di Masa Lampau (Agenda Baru 'scheduled')
        if ($ignoreAgendaId === null && $status === 'scheduled') {
            $pastError = self::validatePastDateTime($mulai);
            if ($pastError) {
                $errors['waktu_mulai'][] = $pastError;
                $hardConflictFields['waktu_mulai'] = true;
            }
        }

        // HARD CONFLICT 2: Bentrok Ruangan Fisik (Physical Room Collision — tidak dapat di-override)
        if (in_array($tipeRapat, ['offline', 'hybrid']) && filled($ruangan)) {
            $roomError = self::validateRoomConflict($ignoreAgendaId, $ruangan, $mulai, $selesai);
            if ($roomError) {
                $errors['lokasi_ruang'][] = $roomError;
                $hardConflictFields['lokasi_ruang'] = true;
            }
        }

        // SOFT CONFLICTS: Dapat diizinkan secara sadar via allow_schedule_overlap = true
        if (! $allowOverlap) {
            if ($user) {
                $ongoingError = self::validateOngoingUnitConflict($user, $status, $mulai, $ignoreAgendaId);
                if ($ongoingError) {
                    $errors['status'][] = $ongoingError;
                }
            }

            $unitError = self::validateUnitScheduleConflict($ignoreAgendaId, $user, $isAllUnits, $unitIds, $mulai, $selesai);
            if ($unitError) {
                $errors['waktu_mulai'][] = $unitError;
            }

            $personnelErrors = self::validatePersonnelConflict($ignoreAgendaId, $pimpinanId, $notulisId, $mulai, $selesai);
            foreach ($personnelErrors as $field => $msg) {
                $errors[$field][] = $msg;
            }
        }

        return [
            'has_conflicts' => !empty($errors),
            'errors' => $errors,
            'hard_conflict_fields' => array_keys($hardConflictFields),
            'can_override_overlap' => !empty($errors) && empty($hardConflictFields),
        ];
    }

    /**
     * Mencegah agenda baru berstatus 'scheduled' dibuat dengan waktu mulai di masa lampau.
     */
    public static function validatePastDateTime(Carbon $mulai): ?string
    {
        $threshold = now()->subMinutes(self::PAST_TOLERANCE_MINUTES);
        if ($mulai->lt($threshold)) {
            return "Waktu mulai rapat terjadwal tidak boleh di masa lampau (minimal {$threshold->format('d/m/Y H:i')} WIB).";
        }
        return null;
    }

    /**
     * Memeriksa apakah unit penyelenggara masih memiliki rapat aktif berstatus 'ongoing'.
     */
    public static function validateOngoingUnitConflict(User $user, string $newStatus, Carbon $mulai, ?int $ignoreAgendaId = null): ?string
    {
        // Administrator memiliki fleksibilitas universal
        if ($user->isAdministrator()) {
            return null;
        }

        $unitId = $user->unit_id;
        if (!$unitId) {
            return null;
        }

        $ignoreId = $ignoreAgendaId ? (int) $ignoreAgendaId : null;

        // Cari apakah unit pengguna memiliki rapat yang sedang berlangsung (ongoing)
        $ongoingQuery = Agenda::query()
            ->where('status', 'ongoing')
            ->where(function (Builder $q) use ($user, $unitId) {
                $q->where('created_by', $user->id)
                  ->orWhereHas('units', function (Builder $uq) use ($unitId) {
                      $uq->where('units.id', $unitId);
                  });
            });

        if ($ignoreId) {
            $ongoingQuery->where('id', '!=', $ignoreId);
        }

        $ongoingAgenda = $ongoingQuery->first();
        if (!$ongoingAgenda) {
            return null;
        }

        // Jika agenda baru langsung disetel 'ongoing', ATAU dimulai hari ini saat rapat lama masih berlangsung
        if ($newStatus === 'ongoing' || $mulai->isToday()) {
            $namaUnit = $user->unit?->nama_unit ?? 'Unit Kerja Anda';
            return "Unit kerja {$namaUnit} masih memiliki agenda rapat yang sedang berlangsung: '{$ongoingAgenda->judul_rapat}'. Harap selesaikan rapat tersebut sebelum memulai rapat baru hari ini.";
        }

        return null;
    }

    /**
     * Memeriksa apakah ruangan fisik sudah digunakan oleh agenda lain pada rentang waktu yang beririsan.
     */
    public static function validateRoomConflict(?int $ignoreAgendaId, string $ruangan, Carbon $mulai, ?Carbon $selesai): ?string
    {
        $cleanRoom = Agenda::normalizeRoom($ruangan);

        // A room is only bookable if it has a name; a blank value cannot conflict.
        if ($cleanRoom === null) {
            return null;
        }

        $query = Agenda::query()
            ->whereIn('status', ['scheduled', 'ongoing'])
            ->whereIn('tipe_rapat', ['offline', 'hybrid'])
            // Plain equality against the normalised column, so the
            // (lokasi_ruang_normalized, status) index can be used. The previous
            // LOWER(TRIM(lokasi_ruang)) = ? wrapped the column in a function and
            // forced a full table scan on every agenda save.
            ->where('lokasi_ruang_normalized', $cleanRoom);

        $ignoreId = $ignoreAgendaId ? (int) $ignoreAgendaId : null;
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        self::applyTimeOverlapScope($query, $mulai, $selesai);

        $conflictingAgenda = $query->first();
        if ($conflictingAgenda) {
            $rentang = $conflictingAgenda->rentang_waktu;
            return "Ruang rapat '{$conflictingAgenda->lokasi_ruang}' telah digunakan oleh agenda '{$conflictingAgenda->judul_rapat}' pada jam {$rentang}. Harap pilih ruangan atau jadwal lain.";
        }

        return null;
    }

    /**
     * Memeriksa apakah ada bentrok jadwal rapat pada unit yang sama.
     */
    public static function validateUnitScheduleConflict(
        ?int $ignoreAgendaId,
        ?User $user,
        bool $isAllUnits,
        array $unitIds,
        Carbon $mulai,
        ?Carbon $selesai
    ): ?string {
        $query = Agenda::query()
            ->whereIn('status', ['scheduled', 'ongoing']);

        $ignoreId = $ignoreAgendaId ? (int) $ignoreAgendaId : null;
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        self::applyTimeOverlapScope($query, $mulai, $selesai);

        // Kasus 1: Rapat Pleno (is_all_units = true)
        if ($isAllUnits) {
            // Jika ada rapat pleno lain di jam yang sama
            $existingPleno = (clone $query)->where('is_all_units', true)->first();
            if ($existingPleno) {
                return "Telah terdapat agenda rapat pleno '{$existingPleno->judul_rapat}' ({$existingPleno->rentang_waktu}) di waktu yang sama. Rapat pleno melibatkan seluruh unit kerja.";
            }
        }

        // Kasus 2: Rapat Unit Terbatas (Cek jika unit pembuat yang sama mengadakan 2 rapat sekaligus)
        if ($user && $user->unit_id && !$user->isAdministrator()) {
            $unitId = $user->unit_id;
            $existingUnitMeeting = (clone $query)
                ->where(function (Builder $q) use ($unitId, $user) {
                    $q->where('created_by', $user->id)
                      ->orWhereHas('units', function (Builder $uq) use ($unitId) {
                          $uq->where('units.id', $unitId);
                      });
                })
                ->first();

            if ($existingUnitMeeting) {
                $namaUnit = $user->unit?->nama_unit ?? 'Unit Kerja Anda';
                return "Unit kerja {$namaUnit} telah memiliki agenda rapat '{$existingUnitMeeting->judul_rapat}' pada rentang waktu yang sama ({$existingUnitMeeting->rentang_waktu}).";
            }
        }

        return null;
    }

    /**
     * Memeriksa apakah pimpinan atau notulis yang ditunjuk sudah bertugas pada agenda lain di jam tersebut.
     *
     * @return array<string, string>
     */
    public static function validatePersonnelConflict(
        ?int $ignoreAgendaId,
        ?int $pimpinanId,
        ?int $notulisId,
        Carbon $mulai,
        ?Carbon $selesai
    ): array {
        $conflicts = [];
        $ignoreId = $ignoreAgendaId ? (int) $ignoreAgendaId : null;

        // 1. Cek bentrok pimpinan
        if ($pimpinanId) {
            $queryPimpinan = Agenda::query()
                ->whereIn('status', ['scheduled', 'ongoing'])
                ->where(function (Builder $q) use ($pimpinanId) {
                    $q->where('pimpinan_id', $pimpinanId)
                      ->orWhere(function (Builder $sub) use ($pimpinanId) {
                          $sub->whereNull('pimpinan_id')
                              ->where('created_by', $pimpinanId);
                      });
                });

            if ($ignoreId) {
                $queryPimpinan->where('id', '!=', $ignoreId);
            }

            self::applyTimeOverlapScope($queryPimpinan, $mulai, $selesai);

            $clashingAgenda = $queryPimpinan->first();
            if ($clashingAgenda) {
                $pejabat = User::find($pimpinanId);
                $nama = $pejabat?->name ?? 'Pegawai';
                $conflicts['pimpinan_id'] = "Pegawai '{$nama}' telah ditugaskan sebagai Pemimpin Rapat pada '{$clashingAgenda->judul_rapat}' ({$clashingAgenda->rentang_waktu}).";
            }
        }

        // 2. Cek bentrok notulis
        if ($notulisId) {
            $queryNotulis = Agenda::query()
                ->whereIn('status', ['scheduled', 'ongoing'])
                ->where('notulis_id', $notulisId);

            if ($ignoreId) {
                $queryNotulis->where('id', '!=', $ignoreId);
            }

            self::applyTimeOverlapScope($queryNotulis, $mulai, $selesai);

            $clashingAgenda = $queryNotulis->first();
            if ($clashingAgenda) {
                $pegawai = User::find($notulisId);
                $nama = $pegawai?->name ?? 'Pegawai';
                $conflicts['notulis_id'] = "Pegawai '{$nama}' telah ditugaskan sebagai Notulis pada '{$clashingAgenda->judul_rapat}' ({$clashingAgenda->rentang_waktu}).";
            }
        }
        return $conflicts;
    }

    /**
     * Menerapkan filter interval waktu tumpang tindih (Time Interval Overlap Scope).
     * Logika: StartA < EndB AND EndA > StartB
     */
    public static function applyTimeOverlapScope(Builder $query, Carbon $mulai, ?Carbon $selesai): void
    {
        // Jika agenda baru tidak memiliki waktu selesai, estimasi hingga akhir hari (endOfDay)
        $effectiveEnd = ($selesai && $selesai->gte($mulai)) ? $selesai->copy() : $mulai->copy()->endOfDay();

        $query->where(function (Builder $q) use ($mulai, $effectiveEnd) {
            // Syarat 1: Agenda lain mulai sebelum waktu selesai agenda baru
            $q->where('waktu_mulai', '<', $effectiveEnd)
              ->where(function (Builder $sub) use ($mulai) {
                  // Syarat 2A: Agenda lain memiliki waktu_selesai dan waktu_selesai > waktu_mulai agenda baru
                  $sub->where(function (Builder $s1) use ($mulai) {
                      $s1->whereNotNull('waktu_selesai')
                         ->where('waktu_selesai', '>', $mulai);
                  })
                  // Syarat 2B: Agenda lain "Hingga Selesai" (waktu_selesai IS NULL) pada hari yang sama.
                  // A between-range on the raw column, not whereDate(): wrapping the
                  // column in DATE() would disable the waktu_mulai index here too.
                  ->orWhere(function (Builder $s2) use ($mulai) {
                      $s2->whereNull('waktu_selesai')
                         ->whereBetween('waktu_mulai', [
                             $mulai->copy()->startOfDay(),
                             $mulai->copy()->endOfDay(),
                         ]);
                  });
              });
        });
    }
}
