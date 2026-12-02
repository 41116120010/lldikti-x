<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agenda\AddAgendaParticipantsRequest;
use App\Http\Requests\Agenda\StoreAgendaRequest;
use App\Http\Requests\Agenda\UpdateAgendaRequest;
use App\Http\Requests\Agenda\UpdateAgendaStatusRequest;
use App\Http\Requests\Agenda\UpdateMinutesRequest;
use App\Http\Requests\Agenda\UpdateRolesRequest;
use App\Http\Requests\Agenda\UpdateSuratEdaranRequest;
use App\Http\Requests\Agenda\UploadNotulenImageRequest;
use App\Http\Resources\AgendaResource;
use App\Http\Resources\AttendanceResource;
use App\Http\Resources\DocumentationResource;
use App\Models\Agenda;
use App\Models\AgendaDocumentation;
use App\Services\AgendaService;
use App\Services\ReportConfigService;
use App\Services\SuratEdaranService;
use App\Services\WordExportService;
use App\Support\Html;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AgendaController extends Controller
{
    /**
     * Display a listing of agendas visible to the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Agenda::accessibleTo($user);

        // Filter: Tipe Rapat (daring/online, luring/offline, hybrid)
        if ($request->filled('tipe_rapat')) {
            $query->where('tipe_rapat', $request->query('tipe_rapat'));
        }

        // Filter: Jenis Rapat
        if ($request->filled('jenis_rapat')) {
            $query->where('jenis_rapat', $request->query('jenis_rapat'));
        }

        // Filter: Search title, location, or meeting category
        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->whereLike('judul_rapat', "%{$search}%")
                    ->orWhereLike('lokasi_ruang', "%{$search}%")
                    ->orWhereLike('jenis_rapat', "%{$search}%");
            });
        }

        // Filter: Unit (for Administrator & Admin Unit, including 'all_units' pleno filter)
        if ($request->filled('unit_id')) {
            $unitId = $request->query('unit_id');
            if ($unitId === 'all_units') {
                $query->where('is_all_units', true);
            } elseif ($user->isAdministrator()) {
                $uid = (int) $unitId;
                $query->where(function (Builder $q) use ($uid) {
                    $q->where('is_all_units', true)
                        ->orWhereHas('units', fn (Builder $u) => $u->where('units.id', $uid))
                        ->orWhereHas('invitedUsers', fn (Builder $iu) => $iu->where('users.unit_id', $uid));
                });
            }
        }

        // Calculate status counts before applying status filter and withCount (mirrors Web AgendaController::index)
        $rawCounts = (clone $query)
            ->reorder()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = [
            'all' => (int) $rawCounts->sum(),
            'draft' => (int) ($rawCounts['draft'] ?? 0),
            'ongoing' => (int) ($rawCounts['ongoing'] ?? 0),
            'scheduled' => (int) ($rawCounts['scheduled'] ?? 0),
            'completed' => (int) ($rawCounts['completed'] ?? 0),
            'cancelled' => (int) ($rawCounts['cancelled'] ?? 0),
        ];

        // Filter: Status
        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);
        $agendas = $query
            ->with([
                'creator.unit',
                'pimpinan.unit',
                'notulis.unit',
                'units',
                'invitedUsers.unit',
                'attendances' => fn ($q) => $q->where('user_id', $user->id),
            ])
            ->withCount('attendances')
            ->latest('waktu_mulai')
            ->paginate($perPage);

        if (method_exists(Agenda::class, 'preloadTotalInvited')) {
            Agenda::preloadTotalInvited($agendas->getCollection());
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar agenda rapat berhasil diambil.',
            'data' => AgendaResource::collection($agendas),
            'meta' => [
                'current_page' => $agendas->currentPage(),
                'last_page' => $agendas->lastPage(),
                'per_page' => $agendas->perPage(),
                'total' => $agendas->total(),
            ],
            'summary' => [
                'status_counts' => $statusCounts,
            ],
        ]);
    }

    /**
     * Store a newly created agenda in storage.
     */
    public function store(StoreAgendaRequest $request, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('create', Agenda::class);

        try {
            $agenda = $agendaService->createAgenda(
                creator: $request->user(),
                validated: $request->validated(),
                isAllUnits: $request->boolean('is_all_units', true),
                suratEdaran: $request->file('surat_edaran')
            );
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $userId = $request->user()?->id;
        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => "Agenda rapat '{$agenda->judul_rapat}' berhasil dibuat.",
            'data' => new AgendaResource($agenda),
        ], 201);
    }

    /**
     * Display the specified agenda.
     */
    public function show(Agenda $agenda, Request $request): JsonResponse
    {
        $user = $request->user();

        // Check view permissions (Admin view or Staff view)
        if ($user->isStaff()) {
            $response = Gate::inspect('viewStaff', $agenda);
            if ($response->denied() && ! Gate::allows('view', $agenda)) {
                return response()->json([
                    'success' => false,
                    'message' => $response->message() ?: 'Anda tidak memiliki hak akses untuk melihat agenda rapat ini.',
                ], 403);
            }
        } else {
            $canView = Gate::allows('view', $agenda) || Gate::allows('viewStaff', $agenda);
            if (! $canView) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk melihat agenda rapat ini.',
                ], 403);
            }
        }

        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $user->id),
        ]);
        $agenda->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Detail agenda rapat berhasil diambil.',
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Update the specified agenda in storage.
     */
    public function update(UpdateAgendaRequest $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('update', $agenda);

        try {
            $agenda = $agendaService->updateAgenda(
                agenda: $agenda,
                actor: $request->user(),
                validated: $request->validated(),
                isAllUnits: $request->boolean('is_all_units', (bool) $agenda->is_all_units),
                suratEdaran: $request->file('surat_edaran')
            );
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $userId = $request->user()?->id;
        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => "Agenda rapat '{$agenda->judul_rapat}' berhasil diperbarui.",
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Stream protected circular letter (Surat Edaran) document for authorized mobile clients.
     */
    public function streamSuratEdaran(Agenda $agenda, Request $request, SuratEdaranService $suratEdaranService): Response
    {
        $canView = Gate::allows('view', $agenda) || Gate::allows('viewStaff', $agenda);
        if (! $canView) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengunduh surat edaran agenda rapat ini.');
        }

        // Support digital circular fallback streaming (with automatic template freshness invalidation)
        if ($agenda->is_surat_edaran_digital) {
            $pdfBinary = $suratEdaranService->resolveCachedOrFreshPdfBytes($agenda);
            $filename = 'surat_undangan_' . ($agenda->slug ?? $agenda->id) . '.pdf';

            return response($pdfBinary, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $filename . '"',
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]);
        }

        if (! $agenda->surat_edaran_path || ! Storage::disk('public')->exists($agenda->surat_edaran_path)) {
            abort(404, 'Berkas surat edaran tidak ditemukan.');
        }

        return Storage::disk('public')->response(
            $agenda->surat_edaran_path,
            headers: [
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]
        );
    }

    /**
     * Get digital circular configuration and content for mobile workstation editor.
     */
    public function digitalSuratEdaran(Agenda $agenda, Request $request): JsonResponse
    {
        $canView = Gate::allows('view', $agenda) || Gate::allows('viewStaff', $agenda);
        if (! $canView) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk melihat naskah surat agenda rapat ini.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Konfigurasi naskah dinas digital berhasil diambil.',
            'data' => [
                'agenda_id' => $agenda->id,
                'judul_rapat' => $agenda->judul_rapat,
                'is_digital' => (bool) $agenda->is_surat_edaran_digital,
                'surat_edaran_type' => $agenda->surat_edaran_type ?? 'upload',
                'surat_edaran_content' => $agenda->surat_edaran_content,
                'config' => $agenda->resolved_surat_edaran_config,
                'pdf_stream_url' => url("/api/v1/agendas/{$agenda->id}/surat-edaran"),
                'can_manage' => (bool) $request->user()?->can('manageCircular', $agenda),
            ],
        ]);
    }

    /**
     * Store or update digital circular configuration and content via API.
     */
    public function updateDigitalSuratEdaran(UpdateSuratEdaranRequest $request, Agenda $agenda, SuratEdaranService $suratEdaranService): JsonResponse
    {
        $validated = $request->validated();
        $agenda = $suratEdaranService->saveDigitalSurat($agenda, $validated, $request);

        $userId = $request->user()?->id;
        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Naskah dinas digital berhasil disimpan dan disinkronkan ke PDF.',
            'data' => [
                'agenda' => new AgendaResource($agenda),
                'config' => $agenda->resolved_surat_edaran_config,
                'surat_edaran_content' => $agenda->surat_edaran_content,
                'pdf_url' => url("/api/v1/agendas/{$agenda->id}/surat-edaran"),
            ],
        ]);
    }

    /**
     * Upload or replace circular letter document independently.
     */
    public function updateSuratEdaran(Request $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('manageCircular', $agenda);

        $request->validate([
            'surat_edaran' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $agenda = $agendaService->updateSuratEdaran(
            agenda: $agenda,
            suratEdaran: $request->file('surat_edaran')
        );

        $userId = $request->user()?->id;
        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Berkas surat edaran rapat berhasil diunggah.',
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Remove the specified agenda from storage.
     */
    public function destroy(Agenda $agenda, Request $request, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('delete', $agenda);

        try {
            $agendaService->deleteAgenda($agenda, $request->user());
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Agenda rapat '{$agenda->judul_rapat}' berhasil dihapus.",
        ]);
    }

    /**
     * Update status of the agenda (e.g. Mulai Rapat / ongoing, Selesai / completed).
     */
    public function updateStatus(UpdateAgendaStatusRequest $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('manageStatus', $agenda);

        $validated = $request->validated();

        try {
            $statusText = $agendaService->updateStatus(
                $agenda,
                $validated['status'],
                $request->user(),
                (bool) ($validated['allow_schedule_overlap'] ?? false)
            );
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $userId = $request->user()?->id;
        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => "Status agenda rapat berhasil diubah menjadi {$statusText}.",
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Add ad-hoc ASN participants to an agenda (Administrator, organizer Admin Unit, or appointed Pimpinan).
     */
    public function addParticipants(AddAgendaParticipantsRequest $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        try {
            $updated = $agendaService->addParticipants(
                $agenda,
                $request->validated('user_ids'),
                $request->user()
            );
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $userId = $request->user()?->id;
        $updated->load([
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Peserta ASN tambahan berhasil ditambahkan ke agenda.',
            'data' => new AgendaResource($updated),
        ]);
    }

    /**
     * Update meeting leader and minute taker dynamically.
     */
    public function updateRoles(UpdateRolesRequest $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('update', $agenda);

        $agendaService->updateRoles($agenda, $request->roles());
        $userId = $request->user()?->id;
        $agenda->refresh()->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Penugasan Pemimpin Rapat dan Notulis berhasil diperbarui.',
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Retrieve complete Notulensi & Documentation workstation payload for mobile editor.
     */
    public function notulen(Agenda $agenda, Request $request): JsonResponse
    {
        Gate::authorize('manageMinutes', $agenda);

        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
        ]);
        $agenda->loadCount('attendances');

        $attendances = $agenda->attendances()
            ->with('user.unit')
            ->orderBy('signed_at', 'asc')
            ->get();
        $attendances->each(fn ($att) => $att->setRelation('agenda', $agenda));
        $agenda->setRelation('attendances', $attendances);

        return response()->json([
            'success' => true,
            'message' => 'Data editor notulensi dan konfigurasi dokumen berhasil diambil.',
            'data' => [
                'agenda' => new AgendaResource($agenda),
                'notulensi_raw' => $agenda->notulensi,
                'kesimpulan_raw' => $agenda->kesimpulan,
                'report_config' => $agenda->resolved_report_config,
                'documentations' => DocumentationResource::collection($agenda->documentations),
                'attendances' => AttendanceResource::collection($attendances),
            ],
        ]);
    }

    /**
     * Update minutes of meeting, conclusions, photos, and optional document configurations.
     */
    public function updateNotulen(UpdateMinutesRequest $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        $expectedUpdatedAt = $request->header('X-Expected-Updated-At');
        $forceOverwrite = $request->boolean('force_overwrite') || $request->header('X-Force-Overwrite') === '1';
        $currentUpdatedAt = $agenda->updated_at?->toIso8601String();

        if (is_string($expectedUpdatedAt) && $expectedUpdatedAt !== '' && ! $forceOverwrite && $currentUpdatedAt !== null && $expectedUpdatedAt !== $currentUpdatedAt) {
            return response()->json([
                'success' => false,
                'message' => 'Notulensi atau pengaturan dokumen telah diperbarui oleh pengguna lain. Muat ulang versi terbaru atau pilih Timpa Paksa.',
                'current_updated_at' => $currentUpdatedAt,
            ], 409);
        }

        $validated = $request->validated();

        $agendaService->updateNotulen(
            agenda: $agenda,
            data: [
                'notulensi' => $validated['notulensi'] ?? null,
                'kesimpulan' => $validated['kesimpulan'] ?? null,
                'photos' => $request->file('photos'),
                'captions' => $request->input('captions', []),
                'existing_captions' => $request->input('existing_captions', []),
            ],
            request: $request,
        );

        $userId = $request->user()?->id;
        $agenda->refresh()->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Notulensi dan dokumentasi rapat berhasil disimpan.',
            'data' => new AgendaResource($agenda),
        ]);
    }

    /**
     * Upload one or more documentation photos directly to an agenda from mobile camera/gallery.
     */
    public function uploadDocumentation(Request $request, Agenda $agenda, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('manageMinutes', $agenda);

        $request->validate([
            'photos' => ['required_without:photo', 'nullable', 'array', 'max:10'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'photo' => ['required_without:photos', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'captions' => ['nullable', 'array', 'max:10'],
            'captions.*' => ['nullable', 'string', 'max:255'],
            'caption' => ['nullable', 'string', 'max:255'],
        ], [
            'photos.required_without' => 'Pilih minimal satu berkas foto dokumentasi kegiatan.',
            'photos.*.image' => 'Berkas dokumentasi wajib berupa gambar.',
            'photos.*.mimes' => 'Format foto dokumentasi harus JPG, PNG, atau WebP.',
            'photos.*.max' => 'Ukuran setiap foto dokumentasi maksimal 4 MB.',
            'photo.image' => 'Berkas dokumentasi wajib berupa gambar.',
            'photo.mimes' => 'Format foto dokumentasi harus JPG, PNG, atau WebP.',
            'photo.max' => 'Ukuran foto dokumentasi maksimal 4 MB.',
        ]);

        $photos = $request->file('photos') ?? ($request->hasFile('photo') ? [$request->file('photo')] : []);
        $captions = $request->input('captions') ?? ($request->filled('caption') ? [$request->input('caption')] : []);

        $agendaService->updateNotulen(
            agenda: $agenda,
            data: [
                'photos' => $photos,
                'captions' => $captions,
            ],
        );

        $userId = $request->user()?->id;
        $agenda->refresh()->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'invitedUsers.unit',
            'documentations',
            'attendances' => fn ($q) => $q->where('user_id', $userId),
        ])->loadCount('attendances');

        return response()->json([
            'success' => true,
            'message' => 'Foto dokumentasi kegiatan berhasil diunggah.',
            'data' => new AgendaResource($agenda),
        ], 201);
    }

    /**
     * Remove a specific documentation photo from the agenda.
     */
    public function deleteDocumentation(Agenda $agenda, AgendaDocumentation $documentation, AgendaService $agendaService): JsonResponse
    {
        Gate::authorize('manageMinutes', $agenda);

        try {
            $agendaService->deleteDocumentation($agenda, $documentation);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Foto dokumentasi kegiatan berhasil dihapus.',
        ]);
    }

    /**
     * Upload an inline image embedded inside Notulensi or Kesimpulan rich text from mobile editor.
     */
    public function uploadNotulenImage(
        UploadNotulenImageRequest $request,
        Agenda $agenda,
        AgendaService $agendaService,
    ): JsonResponse {
        try {
            $uploaded = $agendaService->storeNotulenInlineImage(
                agenda: $agenda,
                file: $request->file('image'),
                alt: $request->validated('alt'),
            );

            return response()->json([
                'success' => true,
                'message' => 'Gambar berhasil disisipkan ke dokumen notulensi.',
                'data' => $uploaded,
            ], 201);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Gagal mengunggah gambar inline notulensi mobile API', [
                'agenda_id' => $agenda->id,
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memproses gambar notulensi.',
            ], 500);
        }
    }

    /**
     * Render A4 Berita Acara HTML preview from unsaved draft minutes & temporary report_config.
     */
    public function previewNotulenHtml(
        Request $request,
        Agenda $agenda,
        WordExportService $wordExportService,
        ReportConfigService $reportConfigService,
    ): JsonResponse {
        Gate::authorize('manageMinutes', $agenda);

        $validated = $request->validate([
            'notulensi' => ['nullable', 'string'],
            'kesimpulan' => ['nullable', 'string'],
            'report_config' => ['nullable', 'array'],
        ]);

        $previewAgenda = clone $agenda;
        if (array_key_exists('notulensi', $validated)) {
            $previewAgenda->notulensi = Html::sanitize($validated['notulensi']);
        }
        if (array_key_exists('kesimpulan', $validated)) {
            $previewAgenda->kesimpulan = Html::sanitize($validated['kesimpulan']);
        }

        $configOverrides = [];
        if (isset($validated['report_config']) && is_array($validated['report_config'])) {
            $safeInput = $validated['report_config'];
            unset($safeInput['reset_custom_logo'], $safeInput['custom_logo']);
            $previewRequest = Request::create('', 'POST', $safeInput);
            $configOverrides = $reportConfigService->extractFromRequest($previewRequest, $previewAgenda);
        }

        $viewData = $wordExportService->prepareViewData($previewAgenda, $configOverrides, 'plain');
        $html = view('exports.word_berita_acara', $viewData)->render();

        return response()->json([
            'success' => true,
            'message' => 'Pratinjau dokumen A4 berhasil disusun.',
            'data' => [
                'html' => $html,
            ],
        ]);
    }
}


