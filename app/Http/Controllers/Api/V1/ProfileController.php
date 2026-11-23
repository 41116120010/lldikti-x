<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\FiltersByDateRange;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    use FiltersByDateRange;

    /**
     * Get authenticated user profile.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load('unit');

        return response()->json([
            'success' => true,
            'message' => 'Profil pengguna berhasil diambil.',
            'data' => new UserResource($user),
        ]);
    }

    /**
     * Update authenticated user profile.
     */
    public function update(UpdateProfileRequest $request, UserService $userService): JsonResponse
    {
        $user = $request->user();

        $userService->updateProfile($user, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Profil akun Anda berhasil diperbarui.',
            'data' => new UserResource($user->fresh()->load('unit')),
        ]);
    }

    /**
     * Update authenticated user password with token rotation and audit trail.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $deviceName = (string) $request->input('device_name', 'SIPERAPAT Mobile');

        $newToken = DB::transaction(function () use ($user, $request, $deviceName) {
            $user->password = Hash::make($request->input('password'));
            $user->session_version = ((int) $user->session_version) + 1;
            $user->save();

            // Revoke all existing tokens as required by AGENTS.md Rule 3.6
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }

            // Issue a fresh rotated token for the active session/device
            $token = $user->createToken($deviceName)->plainTextToken;

            ActivityLogger::log(
                type: 'AUTH_CHANGE_PASSWORD',
                description: "Pengguna {$user->name} (NIP: {$user->nip}) berhasil memperbarui kata sandi akun.",
                targetModel: get_class($user),
                targetId: $user->id,
                properties: [
                    'device_name' => $deviceName,
                    'ip' => $request->ip(),
                ]
            );

            return $token;
        });

        return response()->json([
            'success' => true,
            'message' => 'Kata sandi akun Anda berhasil diperbarui.',
            'data' => [
                'token' => $newToken,
                'token_type' => 'Bearer',
                'expires_in_days' => 30,
                'user' => new UserResource($user->fresh()->load('unit')),
            ],
        ]);
    }

    /**
     * Get authenticated user activity audit logs.
     */
    public function logs(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = ActivityLog::where('user_id', $user->id)->latest('id');

        if ($type = $request->input('type')) {
            $query->where('activity_type', $type);
        }

        if ($category = $request->input('category')) {
            $query->forCategory($category);
        }

        $this->applyDateRange(
            $query,
            'created_at',
            $request->input('start_date'),
            $request->input('end_date'),
        );

        if ($search = $request->input('search')) {
            $search = trim((string) $search);
            $query->where(function ($q) use ($search) {
                $q->whereLike('description', "%{$search}%")
                    ->orWhereLike('ip_address', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);
        $logs = $query->paginate($perPage);

        // Base metrics query for the authenticated user
        $baseMetricsQuery = ActivityLog::where('user_id', $user->id);
        $this->applyDateRange(
            $baseMetricsQuery,
            'created_at',
            $request->input('start_date'),
            $request->input('end_date'),
        );
        if ($search = $request->input('search')) {
            $search = trim((string) $search);
            $baseMetricsQuery->where(function ($q) use ($search) {
                $q->whereLike('description', "%{$search}%")
                    ->orWhereLike('ip_address', "%{$search}%");
            });
        }

        $loginTypes = ActivityLog::CATEGORY_TYPES[ActivityLog::CATEGORY_LOGIN];
        $agendaTypes = ActivityLog::CATEGORY_TYPES[ActivityLog::CATEGORY_AGENDA];
        $presensiTypes = ActivityLog::CATEGORY_TYPES[ActivityLog::CATEGORY_PRESENSI];
        $userTypes = ActivityLog::CATEGORY_TYPES[ActivityLog::CATEGORY_USER];
        $loginPh = implode(', ', array_fill(0, count($loginTypes), '?'));
        $agendaPh = implode(', ', array_fill(0, count($agendaTypes), '?'));
        $presensiPh = implode(', ', array_fill(0, count($presensiTypes), '?'));
        $userPh = implode(', ', array_fill(0, count($userTypes), '?'));
        $todayStart = now('Asia/Jakarta')->startOfDay()->toDateTimeString();

        $agg = (clone $baseMetricsQuery)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN activity_type IN ('AUTH_LOGIN', 'AUTH_API_LOGIN') THEN 1 ELSE 0 END), 0) AS auth_success"
            )
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS today_count', [$todayStart])
            ->selectRaw("COALESCE(SUM(CASE WHEN activity_type IN ({$loginPh}) THEN 1 ELSE 0 END), 0) AS cat_login", $loginTypes)
            ->selectRaw("COALESCE(SUM(CASE WHEN activity_type IN ({$agendaPh}) THEN 1 ELSE 0 END), 0) AS cat_agenda", $agendaTypes)
            ->selectRaw("COALESCE(SUM(CASE WHEN activity_type IN ({$presensiPh}) THEN 1 ELSE 0 END), 0) AS cat_presensi", $presensiTypes)
            ->selectRaw("COALESCE(SUM(CASE WHEN activity_type IN ({$userPh}) THEN 1 ELSE 0 END), 0) AS cat_user", $userTypes)
            ->first();

        $summary = [
            'total_logs' => $logs->total(),
            'auth_success' => (int) ($agg->auth_success ?? 0),
            'incident_count' => 0,
            'today_count' => (int) ($agg->today_count ?? 0),
            'categories' => [
                'login' => (int) ($agg->cat_login ?? 0),
                'agenda' => (int) ($agg->cat_agenda ?? 0),
                'presensi' => (int) ($agg->cat_presensi ?? 0),
                'user' => (int) ($agg->cat_user ?? 0),
            ],
        ];

        return response()->json([
            'success' => true,
            'message' => 'Riwayat aktivitas berhasil diambil.',
            'data' => ActivityLogResource::collection($logs),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
            'summary' => $summary,
        ]);
    }
}
