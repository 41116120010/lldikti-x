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
     * @return Collection<int, Unit>
     */
    public static function cachedActive(): Collection
    {
        return Cache::remember(
            'units:active',
            3600,
            static fn (): Collection => static::active()->orderBy('nama_unit')->get()
        );
    }

    /**
     * Invalidate cached active units list after unit mutations.
     */
    public static function forgetActiveCache(): void
    {
        Cache::forget('units:active');
    }
}
