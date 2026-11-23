@extends('layouts.app')

@section('title', 'Rekap: ' . $agenda->judul_rapat)
@section('heading', 'Rekapitulasi Kehadiran & Dokumen Rapat')
@section('subtitle', 'Detail rekapitulasi kehadiran resmi, notulensi rapat, dokumen edaran, dan dokumentasi')

@section('content')
<style>
    .prose-gov table { width: 100%; border-collapse: collapse; margin: 0.75em 0; font-size: 0.8125rem; }
    .prose-gov th, .prose-gov td { border: 1px solid #cbd5e1; padding: 0.45rem 0.65rem; text-align: left; vertical-align: top; }
    .prose-gov th { background-color: #f1f5f9; font-weight: 700; color: #0f172a; }
    .prose-gov a { color: #1d4ed8; text-decoration: underline; }
    .prose-gov s, .prose-gov del, .prose-gov strike { text-decoration: line-through; color: #64748b; }
</style>
<div class="space-y-6">
    <!-- Top Hero Banner (Deep Navy Gov-Tech Pattern) -->
    <div class="bg-slate-950 text-white rounded-2xl p-6 sm:p-8 shadow-sm border border-slate-800 space-y-4">
        <!-- Top Row: Meeting Type & Status Badges -->
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs {{ $agenda->status_meta['class'] }}">
                {{ $agenda->status_meta['label'] }}
            </span>

            <span class="text-xs uppercase font-mono font-bold px-2.5 py-1 bg-slate-900 border border-slate-700 rounded-md text-slate-200">
                {{ $agenda->tipe_rapat }}
            </span>

            <span class="text-xs uppercase font-bold px-2.5 py-1 bg-slate-900 border border-slate-700 rounded-md text-slate-200">
                {{ $agenda->jenis_rapat }}
            </span>
        </div>

        <!-- Full Width Meeting Title: Never squeezed by action buttons -->
        <h1 class="text-xl sm:text-2xl font-extrabold text-white tracking-tight leading-snug">
            {{ $agenda->judul_rapat }}
        </h1>

        <!-- Metadata Row: Date, Location, Organizer -->
        <div class="flex flex-wrap items-center gap-y-2 gap-x-5 text-xs text-slate-300 font-medium">
            <div class="flex items-center gap-1.5">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>{{ $agenda->waktu_mulai->translatedFormat('l, d F Y') }} &bull; {{ $agenda->waktu_mulai->format('H:i') }} {{ $agenda->waktu_selesai ? '- ' . $agenda->waktu_selesai->format('H:i') . ' WIB' : 'WIB s.d. Selesai' }}</span>
            </div>

            <div class="flex items-center gap-1.5">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <span>{{ $agenda->lokasi_ruang ?? 'Daring / Ruang Virtual' }}</span>
            </div>

            <div class="flex items-center gap-1.5">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                <span>Penyelenggara: {{ $agenda->creator?->name ?? 'Penyelenggara Rapat' }} ({{ $agenda->creator?->unit?->kode_unit ?? 'Pusat' }})</span>
            </div>
        </div>

        <!-- Dedicated Action Toolbar (Full Width Bottom Bar) -->
        @php
            $reportsIndexUrl = route('admin.reports.index');
            $previousUrl = url()->previous();
            $reportsIndexPath = rtrim((string) parse_url($reportsIndexUrl, PHP_URL_PATH), '/');
            $previousPath = rtrim((string) parse_url($previousUrl, PHP_URL_PATH), '/');
            $previousHost = parse_url($previousUrl, PHP_URL_HOST);
            $safeBackUrl = ($previousUrl !== '' && ($previousHost === null || $previousHost === request()->getHost()) && $previousPath === $reportsIndexPath)
                ? $previousUrl
                : $reportsIndexUrl;
        @endphp
        <div class="pt-4 border-t border-slate-800/80 flex flex-wrap items-center justify-between gap-3">
            <!-- Left: Back Navigation to Reports Index -->
            <a href="{{ $safeBackUrl }}" class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-lg text-xs font-bold text-white bg-white/10 hover:bg-white/20 border border-white/20 transition">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                <span>Daftar Rekapitulasi</span>
            </a>

            <!-- Right: Action Controls (Exports & Agenda Management Shortcut) -->
            <div class="flex flex-wrap items-center gap-2.5">
                @can('manageMinutes', $agenda)
                    <a 
                        href="{{ route('admin.agendas.notulen', $agenda) }}" 
                        class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-lg text-xs font-bold text-slate-950 bg-amber-300 hover:bg-amber-400 transition shadow-sm"
                        title="Buka Pengolah Kata untuk menyusun notulensi dan menyesuaikan format dokumen"
                    >
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                        <span>Notulensi &amp; Format Dokumen</span>
                    </a>
                @endcan

                <!-- Direct Binary PDF Export Button -->
                <a 
                    href="{{ route('admin.reports.export.pdf', $agenda) }}" 
                    class="inline-flex items-center gap-2 px-3.5 py-2.5 min-h-[44px] rounded-lg text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 transition shadow-xs"
                    title="Unduh langsung berkas Berita Acara & Rekap Kehadiran PDF (.pdf)"
                >
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                    <span>Unduh PDF (.pdf)</span>
                </a>

                <!-- Word Export Button -->
                <a 
                    href="{{ route('admin.reports.export.word', $agenda) }}" 
                    class="inline-flex items-center gap-2 px-3.5 py-2.5 min-h-[44px] rounded-lg text-xs font-bold text-white bg-white/10 hover:bg-white/20 border border-white/20 transition shadow-xs"
                    title="Unduh Berita Acara Format Microsoft Word (.docx)"
                >
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><polyline points="8 13 12 17 16 13"/><line x1="12" y1="9" x2="12" y2="17"/></svg>
                    <span>Unduh Format Word (.docx)</span>
                </a>


                <!-- Switch to Agenda Management Page -->
                <a 
                    href="{{ route('admin.agendas.show', $agenda) }}" 
                    class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-lg text-xs font-bold text-slate-950 bg-white hover:bg-slate-100 transition shadow-sm"
                    title="Buka halaman kelola agenda rapat"
                >
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="4" rx="2" ry="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/></svg>
                    <span>Kelola Agenda</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Metadata Info Bar -->
    <div class="bg-white border border-slate-300 rounded-2xl shadow-xs">
        <div class="flex flex-wrap items-center divide-x divide-slate-200">
            <div class="px-5 py-3 text-xs">
                <div class="text-[10px] uppercase font-bold text-slate-500 font-mono">MPI No. / Kode</div>
                <div class="font-bold text-slate-900">{{ $agenda->slug }}</div>
            </div>
            <div class="px-5 py-3 text-xs">
                <div class="text-[10px] uppercase font-bold text-slate-500 font-mono">Penyelenggara</div>
                <div class="font-bold text-slate-900">{{ $agenda->creator?->name ?? 'Penyelenggara' }} ({{ $agenda->creator?->unit?->kode_unit ?? 'Pusat' }})</div>
            </div>
            <div class="px-5 py-3 text-xs">
                <div class="text-[10px] uppercase font-bold text-slate-500 font-mono">Pemimpin Rapat</div>
                <div class="font-bold text-slate-900 flex items-center gap-1.5">
                    <span>{{ $agenda->nama_pimpinan }}</span>
                    @if($agenda->pimpinan_id)
                        <span class="text-[10px] font-semibold text-blue-700 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200">Khusus</span>
                    @endif
                </div>
            </div>
            <div class="px-5 py-3 text-xs">
                <div class="text-[10px] uppercase font-bold text-slate-500 font-mono">Notulis Rapat</div>
                <div class="font-bold text-slate-900 flex items-center gap-1.5">
                    <span>{{ $agenda->nama_notulis }}</span>
                    @if($agenda->notulis_id)
                        <span class="text-[10px] font-semibold text-blue-700 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200">Khusus</span>
                    @endif
                </div>
            </div>
            <div class="px-5 py-3 text-xs">
                <div class="text-[10px] uppercase font-bold text-slate-500 font-mono">Total Kehadiran</div>
                <div class="font-bold text-slate-900 font-mono">{{ $attendances->total() }} Pegawai Hadir</div>
            </div>
        </div>
    </div>

    <!-- Online Meeting Link (if available) -->
    @if($agenda->link_meeting)
        <div class="p-4 bg-white border border-slate-300 rounded-xl flex items-center justify-between gap-4 shadow-xs">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-slate-900 text-white flex items-center justify-center shrink-0">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 8-6 4 6 4V8Z"/><rect width="14" height="12" x="2" y="6" rx="2"/></svg>
                </div>
                <div>
                    <div class="font-bold text-xs text-slate-900">Tautan Pertemuan Daring</div>
                    <div class="text-xs text-slate-700 font-medium truncate max-w-sm">{{ $agenda->link_meeting }}</div>
                </div>
            </div>
            <a href="{{ $agenda->link_meeting }}" target="_blank" class="button small text-xs shrink-0 font-bold">
                Buka Zoom / GMeet
            </a>
        </div>
    @endif

    <!-- Main 4-Column Grid: Left (1 col: Surat & Scope) + Right (3 cols: Notulensi Resmi) -->
    <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
        <!-- Left: Surat Edaran, Target Unit, & Status Partisipasi (1 col) -->
        <div class="space-y-6">
            <!-- Surat Edaran / Undangan Card -->
            @include('agendas.partials.surat_edaran_preview', ['agenda' => $agenda])

            <!-- Target Partisipan Unit Card -->
            <div class="panel">
                <div class="toolbar">
                    <h3 class="font-bold text-slate-900 text-sm">Target Partisipan Rapat</h3>
                </div>
                <div class="p-5">
                    @if($agenda->target_type === 'selected_users')
                        @php
                            $effectivePimpinanId = $agenda->effectivePimpinanId();
                            $effectiveNotulisId = $agenda->effectiveNotulisId();
                            $selectedUsersDisplay = collect($agenda->invitedUsers ?? [])
                                ->concat(array_filter([$agenda->effective_pimpinan, $agenda->effective_notulis]))
                                ->filter()
                                ->unique('id')
                                ->values();
                        @endphp
                        <div class="space-y-3">
                            <div class="p-3 bg-slate-100 border border-slate-300 rounded-xl text-xs text-slate-900 font-bold flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" class="text-slate-700 shrink-0"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                    <span>Khusus Pegawai ASN Tertentu</span>
                                </div>
                                <span class="px-2.5 py-0.5 rounded-md text-[11px] font-bold bg-white text-slate-900 border border-slate-300 shadow-2xs">
                                    {{ $selectedUsersDisplay->count() }} Pegawai
                                </span>
                            </div>
                            <div class="text-[11px] text-slate-600 font-semibold">Daftar Pegawai yang Diundang:</div>
                            <div class="grid grid-cols-1 gap-1.5 max-h-48 overflow-y-auto pr-1">
                                @forelse($selectedUsersDisplay as $u)
                                    @php
                                        $isPimpinan = $effectivePimpinanId !== null && (int) $u->id === $effectivePimpinanId;
                                        $isNotulis = $effectiveNotulisId !== null && (int) $u->id === $effectiveNotulisId;
                                    @endphp
                                    <div class="p-2 bg-slate-50 border border-slate-200 rounded-lg text-xs">
                                        <div class="font-bold text-slate-900 truncate flex items-center gap-1.5 flex-wrap">
                                            <span class="truncate">{{ $u->name }}</span>
                                            @if($isPimpinan)
                                                <span class="text-[10px] font-bold text-amber-900 bg-amber-100 border border-amber-200 px-1.5 py-0.5 rounded shrink-0">Pemimpin Rapat</span>
                                            @endif
                                            @if($isNotulis)
                                                <span class="text-[10px] font-bold text-emerald-900 bg-emerald-100 border border-emerald-200 px-1.5 py-0.5 rounded shrink-0">Notulis</span>
                                            @endif
                                        </div>
                                        <div class="text-[10px] text-slate-500 font-mono truncate">
                                            NIP: {{ $u->nip ?? '-' }} &bull; {{ $u->unit?->kode_unit ?? 'Pusat' }}
                                        </div>
                                    </div>
                                @empty
                                    <div class="text-xs text-slate-500 italic">Belum ada ASN yang ditugaskan.</div>
                                @endforelse
                            </div>
                        </div>
                    @elseif($agenda->is_all_units || $agenda->target_type === 'all_units')
                        <div class="p-3 bg-emerald-50 border border-emerald-300 rounded-xl text-xs text-emerald-950 font-bold flex items-center gap-2">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            <span>Terbuka untuk Seluruh Unit LLDIKTI</span>
                        </div>
                    @else
                        <div class="space-y-2">
                            <div class="text-xs text-slate-600 font-semibold mb-2">Hanya unit kerja berikut:</div>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach($agenda->units as $u)
                                    <span class="px-2.5 py-1 bg-slate-100 text-slate-900 font-bold text-xs rounded-md border border-slate-300">
                                        {{ $u->kode_unit }} — {{ $u->nama_unit }}
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Ringkasan Validasi Kehadiran Card -->
            <div class="panel p-5 space-y-3">
                <div class="toolbar p-0 pb-3 border-b border-slate-200">
                    <h3 class="font-bold text-slate-900 text-sm">Status Rekapitulasi</h3>
                </div>
                <div class="space-y-2 text-xs">
                    <div class="flex items-center justify-between">
                        <span class="text-slate-600 font-medium">Status Sesi:</span>
                        <span class="font-bold text-slate-950">{{ ucfirst($agenda->status) }}</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-600 font-medium">Presensi Tervalidasi:</span>
                        <span class="font-bold text-emerald-700 font-mono">{{ $attendances->total() }} Data</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-600 font-medium">Metode Verifikasi:</span>
                        <span class="font-bold text-slate-900">Selfie + TTD Digital</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right: Notulensi Rapat & Berita Acara Resmi (3 cols) -->
        <div class="lg:col-span-3 space-y-6">
            <div class="panel">
                <div class="toolbar">
                    <div class="flex items-center gap-2">
                        <svg class="text-slate-900" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/><line x1="16" x2="8" y1="17" y2="17"/></svg>
                        <h3 class="font-bold text-slate-900 text-sm">Notulensi Rapat</h3>
                    </div>

                    @can('manageMinutes', $agenda)
                        <a href="{{ route('admin.agendas.notulen', $agenda) }}" class="text-xs font-bold text-slate-900 hover:underline">
                            Edit Notulensi
                        </a>
                    @endcan
                </div>

                @php
                    $config = $agenda->resolved_report_config;
                @endphp
                <div class="p-6 space-y-5">
                    @if(($config['show_dasar_surat'] ?? false) && filled($config['dasar_surat'] ?? ''))
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-800">
                            <span class="font-bold text-slate-900">Dasar Surat:</span>
                            <span>{{ $config['dasar_surat'] }}</span>
                        </div>
                    @endif

                    @if(($config['show_opening_ba'] ?? true) && filled($config['opening_ba'] ?? ''))
                        <div class="rounded-xl border border-slate-200 bg-slate-50/70 px-4 py-3 text-xs text-slate-800 leading-relaxed">
                            {{ $config['opening_ba'] }}
                        </div>
                    @endif

                    <!-- Pembahasan -->
                    <div>
                        <h4 class="text-xs font-bold text-slate-900 mb-2 flex items-center gap-2">
                            <span class="w-5 h-5 rounded-full bg-slate-900 text-white flex items-center justify-center text-[10px] font-bold shrink-0">P</span>
                            Pembahasan Jalannya Rapat
                        </h4>
                        @if($agenda->notulensi)
                            <div class="text-xs text-slate-900 font-medium leading-relaxed pl-7 prose-gov">
                                {!! $agenda->formatted_notulensi !!}
                            </div>
                        @else
                            <p class="text-xs text-slate-600 italic pl-7">
                                Notulensi jalannya rapat belum diinput oleh pengelola rapat.
                            </p>
                        @endif
                    </div>

                    @if($agenda->notulensi)
                        <div class="border-t border-slate-200"></div>
                    @endif

                    <!-- Kesimpulan & Tindak Lanjut -->
                    <div>
                        <h4 class="text-xs font-bold text-slate-900 mb-2 flex items-center gap-2">
                            <span class="w-5 h-5 rounded-full bg-slate-900 text-white flex items-center justify-center text-[10px] font-bold shrink-0">K</span>
                            Kesimpulan, Keputusan & Rencana Tindak Lanjut (RTL)
                        </h4>
                        @if($agenda->kesimpulan)
                            <div class="text-xs text-slate-900 font-medium leading-relaxed pl-7 prose-gov">
                                {!! $agenda->formatted_kesimpulan !!}
                            </div>
                        @else
                            <p class="text-xs text-slate-600 italic pl-7">
                                Kesimpulan rapat belum diinput.
                            </p>
                        @endif
                    </div>

                    @if(($config['show_closing_ba'] ?? true) && filled($config['penutup'] ?? ''))
                        <div class="border-t border-slate-200"></div>

                        <!-- Penutup -->
                        <div>
                            <h4 class="text-xs font-bold text-slate-900 mb-2 flex items-center gap-2">
                                <span class="w-5 h-5 rounded-full bg-slate-900 text-white flex items-center justify-center shrink-0">
                                    <svg viewBox="0 0 24 24" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                </span>
                                Penutup
                            </h4>
                            <p class="text-xs text-slate-700 font-medium leading-relaxed pl-7">
                                {{ $config['penutup'] }}
                            </p>
                        </div>
                    @endif

                    @if(($config['show_tembusan'] ?? false) && filled($config['tembusan'] ?? ''))
                        <div class="border-t border-slate-200 pt-4 pl-7 text-xs text-slate-700">
                            <div class="font-bold text-slate-900 mb-1">Tembusan:</div>
                            <div class="leading-relaxed">{!! nl2br(e(trim((string) $config['tembusan']))) !!}</div>
                        </div>
                    @endif
                </div>

                <!-- Signature Verification Section -->
                @php
                    $pimpinanAtt = $agenda->pimpinan_attendance;
                    $notulisAtt = $agenda->notulis_attendance;
                    $showSigner3 = (bool) ($config['show_signer3'] ?? false);
                    $signer3Att = null;
                    if ($showSigner3 && ($config['show_signer3_signature'] ?? false) && !empty($config['signer3_user_id'])) {
                        $signer3Id = (int) $config['signer3_user_id'];
                        $signer3Att = $attendances->getCollection()->firstWhere('user_id', $signer3Id)
                            ?? ($agenda->relationLoaded('attendances') ? $agenda->attendances->firstWhere('user_id', $signer3Id) : null);
                        $signer3Att?->setRelation('agenda', $agenda);
                    }
                    $s1Prefix = trim((string) ($config['signer1_prefix'] ?? 'Mengetahui,'));
                    $s3Prefix = trim((string) ($config['signer3_prefix'] ?? ''));
                @endphp
                <div class="border-t border-slate-200 px-6 py-6">
                    <div class="grid grid-cols-1 {{ $showSigner3 ? 'sm:grid-cols-3 max-w-4xl' : 'sm:grid-cols-2 max-w-2xl' }} gap-8 mx-auto">
                        <div class="text-center space-y-4">
                            <div>
                                @if($s1Prefix !== '')
                                    <div class="text-[11px] text-slate-600">{{ $s1Prefix }}</div>
                                @endif
                                <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider font-mono">{{ $config['signer1_role'] ?? 'Pemimpin Rapat' }}</div>
                            </div>
                            <div class="h-16 flex items-center justify-center">
                                @if(($config['show_signer1_signature'] ?? true) && $pimpinanAtt && $pimpinanAtt->signature_path)
                                    @can('view', $pimpinanAtt)
                                        <img src="{{ route('attendances.signature', $pimpinanAtt) }}" alt="Tanda Tangan Pimpinan" class="h-14 max-w-[140px] object-contain">
                                    @else
                                        <x-biometric-privacy-badge variant="signature" label="Dilindungi Privasi" />
                                    @endcan
                                @else
                                    <div class="px-3 py-2 border border-dashed border-slate-300 rounded-lg bg-slate-50 text-[11px] text-slate-400 italic">
                                        Belum Mengisi Presensi
                                    </div>
                                @endif
                            </div>
                            <div class="border-t border-slate-300 pt-2 flex flex-col items-center text-center">
                                <table align="center" border="0" cellspacing="0" cellpadding="0" style="margin: 0 auto; border-collapse: collapse; border: none; text-align: left; display: inline-table;">
                                    <tr>
                                        <td style="border: none; padding: 0; text-align: left;">
                                            <div class="inline-block text-left space-y-0.5" style="display: block; text-align: left;">
                                                <div class="text-xs font-bold text-slate-900">{{ $config['signer1_name'] ?? $agenda->nama_pimpinan }}</div>
                                                @php $s1Nip = $config['signer1_nip'] ?? $agenda->nip_pimpinan; @endphp
                                                @if($s1Nip && $s1Nip !== '-')
                                                    <div class="text-[10px] text-slate-500 font-mono">NIP {{ $s1Nip }}</div>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                                @if($pimpinanAtt)
                                    <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200 mt-1.5">
                                        <svg viewBox="0 0 24 24" width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                        Tervalidasi Hadir ({{ $pimpinanAtt->signed_at->format('H:i') }} WIB)
                                    </span>
                                @endif
                            </div>
                        </div>

                        @if($showSigner3)
                        <div class="text-center space-y-4">
                            <div>
                                @if($s3Prefix !== '')
                                    <div class="text-[11px] text-slate-600">{{ $s3Prefix }}</div>
                                @endif
                                <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider font-mono">{{ $config['signer3_role'] ?? 'Kepala Lembaga Layanan Pendidikan Tinggi Wilayah X' }}</div>
                            </div>
                            <div class="h-16 flex items-center justify-center">
                                @if(($config['show_signer3_signature'] ?? false) && $signer3Att && $signer3Att->signature_path)
                                    @can('view', $signer3Att)
                                        <img src="{{ route('attendances.signature', $signer3Att) }}" alt="Tanda Tangan Penandatangan 3" class="h-14 max-w-[140px] object-contain">
                                    @else
                                        <x-biometric-privacy-badge variant="signature" label="Dilindungi Privasi" />
                                    @endcan
                                @else
                                    <div class="px-3 py-2 border border-dashed border-slate-300 rounded-lg bg-slate-50 text-[11px] text-slate-400 italic">
                                        Pengesahan Eksekutif
                                    </div>
                                @endif
                            </div>
                            <div class="border-t border-slate-300 pt-2 flex flex-col items-center text-center">
                                <table align="center" border="0" cellspacing="0" cellpadding="0" style="margin: 0 auto; border-collapse: collapse; border: none; text-align: left; display: inline-table;">
                                    <tr>
                                        <td style="border: none; padding: 0; text-align: left;">
                                            <div class="inline-block text-left space-y-0.5" style="display: block; text-align: left;">
                                                <div class="text-xs font-bold text-slate-900">{{ $config['signer3_name'] ?: '-' }}</div>
                                                @php $s3Nip = $config['signer3_nip'] ?? '-'; @endphp
                                                @if($s3Nip && $s3Nip !== '-')
                                                    <div class="text-[10px] text-slate-500 font-mono">NIP {{ $s3Nip }}</div>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                        @endif

                        <div class="text-center space-y-4">
                            <div>
                                <div class="text-[11px] text-slate-600">{{ $config['signing_city'] ?? 'Padang' }}, {{ $config['signing_date'] ?? now()->translatedFormat('d F Y') }}</div>
                                <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider font-mono">{{ $config['signer2_role'] ?? 'Notulis Rapat' }}</div>
                            </div>
                            <div class="h-16 flex items-center justify-center">
                                @if(($config['show_signer2_signature'] ?? true) && $notulisAtt && $notulisAtt->signature_path)
                                    @can('view', $notulisAtt)
                                        <img src="{{ route('attendances.signature', $notulisAtt) }}" alt="Tanda Tangan Notulis" class="h-14 max-w-[140px] object-contain">
                                    @else
                                        <x-biometric-privacy-badge variant="signature" label="Dilindungi Privasi" />
                                    @endcan
                                @else
                                    <div class="px-3 py-2 border border-dashed border-slate-300 rounded-lg bg-slate-50 text-[11px] text-slate-400 italic">
                                        Belum Mengisi Presensi
                                    </div>
                                @endif
                            </div>
                            <div class="border-t border-slate-300 pt-2 flex flex-col items-center text-center">
                                <table align="center" border="0" cellspacing="0" cellpadding="0" style="margin: 0 auto; border-collapse: collapse; border: none; text-align: left; display: inline-table;">
                                    <tr>
                                        <td style="border: none; padding: 0; text-align: left;">
                                            <div class="inline-block text-left space-y-0.5" style="display: block; text-align: left;">
                                                <div class="text-xs font-bold text-slate-900">{{ $config['signer2_name'] ?? $agenda->nama_notulis }}</div>
                                                @php $s2Nip = $config['signer2_nip'] ?? $agenda->nip_notulis; @endphp
                                                @if($s2Nip && $s2Nip !== '-')
                                                    <div class="text-[10px] text-slate-500 font-mono">NIP {{ $s2Nip }}</div>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                                @if($notulisAtt)
                                    <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200 mt-1.5">
                                        <svg viewBox="0 0 24 24" width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                        Tervalidasi Hadir ({{ $notulisAtt->signed_at->format('H:i') }} WIB)
                                    </span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Table of Attendees with Verified Media (Full Width Section) -->
    <div class="panel">
        <div class="toolbar">
            <div class="flex items-center gap-2">
                <svg class="text-slate-950" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                <h3 class="font-bold text-slate-950 text-sm">Daftar Kehadiran Pegawai &amp; Verifikasi Media Digital ({{ $attendances->total() }})</h3>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th class="w-12 text-center">No</th>
                        <th>Pegawai</th>
                        <th>Unit Kerja</th>
                        <th>Waktu Presensi</th>
                        <th class="text-center">Selfie Wajah</th>
                        <th class="text-center">Tanda Tangan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($attendances as $index => $att)
                        <tr class="hover:bg-slate-50 transition">
                            <td class="text-center text-xs text-slate-900 font-mono font-bold">{{ $attendances->firstItem() + $index }}</td>
                            <td>
                                <div class="font-bold text-slate-950 text-xs">{{ $att->user->name }}</div>
                                <div class="text-[10px] text-slate-600 font-mono font-medium">NIP: {{ $att->user->nip }}</div>
                            </td>
                            <td class="text-xs text-slate-800 font-medium">
                                {{ $att->user->unit?->kode_unit ?? 'Pusat' }} &bull; {{ $att->user->unit?->nama_unit ?? 'Tingkat Lembaga' }}
                            </td>
                            <td>
                                <div class="font-mono text-xs text-slate-950 font-bold">
                                    {{ $att->signed_at->format('H:i:s') }} WIB
                                </div>
                                <div class="text-[10px] text-slate-600 font-mono font-medium">IP: {{ $att->ip_address ?? '127.0.0.1' }}</div>
                            </td>
                            <td class="text-center">
                                @if($att->selfie_path)
                                    @can('view', $att)
                                        <button 
                                            type="button" 
                                            class="w-10 h-10 rounded-lg overflow-hidden border border-slate-300 hover:border-slate-800 hover:ring-2 hover:ring-slate-400 mx-auto shadow-xs block cursor-pointer transition"
                                            data-selfie-modal-trigger
                                            data-selfie-url="{{ route('attendances.selfie', $att) }}"
                                            data-user-name="{{ $att->user->name }}"
                                            data-user-nip="{{ $att->user->nip ?? '-' }}"
                                            data-unit-name="{{ $att->user->unit?->kode_unit ? $att->user->unit->kode_unit . ' — ' . $att->user->unit->nama_unit : 'Tingkat Lembaga' }}"
                                            data-signed-at="{{ $att->signed_at->format('d/m/Y H:i:s') }} WIB"
                                            data-ip-address="{{ $att->ip_address ?? '127.0.0.1' }}"
                                            title="Klik untuk memverifikasi & memperbesar Foto Selfie"
                                            aria-label="Verifikasi Foto Selfie {{ $att->user->name }}"
                                        >
                                            <img src="{{ route('attendances.selfie', $att) }}" alt="Foto selfie {{ $att->user->name }}" class="w-full h-full object-cover" loading="lazy" decoding="async">
                                        </button>
                                    @else
                                        <x-biometric-privacy-badge variant="avatar" />
                                    @endcan
                                @else
                                    <span class="text-[11px] text-slate-400 italic">Tanpa Foto</span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if($att->signature_path)
                                    @can('view', $att)
                                        <button 
                                            type="button" 
                                            class="w-16 h-10 rounded-lg overflow-hidden border border-slate-300 bg-white mx-auto shadow-xs flex items-center justify-center p-1 cursor-pointer hover:opacity-80 transition"
                                            data-preview-media="{{ route('attendances.signature', $att) }}"
                                            data-preview-title="Tanda Tangan: {{ $att->user->name }}"
                                            title="Klik untuk memperbesar Tanda Tangan"
                                        >
                                            <img src="{{ route('attendances.signature', $att) }}" alt="Tanda tangan {{ $att->user->name }}" class="max-w-full max-h-full object-contain" loading="lazy" decoding="async">
                                        </button>
                                    @else
                                        <x-biometric-privacy-badge variant="pill" label="Dilindungi Privasi" />
                                    @endcan
                                @else
                                    <span class="text-[11px] text-slate-400 italic">Tanpa TTD</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty-search py-10">
                                <p class="text-slate-700 font-bold text-xs">Belum ada data presensi yang masuk pada agenda rapat ini.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($attendances->hasPages())
            {{ $attendances->links() }}
        @endif
    </div>

    <!-- Dokumentasi Foto & Lampiran (Full Width Bottom Section, matching agendas/show) -->
    <div class="panel">
        <div class="toolbar">
            <div class="flex items-center gap-2">
                <svg class="text-slate-900" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>
                <h3 class="font-bold text-slate-900 text-sm">Dokumentasi Foto &amp; Lampiran Rapat</h3>
            </div>

            <div class="flex items-center gap-2">
                @if($documentations->hasPages())
                    <div class="flex items-center gap-1 text-xs">
                        {{ $documentations->links('vendor.pagination.compact') }}
                    </div>
                @endif
                <span class="text-xs font-bold text-slate-500 font-mono">{{ $documentations->total() }} File</span>
            </div>
        </div>

        <div class="p-6">
            @if($documentations->count() > 0)
                <div class="flex gap-4 overflow-x-auto pb-2">
                    @foreach($documentations as $doc)
                        <div class="shrink-0 w-40 group">
                            @php
                                $ext = strtolower(pathinfo($doc->file_path, PATHINFO_EXTENSION));
                                $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg']);
                                $isPdf = $ext === 'pdf';
                                $isVideo = in_array($ext, ['mp4', 'mov', 'avi', 'webm']);
                                $docType = $isPdf ? 'pdf' : ($isVideo ? 'video' : 'image');
                            @endphp

                            <button 
                                type="button"
                                class="w-full text-left relative bg-slate-100 rounded-xl overflow-hidden border border-slate-300 block cursor-pointer group/thumb focus:outline-hidden focus:ring-2 focus:ring-slate-900"
                                data-doc-modal-trigger
                                data-doc-gallery="report-docs"
                                data-doc-url="{{ Storage::disk('public')->url($doc->file_path) }}"
                                data-doc-caption="{{ $doc->caption ?? basename($doc->file_path) }}"
                                data-doc-agenda="{{ $agenda->judul_rapat }}"
                                data-doc-date="{{ $doc->created_at ? $doc->created_at->format('d/m/Y H:i') . ' WIB' : '' }}"
                                data-doc-type="{{ $docType }}"
                                aria-label="Lihat foto {{ $doc->caption ?? basename($doc->file_path) }}"
                            >
                                @if($isImage)
                                    <img 
                                        src="{{ Storage::disk('public')->url($doc->file_path) }}" 
                                        alt="{{ $doc->caption ?? 'Dokumentasi Rapat' }}" 
                                        class="w-full h-28 object-cover group-hover/thumb:scale-105 transition duration-300"
                                        loading="lazy" decoding="async"
                                    >
                                    <div class="absolute inset-0 bg-slate-950/0 group-hover/thumb:bg-slate-950/25 transition flex items-center justify-center">
                                        <div class="w-8 h-8 rounded-full bg-slate-900/80 text-white flex items-center justify-center opacity-0 group-hover/thumb:opacity-100 transition shadow-md">
                                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
                                        </div>
                                    </div>
                                @elseif($isPdf)
                                    <div class="w-full h-28 flex items-center justify-center bg-slate-50 group-hover/thumb:bg-slate-100 transition">
                                        <div class="text-center">
                                            <span class="inline-block px-2 py-0.5 bg-rose-500 text-white text-[10px] font-bold rounded mb-1">PDF</span>
                                            <div class="text-[10px] text-slate-500 font-medium px-2 truncate">{{ basename($doc->file_path) }}</div>
                                        </div>
                                    </div>
                                @elseif($isVideo)
                                    <div class="w-full h-28 flex items-center justify-center bg-slate-900 group-hover/thumb:bg-slate-800 transition">
                                        <div class="text-center">
                                            <span class="inline-block px-2 py-0.5 bg-rose-500 text-white text-[10px] font-bold rounded mb-1">VID</span>
                                            <div class="text-[10px] text-slate-400 font-medium px-2 truncate">{{ basename($doc->file_path) }}</div>
                                        </div>
                                    </div>
                                @else
                                    <div class="w-full h-28 flex items-center justify-center bg-slate-50 group-hover/thumb:bg-slate-100 transition">
                                        <div class="text-center">
                                            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" class="text-slate-400 mx-auto"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                            <div class="text-[10px] text-slate-500 font-medium px-2 mt-1 truncate">{{ basename($doc->file_path) }}</div>
                                        </div>
                                    </div>
                                @endif
                            </button>

                            <div class="mt-2 px-0.5">
                                <div class="text-[11px] text-slate-800 font-semibold truncate" title="{{ $doc->caption ?? basename($doc->file_path) }}">
                                    {{ $doc->caption ?? basename($doc->file_path) }}
                                </div>
                                @if($doc->created_at)
                                    <div class="text-[10px] text-slate-400 font-medium">{{ $doc->created_at->diffForHumans() }}</div>
                                @endif
                            </div>

                            <div class="mt-1.5 flex items-center gap-1">
                                <button 
                                    type="button" 
                                    class="flex-1 text-center px-2 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10px] font-bold rounded border border-slate-200 transition cursor-pointer"
                                    data-doc-modal-trigger
                                    data-doc-gallery="report-docs"
                                    data-doc-url="{{ Storage::disk('public')->url($doc->file_path) }}"
                                    data-doc-caption="{{ $doc->caption ?? basename($doc->file_path) }}"
                                    data-doc-agenda="{{ $agenda->judul_rapat }}"
                                    data-doc-date="{{ $doc->created_at ? $doc->created_at->format('d/m/Y H:i') . ' WIB' : '' }}"
                                    data-doc-type="{{ $docType }}"
                                >
                                    Pratinjau
                                </button>
                                <a 
                                    href="{{ Storage::disk('public')->url($doc->file_path) }}" 
                                    download 
                                    class="px-1.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded border border-slate-200 transition"
                                    title="Unduh Berkas"
                                >
                                    <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-xs text-slate-500 italic text-center py-6">
                    Belum ada foto dokumentasi yang diunggah untuk agenda ini.
                </p>
            @endif
        </div>
    </div>
</div>

<script>
/*
 * Media preview is driven by data-preview-* attributes rather than an inline
 * onclick handler. The previous form interpolated the employee's name into a
 * JavaScript string literal inside an HTML attribute, so a name containing an
 * apostrophe could terminate the literal and inject arbitrary script.
 */
(function () {
    const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    }[ch]));

    const previewAttendanceMedia = (mediaUrl, title) => {
        const markup = `
            <div class="text-center p-2">
                <div class="max-w-xs sm:max-w-sm mx-auto rounded-xl overflow-hidden border border-slate-300 shadow-md bg-white">
                    <img src="${escapeHtml(mediaUrl)}" alt="${escapeHtml(title)}" class="w-full h-auto object-contain max-h-96">
                </div>
            </div>
        `;

        if (typeof window.showModal === 'function') {
            window.showModal({
                title: title,
                message: markup,
                isHtml: true,
                type: 'info',
                confirmText: 'Tutup',
                autoClose: false,
            });
        } else {
            window.open(mediaUrl, '_blank', 'noopener');
        }
    };

    document.querySelectorAll('[data-preview-media]').forEach((button) => {
        if (button.dataset.previewBound === 'true') return;
        button.dataset.previewBound = 'true';
        button.addEventListener('click', () => {
            previewAttendanceMedia(button.dataset.previewMedia, button.dataset.previewTitle);
        });
    });
})();
</script>

@include('attendances.partials.selfie_preview_modal')
@include('agendas.partials.documentation_preview_modal')
@endsection

