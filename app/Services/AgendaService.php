<?php

namespace App\Services;

use App\Models\Agenda;
use App\Models\AgendaDocumentation;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AgendaService
{
    public function __construct(
        protected ReportConfigService $reportConfigService,
        protected SuratEdaranService $suratEdaranService,
    ) {}

    /**
     * Create an agenda under room advisory lock and database transaction.
     */
    public function createAgenda(User $creator, array $validated, bool $isAllUnits, ?UploadedFile $suratEdaran = null): Agenda
    {
        $targetType = $validated['target_type'] ?? ($isAllUnits ? 'all_units' : (!empty($validated['user_ids']) ? 'selected_users' : 'selected_units'));
        $effectiveIsAllUnits = ($targetType === 'all_units');
        $suratEdaranType = $validated['surat_edaran_type'] ?? 'upload';
        $storedUploadPath = null;
        $shouldGenerateDigitalPdf = false;

        if ($suratEdaran && $suratEdaranType === 'upload') {
            $storedUploadPath = $suratEdaran->store('surat_edaran', 'public');
        }

        try {
            /** @var Agenda $agenda */
            $agenda = AgendaConflictService::runUnderRoomLock(
                data: $validated,
                ignoreAgendaId: null,
                user: $creator,
                callback: function () use ($creator, $validated, $targetType, $effectiveIsAllUnits, $suratEdaran, $suratEdaranType, $storedUploadPath, &$shouldGenerateDigitalPdf) {
                    return DB::transaction(function () use ($creator, $validated, $targetType, $effectiveIsAllUnits, $suratEdaran, $suratEdaranType, $storedUploadPath, &$shouldGenerateDigitalPdf) {
                        $waktuMulai = $validated['waktu_mulai'];
                        $waktuSelesai = !empty($validated['waktu_selesai']) ? $validated['waktu_selesai'] : null;

                        $agendaData = [
                            'created_by' => $creator->id,
                            'pimpinan_id' => $validated['pimpinan_id'] ?? null,
                            'notulis_id' => $validated['notulis_id'] ?? null,
                            'judul_rapat' => $validated['judul_rapat'],
                            'slug' => Str::slug($validated['judul_rapat']) . '-' . Str::lower(Str::random(6)),
                            'jenis_rapat' => $validated['jenis_rapat'],
                            'tipe_rapat' => $validated['tipe_rapat'],
                            'lokasi_ruang' => $validated['lokasi_ruang'] ?? null,
                            'link_meeting' => $validated['link_meeting'] ?? null,
                            'waktu_mulai' => $waktuMulai,
                            'waktu_selesai' => $waktuSelesai,
                            'target_type' => $targetType,
                            'is_all_units' => $effectiveIsAllUnits,
                            'surat_edaran_type' => $suratEdaranType,
                            'status' => $validated['status'] ?? 'scheduled',
                        ];

                        if ($storedUploadPath !== null) {
                            $agendaData['surat_edaran_path'] = $storedUploadPath;
                        }

                        $agenda = Agenda::create($agendaData);

                        // Sync participants according to target_type
                        if ($targetType === 'all_units') {
                            $allUnitIds = Unit::active()->pluck('id')->toArray();
                            $agenda->units()->sync($allUnitIds);
                            $agenda->invitedUsers()->sync([]);
                        } elseif ($targetType === 'selected_users') {
                            $userIds = $validated['user_ids'] ?? [];
                            $agenda->invitedUsers()->sync($userIds);
                            $agenda->units()->sync([]);
                        } else {
                            $unitIds = $validated['unit_ids'] ?? ($validated['units'] ?? []);
                            if ($creator->isAdmin() && empty($unitIds)) {
                                $unitIds = [$creator->unit_id];
                            }
                            $agenda->units()->sync($unitIds);
                            $agenda->invitedUsers()->sync([]);
                        }

                        if ($suratEdaranType === 'digital') {
                            $agenda->load([
                                'creator.unit',
                                'pimpinan.unit',
                                'notulis.unit',
                                'units',
                                'invitedUsers.unit',
                            ]);
                            $this->suratEdaranService->saveDigitalSurat(
                                $agenda,
                                $agenda->getDefaultSuratEdaranConfig(),
                                null,
                                generatePdf: false
                            );
                            $shouldGenerateDigitalPdf = true;
                        }

                        return $agenda;
                    });
                }
            );
        } catch (\Throwable $e) {
            if ($storedUploadPath && Storage::disk('public')->exists($storedUploadPath)) {
                Storage::disk('public')->delete($storedUploadPath);
            }
            throw $e;
        }

        // Render and cache the digital PDF outside DB::transaction() and room advisory lock
        if ($shouldGenerateDigitalPdf) {
            $this->suratEdaranService->generateAndStorePdf($agenda);
        }

        if ($agenda->status === 'completed') {
            AttendanceMetricsService::forgetCache();
        }

        ActivityLogger::log(
            type: 'CREATE_AGENDA',
            description: "Agenda rapat baru '{$agenda->judul_rapat}' ({$agenda->jenis_rapat}, {$agenda->tipe_rapat}, {$agenda->target_label}) berhasil dibuat.",
            targetModel: Agenda::class,
            targetId: $agenda->id,
            properties: $agenda->only(['judul_rapat', 'jenis_rapat', 'tipe_rapat', 'waktu_mulai', 'waktu_selesai', 'is_all_units', 'target_type'])
        );

        return $agenda;
    }

    /**
     * Update an agenda under room advisory lock and database transaction.
     */
    public function updateAgenda(Agenda $agenda, User $actor, array $validated, bool $isAllUnits, ?UploadedFile $suratEdaran = null): Agenda
    {
        $newStatus = $validated['status'] ?? $agenda->status;

        if ($newStatus !== $agenda->status) {
            if (! $agenda->canTransitionTo($newStatus)) {
                throw new \DomainException("Perubahan status agenda dari '{$agenda->status}' menjadi '{$newStatus}' tidak diizinkan oleh sistem.");
            }

            if ($agenda->status === 'scheduled' && $newStatus === 'ongoing') {
                if (! $agenda->can_start_now) {
                    if ($agenda->waktu_mulai && now()->lt($agenda->earliest_start_at)) {
                        $earliestStr = $agenda->earliest_start_at->translatedFormat('H:i');
                        throw new \DomainException("Sesi rapat belum dapat dimulai. Tombol mulai baru dapat diakses 15 menit sebelum jadwal rapat ({$earliestStr} WIB).");
                    }

                    if ($agenda->effective_end_at && now()->gt($agenda->effective_end_at)) {
                        $effectiveEndStr = $agenda->effective_end_at->translatedFormat('H:i');
                        throw new \DomainException("Sesi rapat tidak dapat dimulai karena telah melewati batas akhir pelaksanaan ({$effectiveEndStr} WIB).");
                    }
                }
            }

            if ($agenda->status === 'ongoing' && $newStatus === 'scheduled') {
                if ($agenda->attendances()->count() > 0) {
                    throw new \DomainException("Sesi rapat yang telah memiliki catatan presensi kehadiran pegawai tidak dapat dikembalikan ke status Terjadwal demi integritas Berita Acara.");
                }
            }

            if ($agenda->status === 'draft' && $newStatus === 'scheduled') {
                $checkMulai = Carbon::parse($validated['waktu_mulai'] ?? $agenda->waktu_mulai);
                if ($checkMulai->isPast()) {
                    throw new \DomainException("Agenda konsep dengan jadwal pelaksanaan di masa lampau ({$checkMulai->translatedFormat('d F Y, H:i')} WIB) tidak dapat diterbitkan ke status Terjadwal. Silakan perbarui waktu mulai terlebih dahulu.");
                }
            }
        }

        $auditFields = [
            'judul_rapat',
            'jenis_rapat',
            'tipe_rapat',
            'lokasi_ruang',
            'link_meeting',
            'waktu_mulai',
            'waktu_selesai',
            'pimpinan_id',
            'notulis_id',
            'target_type',
            'is_all_units',
            'surat_edaran_type',
            'status',
        ];
        $oldStatus = $agenda->status;
        $oldData = $agenda->only($auditFields);
        $wasDigital = $agenda->is_surat_edaran_digital;
        $canManageCircular = $actor->can('manageCircular', $agenda);
        if (! $canManageCircular) {
            $suratEdaran = null;
            $targetSuratType = $agenda->surat_edaran_type ?? 'upload';
        } else {
            $requestedType = $validated['surat_edaran_type'] ?? null;
            $targetSuratType = ($suratEdaran !== null && $requestedType !== 'digital')
                ? 'upload'
                : ($requestedType ?? ($agenda->surat_edaran_type ?? 'upload'));
        }

        $oldCircularPath = $agenda->surat_edaran_path;
        $oldCustomLogoPath = $agenda->surat_edaran_config['custom_logo_path'] ?? null;
        $oldUnitIds = $agenda->units()->pluck('units.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $oldUserIds = $agenda->invitedUsers()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $oldPdfSnapshot = [
            'judul_rapat' => $agenda->judul_rapat,
            'waktu_mulai' => $agenda->waktu_mulai?->format('Y-m-d H:i:s'),
            'waktu_selesai' => $agenda->waktu_selesai?->format('Y-m-d H:i:s'),
            'lokasi_ruang' => $agenda->lokasi_ruang,
            'link_meeting' => $agenda->link_meeting,
            'tipe_rapat' => $agenda->tipe_rapat,
            'target_type' => $agenda->target_type,
            'is_all_units' => (bool) $agenda->is_all_units,
            'pimpinan_id' => $agenda->pimpinan_id ? (int) $agenda->pimpinan_id : null,
            'notulis_id' => $agenda->notulis_id ? (int) $agenda->notulis_id : null,
            'surat_edaran_type' => $agenda->surat_edaran_type ?? 'upload',
        ];

        $newCircularPath = null;
        $filesToDeleteAfterCommit = [];
        $shouldGenerateDigitalPdf = false;

        if ($suratEdaran !== null && $targetSuratType === 'upload') {
            $newCircularPath = $suratEdaran->store('circulars', 'public');
        }

        $isOrganizer = $agenda->isOrganizer($actor);

        $wasSelectedUsers = $agenda->target_type === 'selected_users';
        $existingIsAllUnits = $agenda->target_type === 'all_units' || (bool) $agenda->is_all_units;
        $targetType = $validated['target_type'] ?? ($isAllUnits ? 'all_units' : (!empty($validated['user_ids']) ? 'selected_users' : 'selected_units'));

        if (! $actor->isAdministrator() && $existingIsAllUnits) {
            $targetType = 'all_units';
        } elseif (! $isOrganizer) {
            if ($wasSelectedUsers) {
                $targetType = 'selected_users';
            } elseif ($agenda->target_type === 'selected_units' || ! $existingIsAllUnits) {
                $targetType = 'selected_units';
            }
        }
        $effectiveIsAllUnits = ($targetType === 'all_units');

        try {
            AgendaConflictService::runUnderRoomLock(
                data: $validated,
                ignoreAgendaId: (int) $agenda->getKey(),
                user: $actor,
                callback: function () use (
                    $validated,
                    $agenda,
                    $auditFields,
                    $oldData,
                    $newCircularPath,
                    $suratEdaran,
                    $targetSuratType,
                    $wasDigital,
                    $wasSelectedUsers,
                    $existingIsAllUnits,
                    $isOrganizer,
                    $oldCircularPath,
                    $oldCustomLogoPath,
                    $oldUnitIds,
                    $oldUserIds,
                    $oldPdfSnapshot,
                    $targetType,
                    $effectiveIsAllUnits,
                    &$filesToDeleteAfterCommit,
                    &$shouldGenerateDigitalPdf
                ) {
                    DB::transaction(function () use (
                        $validated,
                        $agenda,
                        $auditFields,
                        $oldData,
                        $newCircularPath,
                        $suratEdaran,
                        $targetSuratType,
                        $wasDigital,
                        $wasSelectedUsers,
                        $existingIsAllUnits,
                        $isOrganizer,
                        $oldCircularPath,
                        $oldCustomLogoPath,
                        $oldUnitIds,
                        $oldUserIds,
                        $oldPdfSnapshot,
                        $targetType,
                        $effectiveIsAllUnits,
                        &$filesToDeleteAfterCommit,
                        &$shouldGenerateDigitalPdf
                    ) {
                        /** @var Agenda $locked */
                        $locked = Agenda::query()
                            ->whereKey($agenda->getKey())
                            ->lockForUpdate()
                            ->firstOrFail();

                        $targetStatus = $validated['status'] ?? $locked->status;
                        if ($targetStatus !== $locked->status) {
                            if (! $locked->canTransitionTo($targetStatus)) {
                                throw new \DomainException("Perubahan status agenda dari '{$locked->status}' menjadi '{$targetStatus}' tidak diizinkan oleh sistem.");
                            }
                            if ($locked->status === 'ongoing' && $targetStatus === 'scheduled' && $locked->attendances()->exists()) {
                                throw new \DomainException("Sesi rapat yang telah memiliki catatan presensi kehadiran pegawai tidak dapat dikembalikan ke status Terjadwal demi integritas Berita Acara.");
                            }
                        }

                        $waktuMulai = $validated['waktu_mulai'];
                        $waktuSelesai = !empty($validated['waktu_selesai']) ? $validated['waktu_selesai'] : null;

                        $updateData = [
                            'pimpinan_id' => array_key_exists('pimpinan_id', $validated) ? $validated['pimpinan_id'] : $locked->pimpinan_id,
                            'notulis_id' => array_key_exists('notulis_id', $validated) ? $validated['notulis_id'] : $locked->notulis_id,
                            'judul_rapat' => $validated['judul_rapat'],
                            'jenis_rapat' => $validated['jenis_rapat'],
                            'tipe_rapat' => $validated['tipe_rapat'],
                            'lokasi_ruang' => $validated['lokasi_ruang'] ?? null,
                            'link_meeting' => $validated['link_meeting'] ?? null,
                            'waktu_mulai' => $waktuMulai,
                            'waktu_selesai' => $waktuSelesai,
                            'target_type' => $targetType,
                            'is_all_units' => $effectiveIsAllUnits,
                            'surat_edaran_type' => $targetSuratType,
                            'status' => $targetStatus,
                        ];

                        if ($targetSuratType === 'upload') {
                            if ($newCircularPath !== null) {
                                $updateData['surat_edaran_path'] = $newCircularPath;

                                if ($oldCircularPath && $oldCircularPath !== $newCircularPath) {
                                    $filesToDeleteAfterCommit[] = $oldCircularPath;
                                }
                                if ($wasDigital || ! empty($locked->surat_edaran_config) || ! empty($locked->surat_edaran_content)) {
                                    $updateData['surat_edaran_config'] = null;
                                    $updateData['surat_edaran_content'] = null;
                                    if ($oldCustomLogoPath) {
                                        $filesToDeleteAfterCommit[] = $oldCustomLogoPath;
                                    }
                                }
                            } elseif ($wasDigital) {
                                $updateData['surat_edaran_path'] = null;
                                $updateData['surat_edaran_config'] = null;
                                $updateData['surat_edaran_content'] = null;
                                if ($oldCircularPath) {
                                    $filesToDeleteAfterCommit[] = $oldCircularPath;
                                }
                                if ($oldCustomLogoPath) {
                                    $filesToDeleteAfterCommit[] = $oldCustomLogoPath;
                                }
                            }
                        } else {
                            // Switching upload -> digital: remove legacy uploaded circular path (keep digital PDF path slot)
                            $digitalPdfPath = "surat_edaran/surat_digital_{$locked->id}.pdf";
                            if (! $wasDigital && $oldCircularPath && $oldCircularPath !== $digitalPdfPath) {
                                $filesToDeleteAfterCommit[] = $oldCircularPath;
                                $updateData['surat_edaran_path'] = null;
                            }
                        }

                        $locked->update($updateData);

                        // Sync participants according to target_type
                        if ($targetType === 'all_units') {
                            if (! $isOrganizer && $existingIsAllUnits) {
                                $newUnitIds = $oldUnitIds;
                                $newUserIds = $oldUserIds;
                            } else {
                                $allUnitIds = Unit::active()->pluck('id')->toArray();
                                $locked->units()->sync($allUnitIds);
                                $locked->invitedUsers()->sync([]);
                                $newUnitIds = collect($allUnitIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
                                $newUserIds = [];
                            }
                        } elseif ($targetType === 'selected_users') {
                            if (array_key_exists('user_ids', $validated)) {
                                $userIds = $validated['user_ids'] ?? [];
                                $locked->invitedUsers()->sync($userIds);
                                $locked->units()->sync([]);
                                $newUnitIds = [];
                                $newUserIds = collect($userIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
                            } else {
                                $locked->units()->sync([]);
                                $newUnitIds = [];
                                $newUserIds = $oldUserIds;
                            }
                        } else {
                            if (! $isOrganizer) {
                                $newUnitIds = $oldUnitIds;
                            } else {
                                $unitIds = $validated['unit_ids'] ?? ($validated['units'] ?? []);
                                $locked->units()->sync($unitIds);
                                $newUnitIds = collect($unitIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
                            }
                            if ($wasSelectedUsers) {
                                $locked->invitedUsers()->sync([]);
                                $newUserIds = [];
                            } else {
                                $newUserIds = $locked->invitedUsers()
                                    ->pluck('users.id')
                                    ->map(fn ($id) => (int) $id)
                                    ->sort()
                                    ->values()
                                    ->all();
                            }
                        }

                        if ($targetSuratType === 'digital') {
                            $locked->refresh();
                            $newPdfSnapshot = [
                                'judul_rapat' => $locked->judul_rapat,
                                'waktu_mulai' => $locked->waktu_mulai?->format('Y-m-d H:i:s'),
                                'waktu_selesai' => $locked->waktu_selesai?->format('Y-m-d H:i:s'),
                                'lokasi_ruang' => $locked->lokasi_ruang,
                                'link_meeting' => $locked->link_meeting,
                                'tipe_rapat' => $locked->tipe_rapat,
                                'target_type' => $locked->target_type,
                                'is_all_units' => (bool) $locked->is_all_units,
                                'pimpinan_id' => $locked->pimpinan_id ? (int) $locked->pimpinan_id : null,
                                'notulis_id' => $locked->notulis_id ? (int) $locked->notulis_id : null,
                                'surat_edaran_type' => $locked->surat_edaran_type ?? 'upload',
                            ];

                            $relevantChanged = ($oldPdfSnapshot !== $newPdfSnapshot)
                                || ($oldUnitIds !== $newUnitIds)
                                || ($oldUserIds !== $newUserIds);

                            $hasCachedPdf = $locked->surat_edaran_path
                                && Storage::disk('public')->exists($locked->surat_edaran_path);

                            if ($relevantChanged || empty($locked->surat_edaran_config) || ! $hasCachedPdf) {
                                $locked->load([
                                    'creator.unit',
                                    'pimpinan.unit',
                                    'notulis.unit',
                                    'units',
                                    'invitedUsers.unit',
                                ]);

                                if (empty($locked->surat_edaran_config)) {
                                    $this->suratEdaranService->saveDigitalSurat(
                                        $locked,
                                        $locked->getDefaultSuratEdaranConfig(),
                                        null,
                                        generatePdf: false
                                    );
                                }

                                $shouldGenerateDigitalPdf = true;
                            }
                        }

                        $agenda->setRawAttributes($locked->getAttributes(), true);

                        // Store only compact metadata changes in activity_logs (avoid duplicating LONGTEXT HTML)
                        $newData = $locked->only($auditFields);
                        ActivityLogger::log(
                            type: 'UPDATE_AGENDA',
                            description: "Agenda rapat '{$locked->judul_rapat}' diperbarui.",
                            targetModel: Agenda::class,
                            targetId: $locked->id,
                            properties: ['old' => $oldData, 'new' => $newData]
                        );
                    });
                }
            );
        } catch (\Throwable $e) {
            if ($newCircularPath && Storage::disk('public')->exists($newCircularPath)) {
                Storage::disk('public')->delete($newCircularPath);
            }
            throw $e;
        }

        $filesToDeleteAfterCommit = array_values(array_unique(array_filter($filesToDeleteAfterCommit)));
        if ($filesToDeleteAfterCommit !== []) {
            Storage::disk('public')->delete($filesToDeleteAfterCommit);
        }

        $freshAgenda = $agenda->fresh();

        // Render and cache the digital PDF outside DB::transaction() and room advisory lock
        if ($shouldGenerateDigitalPdf && $freshAgenda) {
            $freshAgenda->load([
                'creator.unit',
                'pimpinan.unit',
                'notulis.unit',
                'units',
                'invitedUsers.unit',
            ]);
            $this->suratEdaranService->generateAndStorePdf($freshAgenda);
            $freshAgenda = $freshAgenda->fresh();
        }

        if ($oldStatus === 'completed' || ($freshAgenda && $freshAgenda->status === 'completed')) {
            AttendanceMetricsService::forgetCache();
        }

        return $freshAgenda;
    }

    /**
     * Upload or replace circular letter file independently.
     */
    public function updateSuratEdaran(Agenda $agenda, UploadedFile $suratEdaran): Agenda
    {
        $newCircularPath = $suratEdaran->store('circulars', 'public');
        $supersededCircularPath = $agenda->surat_edaran_path;

        DB::transaction(function () use ($agenda, $newCircularPath) {
            $agenda->update(['surat_edaran_path' => $newCircularPath]);

            ActivityLogger::log(
                type: 'UPDATE_AGENDA_CIRCULAR',
                description: "Berkas surat edaran rapat '{$agenda->judul_rapat}' diperbarui.",
                targetModel: Agenda::class,
                targetId: $agenda->id
            );
        });

        if ($supersededCircularPath && $supersededCircularPath !== $newCircularPath) {
            Storage::disk('public')->delete($supersededCircularPath);
        }

        return $agenda->fresh();
    }

    /**
     * Delete an agenda safely under row lock to prevent concurrent check-in data loss.
     *
     * @throws \DomainException If agenda has attendances.
     */
    public function deleteAgenda(Agenda $agenda, User $actor): void
    {
        $judul = $agenda->judul_rapat;
        $id = $agenda->id;
        $agendaId = (int) $agenda->getKey();
        $wasCompleted = $agenda->status === 'completed';
        $filesToDelete = [];

        DB::transaction(function () use ($agenda, $judul, &$filesToDelete, &$wasCompleted) {
            /** @var Agenda $locked */
            $locked = Agenda::query()
                ->whereKey($agenda->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->attendances()->exists()) {
                throw new \DomainException("Agenda rapat '{$judul}' telah memiliki catatan presensi kehadiran pegawai. Agenda tidak dapat dihapus demi integritas arsip kegiatan. Ubah status agenda menjadi 'Dibatalkan' jika agenda batal terlaksana.");
            }

            $wasCompleted = $locked->status === 'completed';
            $documentations = $locked->documentations()->pluck('file_path')->all();

            $filesToDelete = array_values(array_filter(array_merge(
                [$locked->surat_edaran_path],
                [$locked->report_config['custom_logo_path'] ?? null],
                [$locked->surat_edaran_config['custom_logo_path'] ?? null],
                $documentations,
            )));

            $locked->delete();
        });

        if ($wasCompleted) {
            AttendanceMetricsService::forgetCache();
        }

        if ($filesToDelete !== []) {
            Storage::disk('public')->delete($filesToDelete);
        }

        Storage::disk('public')->deleteDirectory("documentations/{$agendaId}");
        Storage::disk('public')->deleteDirectory("attendances/{$agendaId}");
        Storage::disk('public')->deleteDirectory("agendas/{$agendaId}");

        ActivityLogger::log(
            type: 'DELETE_AGENDA',
            description: "Agenda rapat '{$judul}' (ID: {$id}) berhasil dihapus oleh " . $actor->name . ".",
            targetModel: Agenda::class,
            targetId: $id
        );
    }

    /**
     * Update agenda status with state machine verification and conflict prevention.
     *
     * @throws \DomainException If status transition is prohibited or time preconditions fail.
     */
    public function updateStatus(Agenda $agenda, string $newStatus, ?User $actor = null, bool $allowScheduleOverlap = false): string
    {
        $statusLabels = [
            'draft' => 'Draft',
            'scheduled' => 'Terjadwal',
            'ongoing' => 'Sedang Berlangsung (Presensi Dibuka)',
            'completed' => 'Selesai (Presensi Ditutup)',
            'cancelled' => 'Dibatalkan',
        ];

        $statusText = $statusLabels[$newStatus] ?? $newStatus;

        if ($agenda->status === $newStatus) {
            return $statusText;
        }

        // 1. Validasi Matriks Transisi Resmi (State Machine)
        if (! $agenda->canTransitionTo($newStatus)) {
            throw new \DomainException("Perubahan status agenda dari '{$agenda->status}' menjadi '{$newStatus}' tidak diizinkan oleh sistem.");
        }

        // 2. Transisi scheduled -> ongoing: Penegakan Jendela Waktu Mulai (15 Menit)
        if ($agenda->status === 'scheduled' && $newStatus === 'ongoing') {
            if (! $agenda->can_start_now) {
                if ($agenda->waktu_mulai && now()->lt($agenda->earliest_start_at)) {
                    $earliestStr = $agenda->earliest_start_at->translatedFormat('H:i');
                    throw new \DomainException("Sesi rapat belum dapat dimulai. Tombol mulai baru dapat diakses 15 menit sebelum jadwal rapat ({$earliestStr} WIB).");
                }

                if ($agenda->effective_end_at && now()->gt($agenda->effective_end_at)) {
                    $effectiveEndStr = $agenda->effective_end_at->translatedFormat('H:i');
                    throw new \DomainException("Sesi rapat tidak dapat dimulai karena telah melewati batas akhir pelaksanaan ({$effectiveEndStr} WIB).");
                }
            }
        }

        // 3. Transisi ongoing -> scheduled: Hanya diizinkan jika belum ada presensi
        if ($agenda->status === 'ongoing' && $newStatus === 'scheduled') {
            if ($agenda->attendances()->count() > 0) {
                throw new \DomainException("Sesi rapat yang telah memiliki catatan presensi kehadiran pegawai tidak dapat dikembalikan ke status Terjadwal demi integritas Berita Acara.");
            }
        }

        $expectedFromStatus = $agenda->status;

        // 4. Transisi draft -> scheduled: Penguncian Ruangan, Validasi Konflik, dan Anti-Waktu Lampau
        if ($agenda->status === 'draft' && $newStatus === 'scheduled') {
            if ($agenda->waktu_mulai && $agenda->waktu_mulai->isPast()) {
                throw new \DomainException("Agenda konsep dengan jadwal pelaksanaan di masa lampau ({$agenda->waktu_mulai->translatedFormat('d F Y, H:i')} WIB) tidak dapat diterbitkan ke status Terjadwal. Silakan perbarui waktu mulai terlebih dahulu.");
            }

            $data = [
                'lokasi_ruang' => $agenda->lokasi_ruang,
                'tipe_rapat' => $agenda->tipe_rapat,
                'waktu_mulai' => $agenda->waktu_mulai?->format('Y-m-d H:i:s'),
                'waktu_selesai' => $agenda->waktu_selesai?->format('Y-m-d H:i:s'),
                'pimpinan_id' => $agenda->pimpinan_id,
                'notulis_id' => $agenda->notulis_id,
                'is_all_units' => $agenda->is_all_units,
                'target_type' => $agenda->target_type,
                'unit_ids' => $agenda->units()->pluck('units.id')->all(),
                'status' => 'scheduled',
                'allow_schedule_overlap' => $allowScheduleOverlap,
            ];

            return AgendaConflictService::runUnderRoomLock(
                data: $data,
                ignoreAgendaId: (int) $agenda->getKey(),
                user: $actor,
                callback: function () use ($agenda, $newStatus, $statusText, $expectedFromStatus) {
                    return $this->applyStatusUpdate($agenda, $newStatus, $statusText, $expectedFromStatus);
                }
            );
        }

        return $this->applyStatusUpdate($agenda, $newStatus, $statusText, $expectedFromStatus);
    }

    /**
     * Terapkan update status agenda di bawah row lock (anti race condition) dan catat activity log.
     */
    private function applyStatusUpdate(Agenda $agenda, string $newStatus, string $statusText, ?string $expectedFromStatus = null): string
    {
        $touchedCompleted = false;

        $result = DB::transaction(function () use ($agenda, $newStatus, $statusText, $expectedFromStatus, &$touchedCompleted) {
            /** @var Agenda $locked */
            $locked = Agenda::query()
                ->whereKey($agenda->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === $newStatus) {
                $agenda->setRawAttributes($locked->getAttributes(), true);

                return $statusText;
            }

            if ($expectedFromStatus !== null && $locked->status !== $expectedFromStatus) {
                throw new \DomainException("Status agenda telah berubah menjadi '{$locked->status}' oleh proses lain. Silakan muat ulang halaman.");
            }

            if (! $locked->canTransitionTo($newStatus)) {
                throw new \DomainException("Perubahan status agenda dari '{$locked->status}' menjadi '{$newStatus}' tidak diizinkan oleh sistem.");
            }

            // Re-verify inside lockForUpdate() to close concurrent check-in race before reverting ongoing -> scheduled
            if ($locked->status === 'ongoing' && $newStatus === 'scheduled' && $locked->attendances()->exists()) {
                throw new \DomainException("Sesi rapat yang telah memiliki catatan presensi kehadiran pegawai tidak dapat dikembalikan ke status Terjadwal demi integritas Berita Acara.");
            }

            $touchedCompleted = ($locked->status === 'completed' || $newStatus === 'completed');

            $locked->status = $newStatus;
            $locked->save();
            $agenda->setRawAttributes($locked->getAttributes(), true);

            ActivityLogger::log(
                type: 'UPDATE_AGENDA_STATUS',
                description: "Status agenda rapat '{$locked->judul_rapat}' diubah menjadi {$statusText}.",
                targetModel: Agenda::class,
                targetId: $locked->id,
                properties: ['status' => $newStatus]
            );

            return $statusText;
        });

        if ($touchedCompleted) {
            AttendanceMetricsService::forgetCache();
        }

        return $result;
    }

    /**
     * Add ad-hoc active ASN participants to an agenda (e.g. during live sessions).
     *
     * @param  array<int, int|string>  $userIds
     */
    public function addParticipants(Agenda $agenda, array $userIds, User $actor): Agenda
    {
        if ($agenda->target_type === 'all_units' || $agenda->is_all_units) {
            throw new \DomainException('Agenda rapat Pleno sudah mengundang seluruh pegawai ASN aktif tanpa perlu penambahan peserta khusus.');
        }

        $cleanIds = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $activeUserIds = empty($cleanIds)
            ? []
            : User::where('is_active', true)->whereIn('id', $cleanIds)->pluck('id')->all();

        if (empty($activeUserIds)) {
            throw new \DomainException('Pilih minimal satu pegawai ASN aktif untuk ditambahkan sebagai peserta rapat.');
        }

        $digitalCacheToDelete = null;

        $result = DB::transaction(function () use ($agenda, $activeUserIds, $actor, &$digitalCacheToDelete) {
            /** @var Agenda $locked */
            $locked = Agenda::query()
                ->whereKey($agenda->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $existingIds = $locked->invitedUsers()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $newlyAddedIds = array_values(array_diff($activeUserIds, $existingIds));

            $locked->invitedUsers()->syncWithoutDetaching($activeUserIds);

            $cachedDigitalPath = "surat_edaran/surat_digital_{$locked->id}.pdf";
            if ($newlyAddedIds !== [] && $locked->is_surat_edaran_digital) {
                $locked->touch();
                if ($locked->surat_edaran_path === $cachedDigitalPath || Storage::disk('public')->exists($cachedDigitalPath)) {
                    $digitalCacheToDelete = $cachedDigitalPath;
                }
            }

            $addedCount = count($newlyAddedIds);
            ActivityLogger::log(
                type: 'ADD_AGENDA_PARTICIPANTS',
                description: "Penambahan {$addedCount} peserta ASN susulan pada agenda '{$locked->judul_rapat}'.",
                targetModel: Agenda::class,
                targetId: $locked->id,
                properties: [
                    'added_user_ids' => $newlyAddedIds,
                    'requested_user_ids' => $activeUserIds,
                ],
                user: $actor
            );

            return $locked->fresh(['creator.unit', 'pimpinan.unit', 'notulis.unit', 'units', 'invitedUsers.unit']);
        });

        if ($digitalCacheToDelete !== null && Storage::disk('public')->exists($digitalCacheToDelete)) {
            Storage::disk('public')->delete($digitalCacheToDelete);
        }

        return $result;
    }

    /**
     * Update agenda roles (pimpinan & notulis).
     */
    public function updateRoles(Agenda $agenda, array $roles): void
    {
        DB::transaction(function () use ($agenda, $roles) {
            $before = [
                $agenda->nama_pimpinan,
                $agenda->nama_notulis,
            ];

            $agenda->update($roles);
            $agenda->refresh();

            ActivityLogger::log(
                type: 'UPDATE_AGENDA_ROLES',
                description: "Penugasan pimpinan rapat ('{$agenda->nama_pimpinan}') dan notulis ('{$agenda->nama_notulis}') untuk rapat '{$agenda->judul_rapat}' diperbarui.",
                targetModel: Agenda::class,
                targetId: $agenda->id,
                properties: [
                    'old' => ['pimpinan' => $before[0], 'notulis' => $before[1]],
                    'new' => ['pimpinan' => $agenda->nama_pimpinan, 'notulis' => $agenda->nama_notulis],
                ]
            );
        });
    }

    /**
     * Update notulensi, kesimpulan, and optional documentation photos.
     *
     * @param  array{
     *     notulensi?: ?string,
     *     kesimpulan?: ?string,
     *     photos?: ?array<UploadedFile>,
     *     captions?: ?array<string>
     * } $data
     * @param  \Illuminate\Http\Request|null $request Optional request for ReportConfigService
     */
    public function updateNotulen(Agenda $agenda, array $data, ?Request $request = null): void
    {
        $uploadedPhotoPaths = [];

        try {
            DB::transaction(function () use ($agenda, $data, $request, &$uploadedPhotoPaths) {
                $updatePayload = [];
                if (array_key_exists('notulensi', $data)) {
                    $updatePayload['notulensi'] = $data['notulensi'];
                }
                if (array_key_exists('kesimpulan', $data)) {
                    $updatePayload['kesimpulan'] = $data['kesimpulan'];
                }
                if (!empty($updatePayload)) {
                    $agenda->update($updatePayload);
                }

                if ($request && ($request->boolean('has_document_config') || $request->filled('document_title') || $request->hasFile('custom_logo') || $request->boolean('reset_custom_logo'))) {
                    $this->reportConfigService->syncFromRequest($request, $agenda, persist: true);
                }

                if (!empty($data['existing_captions']) && is_array($data['existing_captions'])) {
                    foreach ($data['existing_captions'] as $docId => $captionText) {
                        $normalizedCaption = is_string($captionText) ? trim($captionText) : null;
                        $agenda->documentations()
                            ->whereKey((int) $docId)
                            ->update([
                                'caption' => $normalizedCaption !== '' ? $normalizedCaption : null,
                            ]);
                    }
                }

                if (!empty($data['photos']) && is_array($data['photos'])) {
                    $captions = $data['captions'] ?? [];
                    $baseSortOrder = (int) $agenda->documentations()->max('sort_order');

                    foreach ($data['photos'] as $index => $photo) {
                        if ($photo instanceof UploadedFile) {
                            $path = $photo->store('documentations/' . $agenda->id, 'public');
                            $uploadedPhotoPaths[] = $path;
                            $captionVal = isset($captions[$index]) && is_string($captions[$index])
                                ? trim($captions[$index])
                                : null;

                            AgendaDocumentation::create([
                                'agenda_id' => $agenda->id,
                                'file_path' => $path,
                                'caption' => $captionVal !== '' ? $captionVal : null,
                                'sort_order' => $baseSortOrder + $index + 1,
                            ]);
                        }
                    }
                }

                ActivityLogger::log(
                    type: 'UPDATE_AGENDA_MINUTES',
                    description: "Notulensi, kesimpulan, dan konfigurasi dokumen rapat '{$agenda->judul_rapat}' diperbarui.",
                    targetModel: Agenda::class,
                    targetId: $agenda->id
                );
            });
        } catch (\Throwable $e) {
            if ($uploadedPhotoPaths !== []) {
                Storage::disk('public')->delete($uploadedPhotoPaths);
            }

            throw $e;
        }
    }

    /**
     * Delete a single documentation image (removes physical file only after DB commit).
     */
    public function deleteDocumentation(Agenda $agenda, AgendaDocumentation $documentation): void
    {
        if ($documentation->agenda_id !== $agenda->id) {
            throw new \InvalidArgumentException('Foto dokumentasi tidak terkait dengan agenda rapat ini.');
        }

        $filePathToDelete = $documentation->file_path;

        DB::transaction(function () use ($agenda, $documentation) {
            $docId = $documentation->id;
            $documentation->delete();

            ActivityLogger::log(
                type: 'DELETE_AGENDA_DOCUMENTATION',
                description: "Foto dokumentasi pada agenda rapat '{$agenda->judul_rapat}' dihapus.",
                targetModel: AgendaDocumentation::class,
                targetId: $docId
            );
        });

        if ($filePathToDelete && Storage::disk('public')->exists($filePathToDelete)) {
            Storage::disk('public')->delete($filePathToDelete);
        }
    }

    /**
     * Store an inline notulensi image on public disk (never persisted as base64 in DB),
     * validating genuine raster headers and optionally downscaling wide images via GD.
     *
     * @return array{path: string, url: string, width: int, height: int, alt: string}
     */
    public function storeNotulenInlineImage(Agenda $agenda, UploadedFile $file, ?string $alt = null): array
    {
        $realPath = $file->getRealPath();
        $raw = is_string($realPath) && is_file($realPath) ? @file_get_contents($realPath) : false;
        if (! is_string($raw) || $raw === '') {
            throw new \DomainException('Berkas gambar tidak dapat dibaca.');
        }

        $info = function_exists('getimagesizefromstring') ? @getimagesizefromstring($raw) : false;
        if (! is_array($info) || ! isset($info[0], $info[1], $info[2])) {
            throw new \DomainException('Berkas bukan gambar raster yang valid.');
        }

        [$origW, $origH, $imageType] = $info;
        $extMap = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
        ];

        if (! isset($extMap[$imageType]) || $origW <= 0 || $origH <= 0 || $origW > 4000 || $origH > 4000) {
            throw new \DomainException('Format atau dimensi gambar tidak didukung (maksimal 4000 × 4000 piksel).');
        }

        $ext = $extMap[$imageType];
        $finalW = (int) $origW;
        $finalH = (int) $origH;
        $payload = $raw;

        if ($origW > 1200 && extension_loaded('gd')) {
            $src = @imagecreatefromstring($raw);
            if ($src) {
                $targetW = 1200;
                $targetH = max(1, (int) round(($origH / $origW) * $targetW));
                $dst = imagecreatetruecolor($targetW, $targetH);

                if ($dst) {
                    if ($imageType === IMAGETYPE_PNG || $imageType === IMAGETYPE_WEBP) {
                        imagealphablending($dst, false);
                        imagesavealpha($dst, true);
                        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                        imagefill($dst, 0, 0, $transparent);
                    }

                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);

                    ob_start();
                    $encodedOk = match ($imageType) {
                        IMAGETYPE_PNG => imagepng($dst, null, 6),
                        IMAGETYPE_WEBP => function_exists('imagewebp')
                            ? imagewebp($dst, null, 82)
                            : imagepng($dst, null, 6),
                        default => imagejpeg($dst, null, 82),
                    };
                    $resized = ob_get_clean();
                    imagedestroy($dst);

                    if ($encodedOk && is_string($resized) && $resized !== '') {
                        $payload = $resized;
                        $finalW = $targetW;
                        $finalH = $targetH;
                        if ($imageType === IMAGETYPE_WEBP && ! function_exists('imagewebp')) {
                            $ext = 'png';
                        }
                    }
                }

                imagedestroy($src);
            }
        }

        $relativePath = "agendas/{$agenda->id}/notulen_images/".Str::random(40).'.'.$ext;
        if (! Storage::disk('public')->put($relativePath, $payload)) {
            throw new \RuntimeException('Gagal menyimpan berkas gambar ke penyimpanan publik.');
        }

        $cleanAlt = trim(strip_tags((string) $alt));
        $cleanAlt = preg_replace('/[\x00-\x1F\x7F]/u', '', $cleanAlt) ?? '';

        return [
            'path' => $relativePath,
            'url' => '/storage/'.$relativePath,
            'width' => $finalW,
            'height' => $finalH,
            'alt' => mb_substr($cleanAlt !== '' ? $cleanAlt : 'Gambar Notulensi', 0, 200),
        ];
    }
}
