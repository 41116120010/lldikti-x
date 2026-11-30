<?php

namespace App\Models;

use App\Support\Html;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Agenda extends Model
{
    use HasFactory;

    /**
     * Matriks transisi status agenda yang diizinkan sistem (State Machine).
     */
    public const ALLOWED_TRANSITIONS = [
        'draft' => ['scheduled', 'cancelled'],
        'scheduled' => ['ongoing', 'draft', 'cancelled'],
        'ongoing' => ['completed', 'scheduled'],
        'completed' => [],
        'cancelled' => ['draft'],
    ];

    protected $fillable = [
        'created_by',
        'pimpinan_id',
        'notulis_id',
        'judul_rapat',
        'slug',
        'jenis_rapat',
        'tipe_rapat',
        'lokasi_ruang',
        'link_meeting',
        'waktu_mulai',
        'waktu_selesai',
        'is_all_units',
        'target_type',
        'surat_edaran_path',
        'surat_edaran_type',
        'surat_edaran_content',
        'surat_edaran_config',
        'notulensi',
        'kesimpulan',
        'report_config',
        'status',
    ];

    /**
     * Request-scoped preloaded count for `total_invited` to eliminate list N+1 queries.
     */
    protected ?int $preloadedTotalInvited = null;

    /**
     * Request-scoped preloaded count for invited attendees to keep unattended/rate math consistent without N+1 queries.
     */
    private ?int $preloadedInvitedAttended = null;

    protected function casts(): array
    {
        return [
            'waktu_mulai' => 'datetime',
            'waktu_selesai' => 'datetime',
            'is_all_units' => 'boolean',
            'target_type' => 'string',
            'surat_edaran_config' => 'array',
            'report_config' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($agenda) {
            if (empty($agenda->slug)) {
                $baseSlug = Str::slug($agenda->judul_rapat);
                $uniqueSlug = $baseSlug.'-'.Str::lower(Str::random(6));
                $agenda->slug = $uniqueSlug;
            }
        });

        static::saving(function (Agenda $agenda) {
            if (empty($agenda->target_type)) {
                $agenda->target_type = $agenda->is_all_units ? 'all_units' : 'selected_units';
            }
            $agenda->is_all_units = ($agenda->target_type === 'all_units');

            if ($agenda->isDirty(['pimpinan_id', 'notulis_id']) && is_array($agenda->report_config)) {
                $config = $agenda->report_config;

                if ($agenda->isDirty('pimpinan_id')) {
                    $newPimpinan = $agenda->pimpinan_id ? User::find($agenda->pimpinan_id) : $agenda->creator;
                    $config['signer1_name'] = $newPimpinan?->name ?? 'Pemimpin Rapat';
                    $config['signer1_nip'] = ($newPimpinan?->nip && $newPimpinan->nip !== '-') ? $newPimpinan->nip : '-';
                }

                if ($agenda->isDirty('notulis_id')) {
                    $newNotulis = $agenda->notulis_id ? User::find($agenda->notulis_id) : $agenda->creator;
                    $config['signer2_name'] = $newNotulis?->name ?? 'Notulis Rapat';
                    $config['signer2_nip'] = ($newNotulis?->nip && $newNotulis->nip !== '-') ? $newNotulis->nip : '-';
                }

                $agenda->report_config = $config;
            }

            // Keep the sargable room key in sync whenever the room actually changes.
            // Intentionally not fillable: this is derived server-side and must never
            // be settable through mass assignment.
            if ($agenda->isDirty('lokasi_ruang')) {
                $agenda->lokasi_ruang_normalized = self::normalizeRoom($agenda->lokasi_ruang);
            }
        });
    }

    /**
     * Canonical form of a physical room name, used for conflict matching.
     *
     * Kept as a single definition so AgendaConflictService and the write path agree.
     * The migration that backfills lokasi_ruang_normalized mirrors this logic on
     * purpose — migrations must not depend on mutable application code.
     */
    public static function normalizeRoom(?string $room): ?string
    {
        if ($room === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($room));

        return $normalized === '' ? null : mb_substr($normalized, 0, 150);
    }

    /**
     * Relationship to the user who created the agenda.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Relationship to the designated meeting leader.
     *
     * @return BelongsTo<User, $this>
     */
    public function pimpinan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pimpinan_id');
    }

    /**
     * Relationship to the designated meeting minute taker.
     *
     * @return BelongsTo<User, $this>
     */
    public function notulis(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notulis_id');
    }

    /**
     * Relationship to units invited to this agenda.
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'agenda_units')
            ->withTimestamps();
    }

    /**
     * Relationship to specific civil servants (ASN) invited to this agenda.
     *
     * @return BelongsToMany<User, $this>
     */
    public function invitedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'agenda_users')
            ->withTimestamps();
    }

    /**
     * Relationship to attendances recorded for this agenda.
     *
     * @return HasMany<Attendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * Relationship to photo documentations of this agenda.
     */
    public function documentations(): HasMany
    {
        return $this->hasMany(AgendaDocumentation::class)->orderBy('sort_order');
    }

    /**
     * Scope for draft/concept agendas.
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', 'draft');
    }

    /**
     * Scope for ongoing agendas.
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeOngoing(Builder $query): Builder
    {
        return $query->where('status', 'ongoing');
    }

    /**
     * Scope for scheduled agendas (pure status check).
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeScheduled(Builder $query): Builder
    {
        return $query->where('status', 'scheduled');
    }

    /**
     * Scope for upcoming scheduled agendas that have not passed yet.
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        $graceMinutes = (int) (function_exists('config') && function_exists('app') && app()->bound('config') ? config('agenda.close_grace_minutes', 15) : 15);

        return $query->where('status', 'scheduled')
            ->where(function (Builder $q) use ($graceMinutes) {
                $q->where(function (Builder $sub) use ($graceMinutes) {
                    $sub->whereNotNull('waktu_selesai')
                        ->where('waktu_selesai', '>=', now()->subMinutes($graceMinutes));
                })->orWhere(function (Builder $sub) use ($graceMinutes) {
                    $sub->whereNull('waktu_selesai')
                        ->where('waktu_mulai', '>=', now()->startOfDay()->subMinutes($graceMinutes));
                });
            });
    }

    /**
     * Scope for active/relevant agendas on the dashboard (ongoing right now OR upcoming).
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeRelevantForDashboard(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(function (Builder $ongoingQ) {
                $ongoingQ->where('status', 'ongoing')
                    ->where(function (Builder $timeLimit) {
                        $timeLimit->where('waktu_mulai', '>=', now()->subDays(2))
                            ->orWhereNull('waktu_mulai');
                    });
            })->orWhere(function (Builder $sub) {
                $sub->upcoming();
            });
        });
    }

    /**
     * Scope for completed agendas.
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope for agendas visible to a specific user based on unit & permissions.
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdministrator()) {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($user) {
            $sub->where('is_all_units', true)
                ->orWhere('pimpinan_id', $user->id)
                ->orWhere('notulis_id', $user->id)
                ->orWhere('created_by', $user->id)
                ->orWhereHas('invitedUsers', function (Builder $uQuery) use ($user) {
                    $uQuery->where('users.id', $user->id);
                });

            if ($user->unit_id) {
                $sub->orWhereHas('creator', function (Builder $cQuery) use ($user) {
                    $cQuery->where('unit_id', $user->unit_id);
                });
                $sub->orWhereHas('units', function (Builder $uQuery) use ($user) {
                    $uQuery->where('units.id', $user->unit_id);
                });
            }
        });
    }

    /**
     * Scope for agendas genuinely accessible to the user, combining visibility with
     * staff confidentiality rules (hiding draft/cancelled and unattended completed agendas).
     *
     * @param  Builder<Agenda>  $query
     */
    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        $query->visibleTo($user);

        if ($user->isStaff()) {
            $query->whereNotIn('status', ['draft', 'cancelled'])
                ->where(function (Builder $q) use ($user) {
                    $q->where('status', '!=', 'completed')
                        ->orWhere('pimpinan_id', $user->id)
                        ->orWhere('notulis_id', $user->id)
                        ->orWhereHas('attendances', function (Builder $attQuery) use ($user) {
                            $attQuery->where('user_id', $user->id);
                        });
                });
        }

        return $query;
    }

    /**
     * Unit kerja milik pembuat agenda, atau null bila tidak diketahui.
     *
     * Policies need this on every authorisation check, and reading $agenda->creator
     * there would lazy-load the relation — one extra query per check, plus a
     * lazy-loading violation once the strict guard is enabled. This mirrors the
     * relationLoaded() pattern already used by isUserEligible(): use the loaded
     * relation when it is available, otherwise ask the database directly.
     */
    public function creatorUnitId(): ?int
    {
        if ($this->relationLoaded('creator')) {
            return $this->creator?->unit_id;
        }

        $unitId = $this->creator()->value('unit_id');

        return $unitId === null ? null : (int) $unitId;
    }

    /**
     * Determine whether the given user is a primary organizer of this agenda
     * (Administrator, agenda creator, or Admin Unit belonging to the creator's unit).
     */
    public function isOrganizer(User $user): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        if ((int) $this->created_by === (int) $user->getKey()) {
            return true;
        }

        if ($user->isAdmin() && $user->unit_id !== null) {
            $creatorUnitId = $this->creatorUnitId();

            return $creatorUnitId !== null && (int) $creatorUnitId === (int) $user->unit_id;
        }

        return false;
    }

    /**
     * Check if a specific user is eligible to attend this agenda.
     */
    public function isUserEligible(User $user): bool
    {
        // Administrator has global oversight and can attend any agenda across all units
        if ($user->isAdministrator()) {
            return true;
        }

        if ($this->target_type === 'all_units' || $this->is_all_units) {
            return true;
        }

        // Penugasan Individu: Pemimpin Rapat dan Notulis (termasuk fallback ke pembuat agenda bila belum didelegasikan) selalu memenuhi syarat hadir
        $effectivePimpinanId = $this->effectivePimpinanId();
        $effectiveNotulisId = $this->effectiveNotulisId();
        if (
            ($effectivePimpinanId !== null && $effectivePimpinanId === (int) $user->id) ||
            ($effectiveNotulisId !== null && $effectiveNotulisId === (int) $user->id)
        ) {
            return true;
        }

        // Sasaran explicit ASN (baik pada mode selected_users maupun peserta tambahan pada selected_units)
        $isExplicitlyInvited = $this->relationLoaded('invitedUsers')
            ? $this->invitedUsers->contains('id', $user->id)
            : ($this->exists ? $this->invitedUsers()->where('users.id', $user->id)->exists() : false);

        if ($isExplicitlyInvited) {
            return true;
        }

        // Jika sasaran eksklusif adalah ASN tertentu
        if ($this->target_type === 'selected_users') {
            return false;
        }

        if (! $user->unit_id) {
            return false;
        }

        if ($this->relationLoaded('units')) {
            return $this->units->contains('id', $user->unit_id);
        }

        return $this->units()->where('units.id', $user->unit_id)->exists();
    }

    /**
     * Check if a user has already checked in.
     */
    public function hasUserAttended(User $user): bool
    {
        if ($this->relationLoaded('attendances')) {
            return $this->attendances->contains('user_id', $user->id);
        }

        return $this->attendances()->where('user_id', $user->id)->exists();
    }

    /**
     * Determine whether the agenda already has recorded attendee attendances.
     */
    public function hasAttendances(): bool
    {
        if (isset($this->attendances_count)) {
            return $this->attendances_count > 0;
        }

        if ($this->relationLoaded('attendances')) {
            return $this->attendances->isNotEmpty();
        }

        return $this->attendances()->exists();
    }

    /**
     * Insert zero-width space (\u{200B}) into unbroken words longer than threshold (e.g., URLs, hashes)
     * to ensure proper wrapping and prevent margin overflow in Web Preview, PDF, and Word exports.
     * Safely preserves HTML tags, tag attributes, and entities.
     */
    public static function wrapLongWordsWithZeroWidthSpace(?string $html, int $threshold = 30): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        $zwsp = "\u{200B}";

        // Split HTML by tags to isolate text nodes from tags/attributes
        $parts = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }

        foreach ($parts as $i => $part) {
            // Even indices are text nodes; odd indices are HTML tags
            if ($i % 2 === 0 && $part !== '') {
                // Split text node by HTML entities so entities like &nbsp; are not corrupted
                $entityParts = preg_split('/(&[a-zA-Z0-9#]+;)/u', $part, -1, PREG_SPLIT_DELIM_CAPTURE);
                if ($entityParts !== false) {
                    foreach ($entityParts as $j => $entityPart) {
                        // Even indices are raw text; odd indices are entities
                        if ($j % 2 === 0 && $entityPart !== '') {
                            $entityParts[$j] = preg_replace_callback('/([^\s]{'.$threshold.'})/u', function ($m) use ($zwsp) {
                                return $m[1].$zwsp;
                            }, $entityPart);
                        }
                    }
                    $parts[$i] = implode('', $entityParts);
                }
            }
        }

        return implode('', $parts);
    }

    /**
     * Get the formatted notulensi, sanitised for safe raw rendering.
     *
     * Sanitising lives here, in the accessor, rather than in a FormRequest. An
     * accessor is the choke point every read path goes through — a seeder, an
     * import, a future endpoint, or a row that predates the current validation
     * rules. Sanitising on write meant any of those could store markup that the
     * template then emitted through {!! !!} unfiltered.
     */
    public function getFormattedNotulensiAttribute(): ?string
    {
        return self::renderSafeRichText($this->notulensi);
    }

    /**
     * Get the formatted kesimpulan, sanitised for safe raw rendering.
     */
    public function getFormattedKesimpulanAttribute(): ?string
    {
        return self::renderSafeRichText($this->kesimpulan);
    }

    /**
     * Shared render path for both rich-text fields.
     */
    private static function renderSafeRichText(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        // Legacy rows may hold plain text rather than markup.
        if ($raw === strip_tags($raw)) {
            return self::wrapLongWordsWithZeroWidthSpace(nl2br(e($raw)));
        }

        $safe = Html::sanitize($raw);

        return $safe === null ? null : self::wrapLongWordsWithZeroWidthSpace($safe);
    }

    /**
     * Label dan warna badge untuk status agenda.
     *
     * consolidated here after the same match() block was duplicated across five
     * templates with three different results. staff_show.blade.php in particular
     * had no 'cancelled' case, so a cancelled meeting rendered in neutral grey —
     * the most safety-critical status to communicate was the one hardest to spot.
     *
     * @return array{label: string, class: string}
     */
    public function getStatusMetaAttribute(): array
    {
        return match ($this->status) {
            'ongoing' => [
                'label' => 'Sedang Berlangsung (Presensi Dibuka)',
                'class' => 'bg-amber-400 text-slate-950 font-bold',
            ],
            'completed' => [
                'label' => 'Selesai (Presensi Ditutup)',
                'class' => 'bg-emerald-400 text-slate-950 font-bold',
            ],
            'draft' => [
                'label' => 'Konsep',
                'class' => 'bg-slate-800 text-slate-200 border border-slate-700',
            ],
            'cancelled' => [
                'label' => 'Dibatalkan',
                'class' => 'bg-rose-400 text-slate-950 font-bold',
            ],
            default => [
                'label' => 'Terjadwal',
                'class' => 'bg-slate-800 text-white border border-slate-700 font-bold',
            ],
        };
    }

    /**
     * Status badge in the light card palette used by list and dashboard views.
     *
     * Kept alongside status_meta so both surfaces stay in step. The card variant
     * previously had a 'cancelled' label with no matching colour arm, which meant
     * a cancelled meeting showed the word "Dibatalkan" on a neutral grey chip.
     *
     * @return array{label: string, class: string}
     */
    public function getStatusMetaSoftAttribute(): array
    {
        if ($this->is_overdue) {
            return [
                'label' => 'Terlewat',
                'class' => 'bg-amber-50 text-amber-800 border-amber-300 font-semibold',
            ];
        }

        return match ($this->status) {
            'ongoing' => [
                'label' => 'Sedang Berlangsung',
                'class' => 'bg-emerald-50 text-emerald-800 border-emerald-300 font-semibold',
            ],
            'completed' => [
                'label' => 'Selesai',
                'class' => 'bg-slate-100 text-slate-700 border-slate-300 font-medium',
            ],
            'draft' => [
                'label' => 'Konsep',
                'class' => 'bg-slate-100 text-slate-600 border-slate-300 font-medium',
            ],
            'cancelled' => [
                'label' => 'Dibatalkan',
                'class' => 'bg-rose-50 text-rose-800 border-rose-300 font-medium',
            ],
            default => [
                'label' => 'Terjadwal',
                'class' => 'bg-blue-50 text-blue-800 border-blue-200 font-medium',
            ],
        };
    }

    /**
     * Format rentang waktu kedinasan (contoh: "09:00 - 11:00 WIB" atau "09:00 WIB s.d. Selesai").
     */
    public function getRentangWaktuAttribute(): string
    {
        if (! $this->waktu_mulai) {
            return '-';
        }

        $mulai = $this->waktu_mulai->format('H:i');

        if ($this->waktu_selesai) {
            return $mulai.' - '.$this->waktu_selesai->format('H:i').' WIB';
        }

        return $mulai.' WIB s.d. Selesai';
    }

    /**
     * Format jadwal lengkap dengan hari dan tanggal (contoh: "Selasa, 15 Sep 2026 • 09:00 - 11:00 WIB").
     */
    public function getJadwalLengkapAttribute(): string
    {
        if (! $this->waktu_mulai) {
            return '-';
        }

        $tanggal = $this->waktu_mulai->translatedFormat('l, d M Y');

        return $tanggal.' • '.$this->rentang_waktu;
    }

    /**
     * Format deskripsi pelaksanaan rapat kedinasan untuk tampilan tanda terima & tiket presensi.
     */
    public function getFormatKedinasanAttribute(): string
    {
        $ruang = $this->lokasi_ruang ? trim($this->lokasi_ruang) : 'Ruang Rapat LLDIKTI';

        return match ($this->tipe_rapat) {
            'hybrid' => "Hybrid (Luring di {$ruang} & Daring via Tautan Virtual)",
            'offline' => "Luring di {$ruang}",
            'online' => $this->link_meeting ? "Daring via Tautan Virtual ({$this->link_meeting})" : 'Daring via Tautan Virtual',
            default => "Luring di {$ruang}",
        };
    }

    /**
     * Effective meeting leader (designated pimpinan or fallback to creator).
     */
    public function getEffectivePimpinanAttribute(): ?User
    {
        return $this->pimpinan ?? $this->creator;
    }

    /**
     * Effective minute taker (designated notulis or fallback to creator).
     */
    public function getEffectiveNotulisAttribute(): ?User
    {
        return $this->notulis ?? $this->creator;
    }

    /**
     * Leader's full name.
     */
    public function getNamaPimpinanAttribute(): string
    {
        return $this->effective_pimpinan?->name ?? 'Pimpinan Rapat';
    }

    /**
     * Leader's NIP.
     */
    public function getNipPimpinanAttribute(): string
    {
        return $this->effective_pimpinan?->nip ?? '-';
    }

    /**
     * Minute taker's full name.
     */
    public function getNamaNotulisAttribute(): string
    {
        return $this->effective_notulis?->name ?? 'Notulis Rapat';
    }

    /**
     * Minute taker's NIP.
     */
    public function getNipNotulisAttribute(): string
    {
        return $this->effective_notulis?->nip ?? '-';
    }

    /**
     * Attendance record of the effective pimpinan.
     */
    public function getPimpinanAttendanceAttribute(): ?Attendance
    {
        $pimpinanId = $this->effective_pimpinan?->id;
        if (! $pimpinanId) {
            return null;
        }

        if ($this->relationLoaded('attendances')) {
            return $this->attendances->firstWhere('user_id', $pimpinanId);
        }

        return $this->attendances()->where('user_id', $pimpinanId)->first();
    }

    /**
     * Attendance record of the effective notulis.
     */
    public function getNotulisAttendanceAttribute(): ?Attendance
    {
        $notulisId = $this->effective_notulis?->id;
        if (! $notulisId) {
            return null;
        }

        if ($this->relationLoaded('attendances')) {
            return $this->attendances->firstWhere('user_id', $notulisId);
        }

        return $this->attendances()->where('user_id', $notulisId)->first();
    }

    public const DEFAULT_REPORT_ALAMAT_KONTAK = "Jalan Khatib Sulaiman Padang 25137\nTelepon (0751) 70567376\nLaman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id";

    public const DEFAULT_REPORT_PENUTUP = 'Demikian Berita Acara ini dibuat dengan sesungguhnya untuk dapat dipergunakan sebagaimana mestinya.';

    /**
     * Build the default formal opening paragraph for Berita Acara.
     */
    public function buildDefaultOpeningBa(): string
    {
        $hariTanggal = $this->waktu_mulai
            ? $this->waktu_mulai->translatedFormat('l, d F Y')
            : now()->translatedFormat('l, d F Y');
        $waktu = $this->waktu_mulai
            ? $this->waktu_mulai->format('H:i').($this->waktu_selesai ? ' s.d. '.$this->waktu_selesai->format('H:i').' WIB' : ' WIB s.d. Selesai')
            : '-';
        $tempat = $this->lokasi_ruang ?: 'Daring (Online Meeting)';

        return "Pada hari ini {$hariTanggal}, pukul {$waktu}, bertempat di {$tempat}, telah dilaksanakan rapat {$this->judul_rapat} yang dihadiri oleh peserta sebagaimana tercantum pada Daftar Hadir terlampir.";
    }

    /**
     * Get system default report configuration for this agenda.
     *
     * @return array<string,mixed>
     */
    public function getDefaultReportConfig(): array
    {
        $defaultDasarSurat = trim((string) ($this->surat_edaran_config['nomor_surat'] ?? ''));

        return [
            // Header
            'show_kop' => true,
            'show_logo' => true,
            'custom_logo_path' => null,
            'instansi_induk' => "KEMENTERIAN PENDIDIKAN TINGGI,\nSAINS, DAN TEKNOLOGI",
            'instansi_pelaksana' => 'LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X',
            'alamat_kontak' => self::DEFAULT_REPORT_ALAMAT_KONTAK,
            'document_title' => 'BERITA ACARA DAN DAFTAR HADIR RAPAT',
            'show_document_number' => true,
            'document_number' => 'BA-RAPAT/'.($this->waktu_mulai ? $this->waktu_mulai->format('Y') : date('Y')).'/'.str_pad($this->id, 4, '0', STR_PAD_LEFT),

            // Content
            'show_meeting_info' => true,
            'custom_agenda_title' => $this->judul_rapat,
            'custom_location' => $this->lokasi_ruang ?? 'Daring (Online Meeting)',
            'show_dasar_surat' => false,
            'dasar_surat' => $defaultDasarSurat,
            'show_opening_ba' => true,
            'opening_ba' => $this->buildDefaultOpeningBa(),
            'show_attendees' => true,
            'show_nip' => true,
            'show_unit' => true,
            'show_attendance_time' => true,
            'show_selfie_photos' => true,
            'show_attendee_signatures' => true,
            'show_notulensi' => true,
            'show_kesimpulan' => true,
            'show_closing_ba' => true,
            'penutup' => self::DEFAULT_REPORT_PENUTUP,
            'show_documentation' => true,

            // Footer
            'signing_city' => 'Padang',
            'signing_date' => $this->waktu_mulai ? $this->waktu_mulai->translatedFormat('d F Y') : now()->translatedFormat('d F Y'),
            'signer1_prefix' => 'Mengetahui,',
            'signer1_role' => 'Pemimpin Rapat',
            'signer1_name' => $this->nama_pimpinan,
            'signer1_nip' => ($this->nip_pimpinan && $this->nip_pimpinan !== '-') ? $this->nip_pimpinan : '-',
            'show_signer1_signature' => true,
            'signer2_role' => 'Notulis Rapat',
            'signer2_name' => $this->nama_notulis,
            'signer2_nip' => ($this->nip_notulis && $this->nip_notulis !== '-') ? $this->nip_notulis : '-',
            'show_signer2_signature' => true,
            'show_signer3' => false,
            'signer3_prefix' => '',
            'signer3_role' => 'Kepala Lembaga Layanan Pendidikan Tinggi Wilayah X',
            'signer3_name' => '',
            'signer3_nip' => '-',
            'signer3_user_id' => null,
            'show_signer3_signature' => false,
            'show_tembusan' => false,
            'tembusan' => '',
            'show_footer_note' => false,
            // Kosong secara sengaja. Dokumen ini tidak lagi mencantumkan
            // kalimat resmi SIPERAPAT maupun stempel waktu cetak;-petugas
            // menuliskan catatannya sendiri bila memang diperlukan.
            'footer_note' => '',
        ];
    }

    /**
     * Get resolved report configuration, merging stored config with defaults.
     */
    public function getResolvedReportConfigAttribute(): array
    {
        $defaults = $this->getDefaultReportConfig();
        $stored = is_array($this->report_config) ? $this->report_config : [];

        $resolved = array_replace($defaults, $stored);

        if (trim((string) ($resolved['instansi_induk'] ?? '')) === 'KEMENTERIAN PENDIDIKAN TINGGI, SAINS, DAN TEKNOLOGI') {
            $resolved['instansi_induk'] = $defaults['instansi_induk'];
        }

        if (trim((string) ($resolved['instansi_pelaksana'] ?? '')) === 'LEMBAGA LAYANAN PENDIDIKAN TINGGI (LLDIKTI) WILAYAH X') {
            $resolved['instansi_pelaksana'] = $defaults['instansi_pelaksana'];
        }

        $alamatStored = trim((string) ($resolved['alamat_kontak'] ?? ''));
        if (
            str_contains($alamatStored, 'lldikti10.kemdikbud.go.id')
            || (str_contains($alamatStored, 'Jalan Khatib Sulaiman') && ! str_contains($alamatStored, 'Laman') && ! str_contains($alamatStored, 'Pos-el'))
        ) {
            $resolved['alamat_kontak'] = $defaults['alamat_kontak'];
        }

        // Dynamically track active assigned leader and minute taker if roles were assigned
        if ($this->pimpinan_id && isset($stored['signer1_name'])) {
            if ($stored['signer1_name'] === $this->creator?->name || empty($stored['signer1_name'])) {
                $resolved['signer1_name'] = $this->nama_pimpinan;
                $resolved['signer1_nip'] = ($this->nip_pimpinan && $this->nip_pimpinan !== '-') ? $this->nip_pimpinan : '-';
            }
        }

        if ($this->notulis_id && isset($stored['signer2_name'])) {
            if ($stored['signer2_name'] === $this->creator?->name || empty($stored['signer2_name'])) {
                $resolved['signer2_name'] = $this->nama_notulis;
                $resolved['signer2_nip'] = ($this->nip_notulis && $this->nip_notulis !== '-') ? $this->nip_notulis : '-';
            }
        }

        return $resolved;
    }

    /**
     * Get public root-relative URL for surat edaran file if present.
     * Using root-relative path prevents CSP origin blocks caused by APP_URL / port differences.
     */
    public function getSuratEdaranUrlAttribute(): ?string
    {
        if (! $this->surat_edaran_path) {
            return null;
        }

        return '/storage/'.ltrim($this->surat_edaran_path, '/');
    }

    /**
     * Get lowercase extension of surat edaran file.
     */
    public function getSuratEdaranExtensionAttribute(): ?string
    {
        return $this->surat_edaran_path ? strtolower(pathinfo($this->surat_edaran_path, PATHINFO_EXTENSION)) : null;
    }

    /**
     * Determine if the attached surat edaran is a PDF document.
     */
    public function getIsSuratEdaranPdfAttribute(): bool
    {
        return $this->surat_edaran_extension === 'pdf';
    }

    /**
     * Determine if the attached surat edaran is an image format.
     */
    public function getIsSuratEdaranImageAttribute(): bool
    {
        return in_array($this->surat_edaran_extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true);
    }

    /**
     * Determine whether this agenda uses an in-app digital circular letter / invitation.
     */
    public function getIsSuratEdaranDigitalAttribute(): bool
    {
        return $this->surat_edaran_type === 'digital' || ! empty($this->surat_edaran_config) || ! empty($this->surat_edaran_content);
    }

    /**
     * Get system default configuration for digital surat edaran / undangan.
     *
     * @return array<string, mixed>
     */
    public function getDefaultSuratEdaranConfig(): array
    {
        $year = $this->waktu_mulai ? $this->waktu_mulai->format('Y') : date('Y');
        $defaultNumber = str_pad((string) ($this->id ?? 1), 4, '0', STR_PAD_LEFT) . '/LL10/KP/' . $year;
        $defaultDate = $this->waktu_mulai ? $this->waktu_mulai->translatedFormat('d F Y') : now()->translatedFormat('d F Y');

        // Sasaran peserta default
        $defaultTujuan = 'Pimpinan Unit Kerja dan Seluruh Pegawai ASN di Lingkungan LLDIKTI Wilayah X';
        if ($this->target_type === 'selected_units') {
            $unitNames = $this->relationLoaded('units') ? $this->units->pluck('nama_unit')->join(', ') : '';
            $defaultTujuan = $unitNames ? "Pimpinan dan Pegawai pada Unit Kerja: {$unitNames}" : 'Pimpinan dan Pegawai Unit Kerja Terpilih';
        } elseif ($this->target_type === 'selected_users') {
            $userNames = $this->relationLoaded('invitedUsers') ? $this->invitedUsers->pluck('name')->join(', ') : '';
            $defaultTujuan = $userNames ? "Pegawai ASN Terundang: {$userNames}" : 'Pegawai ASN Terdaftar pada Lampiran';
        }

        // Default Daftar Undangan untuk Lampiran Halaman 2
        $defaultLampiranList = '<ol style="margin: 0; padding-left: 18pt;"><li>Seluruh Ketua Tim Kerja di Lingkungan LLDIKTI Wilayah X</li><li>Seluruh Pegawai ASN di Lingkungan LLDIKTI Wilayah X</li></ol>';
        if ($this->target_type === 'selected_units' && $this->relationLoaded('units') && $this->units->isNotEmpty()) {
            $items = $this->units->map(fn ($u) => '<li>' . e($u->nama_unit) . '</li>')->join('');
            $defaultLampiranList = '<ol style="margin: 0; padding-left: 18pt;">' . $items . '</ol>';
        } elseif ($this->target_type === 'selected_users' && $this->relationLoaded('invitedUsers') && $this->invitedUsers->isNotEmpty()) {
            $items = $this->invitedUsers->map(fn ($u) => '<li>' . e($u->name) . ($u->nip ? ' (NIP ' . e($u->nip) . ')' : '') . '</li>')->join('');
            $defaultLampiranList = '<ol style="margin: 0; padding-left: 18pt;">' . $items . '</ol>';
        }

        return [
            'template_type' => 'undangan', // 'undangan' or 'edaran'
            'show_kop' => true,
            'show_logo' => true,
            'custom_logo_path' => null,
            'instansi_induk' => "KEMENTERIAN PENDIDIKAN TINGGI,\nSAINS, DAN TEKNOLOGI",
            'instansi_pelaksana' => 'LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X',
            'alamat_kontak' => "Jalan Khatib Sulaiman Padang 25137\nTelepon (0751) 70567376\nLaman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id",
            'nomor_surat' => $defaultNumber,
            'sifat' => 'Biasa',
            'lampiran' => '-',
            'perihal' => 'Undangan Rapat ' . ($this->judul_rapat ?? 'Koordinasi Kedinasan'),
            'tempat_surat' => 'Padang',
            'tanggal_surat' => $defaultDate,
            'tujuan_surat' => $defaultTujuan,
            'pembuka' => 'Dalam rangka pelaksanaan program kerja dan koordinasi pelaksanaan tugas kedinasan, dengan hormat kami mengharapkan kehadiran Bapak/Ibu pada',
            'catatan' => '',
            'penutup' => 'Atas perhatian dan kerja sama yang baik, kami ucapkan terima kasih.',
            'signer_role' => 'Kepala',
            'signer_name' => 'Afdalisma',
            'signer_nip' => '197012051992032002',
            'signature_mode' => 'blank',
            'show_signature' => false,
            'hari_tanggal_text' => '',
            'pukul_text' => '',
            'tempat_text' => '',
            'acara_text' => '',
            'tembusan' => "1. Sekretaris Direktorat Jenderal Pendidikan Tinggi, Sains, dan Teknologi\n2. Pertinggal",
            'show_lampiran' => false,
            'lampiran_title' => 'Daftar Undangan',
            'lampiran_content' => $defaultLampiranList,
        ];
    }

    /**
     * Get resolved digital circular configuration, merging stored config with defaults.
     *
     * @return array<string, mixed>
     */
    public function getResolvedSuratEdaranConfigAttribute(): array
    {
        $defaults = $this->getDefaultSuratEdaranConfig();
        $stored = is_array($this->surat_edaran_config) ? $this->surat_edaran_config : [];

        $resolved = array_replace($defaults, $stored);

        // Normalisasi nilai legacy lama agar otomatis mengikuti standar Template_Surat_Undangan.docx
        if (($resolved['instansi_induk'] ?? '') === 'KEMENTERIAN PENDIDIKAN TINGGI, SAINS, DAN TEKNOLOGI') {
            $resolved['instansi_induk'] = $defaults['instansi_induk'];
        }
        if (($resolved['instansi_pelaksana'] ?? '') === 'LEMBAGA LAYANAN PENDIDIKAN TINGGI (LLDIKTI) WILAYAH X') {
            $resolved['instansi_pelaksana'] = $defaults['instansi_pelaksana'];
        }
        $alamatSuratStored = trim((string) ($resolved['alamat_kontak'] ?? ''));
        if (
            str_contains($alamatSuratStored, 'lldikti10.kemdikbud.go.id')
            || (str_contains($alamatSuratStored, 'Jalan Khatib Sulaiman') && ! str_contains($alamatSuratStored, 'Laman') && ! str_contains($alamatSuratStored, 'Pos-el'))
        ) {
            $resolved['alamat_kontak'] = $defaults['alamat_kontak'];
        }
        if (($resolved['signer_role'] ?? '') === 'Kepala Lembaga Layanan Pendidikan Tinggi Wilayah X') {
            $resolved['signer_role'] = 'Kepala';
        }
        if (($resolved['signer_name'] ?? '') === 'Afdalisma, S.H., M.Pd.') {
            $resolved['signer_name'] = 'Afdalisma';
        }
        if (($resolved['signer_nip'] ?? '') === '196909281994032001' || ($resolved['signer_nip'] ?? '') === '-') {
            $resolved['signer_nip'] = '197012051992032002';
        }

        if (! array_key_exists('signature_mode', $stored)) {
            $resolved['signature_mode'] = ! empty($stored['show_signature']) ? 'stamp' : 'blank';
        } elseif (! in_array($resolved['signature_mode'], ['blank', 'stamp', 'tte_placeholder'], true)) {
            $resolved['signature_mode'] = 'blank';
        }
        $resolved['show_signature'] = $resolved['signature_mode'] !== 'blank';

        if (trim((string) ($resolved['lampiran_title'] ?? '')) === '') {
            $resolved['lampiran_title'] = 'Daftar Undangan';
        }

        return $resolved;
    }

    /**
     * Human-readable label for target participant scope.
     */
    public function getTargetLabelAttribute(): string
    {
        return match ($this->target_type) {
            'all_units' => 'Seluruh Unit LLDIKTI (Pleno)',
            'selected_users' => 'Khusus ASN Tertentu',
            'selected_units' => 'Unit Kerja Tertentu',
            default => $this->is_all_units ? 'Seluruh Unit LLDIKTI (Pleno)' : 'Unit Kerja Tertentu',
        };
    }

    /**
     * Set the preloaded `total_invited` count for this agenda instance.
     */
    public function setPreloadedTotalInvited(?int $count): void
    {
        $this->preloadedTotalInvited = $count;
    }

    /**
     * Whether `total_invited` has already been preloaded for this instance.
     */
    public function hasPreloadedTotalInvited(): bool
    {
        return $this->preloadedTotalInvited !== null;
    }

    /**
     * Precompute `total_invited` across a collection of agendas using at most 3 aggregate queries.
     *
     * @param  Collection<int, Agenda>  $agendas
     */
    public static function preloadTotalInvited(Collection $agendas): void
    {
        $items = $agendas->filter(fn ($agenda): bool => $agenda instanceof self)->values();
        if ($items->isEmpty()) {
            return;
        }

        $allUnitsAgendas = [];
        $selectedUserAgendas = [];
        $selectedUnitAgendas = [];

        foreach ($items as $agenda) {
            if ($agenda->target_type === 'all_units' || $agenda->is_all_units) {
                $allUnitsAgendas[] = $agenda;
            } elseif ($agenda->target_type === 'selected_users') {
                $selectedUserAgendas[] = $agenda;
            } else {
                $selectedUnitAgendas[] = $agenda;
            }
        }

        if ($allUnitsAgendas !== []) {
            $activeUserCount = User::where('is_active', true)->count();
            $allUnitsAgendaIds = array_map(fn (self $agenda) => $agenda->id, $allUnitsAgendas);
            $allUnitsAttendedCounts = DB::table('attendances')
                ->join('users', 'users.id', '=', 'attendances.user_id')
                ->whereIn('attendances.agenda_id', $allUnitsAgendaIds)
                ->where('users.is_active', true)
                ->selectRaw('attendances.agenda_id, COUNT(DISTINCT attendances.user_id) AS cnt')
                ->groupBy('attendances.agenda_id')
                ->pluck('cnt', 'agenda_id');

            foreach ($allUnitsAgendas as $agenda) {
                $agenda->setPreloadedTotalInvited($activeUserCount);
                $agenda->setPreloadedInvitedAttended((int) ($allUnitsAttendedCounts[$agenda->id] ?? 0));
            }
        }

        if ($selectedUserAgendas !== []) {
            $selectedUserAgendaIds = array_map(fn (self $agenda) => $agenda->id, $selectedUserAgendas);

            $buildSelectedUserUnion = static function () use ($selectedUserAgendaIds) {
                $pivotSub = DB::table('agenda_users')
                    ->whereIn('agenda_id', $selectedUserAgendaIds)
                    ->select('agenda_id', 'user_id');

                $pimpinanSub = DB::table('agendas')
                    ->whereIn('id', $selectedUserAgendaIds)
                    ->whereRaw('COALESCE(pimpinan_id, created_by) IS NOT NULL')
                    ->selectRaw('id AS agenda_id, COALESCE(pimpinan_id, created_by) AS user_id');

                $notulisSub = DB::table('agendas')
                    ->whereIn('id', $selectedUserAgendaIds)
                    ->whereRaw('COALESCE(notulis_id, created_by) IS NOT NULL')
                    ->selectRaw('id AS agenda_id, COALESCE(notulis_id, created_by) AS user_id');

                return $pivotSub->unionAll($pimpinanSub)->unionAll($notulisSub);
            };

            $selectedUsersAttendedCounts = DB::table('attendances')
                ->joinSub($buildSelectedUserUnion(), 'eligible', function ($join) {
                    $join->on('eligible.agenda_id', '=', 'attendances.agenda_id')
                        ->on('eligible.user_id', '=', 'attendances.user_id');
                })
                ->selectRaw('attendances.agenda_id, COUNT(DISTINCT attendances.user_id) AS cnt')
                ->groupBy('attendances.agenda_id')
                ->pluck('cnt', 'agenda_id');

            $selectedUserCounts = DB::query()
                ->fromSub($buildSelectedUserUnion(), 'invited')
                ->join('users', 'users.id', '=', 'invited.user_id')
                ->where('users.is_active', true)
                ->groupBy('invited.agenda_id')
                ->selectRaw('invited.agenda_id, COUNT(DISTINCT users.id) AS invited_count')
                ->pluck('invited_count', 'invited.agenda_id');

            foreach ($selectedUserAgendas as $agenda) {
                $agenda->setPreloadedInvitedAttended((int) ($selectedUsersAttendedCounts[$agenda->id] ?? 0));
                $agenda->setPreloadedTotalInvited((int) ($selectedUserCounts[$agenda->id] ?? 0));
            }
        }

        if ($selectedUnitAgendas !== []) {
            $selectedUnitAgendaIds = array_map(fn (self $agenda) => $agenda->id, $selectedUnitAgendas);

            $buildSelectedUnitUnion = static function () use ($selectedUnitAgendaIds) {
                $unitUsersSub = DB::table('agenda_units')
                    ->join('users', 'users.unit_id', '=', 'agenda_units.unit_id')
                    ->where('users.is_active', true)
                    ->whereIn('agenda_units.agenda_id', $selectedUnitAgendaIds)
                    ->selectRaw('agenda_units.agenda_id, users.id AS user_id');

                $adHocSub = DB::table('agenda_users')
                    ->whereIn('agenda_id', $selectedUnitAgendaIds)
                    ->select('agenda_id', 'user_id');

                $pimpinanUnitSub = DB::table('agendas')
                    ->whereIn('id', $selectedUnitAgendaIds)
                    ->whereRaw('COALESCE(pimpinan_id, created_by) IS NOT NULL')
                    ->selectRaw('id AS agenda_id, COALESCE(pimpinan_id, created_by) AS user_id');

                $notulisUnitSub = DB::table('agendas')
                    ->whereIn('id', $selectedUnitAgendaIds)
                    ->whereRaw('COALESCE(notulis_id, created_by) IS NOT NULL')
                    ->selectRaw('id AS agenda_id, COALESCE(notulis_id, created_by) AS user_id');

                return $unitUsersSub
                    ->unionAll($adHocSub)
                    ->unionAll($pimpinanUnitSub)
                    ->unionAll($notulisUnitSub);
            };

            $selectedUnitsAttendedCounts = DB::table('attendances')
                ->joinSub($buildSelectedUnitUnion(), 'eligible', function ($join) {
                    $join->on('eligible.agenda_id', '=', 'attendances.agenda_id')
                        ->on('eligible.user_id', '=', 'attendances.user_id');
                })
                ->selectRaw('attendances.agenda_id, COUNT(DISTINCT attendances.user_id) AS cnt')
                ->groupBy('attendances.agenda_id')
                ->pluck('cnt', 'agenda_id');

            $selectedUnitCounts = DB::query()
                ->fromSub($buildSelectedUnitUnion(), 'invited')
                ->join('users', 'users.id', '=', 'invited.user_id')
                ->where('users.is_active', true)
                ->groupBy('invited.agenda_id')
                ->selectRaw('invited.agenda_id, COUNT(DISTINCT users.id) AS invited_count')
                ->pluck('invited_count', 'invited.agenda_id');

            foreach ($selectedUnitAgendas as $agenda) {
                $agenda->setPreloadedInvitedAttended((int) ($selectedUnitsAttendedCounts[$agenda->id] ?? 0));
                $agenda->setPreloadedTotalInvited((int) ($selectedUnitCounts[$agenda->id] ?? 0));
            }
        }
    }

    /**
     * Get total active civil servants (ASN) invited to this agenda.
     */
    public function getTotalInvitedAttribute(): int
    {
        if ($this->preloadedTotalInvited !== null) {
            return $this->preloadedTotalInvited;
        }

        if ($this->target_type === 'all_units' || $this->is_all_units) {
            return User::where('is_active', true)->count();
        }

        if ($this->target_type === 'selected_users') {
            $invitedIds = $this->relationLoaded('invitedUsers')
                ? $this->invitedUsers->pluck('id')->all()
                : $this->invitedUsers()->pluck('users.id')->all();

            if ($effectivePimpinanId = $this->effectivePimpinanId()) {
                $invitedIds[] = $effectivePimpinanId;
            }
            if ($effectiveNotulisId = $this->effectiveNotulisId()) {
                $invitedIds[] = $effectiveNotulisId;
            }

            $uniqueIds = array_values(array_unique(array_filter($invitedIds)));

            return empty($uniqueIds) ? 0 : User::where('is_active', true)->whereIn('id', $uniqueIds)->count();
        }

        $unitIds = $this->relationLoaded('units')
            ? $this->units->pluck('id')->all()
            : $this->units()->pluck('units.id')->all();

        $extraUserIds = $this->relationLoaded('invitedUsers')
            ? $this->invitedUsers->pluck('id')->all()
            : $this->invitedUsers()->pluck('users.id')->all();

        if ($effectivePimpinanId = $this->effectivePimpinanId()) {
            $extraUserIds[] = $effectivePimpinanId;
        }
        if ($effectiveNotulisId = $this->effectiveNotulisId()) {
            $extraUserIds[] = $effectiveNotulisId;
        }

        $uniqueExtraIds = array_values(array_unique(array_filter($extraUserIds)));

        if (empty($unitIds) && empty($uniqueExtraIds)) {
            return 0;
        }

        return User::where('is_active', true)
            ->where(function (Builder $q) use ($unitIds, $uniqueExtraIds) {
                if (! empty($unitIds)) {
                    $q->whereIn('unit_id', $unitIds);
                }
                if (! empty($uniqueExtraIds)) {
                    $method = empty($unitIds) ? 'whereIn' : 'orWhereIn';
                    $q->{$method}('id', $uniqueExtraIds);
                }
            })
            ->count();
    }

    /**
     * Get total attendances recorded for this agenda.
     */
    public function getTotalAttendedAttribute(): int
    {
        return (int) ($this->attendances_count ?? ($this->relationLoaded('attendances') ? $this->attendances->count() : $this->attendances()->count()));
    }

    public function effectivePimpinanId(): ?int
    {
        $id = $this->pimpinan_id ?? $this->created_by;

        return $id !== null ? (int) $id : null;
    }

    public function effectiveNotulisId(): ?int
    {
        $id = $this->notulis_id ?? $this->created_by;

        return $id !== null ? (int) $id : null;
    }

    /**
     * Scope agendas where the given user is genuinely eligible to attend (Opsi A).
     */
    public function scopeWhereUserEligible(Builder $query, User $user): Builder
    {
        $userId = (int) $user->id;
        $unitId = $user->unit_id;

        return $query->where(function (Builder $q) use ($userId, $unitId) {
            $q->where('is_all_units', true)
                ->orWhere('target_type', 'all_units')
                ->orWhere('pimpinan_id', $userId)
                ->orWhere(function (Builder $pq) use ($userId) {
                    $pq->whereNull('pimpinan_id')
                        ->where('created_by', $userId);
                })
                ->orWhere('notulis_id', $userId)
                ->orWhere(function (Builder $nq) use ($userId) {
                    $nq->whereNull('notulis_id')
                        ->where('created_by', $userId);
                })
                ->orWhereHas('invitedUsers', fn (Builder $iq) => $iq->where('users.id', $userId));

            if ($unitId) {
                $q->orWhere(function (Builder $uq) use ($unitId) {
                    $uq->where(function (Builder $tq) {
                        $tq->whereNull('target_type')
                            ->orWhere('target_type', 'selected_units');
                    })->whereHas('units', fn (Builder $u) => $u->where('units.id', $unitId));
                });
            }
        });
    }

    public function setPreloadedInvitedAttended(?int $count): void
    {
        $this->preloadedInvitedAttended = $count;
    }

    public function invitedAttendedCount(): int
    {
        if ($this->preloadedInvitedAttended !== null) {
            return $this->preloadedInvitedAttended;
        }

        if ($this->is_all_units || $this->target_type === 'all_units') {
            return (int) DB::table('attendances')
                ->join('users', 'users.id', '=', 'attendances.user_id')
                ->where('attendances.agenda_id', $this->id)
                ->where('users.is_active', true)
                ->distinct()
                ->count('attendances.user_id');
        }

        if ($this->target_type === 'selected_users') {
            $invitedIds = $this->relationLoaded('invitedUsers')
                ? $this->invitedUsers->pluck('id')->all()
                : $this->invitedUsers()->pluck('users.id')->all();

            if ($effectivePimpinanId = $this->effectivePimpinanId()) {
                $invitedIds[] = $effectivePimpinanId;
            }
            if ($effectiveNotulisId = $this->effectiveNotulisId()) {
                $invitedIds[] = $effectiveNotulisId;
            }

            $invitedIds = array_values(array_unique(array_map('intval', $invitedIds)));
            if ($invitedIds === []) {
                return 0;
            }

            return (int) DB::table('attendances')
                ->where('agenda_id', $this->id)
                ->whereIn('user_id', $invitedIds)
                ->distinct()
                ->count('user_id');
        }

        $unitIds = $this->relationLoaded('units')
            ? $this->units->pluck('id')->all()
            : $this->units()->pluck('units.id')->all();
        $extraUserIds = $this->relationLoaded('invitedUsers')
            ? $this->invitedUsers->pluck('id')->all()
            : $this->invitedUsers()->pluck('users.id')->all();

        if ($effectivePimpinanId = $this->effectivePimpinanId()) {
            $extraUserIds[] = $effectivePimpinanId;
        }
        if ($effectiveNotulisId = $this->effectiveNotulisId()) {
            $extraUserIds[] = $effectiveNotulisId;
        }

        $unitIds = array_values(array_unique(array_map('intval', $unitIds)));
        $extraUserIds = array_values(array_unique(array_map('intval', $extraUserIds)));

        if ($unitIds === [] && $extraUserIds === []) {
            return 0;
        }

        return (int) DB::table('attendances')
            ->join('users', 'users.id', '=', 'attendances.user_id')
            ->where('attendances.agenda_id', $this->id)
            ->where(function ($q) use ($unitIds, $extraUserIds) {
                if ($unitIds !== []) {
                    $q->where(function ($uq) use ($unitIds) {
                        $uq->where('users.is_active', true)
                            ->whereIn('users.unit_id', $unitIds);
                    });
                }
                if ($extraUserIds !== []) {
                    $q->orWhereIn('attendances.user_id', $extraUserIds);
                }
            })
            ->distinct()
            ->count('attendances.user_id');
    }

    /**
     * Get total invited attendees who have not yet checked in.
     */
    public function getUnattendedCountAttribute(): int
    {
        return max(0, $this->total_invited - $this->invitedAttendedCount());
    }

    /**
     * Get participation rate percentage (0.0 to 100.0).
     */
    public function getParticipationRateAttribute(): float
    {
        $invited = $this->total_invited;

        return $invited > 0 ? round(min(($this->invitedAttendedCount() / $invited) * 100, 100.0), 1) : 0.0;
    }

    /**
     * Formatted string of participation rate (e.g. "85.5%").
     */
    public function getParticipationRateLabelAttribute(): string
    {
        return "{$this->participation_rate}%";
    }

    /**
     * Official meeting document number (Nomor Berita Acara).
     */
    public function getNomorBaAttribute(): string
    {
        $config = $this->resolved_report_config;

        return (string) ($config['document_number'] ?? ('BA-RAPAT/'.($this->waktu_mulai ? $this->waktu_mulai->format('Y') : date('Y')).'/'.str_pad($this->id, 4, '0', STR_PAD_LEFT)));
    }

    /**
     * Get the format for database stored dates, with a resilient fallback if connection resolver is unset.
     */
    public function getDateFormat()
    {
        return $this->dateFormat ?: ($this->getConnectionResolver() ? parent::getDateFormat() : 'Y-m-d H:i:s');
    }

    /**
     * Convert a DateTime to a storable string, ensuring conversion to application timezone (Asia/Jakarta / WIB).
     *
     * Prevents UTC ISO-8601 strings (e.g. from mobile or REST API clients) from losing their offset
     * and drifting by 7 hours when saved into the database.
     */
    public function fromDateTime($value)
    {
        if (empty($value)) {
            return $value;
        }

        $date = $this->asDateTime($value);

        $appTimezone = (function_exists('config') && function_exists('app') && app()->bound('config'))
            ? config('app.timezone', 'Asia/Jakarta')
            : 'Asia/Jakarta';
        if ($date instanceof CarbonInterface) {
            $date = $date->copy()->setTimezone($appTimezone);
        }

        return $date->format($this->getDateFormat());
    }

    /**
     * Determine whether the agenda can transition to the given target status.
     */
    public function canTransitionTo(string $targetStatus): bool
    {
        if ($this->status === $targetStatus) {
            return true;
        }

        $allowed = self::ALLOWED_TRANSITIONS[$this->status] ?? [];

        return in_array($targetStatus, $allowed, true);
    }

    /**
     * List of target statuses allowed from current status.
     */
    public function getAllowedTransitionsAttribute(): array
    {
        return self::ALLOWED_TRANSITIONS[$this->status] ?? [];
    }

    /**
     * Effective end time for attendance and operational session,
     * including configured grace minutes tolerance.
     */
    public function getEffectiveEndAtAttribute(): Carbon
    {
        $graceMinutes = (int) (function_exists('config') && function_exists('app') && app()->bound('config') ? config('agenda.close_grace_minutes', 15) : 15);
        $baseEnd = $this->waktu_selesai ?? ($this->waktu_mulai ? $this->waktu_mulai->copy()->endOfDay() : now()->endOfDay());

        return $baseEnd->copy()->addMinutes($graceMinutes);
    }

    /**
     * Earliest start time when the meeting can be opened (status changed to ongoing).
     */
    public function getEarliestStartAtAttribute(): ?Carbon
    {
        if (! $this->waktu_mulai) {
            return null;
        }

        $startWindowMinutes = (int) (function_exists('config') && function_exists('app') && app()->bound('config') ? config('agenda.start_window_minutes', 15) : 15);

        return $this->waktu_mulai->copy()->subMinutes($startWindowMinutes);
    }

    /**
     * Whether the meeting can be started right now.
     * Must be scheduled, and current time must fall within the [earliest_start_at, effective_end_at] window.
     */
    public function getCanStartNowAttribute(): bool
    {
        if ($this->status !== 'scheduled' || ! $this->waktu_mulai) {
            return false;
        }

        $now = now();
        $earliest = $this->earliest_start_at;
        $effectiveEnd = $this->effective_end_at;

        return $now->gte($earliest) && $now->lte($effectiveEnd);
    }

    /**
     * Whether the scheduled meeting has passed its effective end time without ever being started.
     */
    public function getIsOverdueAttribute(): bool
    {
        if ($this->status !== 'scheduled') {
            return false;
        }

        return now()->gt($this->effective_end_at);
    }
}

