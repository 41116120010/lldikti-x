<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\Agenda;
use App\Models\User;
use App\Services\AttendanceMetricsService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    /**
     * Retrieve active ASN employees across all units for Agenda Pimpinan & Notulis selection.
     * Accessible by Administrator and Admin Unit (mirrors Web AgendaController::create/edit/show).
     */
    public function candidates(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $agendaId = $request->query('agenda_id');
        $targetAgenda = $agendaId ? Agenda::find((int) $agendaId) : null;

        $canManageForAgenda = $targetAgenda !== null
            && (Gate::allows('manageParticipants', $targetAgenda) || Gate::allows('update', $targetAgenda));

        if (! Gate::allows('create', Agenda::class) && ! $canManageForAgenda) {
            Gate::authorize('create', Agenda::class);
        }

        $includeInactive = $request->boolean('include_inactive') && ($request->user()?->isAdministrator() ?? false);
        $query = User::query()->with('unit');

        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('nip', "%{$search}%")
                    ->orWhereLike('username', "%{$search}%");
            });
        }

        if ($unitId = $request->query('unit_id')) {
            $query->where('unit_id', (int) $unitId);
        }

        $candidates = $query->orderBy('name', 'asc')->limit(500)->get();

        return response()->json([
            'success' => true,
            'message' => 'Daftar kandidat pejabat rapat (Pimpinan & Notulis) lintas unit berhasil diambil.',
            'data' => UserResource::collection($candidates),
            'meta' => [
                'total' => $candidates->count(),
            ],
        ]);
    }

    /**
     * Display a listing of users scoped by role and unit.
     */
    public function index(Request $request): JsonResponse
    {
        if ($request->boolean('for_agenda_assignment')) {
            return $this->candidates($request);
        }

        Gate::authorize('viewAny', User::class);

        $currentUser = $request->user();
        $query = User::with('unit');

        // Scoping: Admin Unit is restricted to their own unit only
        if ($currentUser->isAdmin()) {
            $query->where('unit_id', $currentUser->unit_id);
        }

        // Search: Name, NIP, Username, or Email
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('nip', "%{$search}%")
                    ->orWhereLike('username', "%{$search}%")
                    ->orWhereLike('email', "%{$search}%");
            });
        }

        // Filter: Unit (Administrator only)
        if ($unitId = $request->input('unit_id')) {
            if ($currentUser->isAdministrator()) {
                if ($unitId === 'none') {
                    $query->whereNull('unit_id');
                } else {
                    $query->where('unit_id', (int) $unitId);
                }
            }
        }

        // Filter: Role (supports direct enum values or friendly UI labels)
        if ($role = $request->input('role')) {
            $roleLower = strtolower(trim($role));
            $roleMap = [
                'administrator' => 'administrator',
                'admin unit' => 'admin',
                'admin' => 'admin',
                'staff' => 'staff',
                'pegawai' => 'staff',
                'pegawai asn' => 'staff',
            ];
            $targetRole = $roleMap[$roleLower] ?? $roleLower;
            $query->where('role', $targetRole);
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

        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);
        $users = $query->orderBy('name', 'asc')->paginate($perPage);

        // Telemetry Summary Calculation (scoped by current user permissions)
        $scopedBaseQuery = User::query();
        if ($currentUser->isAdmin()) {
            $scopedBaseQuery->where('unit_id', $currentUser->unit_id);
        }

        $userStats = (clone $scopedBaseQuery)
            ->selectRaw('COUNT(*) AS total_users')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_active THEN 1 ELSE 0 END), 0) AS active_users')
            ->selectRaw('COALESCE(SUM(CASE WHEN NOT is_active THEN 1 ELSE 0 END), 0) AS inactive_users')
            ->selectRaw("COALESCE(SUM(CASE WHEN role IN ('administrator', 'admin') THEN 1 ELSE 0 END), 0) AS admin_users")
            ->selectRaw("COALESCE(SUM(CASE WHEN role = 'staff' THEN 1 ELSE 0 END), 0) AS staff_users")
            ->first();

        $totalUsers = (int) ($userStats->total_users ?? 0);
        $activeUsers = (int) ($userStats->active_users ?? 0);
        $inactiveUsers = (int) ($userStats->inactive_users ?? 0);
        $adminUsers = (int) ($userStats->admin_users ?? 0);
        $staffUsers = (int) ($userStats->staff_users ?? 0);
        $activeUnits = \App\Models\Unit::cachedActive()->count();

        // Calculate institutional / scoped unit attendance rate
        $attendanceMetrics = AttendanceMetricsService::forDashboardOrReport($currentUser);

        $summary = [
            'total_users' => $totalUsers,
            'active_users' => $activeUsers,
            'inactive_users' => $inactiveUsers,
            'admin_users' => $adminUsers,
            'staff_users' => $staffUsers,
            'active_units' => $activeUnits,
            'attendance_rate' => $attendanceMetrics['attendance_rate'],
            'attendance_rate_label' => $attendanceMetrics['attendance_rate_label'],
            'attendance_rate_subtext' => $attendanceMetrics['attendance_rate_subtext'],
        ];

        return response()->json([
            'success' => true,
            'message' => 'Daftar pengguna berhasil diambil.',
            'data' => UserResource::collection($users),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
            'summary' => $summary,
        ]);
    }

    /**
     * Store a newly created user in storage.
     */
    public function store(StoreUserRequest $request, UserService $userService): JsonResponse
    {
        $currentUser = $request->user();
        $validated = $request->validated();
        $isActive = $request->boolean('is_active', true);

        $user = $userService->createUser($currentUser, $validated, $isActive);
        $user->load('unit');

        return response()->json([
            'success' => true,
            'message' => "Pengguna '{$user->name}' berhasil ditambahkan.",
            'data' => new UserResource($user),
        ], 201);
    }

    /**
     * Display the specified user.
     */
    public function show(User $user, Request $request): JsonResponse
    {
        Gate::authorize('view', $user);

        return response()->json([
            'success' => true,
            'message' => 'Detail pengguna berhasil diambil.',
            'data' => new UserResource($user->load('unit')),
        ]);
    }

    /**
     * Update the specified user in storage.
     */
    public function update(UpdateUserRequest $request, User $user, UserService $userService): JsonResponse
    {
        Gate::authorize('update', $user);

        $currentUser = $request->user();
        $validated = $request->validated();
        $isActive = ($request->has('is_active') || $request->has('status'))
            ? $request->boolean('is_active')
            : null;

        $userService->updateUser($user, $currentUser, $validated, $isActive);

        return response()->json([
            'success' => true,
            'message' => "Data pengguna '{$user->name}' berhasil diperbarui.",
            'data' => new UserResource($user->fresh()->load('unit')),
        ]);
    }

    /**
     * Remove the specified user from storage.
     */
    public function destroy(User $user, Request $request, UserService $userService): JsonResponse
    {
        Gate::authorize('delete', $user);

        $name = $user->name;

        try {
            $userService->deleteUser($user, $request->user());
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Pengguna '{$name}' berhasil dihapus.",
        ]);
    }

    /**
     * Toggle active/inactive user account status.
     */
    public function toggleStatus(User $user, Request $request, UserService $userService): JsonResponse
    {
        Gate::authorize('update', $user);

        try {
            $statusLabel = $userService->toggleStatus($user, $request->user());
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Akun '{$user->name}' berhasil {$statusLabel}.",
            'data' => new UserResource($user->fresh()->load('unit')),
        ]);
    }
}
