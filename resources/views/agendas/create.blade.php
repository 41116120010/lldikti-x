@extends('layouts.app')

@section('title', 'Buat Agenda Rapat')
@section('heading', 'Buat Agenda Rapat Baru')
@section('subtitle', 'Jadwalkan pertemuan kedinasan, tentukan sasaran unit kerja, dan lampirkan surat edaran')
@section('hide_global_errors', true)

@section('content')
@php
    $currentUser = $currentUser ?? Auth::user();
    $defaultMulai = now()->addHour()->format('Y-m-d\TH:i');
    $defaultSelesai = now()->addHours(3)->format('Y-m-d\TH:i');
@endphp
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Main Form Panel (2 Cols) -->
    <div class="lg:col-span-2 panel p-6 sm:p-8">
        <form method="POST" action="{{ route('admin.agendas.store') }}" enctype="multipart/form-data" class="space-y-6">
            @csrf

            @if($errors->any())
                <div class="p-4 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-900 space-y-1.5 shadow-2xs" role="alert">
                    <div class="font-extrabold flex items-center gap-2 text-rose-950">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="text-rose-600 shrink-0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <span>Pemberitahuan Validasi & Deteksi Konflik Jadwal</span>
                    </div>
                    <ul class="list-disc list-inside space-y-1 text-rose-800 font-medium pl-1">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="space-y-5">
                <h3 class="text-sm font-extrabold uppercase tracking-wider text-slate-900 border-b border-slate-200 pb-2">1. Informasi Utama Pertemuan</h3>

                <!-- Judul Rapat -->
                <div class="field">
                    <label for="judul_rapat" class="text-xs font-bold text-slate-900 block mb-1">Judul / Perihal Pertemuan Rapat <span class="text-rose-600">*</span></label>
                    <input 
                        type="text" 
                        id="judul_rapat" 
                        name="judul_rapat" 
                        value="{{ old('judul_rapat') }}" 
                        class="input w-full font-medium @error('judul_rapat') input-error @enderror" 
                        placeholder="Contoh: Rapat Koordinasi Evaluasi Beban Kerja Dosen (BKD)" 
                        required 
                        autofocus
                    >
                    @error('judul_rapat')
                        <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <!-- Jenis Rapat -->
                    <div class="field">
                        <label for="jenis_rapat" class="text-xs font-bold text-slate-900 block mb-1">Jenis Pertemuan <span class="text-rose-600">*</span></label>
                        <input 
                            type="text" 
                            id="jenis_rapat" 
                            name="jenis_rapat" 
                            list="jenis_rapat_suggestions"
                            value="{{ old('jenis_rapat', config('agenda.jenis_rapat_default')) }}" 
                            class="input w-full font-semibold @error('jenis_rapat') input-error @enderror" 
                            placeholder="Contoh: Rapat Koordinasi, Workshop, Rapat Pleno, dsb."
                            maxlength="100"
                            required
                        >
                        <datalist id="jenis_rapat_suggestions">
                            @foreach ((config('agenda.jenis_rapat_suggestions') ?? []) as $suggestion)
                                <option value="{{ $suggestion }}">
                            @endforeach
                        </datalist>
                        <p class="text-[11px] text-slate-500 mt-1 font-medium">Ketik jenis pertemuan bebas atau pilih dari daftar saran.</p>
                        @error('jenis_rapat')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Format Penyelenggaraan -->
                    <div class="field">
                        <label for="tipe_rapat" class="text-xs font-bold text-slate-900 block mb-1">Format Pelaksanaan <span class="text-rose-600">*</span></label>
                        <select id="tipe_rapat" name="tipe_rapat" class="input w-full font-semibold @error('tipe_rapat') input-error @enderror" onchange="toggleFormatFields(this.value)" required>
                            <option value="offline" {{ old('tipe_rapat', 'offline') === 'offline' ? 'selected' : '' }}>Tatap Muka (Luring di Kantor)</option>
                            <option value="online" {{ old('tipe_rapat') === 'online' ? 'selected' : '' }}>Daring (Pertemuan Virtual)</option>
                            <option value="hybrid" {{ old('tipe_rapat') === 'hybrid' ? 'selected' : '' }}>Hibrida (Luring & Daring)</option>
                        </select>
                        @error('tipe_rapat')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <!-- Lokasi Ruang & Tautan Daring -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div class="field" id="wrap-lokasi">
                        <label for="lokasi_ruang" class="text-xs font-bold text-slate-900 block mb-1">Lokasi / Nama Ruang Rapat <span id="req-lokasi" class="text-rose-600">*</span></label>
                        <input 
                            type="text" 
                            id="lokasi_ruang" 
                            name="lokasi_ruang" 
                            value="{{ old('lokasi_ruang') }}" 
                            class="input w-full font-medium @error('lokasi_ruang') input-error @enderror" 
                            placeholder="Contoh: Ruang Sidang Utama Lantai 2"
                        >
                        @error('lokasi_ruang')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="field" id="wrap-link">
                        <label for="link_meeting" class="text-xs font-bold text-slate-900 block mb-1">Tautan Daring (Zoom / GMeet) <span id="req-link" class="text-rose-600 hidden">*</span></label>
                        <input 
                            type="text" 
                            id="link_meeting" 
                            name="link_meeting" 
                            value="{{ old('link_meeting') }}" 
                            class="input w-full font-mono text-xs @error('link_meeting') input-error @enderror" 
                            placeholder="https://zoom.us/j/... atau meet.google.com/..."
                        >
                        @error('link_meeting')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <!-- Waktu Pelaksanaan (Format 24 Jam WIB) -->
                <div class="field">
                    <x-wib-schedule-picker :waktuMulai="$defaultMulai" :waktuSelesai="$defaultSelesai" />
                </div>

                <!-- Opsi Penjadwalan Paralel / Bersamaan -->
                <label class="flex items-start gap-3.5 p-3.5 bg-slate-50 border border-slate-300 rounded-xl cursor-pointer hover:bg-slate-100 transition min-h-[44px]">
                    <input type="hidden" name="allow_schedule_overlap" value="0">
                    <input
                        type="checkbox"
                        name="allow_schedule_overlap"
                        id="allow_schedule_overlap"
                        value="1"
                        {{ filter_var(old('allow_schedule_overlap', true), FILTER_VALIDATE_BOOLEAN) ? 'checked' : '' }}
                        class="w-4 h-4 mt-0.5 accent-slate-950 rounded shrink-0"
                    >
                    <div class="min-w-0">
                        <span class="font-bold text-slate-950 text-xs inline-flex items-center gap-1.5">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="text-slate-700 shrink-0"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span>Izinkan penjadwalan paralel / rapat bersamaan</span>
                        </span>
                        <span class="text-[11px] text-slate-600 font-medium block mt-0.5 leading-relaxed">
                            Aktifkan bila unit kerja, pimpinan, atau notulis dijadwalkan memiliki rapat lain pada waktu yang sama. Bentrok penggunaan ruangan fisik yang sama tetap ditolak.
                        </span>
                    </div>
                </label>
            </div>

            <!-- 2. Target Peserta & Scoping Unit -->
            <div class="space-y-4 pt-4 border-t border-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wider text-slate-900">2. Sasaran Peserta & Unit Kerja</h3>

                <div class="space-y-3">
                    @if($currentUser->isAdministrator())
                        {{-- Opsi 1: Pleno Seluruh Unit (Khusus Administrator) --}}
                        <label class="flex items-center gap-3.5 p-3.5 bg-slate-50 border border-slate-300 rounded-xl cursor-pointer hover:bg-slate-100 transition min-h-[44px]">
                            <input 
                                type="radio" 
                                name="target_type" 
                                value="all_units" 
                                {{ old('target_type', 'all_units') === 'all_units' ? 'checked' : '' }} 
                                onchange="handleTargetTypeChange('all_units')"
                                class="w-4 h-4 accent-slate-950"
                            >
                            <div>
                                <span class="font-bold text-slate-950 text-xs block">Terbuka untuk Seluruh Unit Kerja (Pleno / Universal)</span>
                                <span class="text-[11px] text-slate-600 font-medium">Seluruh pegawai dari semua bagian/Pokja LLDIKTI berhak mengikuti rapat.</span>
                            </div>
                        </label>

                        {{-- Opsi 2: Unit Kerja Tertentu --}}
                        <label class="flex items-center gap-3.5 p-3.5 bg-slate-50 border border-slate-300 rounded-xl cursor-pointer hover:bg-slate-100 transition min-h-[44px]">
                            <input 
                                type="radio" 
                                name="target_type" 
                                value="selected_units" 
                                {{ old('target_type') === 'selected_units' ? 'checked' : '' }} 
                                onchange="handleTargetTypeChange('selected_units')"
                                class="w-4 h-4 accent-slate-950"
                            >
                            <div>
                                <span class="font-bold text-slate-950 text-xs block">Terbatas untuk Unit Kerja Tertentu</span>
                                <span class="text-[11px] text-slate-600 font-medium">Hanya pegawai dari unit kerja terpilih yang dapat mengisi presensi.</span>
                            </div>
                        </label>
                    @else
                        {{-- Untuk Admin Unit: Opsi Rapat Unit Sendiri --}}
                        <label class="flex items-center gap-3.5 p-3.5 bg-slate-50 border border-slate-300 rounded-xl cursor-pointer hover:bg-slate-100 transition min-h-[44px]">
                            <input 
                                type="radio" 
                                name="target_type" 
                                value="selected_units" 
                                {{ old('target_type', 'selected_units') === 'selected_units' ? 'checked' : '' }} 
                                onchange="handleTargetTypeChange('selected_units')"
                                class="w-4 h-4 accent-slate-950"
                            >
                            <div>
                                <span class="font-bold text-slate-950 text-xs block">Internal Unit Kerja: {{ $currentUser->unit?->nama_unit ?? 'Unit Anda' }}</span>
                                <span class="text-[11px] text-slate-600 font-medium">Agenda ditujukan khusus untuk seluruh pegawai di lingkungan unit kerja Anda.</span>
                            </div>
                        </label>
                    @endif

                    {{-- Opsi 3: Khusus Pegawai ASN Tertentu --}}
                    <label class="flex items-center gap-3.5 p-3.5 bg-slate-50 border border-slate-300 rounded-xl cursor-pointer hover:bg-slate-100 transition min-h-[44px]">
                        <input 
                            type="radio" 
                            name="target_type" 
                            value="selected_users" 
                            {{ old('target_type') === 'selected_users' ? 'checked' : '' }} 
                            onchange="handleTargetTypeChange('selected_users')"
                            class="w-4 h-4 accent-slate-950"
                        >
                        <div>
                            <span class="font-bold text-slate-950 text-xs block">Khusus Pegawai ASN Tertentu</span>
                            <span class="text-[11px] text-slate-600 font-medium">Hanya pegawai ASN yang dipilih secara spesifik yang dapat melihat dan mengisi presensi rapat.</span>
                        </div>
                    </label>
                </div>

                <!-- 1. Checklist Unit Kerja (Ditampilkan jika target_type = selected_units dan user adalah Administrator) -->
                @if($currentUser->isAdministrator())
                    <div id="unit-selection-wrap" class="{{ old('target_type', 'all_units') === 'selected_units' ? '' : 'hidden' }} p-4 bg-slate-50 border border-slate-300 rounded-xl space-y-3">
                        <div class="flex items-center justify-between">
                            <div class="text-xs font-bold text-slate-900">Pilih Unit Kerja yang Ditugaskan:</div>
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="selectAllUnits(true)" class="text-[11px] font-bold text-blue-900 hover:underline">Pilih Semua</button>
                                <span class="text-slate-300">|</span>
                                <button type="button" onclick="selectAllUnits(false)" class="text-[11px] font-bold text-slate-600 hover:underline">Hapus Semua</button>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-48 overflow-y-auto pr-2">
                            @foreach($units as $unit)
                                <label class="flex items-center gap-2 p-2 bg-white border border-slate-300 rounded-lg cursor-pointer hover:bg-slate-100 text-xs font-medium min-h-[44px]">
                                    <input 
                                        type="checkbox" 
                                        name="unit_ids[]" 
                                        value="{{ $unit->id }}" 
                                        {{ in_array($unit->id, old('unit_ids', [])) ? 'checked' : '' }}
                                        class="w-4 h-4 accent-slate-950 rounded unit-checkbox"
                                    >
                                    <span class="font-mono font-bold text-slate-950">{{ $unit->kode_unit }}</span>
                                    <span class="text-slate-700 truncate">— {{ $unit->nama_unit }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('unit_ids')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                @else
                    {{-- Hidden input unit_ids jika Admin Unit memilih selected_units --}}
                    <input type="hidden" id="admin-unit-default-id" name="unit_ids[]" value="{{ $currentUser->unit_id }}" {{ old('target_type', 'selected_units') === 'selected_users' ? 'disabled' : '' }}>
                @endif

                <!-- 2. Checklist ASN Tertentu (Ditampilkan jika target_type = selected_users) -->
                <div id="user-selection-wrap" class="{{ old('target_type') === 'selected_users' ? '' : 'hidden' }} p-4 bg-slate-50 border border-slate-300 rounded-xl space-y-3">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-bold text-slate-900">Pilih ASN yang Diundang:</span>
                            <span id="selected-asn-badge" class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-200 text-slate-800">
                                0 ASN Terpilih
                            </span>
                        </div>
                        <div class="flex items-center gap-2 text-xs">
                            <button type="button" onclick="selectAllFilteredAsn(true)" class="text-[11px] font-bold text-blue-900 hover:underline">Pilih Semua Terlihat</button>
                            <span class="text-slate-300">|</span>
                            <button type="button" onclick="selectAllFilteredAsn(false)" class="text-[11px] font-bold text-slate-600 hover:underline">Kosongkan Pilihan</button>
                        </div>
                    </div>

                    <!-- Filter Pencarian Cepat ASN -->
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
                            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        </div>
                        <input 
                            type="text" 
                            id="asn-search-input" 
                            placeholder="Cari berdasarkan nama pegawai, NIP, atau unit kerja..." 
                            oninput="filterAsnList(this.value)"
                            class="input pl-9 text-xs w-full bg-white border-slate-300"
                        >
                    </div>

                    <!-- Daftar Pegawai ASN -->
                    @php
                        $creatorId = (int) ($currentUser->id ?? Auth::id());
                        $defaultSelectedUserIds = session()->hasOldInput() ? (array) old('user_ids', []) : [$creatorId];
                    @endphp
                    <div id="asn-list-container" class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-56 overflow-y-auto pr-1">
                        @foreach($users as $u)
                            @php $isCreatorSelf = (int) $u->id === $creatorId; @endphp
                            <label class="asn-item flex items-center gap-2.5 p-2 bg-white border border-slate-300 rounded-lg cursor-pointer hover:bg-slate-100 text-xs font-medium min-h-[44px]"
                                data-id="{{ $u->id }}"
                                data-name="{{ strtolower($u->name) }}"
                                data-nip="{{ $u->nip ?? '' }}"
                                data-unit="{{ strtolower($u->unit?->nama_unit ?? '') }} {{ strtolower($u->unit?->kode_unit ?? '') }}"
                            >
                                <input 
                                    type="checkbox" 
                                    name="user_ids[]" 
                                    value="{{ $u->id }}" 
                                    {{ in_array($u->id, $defaultSelectedUserIds) ? 'checked' : '' }}
                                    onchange="updateAsnCount()"
                                    class="w-4 h-4 accent-slate-950 rounded asn-checkbox shrink-0"
                                >
                                <div class="min-w-0 flex-1">
                                    <div class="font-bold text-slate-900 truncate flex items-center gap-1.5">
                                        <span class="truncate">{{ $u->name }}</span>
                                        @if($isCreatorSelf)
                                            <span class="text-[10px] font-bold text-blue-900 bg-blue-100 border border-blue-200 px-1.5 py-0.5 rounded shrink-0">Anda</span>
                                        @endif
                                    </div>
                                    <div class="text-[10px] text-slate-500 font-mono truncate">
                                        NIP: {{ $u->nip ?? '-' }} &bull; {{ $u->unit?->kode_unit ?? 'Umum' }}
                                    </div>
                                </div>
                            </label>
                        @endforeach
                    </div>
                    <div id="asn-empty-state" class="hidden text-center py-4 text-xs text-slate-500 font-medium">
                        Tidak ditemukan ASN yang cocok dengan kata kunci pencarian.
                    </div>
                    <div id="asn-load-more-wrap" class="{{ (($totalActiveUsers ?? $users->count()) > $users->count()) ? '' : 'hidden' }} text-center pt-1">
                        <button type="button" id="asn-load-more-btn" onclick="loadMoreAsnCandidates()" class="px-3.5 py-2 rounded-lg text-xs font-bold text-slate-800 bg-white hover:bg-slate-100 border border-slate-300 transition min-h-[40px] cursor-pointer">
                            Muat Pegawai Lainnya...
                        </button>
                    </div>
                    @error('user_ids')
                        <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <!-- 3. Penugasan Pimpinan & Notulis Rapat (Hybrid / Fleksibel) -->
            <div class="space-y-4 pt-4 border-t border-slate-200">
                <div>
                    <h3 class="text-sm font-extrabold uppercase tracking-wider text-slate-900">3. Penugasan Pimpinan & Notulis Rapat</h3>
                    <p class="text-[11px] text-slate-600 font-medium mt-0.5">Opsional. Jika tidak dipilih, pimpinan dan notulis otomatis menggunakan akun pembuat agenda (alur hybrid).</p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <!-- Pemimpin Rapat -->
                    <x-asn-role-selector 
                        name="pimpinan_id"
                        label="Pemimpin Rapat"
                        roleTitle="(Penanggung Jawab Acara)"
                        helpText="Nama dan NIP akan otomatis tertera di lembar pengesahan Berita Acara."
                        :selectedId="old('pimpinan_id')"
                        :defaultUser="$currentUser"
                        :users="$users"
                        :totalUsers="$totalActiveUsers ?? null"
                        :invitedUserIds="old('user_ids', [])"
                    />

                    <!-- Notulis Rapat -->
                    <x-asn-role-selector 
                        name="notulis_id"
                        label="Notulis Rapat"
                        roleTitle="(Pencatat Notulensi & Dokumentasi)"
                        helpText="Pegawai yang ditunjuk otomatis berhak mengisi notulen saat rapat berlangsung."
                        :selectedId="old('notulis_id')"
                        :defaultUser="$currentUser"
                        :users="$users"
                        :totalUsers="$totalActiveUsers ?? null"
                        :invitedUserIds="old('user_ids', [])"
                    />
                </div>
            </div>

            <!-- 4. Berkas Surat Edaran -->
            <div class="space-y-4 pt-4 border-t border-slate-200">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wider text-slate-900">4. Surat Undangan / Edaran Resmi</h3>
                    
                    <!-- Segmented Mode Control -->
                    <div class="inline-flex p-1 bg-slate-100 border border-slate-300 rounded-xl" role="group" aria-label="Metode Surat Undangan">
                        <label class="cursor-pointer">
                            <input 
                                type="radio" 
                                name="surat_edaran_type" 
                                value="upload" 
                                class="sr-only peer"
                                onchange="switchSuratEdaranMode('upload')"
                                {{ old('surat_edaran_type', 'upload') === 'upload' ? 'checked' : '' }}
                            >
                            <span class="px-3 py-1.5 text-xs font-bold rounded-lg flex items-center gap-1.5 transition text-slate-700 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:shadow-xs">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                <span>Unggah Berkas Fisik</span>
                            </span>
                        </label>
                        <label class="cursor-pointer">
                            <input 
                                type="radio" 
                                name="surat_edaran_type" 
                                value="digital" 
                                class="sr-only peer"
                                onchange="switchSuratEdaranMode('digital')"
                                {{ old('surat_edaran_type') === 'digital' ? 'checked' : '' }}
                            >
                            <span class="px-3 py-1.5 text-xs font-bold rounded-lg flex items-center gap-1.5 transition text-slate-700 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:shadow-xs">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                <span>Buat Surat Digital Langsung</span>
                            </span>
                        </label>
                    </div>
                </div>

                <!-- Mode Upload Container -->
                <div id="surat-edaran-upload-container" class="space-y-4 {{ old('surat_edaran_type', 'upload') === 'upload' ? '' : 'hidden' }}">
                    <div class="field">
                        <label for="surat_edaran" class="text-xs font-bold text-slate-900 block mb-1">Unggah Dokumen Undangan Resmi (PDF / Gambar)</label>
                        <input 
                            type="file" 
                            id="surat_edaran" 
                            name="surat_edaran" 
                            accept=".pdf,image/jpeg,image/png,image/webp" 
                            class="block w-full text-xs text-slate-700 font-medium file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-slate-950 file:text-white hover:file:bg-slate-800 cursor-pointer"
                        >
                        <p class="text-[11px] text-slate-600 font-medium mt-1">Format didukung: PDF, JPG, PNG, WebP (Maksimal 5 MB). Bersifat opsional sebagai lampiran resmi bagi peserta.</p>
                        @error('surat_edaran')
                            <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Live Client-side Preview Container -->
                    <div id="surat-edaran-client-preview" class="hidden p-3.5 bg-slate-50 border border-slate-300 rounded-xl space-y-3">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-3 min-w-0">
                                <!-- Thumbnail / Format Icon Container -->
                                <div id="preview-icon-box" class="w-12 h-12 rounded-lg bg-slate-200 border border-slate-300 flex items-center justify-center shrink-0 overflow-hidden">
                                    <!-- Dynamic Icon / Thumbnail injected here -->
                                </div>
                                <div class="min-w-0">
                                    <div id="preview-filename" class="text-xs font-bold text-slate-900 truncate">nama_dokumen.pdf</div>
                                    <div class="flex items-center gap-2 text-[11px] text-slate-600 font-medium mt-0.5">
                                        <span id="preview-filesize">0 KB</span>
                                        <span>&bull;</span>
                                        <span id="preview-filetype" class="uppercase font-mono font-bold text-slate-700">PDF</span>
                                    </div>
                                </div>
                            </div>
                            <button 
                                type="button" 
                                onclick="clearSuratEdaranInput()" 
                                class="button small secondary text-xs font-bold text-rose-700 border-rose-200 hover:bg-rose-50 flex items-center gap-1.5 shrink-0 min-h-[36px] cursor-pointer"
                                title="Batalkan pilihan berkas ini"
                            >
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                <span>Batal</span>
                            </button>
                        </div>

                        <!-- Image Preview Viewport (visible only for image uploads) -->
                        <div id="preview-image-viewport" class="hidden rounded-lg border border-slate-200 bg-white p-2 flex items-center justify-center max-h-56 overflow-hidden">
                            <img id="preview-image-img" src="" alt="Pratinjau Gambar Berkas" class="max-h-52 w-auto object-contain rounded">
                        </div>
                    </div>
                </div>

                <!-- Mode Digital Container -->
                <div id="surat-edaran-digital-container" class="space-y-3 {{ old('surat_edaran_type') === 'digital' ? '' : 'hidden' }}">
                    <div class="p-4 bg-slate-50 border border-slate-300 rounded-xl space-y-3">
                        <div class="flex items-start gap-3">
                            <div class="w-10 h-10 rounded-lg bg-slate-900 text-white flex items-center justify-center shrink-0 mt-0.5">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y1="13"/><line x1="16" y1="17" x2="8" y1="17"/></svg>
                            </div>
                            <div class="space-y-1">
                                <h4 class="text-xs font-bold text-slate-900">Penerbitan Surat Undangan Kedinasan Digital (Tata Naskah Resmi)</h4>
                                <p class="text-[11px] text-slate-600 leading-relaxed font-medium">
                                    Sistem akan otomatis meng-generate draf naskah resmi (Kop Surat Kementerian &amp; LLDIKTI X, Nomor Surat, Rincian Jadwal &amp; Ruang Rapat, Sasaran Peserta, serta Pengesahan Pejabat) langsung berdasarkan data agenda ini.
                                </p>
                            </div>
                        </div>

                        <div class="pt-2 border-t border-slate-200 flex items-center gap-2">
                            <input 
                                type="checkbox" 
                                id="open_surat_edaran_after_save" 
                                name="open_surat_edaran_after_save" 
                                value="1" 
                                class="rounded border-slate-300 text-slate-900 focus:ring-slate-900"
                                {{ old('open_surat_edaran_after_save', '1') === '1' ? 'checked' : '' }}
                            >
                            <label for="open_surat_edaran_after_save" class="text-xs font-semibold text-slate-800 cursor-pointer">
                                Langsung buka Lembar Kerja Digital untuk menyesuaikan isi naskah setelah agenda disimpan
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Status Rapat & Action Buttons -->
            <div class="pt-4 border-t border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <label for="status" class="text-xs font-bold text-slate-900 block mb-1">Status Publikasi Awal</label>
                    <select id="status" name="status" class="input text-xs font-semibold @error('status') input-error @enderror">
                        <option value="scheduled" {{ old('status', 'scheduled') === 'scheduled' ? 'selected' : '' }}>Terjadwal (Langsung Aktif)</option>
                        <option value="draft" {{ old('status', 'draft') === 'draft' ? 'selected' : '' }}>Konsep (Simpan Sementara)</option>
                    </select>
                    @error('status')
                        <p class="text-xs text-rose-700 font-bold mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex items-center gap-3 w-full sm:w-auto justify-end">
                    <a href="{{ route('admin.agendas.index') }}" class="button secondary text-xs font-bold min-h-[44px] flex items-center justify-center">Batal</a>
                    <button type="submit" class="button flex items-center justify-center gap-2 text-xs font-bold min-h-[44px] cursor-pointer">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                        <span>Simpan Agenda Rapat</span>
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Agenda Planning Information (1 Col) -->
    <div class="space-y-4">
        <div class="panel p-6 bg-slate-950 text-white border-slate-900 shadow-sm">
            <h3 class="font-extrabold text-sm text-white mb-3 flex items-center gap-2">
                <svg class="text-slate-300" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="4" rx="2" ry="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/></svg>
                <span>Alur Pelaksanaan Agenda</span>
            </h3>
            <div class="space-y-3 text-xs text-slate-200 leading-relaxed font-medium">
                <div>
                    <strong class="text-white block font-bold">1. Terjadwal:</strong>
                    Agenda diumumkan dan siap dibuka presensi saat waktu rapat dimulai.
                </div>
                <div>
                    <strong class="text-white block font-bold">2. Berlangsung (Aktif):</strong>
                    Pegawai dapat mengisi presensi kehadiran, selfie wajah, dan tanda tangan digital.
                </div>
                <div>
                    <strong class="text-white block font-bold">3. Selesai:</strong>
                    Sesi presensi ditutup, notulen digital diunggah, dan laporan PDF/Word dapat diekspor.
                </div>
            </div>
        </div>

        <div class="panel p-5 text-xs text-slate-800 bg-white border-slate-300">
            <h4 class="font-bold text-slate-950 mb-1">Verifikasi Presensi Digital</h4>
            <p class="leading-relaxed font-medium">Setiap presensi pegawai akan diverifikasi secara otomatis dengan foto selfie WebRTC terkompresi dan tanda tangan canvas HTML5.</p>
        </div>
    </div>
</div>

<script>
function toggleFormatFields(format) {
    const wrapLokasi = document.getElementById('wrap-lokasi');
    const wrapLink = document.getElementById('wrap-link');
    const reqLokasi = document.getElementById('req-lokasi');
    const reqLink = document.getElementById('req-link');

    if (format === 'offline') {
        wrapLokasi.style.display = 'block';
        wrapLink.style.display = 'none';
        if (reqLokasi) reqLokasi.classList.remove('hidden');
        if (reqLink) reqLink.classList.add('hidden');
    } else if (format === 'online') {
        wrapLokasi.style.display = 'none';
        wrapLink.style.display = 'block';
        if (reqLokasi) reqLokasi.classList.add('hidden');
        if (reqLink) reqLink.classList.remove('hidden');
    } else {
        wrapLokasi.style.display = 'block';
        wrapLink.style.display = 'block';
        if (reqLokasi) reqLokasi.classList.remove('hidden');
        if (reqLink) reqLink.classList.remove('hidden');
    }
}

function toggleUnitList(show) {
    const wrap = document.getElementById('unit-selection-wrap');
    if (wrap) {
        if (show) {
            wrap.classList.remove('hidden');
        } else {
            wrap.classList.add('hidden');
        }
    }
}

function handleTargetTypeChange(targetType) {
    const unitWrap = document.getElementById('unit-selection-wrap');
    const userWrap = document.getElementById('user-selection-wrap');
    const adminUnitDefaultId = document.getElementById('admin-unit-default-id');

    if (targetType === 'all_units') {
        if (unitWrap) unitWrap.classList.add('hidden');
        if (userWrap) userWrap.classList.add('hidden');
        if (adminUnitDefaultId) adminUnitDefaultId.disabled = true;
    } else if (targetType === 'selected_units') {
        if (unitWrap) unitWrap.classList.remove('hidden');
        if (userWrap) userWrap.classList.add('hidden');
        if (adminUnitDefaultId) adminUnitDefaultId.disabled = false;
    } else if (targetType === 'selected_users') {
        if (unitWrap) unitWrap.classList.add('hidden');
        if (userWrap) userWrap.classList.remove('hidden');
        if (adminUnitDefaultId) adminUnitDefaultId.disabled = true;
        updateAsnCount();
    }
    notifyRoleSelectors(targetType);
}

function notifyRoleSelectors(targetType) {
    document.querySelectorAll('.asn-role-selector-field').forEach(field => {
        const instId = field.getAttribute('data-instance');
        if (instId && window[instId]) {
            if (targetType) {
                window[instId].syncWithTargetType(targetType);
            } else {
                window[instId].refreshInvitedFromForm();
            }
        }
    });
}

function selectAllUnits(checked) {
    const checkboxes = document.querySelectorAll('.unit-checkbox');
    checkboxes.forEach(cb => cb.checked = checked);
}

function updateAsnCount() {
    const checked = document.querySelectorAll('.asn-checkbox:checked').length;
    const badge = document.getElementById('selected-asn-badge');
    if (badge) {
        badge.textContent = `${checked} ASN Terpilih`;
        if (checked > 0) {
            badge.className = 'px-2.5 py-0.5 rounded-full text-[11px] font-extrabold bg-slate-900 text-white shadow-2xs';
        } else {
            badge.className = 'px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-200 text-slate-800';
        }
    }
    notifyRoleSelectors();
}

var asnCandidatesUrl = @json(route('admin.agendas.candidates'));
var asnTotalActiveCount = {{ (int) ($totalActiveUsers ?? $users->count()) }};
var asnRenderedIds = new Set(Array.from(document.querySelectorAll('.asn-item')).map(el => String(el.getAttribute('data-id') || el.querySelector('.asn-checkbox')?.value || '')));
var asnSearchQuery = '';
var asnCurrentPage = 1;
var asnHasMore = asnTotalActiveCount > asnRenderedIds.size;
var asnIsFetching = false;
var asnSearchTimer = null;
var asnFetchAc = null;

function createAsnCheckboxItem(u) {
    const label = document.createElement('label');
    label.className = 'asn-item flex items-center gap-2.5 p-2 bg-white border border-slate-300 rounded-lg cursor-pointer hover:bg-slate-100 text-xs font-medium min-h-[44px]';
    label.setAttribute('data-id', String(u.id));
    label.setAttribute('data-name', String(u.name || '').toLowerCase());
    label.setAttribute('data-nip', String(u.nip || ''));
    label.setAttribute('data-unit', (String(u.unit_name || '') + ' ' + String(u.unit_code || '')).toLowerCase());

    const input = document.createElement('input');
    input.type = 'checkbox';
    input.name = 'user_ids[]';
    input.value = String(u.id);
    input.className = 'w-4 h-4 accent-slate-950 rounded asn-checkbox shrink-0';
    input.addEventListener('change', updateAsnCount);

    const meta = document.createElement('div');
    meta.className = 'min-w-0 flex-1';

    const nameEl = document.createElement('div');
    nameEl.className = 'font-bold text-slate-900 truncate';
    nameEl.textContent = u.name || '';

    const subEl = document.createElement('div');
    subEl.className = 'text-[10px] text-slate-500 font-mono truncate';
    subEl.textContent = 'NIP: ' + (u.nip || '-') + ' \u2022 ' + (u.unit_code || 'Umum');

    meta.appendChild(nameEl);
    meta.appendChild(subEl);
    label.appendChild(input);
    label.appendChild(meta);
    return label;
}

function updateAsnLoadMoreState() {
    const wrap = document.getElementById('asn-load-more-wrap');
    const btn = document.getElementById('asn-load-more-btn');
    if (!wrap) return;
    wrap.classList.toggle('hidden', !asnHasMore);
    if (btn) {
        btn.disabled = asnIsFetching;
        btn.textContent = asnIsFetching ? 'Memuat...' : 'Muat Pegawai Lainnya...';
    }
}

async function fetchAsnCandidates(query, page) {
    if (!asnCandidatesUrl) return;
    if (asnFetchAc) asnFetchAc.abort();
    asnFetchAc = new AbortController();
    asnIsFetching = true;
    updateAsnLoadMoreState();

    try {
        const params = new URLSearchParams();
        if (query) params.set('search', query);
        params.set('page', String(page));
        params.set('per_page', '25');

        const res = await fetch(asnCandidatesUrl + '?' + params.toString(), {
            signal: asnFetchAc.signal,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (!res.ok) return;
        const payload = await res.json();
        const container = document.getElementById('asn-list-container');
        if (container && Array.isArray(payload.data)) {
            payload.data.forEach(u => {
                const idStr = String(u.id);
                if (asnRenderedIds.has(idStr)) return;
                asnRenderedIds.add(idStr);
                container.appendChild(createAsnCheckboxItem(u));
            });
        }
        asnCurrentPage = payload.meta?.current_page || page;
        asnHasMore = Boolean(payload.meta?.has_more);
        applyLocalAsnFilter(query);
    } catch (err) {
        if (err && err.name === 'AbortError') return;
    } finally {
        asnIsFetching = false;
        updateAsnLoadMoreState();
    }
}

function loadMoreAsnCandidates() {
    if (asnIsFetching || !asnHasMore) return;
    void fetchAsnCandidates(asnSearchQuery, asnCurrentPage + 1);
}

function applyLocalAsnFilter(query) {
    const q = (query || '').toLowerCase().trim();
    const items = document.querySelectorAll('.asn-item');
    const emptyState = document.getElementById('asn-empty-state');
    let visibleCount = 0;

    items.forEach(item => {
        const name = item.getAttribute('data-name') || '';
        const nip = item.getAttribute('data-nip') || '';
        const unit = item.getAttribute('data-unit') || '';

        if (!q || name.includes(q) || nip.includes(q) || unit.includes(q)) {
            item.classList.remove('hidden');
            visibleCount++;
        } else {
            item.classList.add('hidden');
        }
    });

    if (emptyState) {
        if (visibleCount === 0 && !asnIsFetching) {
            emptyState.classList.remove('hidden');
        } else {
            emptyState.classList.add('hidden');
        }
    }
}

function filterAsnList(query) {
    const q = (query || '').toLowerCase().trim();
    applyLocalAsnFilter(q);

    if (q !== asnSearchQuery) {
        asnSearchQuery = q;
        asnCurrentPage = 1;
        if (asnSearchTimer) clearTimeout(asnSearchTimer);
        asnSearchTimer = setTimeout(() => {
            void fetchAsnCandidates(asnSearchQuery, 1);
        }, 220);
    }
}

function selectAllFilteredAsn(checked) {
    const items = document.querySelectorAll('.asn-item');
    items.forEach(item => {
        if (!item.classList.contains('hidden')) {
            const cb = item.querySelector('.asn-checkbox');
            if (cb) cb.checked = checked;
        }
    });
    updateAsnCount();
}

function handleSuratEdaranChange(event) {
    const fileInput = event.target;
    const previewContainer = document.getElementById('surat-edaran-client-preview');
    const iconBox = document.getElementById('preview-icon-box');
    const filenameEl = document.getElementById('preview-filename');
    const filesizeEl = document.getElementById('preview-filesize');
    const filetypeEl = document.getElementById('preview-filetype');
    const imageViewport = document.getElementById('preview-image-viewport');
    const imageImg = document.getElementById('preview-image-img');

    if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
        if (previewContainer) previewContainer.classList.add('hidden');
        return;
    }

    const file = fileInput.files[0];
    const sizeInMB = (file.size / (1024 * 1024)).toFixed(2);
    const sizeInKB = Math.round(file.size / 1024);
    const sizeText = file.size > 1024 * 1024 ? `${sizeInMB} MB` : `${sizeInKB} KB`;

    filenameEl.textContent = file.name;
    filesizeEl.textContent = sizeText;

    const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
    const isImage = file.type.startsWith('image/');

    if (isImage) {
        filetypeEl.textContent = 'Gambar (' + (file.name.split('.').pop() || 'IMG').toUpperCase() + ')';
        const reader = new FileReader();
        reader.onload = function(e) {
            imageImg.src = e.target.result;
            imageViewport.classList.remove('hidden');
            iconBox.innerHTML = `<img src="${e.target.result}" class="w-full h-full object-cover">`;
        };
        reader.readAsDataURL(file);
    } else if (isPdf) {
        filetypeEl.textContent = 'Dokumen PDF';
        imageViewport.classList.add('hidden');
        imageImg.src = '';
        iconBox.innerHTML = `
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" class="text-rose-600">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>
            </svg>
        `;
    } else {
        filetypeEl.textContent = (file.name.split('.').pop() || 'BERKAS').toUpperCase();
        imageViewport.classList.add('hidden');
        imageImg.src = '';
        iconBox.innerHTML = `
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" class="text-slate-600">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>
            </svg>
        `;
    }

    previewContainer.classList.remove('hidden');
}

function switchSuratEdaranMode(mode) {
    const uploadContainer = document.getElementById('surat-edaran-upload-container');
    const digitalContainer = document.getElementById('surat-edaran-digital-container');
    if (!uploadContainer || !digitalContainer) return;

    if (mode === 'digital') {
        uploadContainer.classList.add('hidden');
        digitalContainer.classList.remove('hidden');
    } else {
        digitalContainer.classList.add('hidden');
        uploadContainer.classList.remove('hidden');
    }
}

function clearSuratEdaranInput() {
    const fileInput = document.getElementById('surat_edaran');
    const previewContainer = document.getElementById('surat-edaran-client-preview');
    const imageViewport = document.getElementById('preview-image-viewport');
    const imageImg = document.getElementById('preview-image-img');

    if (fileInput) fileInput.value = '';
    if (previewContainer) previewContainer.classList.add('hidden');
    if (imageViewport) imageViewport.classList.add('hidden');
    if (imageImg) imageImg.src = '';
}

function initAgendaForm() {
    const tipeRapat = document.getElementById('tipe_rapat');
    if (tipeRapat) {
        toggleFormatFields(tipeRapat.value);
    }

    const activeTargetRadio = document.querySelector('input[name="target_type"]:checked');
    if (activeTargetRadio) {
        handleTargetTypeChange(activeTargetRadio.value);
    }
    updateAsnCount();

    updateAsnLoadMoreState();

    const suratEdaranInput = document.getElementById('surat_edaran');
    if (suratEdaranInput && !suratEdaranInput.dataset.previewBound) {
        suratEdaranInput.dataset.previewBound = 'true';
        suratEdaranInput.addEventListener('change', handleSuratEdaranChange);
    }
}

if (document.readyState !== 'loading') {
    initAgendaForm();
} else {
    document.addEventListener('DOMContentLoaded', initAgendaForm);
}
window.addEventListener('page:loaded', initAgendaForm);
window.__siperapatCleanup = window.__siperapatCleanup || [];
window.__siperapatCleanup.push(() => {
    window.removeEventListener('page:loaded', initAgendaForm);
    if (asnSearchTimer) clearTimeout(asnSearchTimer);
    if (asnFetchAc) asnFetchAc.abort();
});
</script>
@endsection
