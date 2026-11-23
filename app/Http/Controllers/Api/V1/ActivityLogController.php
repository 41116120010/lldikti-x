<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\FiltersByDateRange;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ActivityLogController extends Controller
{
    use FiltersByDateRange;

    /**
     * Display a paginated listing of agency-wide activity logs (Superadmin only).
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ActivityLog::class);

        $query = ActivityLog::with('user.unit')->latest('id');

        // Filter by Specific Activity Type
        if ($type = $request->query('type')) {
            $query->where('activity_type', $type);
        }

        // Filter by Macro Category (login, agenda, presensi, user)
        if ($category = $request->query('category')) {
            $query->forCategory($category);
        }

        // Filter by Specific User ID
        if ($userId = $request->query('user_id')) {
            $query->where('user_id', $userId);
        }

        // Filter by Date Range (indexed timestamp comparison)
        $this->applyDateRange(
            $query,
            'created_at',
            $request->query('start_date'),
            $request->query('end_date'),
        );

        // Search in description, IP address, or user name / NIP
        if ($search = $request->query('search')) {
            $search = trim((string) $search);
            $query->where(function ($q) use ($search) {
                $q->whereLike('description', "%{$search}%")
                    ->orWhereLike('ip_address', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->whereLike('name', "%{$search}%")
                            ->orWhereLike('nip', "%{$search}%");
                    });
            });
        }

        $perPage = min(max((int) $request->query('per_page', 10), 1), 100);
        $logs = $query->paginate($perPage);

        // Base metrics query (respecting user_id, date range, and search, but independent of category pill)
        $baseMetricsQuery = ActivityLog::query();
        if ($userId = $request->query('user_id')) {
            $baseMetricsQuery->where('user_id', $userId);
        }
        $this->applyDateRange(
            $baseMetricsQuery,
            'created_at',
            $request->query('start_date'),
            $request->query('end_date'),
        );
        if ($search = $request->query('search')) {
            $search = trim((string) $search);
            $baseMetricsQuery->where(function ($q) use ($search) {
                $q->whereLike('description', "%{$search}%")
                    ->orWhereLike('ip_address', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->whereLike('name', "%{$search}%")
                            ->orWhereLike('nip', "%{$search}%");
                    });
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
            'message' => 'Daftar log aktivitas sistem berhasil diambil.',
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
