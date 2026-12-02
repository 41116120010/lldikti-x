<?php

namespace App\Http\Resources;

use App\Models\Agenda;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class AgendaResource extends JsonResource
{
    /**
     * Preload batch `total_invited` counts before transforming a list of agendas.
     *
     * @param  mixed  $resource
     * @return AnonymousResourceCollection
     */
    public static function collection($resource)
    {
        $items = $resource instanceof AbstractPaginator
            ? $resource->getCollection()
            : ($resource instanceof Collection ? $resource : collect($resource));

        $unpreloadedAgendas = $items
            ->filter(fn ($item): bool => $item instanceof Agenda && ! $item->hasPreloadedTotalInvited())
            ->values();

        if ($unpreloadedAgendas->isNotEmpty()) {
            Agenda::preloadTotalInvited($unpreloadedAgendas);
        }

        return parent::collection($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentUser = $request->user();
        $hasNotulensi = ! empty(trim(strip_tags((string) $this->notulensi)))
            || str_contains((string) $this->notulensi, '<img');
        $isEligible = $currentUser ? $this->isUserEligible($currentUser) : false;

        // Resolve the current user's attendance ONCE to avoid firing duplicate
        // EXISTS + SELECT queries per agenda when the attendances relation is unloaded.
        $myAttendance = null;
        if ($currentUser !== null) {
            $myAttendance = $this->relationLoaded('attendances')
                ? $this->attendances->firstWhere('user_id', $currentUser->id)
                : $this->attendances()->where('user_id', $currentUser->id)->first();
            $myAttendance?->setRelation('agenda', $this->resource);
        }
        $hasAttended = $myAttendance !== null;

        $isDetailContext = $this->relationLoaded('documentations')
            || $request->routeIs(
                'api.v1.agendas.show',
                'api.v1.agendas.store',
                'api.v1.agendas.update',
                'api.v1.agendas.notulen*',
                'api.v1.agendas.documentations.*',
                'api.v1.agendas.surat-edaran*',
                'api.v1.reports.agenda',
                'api.v1.reports.agenda.*',
                'api.v1.agendas.portal',
            );

        return [
            'id' => $this->id,
            'judul_rapat' => $this->judul_rapat,
            'slug' => $this->slug,
            'jenis_rapat' => $this->jenis_rapat,
            'tipe_rapat' => $this->tipe_rapat,
            'lokasi_ruang' => $this->lokasi_ruang,
            'link_meeting' => $this->link_meeting,
            'waktu_mulai' => $this->waktu_mulai?->toIso8601String(),
            'waktu_selesai' => $this->waktu_selesai?->toIso8601String(),
            'rentang_waktu' => $this->rentang_waktu,
            'jadwal_lengkap' => $this->jadwal_lengkap,
            'target_type' => $this->target_type ?? ($this->is_all_units ? 'all_units' : 'selected_units'),
            'target_label' => $this->target_label,
            'is_all_units' => (bool) $this->is_all_units,
            'status' => [
                'value' => $this->status,
                'label' => $this->status_meta['label'] ?? $this->status,
            ],
            'allowed_transitions' => $this->allowed_transitions,
            'can_start_now' => (bool) $this->can_start_now,
            'is_overdue' => (bool) $this->is_overdue,
            'earliest_start_at' => $this->earliest_start_at?->toIso8601String(),
            'effective_end_at' => $this->effective_end_at?->toIso8601String(),
            'surat_edaran' => [
                'type' => $this->surat_edaran_type ?? 'upload',
                'is_digital' => (bool) $this->is_surat_edaran_digital,
                'url' => $this->surat_edaran_path ? url('/storage/'.ltrim($this->surat_edaran_path, '/')) : ($this->is_surat_edaran_digital ? route('agendas.surat-edaran.pdf', $this->id) : null),
                'stream_url' => ($this->surat_edaran_path || $this->is_surat_edaran_digital) ? url("/api/v1/agendas/{$this->id}/surat-edaran") : null,
                'extension' => $this->is_surat_edaran_digital ? 'pdf' : $this->surat_edaran_extension,
                'is_pdf' => (bool) ($this->is_surat_edaran_pdf || $this->is_surat_edaran_digital),
                'is_image' => (bool) $this->is_surat_edaran_image,
            ],
            'creator' => new UserResource($this->whenLoaded('creator')),
            'pimpinan' => new UserResource($this->whenLoaded('pimpinan')),
            'notulis' => new UserResource($this->whenLoaded('notulis')),
            'nama_pimpinan' => $this->nama_pimpinan,
            'nama_notulis' => $this->nama_notulis,
            'units' => UnitResource::collection($this->whenLoaded('units')),
            'invited_users' => UserResource::collection($this->whenLoaded('invitedUsers')),
            'attendances_count' => $this->when(isset($this->attendances_count), (int) ($this->attendances_count ?? 0)),
            'is_eligible' => $isEligible,
            'has_attended' => $hasAttended,
            'my_attendance' => $this->when($currentUser !== null, fn () => $myAttendance ? new AttendanceResource($myAttendance) : null),
            'has_notulensi' => $hasNotulensi,
            'notulensi_html' => $this->when($isDetailContext, fn () => $this->formatted_notulensi),
            'kesimpulan_html' => $this->when($isDetailContext, fn () => $this->formatted_kesimpulan),
            'notulensi_raw' => $this->when($isDetailContext, fn () => $this->notulensi),
            'kesimpulan_raw' => $this->when($isDetailContext, fn () => $this->kesimpulan),
            'documentations' => DocumentationResource::collection($this->whenLoaded('documentations')),
            'attendances' => $this->whenLoaded('attendances', function () {
                $this->attendances->each(fn ($att) => $att->setRelation('agenda', $this->resource));

                return AttendanceResource::collection($this->attendances);
            }),
            'nomor_ba' => $this->nomor_ba,
            'total_invited' => $this->total_invited,
            'total_attended' => $this->total_attended,
            'unattended_count' => $this->unattended_count,
            'participation_rate' => $this->participation_rate,
            'participation_rate_label' => $this->participation_rate_label,
            'report_config' => $this->when(
                $this->relationLoaded('documentations') || $request->routeIs('api.v1.agendas.show', 'api.v1.agendas.notulen*', 'api.v1.reports.agenda'),
                fn () => $this->resolved_report_config
            ),
            'permissions' => $currentUser ? [
                'can_view_admin' => Gate::forUser($currentUser)->allows('view', $this->resource),
                'can_update' => Gate::forUser($currentUser)->allows('update', $this->resource),
                'can_delete' => Gate::forUser($currentUser)->allows('delete', $this->resource),
                'can_manage_status' => Gate::forUser($currentUser)->allows('manageStatus', $this->resource),
                'can_manage_minutes' => Gate::forUser($currentUser)->allows('manageMinutes', $this->resource),
                'can_manage_circular' => Gate::forUser($currentUser)->allows('manageCircular', $this->resource),
                'can_manage_participants' => Gate::forUser($currentUser)->allows('manageParticipants', $this->resource),
                'can_edit_target_scope' => $this->isOrganizer($currentUser),
                'can_attend' => $this->status === 'ongoing' && $isEligible && ! $hasAttended,
                'can_export' => Gate::forUser($currentUser)->allows('view', $this->resource),
            ] : null,
            'export_links' => [
                'pdf' => url("/api/v1/reports/agendas/{$this->id}/export/pdf"),
                'word' => url("/api/v1/reports/agendas/{$this->id}/export/word"),
                'csv' => url("/api/v1/reports/agendas/{$this->id}/export/csv"),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
