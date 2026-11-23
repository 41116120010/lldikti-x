<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Unit\StoreUnitRequest;
use App\Http\Requests\Unit\UpdateUnitRequest;
use App\Http\Resources\UnitResource;
use App\Models\Unit;
use App\Services\UnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class UnitController extends Controller
{
    /**
     * Display a listing of units.
     */
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        if (! $currentUser || (! $currentUser->isAdministrator() && ! $currentUser->isAdmin())) {
            abort(403, 'Anda tidak memiliki hak akses untuk melihat daftar unit kerja.');
        }

        $query = Unit::withCount(['users', 'agendas']);

        // Search: Name, Code, Description
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereLike('nama_unit', "%{$search}%")
                    ->orWhereLike('kode_unit', "%{$search}%")
                    ->orWhereLike('deskripsi', "%{$search}%");
            });
        }

        // Filter: Status (supports active/inactive and Indonesian aktif/nonaktif)
        if ($status = $request->input('status')) {
            $statusLower = strtolower(trim($status));
            if (in_array($statusLower, ['active', 'aktif', '1', 'true'], true)) {
                $query->where('is_active', true);
            } elseif (in_array($statusLower, ['inactive', 'nonaktif', 'tidak aktif', '0', 'false'], true)) {
                $query->where('is_active', false);
            }
        }

        $unitCounts = Unit::query()
            ->selectRaw('COUNT(*) AS total_units')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_active THEN 1 ELSE 0 END), 0) AS active_units')
            ->selectRaw('COALESCE(SUM(CASE WHEN NOT is_active THEN 1 ELSE 0 END), 0) AS inactive_units')
            ->first();
        $totalUnits = (int) ($unitCounts->total_units ?? 0);
        $activeUnits = (int) ($unitCounts->active_units ?? 0);
        $inactiveUnits = (int) ($unitCounts->inactive_units ?? 0);
        $totalUsersAssigned = \App\Models\User::whereNotNull('unit_id')->count();

        $summary = [
            'total_units' => $totalUnits,
            'active_units' => $activeUnits,
            'inactive_units' => $inactiveUnits,
            'total_users_assigned' => $totalUsersAssigned,
        ];

        // Option to fetch all active units for dropdown without pagination
        if ($request->boolean('all')) {
            $units = $query->orderBy('nama_unit', 'asc')->get();
            return response()->json([
                'success' => true,
                'message' => 'Daftar semua unit kerja berhasil diambil.',
                'data' => UnitResource::collection($units),
                'summary' => $summary,
            ]);
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);
        $units = $query->orderBy('nama_unit', 'asc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Daftar unit kerja berhasil diambil.',
            'data' => UnitResource::collection($units),
            'meta' => [
                'current_page' => $units->currentPage(),
                'last_page' => $units->lastPage(),
                'per_page' => $units->perPage(),
                'total' => $units->total(),
            ],
            'summary' => $summary,
        ]);
    }

    /**
     * Store a newly created unit in storage.
     */
    public function store(StoreUnitRequest $request, UnitService $unitService): JsonResponse
    {
        Gate::authorize('create', Unit::class);

        $validated = $request->validated();
        $isActive = $request->boolean('is_active', true);

        $unit = $unitService->createUnit($validated, $isActive);

        return response()->json([
            'success' => true,
            'message' => "Unit kerja '{$unit->nama_unit}' berhasil ditambahkan.",
            'data' => new UnitResource($unit),
        ], 201);
    }

    /**
     * Display the specified unit.
     */
    public function show(Unit $unit, Request $request): JsonResponse
    {
        Gate::authorize('view', $unit);

        $unit->loadCount(['users', 'agendas']);

        return response()->json([
            'success' => true,
            'message' => 'Detail unit kerja berhasil diambil.',
            'data' => new UnitResource($unit),
        ]);
    }

    /**
     * Update the specified unit in storage.
     */
    public function update(UpdateUnitRequest $request, Unit $unit, UnitService $unitService): JsonResponse
    {
        Gate::authorize('update', $unit);

        $validated = $request->validated();
        $isActive = $request->boolean('is_active', true);

        $unitService->updateUnit($unit, $validated, $isActive);

        return response()->json([
            'success' => true,
            'message' => "Unit kerja '{$unit->nama_unit}' berhasil diperbarui.",
            'data' => new UnitResource($unit->fresh()),
        ]);
    }

    /**
     * Remove the specified unit from storage.
     */
    public function destroy(Unit $unit, Request $request, UnitService $unitService): JsonResponse
    {
        Gate::authorize('delete', $unit);

        $namaUnit = $unit->nama_unit;

        try {
            $unitService->deleteUnit($unit);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Unit kerja '{$namaUnit}' berhasil dihapus.",
        ]);
    }

    /**
     * Toggle active/inactive status of a unit.
     */
    public function toggleStatus(Unit $unit, Request $request, UnitService $unitService): JsonResponse
    {
        Gate::authorize('update', $unit);

        $statusLabel = $unitService->toggleStatus($unit);

        return response()->json([
            'success' => true,
            'message' => "Unit kerja '{$unit->nama_unit}' berhasil {$statusLabel}.",
            'data' => new UnitResource($unit->fresh()),
        ]);
    }
}
