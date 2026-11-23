<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    public const CATEGORY_LOGIN = 'login';
    public const CATEGORY_AGENDA = 'agenda';
    public const CATEGORY_PRESENSI = 'presensi';
    public const CATEGORY_USER = 'user';
    public const CATEGORY_OTHER = 'lainnya';

    /**
     * Sargable mapping of macro categories to concrete `activity_type` values.
     *
     * @var array<string, list<string>>
     */
    public const CATEGORY_TYPES = [
        self::CATEGORY_LOGIN => [
            'AUTH_LOGIN',
            'AUTH_LOGOUT',
            'AUTH_API_LOGIN',
            'AUTH_API_LOGOUT',
            'AUTH_LOGIN_FAILED',
            'AUTH_FORGOT_PASSWORD_REQUEST',
            'AUTH_PASSWORD_RESET',
            'AUTH_CHANGE_PASSWORD',
        ],
        self::CATEGORY_PRESENSI => [
            'RECORD_ATTENDANCE',
            'CHECK_IN',
            'ATTENDANCE_CHECK_IN',
            'PRESENSI',
        ],
        self::CATEGORY_AGENDA => [
            'CREATE_AGENDA',
            'UPDATE_AGENDA',
            'DELETE_AGENDA',
            'UPDATE_AGENDA_STATUS',
            'UPDATE_AGENDA_ROLES',
            'UPDATE_AGENDA_MINUTES',
            'UPDATE_AGENDA_CIRCULAR',
            'ADD_AGENDA_PARTICIPANTS',
            'DELETE_AGENDA_DOCUMENTATION',
            'AUTO_CLOSE_AGENDA',
            'EXPORT_PDF',
            'EXPORT_WORD',
            'EXPORT_CSV',
            'EXPORT_PDF_API',
            'EXPORT_WORD_API',
            'EXPORT_CSV_API',
            'EXPORT_AGENDA_CSV_API',
            'RESET_REPORT_CONFIG',
            'RESET_REPORT_CONFIG_API',
        ],
        self::CATEGORY_USER => [
            'CREATE_USER',
            'UPDATE_USER',
            'DELETE_USER',
            'TOGGLE_USER_STATUS',
            'UPDATE_PROFILE',
            'CREATE_UNIT',
            'UPDATE_UNIT',
            'DELETE_UNIT',
            'TOGGLE_UNIT_STATUS',
            'PASSWORD_RESET',
        ],
    ];

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'activity_type',
        'description',
        'target_model',
        'target_id',
        'properties',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Resolve macro category from raw activity type.
     */
    public static function resolveCategory(string $activityType): string
    {
        $type = strtoupper(trim($activityType));

        if (str_starts_with($type, 'AUTH_') || str_contains($type, 'LOGIN') || str_contains($type, 'LOGOUT')) {
            return self::CATEGORY_LOGIN;
        }

        if (str_contains($type, 'ATTENDANCE') || str_contains($type, 'CHECK_IN') || str_contains($type, 'PRESENSI')) {
            return self::CATEGORY_PRESENSI;
        }

        if (
            str_contains($type, 'AGENDA')
            || str_contains($type, 'EXPORT_')
            || str_contains($type, 'REPORT')
            || str_contains($type, 'NOTULEN')
            || str_contains($type, 'DOCUMENTATION')
        ) {
            return self::CATEGORY_AGENDA;
        }

        if (
            str_contains($type, 'USER')
            || str_contains($type, 'UNIT')
            || str_contains($type, 'PROFILE')
            || str_contains($type, 'PASSWORD')
        ) {
            return self::CATEGORY_USER;
        }

        return self::CATEGORY_OTHER;
    }

    /**
     * Scope query to filter activity logs by macro category.
     *
     * @param Builder $query
     * @param string|null $category
     * @return Builder
     */
    public function scopeForCategory(Builder $query, ?string $category): Builder
    {
        if (! $category || $category === 'all' || $category === 'semua') {
            return $query;
        }

        $cat = strtolower(trim($category));

        if (isset(self::CATEGORY_TYPES[$cat])) {
            return $query->whereIn('activity_type', self::CATEGORY_TYPES[$cat]);
        }

        return $query;
    }
}
