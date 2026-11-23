<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Unit extends Model
{
    use HasFactory;

    public const ACTIVE_CACHE_KEY = 'units:active:v2';

    protected $fillable = [
        'nama_unit',
        'kode_unit',
        'deskripsi',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Relationship to Users in this unit.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Relationship to Agendas assigned to this unit.
     */
    public function agendas(): BelongsToMany
    {
        return $this->belongsToMany(Agenda::class, 'agenda_units')
            ->withTimestamps();
    }

    /**
     * Local scope for active units.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Get cached collection of active units ordered alphabetically.
     *
     * Stores plain associative arrays rather than Eloquent models so Laravel 13's
     * default `cache.serializable_classes = false` never turns cached entries into
     * `__PHP_Incomplete_Class`, and self-heals if an unexpected payload is read.
     *
     * @return Collection<int, Unit>
     */
    public static function cachedActive(): Collection
    {
        $rows = Cache::get(self::ACTIVE_CACHE_KEY);

        if (! is_array($rows) || ! array_is_list($rows) || ($rows !== [] && ! is_array($rows[0] ?? null))) {
            $rows = static::query()
                ->where('is_active', true)
                ->orderBy('nama_unit')
                ->toBase()
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();

            Cache::put(self::ACTIVE_CACHE_KEY, $rows, 3600);
        }

        return static::hydrate($rows);
    }

    /**
     * Invalidate cached active units list after unit mutations.
     */
    public static function forgetActiveCache(): void
    {
        Cache::forget(self::ACTIVE_CACHE_KEY);
        Cache::forget('units:active');
    }
}
