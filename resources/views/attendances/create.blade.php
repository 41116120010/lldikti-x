@extends('layouts.app')

@section('title', 'Presensi: ' . $agenda->judul_rapat)
@section('heading', 'Formulir Presensi Rapat Kedinasan')
@section('subtitle', 'Perekaman selfie wajah dan tanda tangan digital terverifikasi')

@section('content')
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
    <!-- Left: Main Attendance Form & Interactive Controls (2 cols) -->
    <div class="lg:col-span-2 space-y-6">
        <form id="attendance-form" method="POST" action="{{ route('attendances.store', $agenda) }}" enctype="multipart/form-data" class="space-y-6">
            @csrf
            <input type="hidden" name="selfie_data" id="selfie_data">
            <input type="hidden" name="signature_data" id="signature_data">

            <!-- Inline Client Validation Alert (replaces redundant popup modal) -->
            <div id="attendance-client-alert" class="hidden bg-amber-50 border border-amber-300 text-amber-950 px-4 py-3 rounded-xl flex items-start gap-3 text-xs shadow-xs" role="alert" aria-live="assertive">
                <svg class="mt-0.5 shrink-0 text-amber-700" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <div class="flex-1 space-y-1">
                    <div id="attendance-client-alert-title" class="font-bold text-amber-950"></div>
                    <div id="attendance-client-alert-message" class="font-medium text-amber-900"></div>
                </div>
                <button type="button" id="btn-dismiss-attendance-alert" class="shrink-0 text-amber-800 hover:text-slate-900 p-1 rounded-lg cursor-pointer" aria-label="Tutup peringatan">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Step 1: Face Selfie Capture (WebRTC + Auto Compression) -->
                <div class="panel p-6 flex flex-col justify-between space-y-4">
                    <div>
                        <div class="flex items-center justify-between border-b border-slate-200 pb-3 mb-4">
                            <div class="flex items-center gap-2">
                                <span class="w-6 h-6 rounded-full bg-slate-950 text-white font-bold text-xs flex items-center justify-center">1</span>
                                <h3 class="font-bold text-slate-950 text-sm">Foto Selfie Wajah</h3>
                            </div>
                            <span id="selfie-status-badge" role="status" aria-live="polite" class="text-[11px] font-bold text-slate-600">Belum Diambil</span>
                        </div>

                        <!-- Camera Viewport with Oval Frame Guide -->
                        <div class="relative bg-slate-950 rounded-2xl overflow-hidden aspect-[4/3] flex items-center justify-center border border-slate-800 shadow-inner">
                            <!-- Live Video Stream -->
                            <video id="camera-stream" autoplay playsinline muted class="w-full h-full object-cover"></video>

                            <!-- Oval Face Overlay Guide -->
                            <div id="camera-guide" class="absolute inset-0 pointer-events-none flex items-center justify-center">
                                <div class="w-44 h-56 border-2 border-dashed border-white/80 rounded-[50%] shadow-2xl"></div>
                                <div class="absolute bottom-3 text-center text-white text-[11px] font-bold bg-slate-950/80 px-3 py-1 rounded-full backdrop-blur-xs">
                                    Posisikan wajah di dalam bingkai oval
                                </div>
                            </div>

                            <!-- Captured Preview Image -->
                            <img id="selfie-preview" class="hidden w-full h-full object-cover" alt="Pratinjau foto selfie yang baru diambil">

                            <!-- Hidden Canvas for Client-side Compression -->
                            <canvas id="selfie-canvas" class="hidden"></canvas>
                        </div>
                    </div>

                    <!-- Camera Controls & Fallback -->
                    <div class="space-y-2.5 pt-2">
                        <button type="button" id="btn-capture-selfie" class="button w-full flex items-center justify-center gap-2 text-xs font-bold bg-slate-950 hover:bg-slate-800 text-white h-11 cursor-pointer">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/></svg>
                            <span>Ambil Foto Wajah</span>
                        </button>

                        <div id="selfie-actions-after-capture" class="hidden grid grid-cols-2 gap-2">
                            <button type="button" id="btn-inspect-selfie" class="button secondary w-full text-xs font-bold h-10 cursor-pointer flex items-center justify-center gap-1.5" title="Periksa / Perbesar Foto Selfie">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                                <span>Periksa Foto</span>
                            </button>

                            <button type="button" id="btn-retake-selfie" class="button secondary w-full text-xs font-bold h-10 cursor-pointer flex items-center justify-center gap-1.5">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
                                <span>Ambil Ulang</span>
                            </button>
                        </div>

                        <!-- Fallback Upload Button -->
                        <div class="pt-2 border-t border-slate-200 text-center">
                            <label class="text-[11px] text-slate-900 font-bold hover:underline cursor-pointer">
                                <span>Bermasalah dengan kamera? Unggah berkas foto</span>
                                <input type="file" id="fallback-selfie-file" name="selfie_file" accept="image/*" capture="user" class="hidden">
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Step 2: Digital Signature Pad -->
                <div class="panel p-6 flex flex-col justify-between space-y-4">
                    <div>
                        <div class="flex items-center justify-between border-b border-slate-200 pb-3 mb-4">
                            <div class="flex items-center gap-2">
                                <span class="w-6 h-6 rounded-full bg-slate-950 text-white font-bold text-xs flex items-center justify-center">2</span>
                                <h3 class="font-bold text-slate-950 text-sm">Tanda Tangan Digital</h3>
                            </div>
                            <span id="signature-status-badge" role="status" aria-live="polite" class="text-[11px] font-bold text-slate-600">Belum Ditandatangani</span>
                        </div>

                        <!-- Canvas Signature Pad -->
                        <div class="relative bg-slate-50 rounded-2xl border-2 border-dashed border-slate-400 aspect-[4/3] flex items-center justify-center overflow-hidden">
                            <canvas id="signature-canvas" class="w-full h-full cursor-crosshair touch-none bg-white"></canvas>

                            <div id="signature-placeholder" class="absolute pointer-events-none text-center text-slate-400 text-xs select-none font-medium">
                                <svg class="mx-auto mb-1 opacity-60" viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                Goreskan tanda tangan Anda di area ini
                            </div>
                        </div>
                    </div>

                    <!-- Signature Controls -->
                    <div class="space-y-2.5 pt-2">
                        <button type="button" id="btn-clear-signature" class="button secondary w-full text-xs font-bold h-11 flex items-center justify-center gap-2 cursor-pointer">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                            <span>Bersihkan / Ulangi TTD</span>
                        </button>
                        <p class="text-[11px] text-slate-600 text-center font-medium">Gunakan jari tangan pada layar sentuh atau mouse pada komputer.</p>
                    </div>
                </div>
            </div>

            <!-- Step 3: Confirmation and Submit -->
            <div class="bg-white p-6 rounded-2xl border border-slate-300 shadow-xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="text-xs text-slate-700">
                    <div class="font-bold text-slate-950 text-sm">Pernyataan Kehadiran:</div>
                    <p class="font-medium">Dengan menekan tombol di samping, saya menyatakan hadir secara sah pada agenda rapat kedinasan ini.</p>
                </div>

                <button type="submit" id="btn-submit-attendance" class="button flex items-center justify-center gap-2 text-sm font-bold bg-emerald-700 hover:bg-emerald-800 text-white px-8 h-12 shadow-md shrink-0 cursor-pointer">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                    <span>Konfirmasi & Kirim Presensi</span>
                </button>
            </div>
        </form>
    </div>

    <!-- Right: Meeting Information & Verification Guide Sidebar (1 col) -->
    <div class="lg:col-span-1 space-y-6">
        <!-- Meeting Info Card -->
        <div class="panel p-5 space-y-3">
            <div class="flex items-center justify-between">
                <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 text-amber-900 border border-amber-300">
                    <span class="w-1.5 h-1.5 rounded-full bg-amber-600 animate-pulse"></span>
                    Sesi Presensi Dibuka
                </span>
                <span class="text-[11px] font-mono font-bold uppercase text-slate-900 bg-slate-100 px-2 py-0.5 rounded border border-slate-300">{{ $agenda->tipe_rapat }}</span>
            </div>

            <h3 class="font-bold text-slate-950 text-sm leading-snug">{{ $agenda->judul_rapat }}</h3>

            <div class="space-y-2 text-xs text-slate-800 pt-2 border-t border-slate-200 font-medium">
                <div class="flex items-center gap-2">
                    <svg class="text-slate-600 shrink-0" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span class="font-bold text-slate-900">{{ $agenda->waktu_mulai->translatedFormat('d M Y, H:i') }} {{ $agenda->waktu_selesai ? '- ' . $agenda->waktu_selesai->format('H:i') . ' WIB' : 'WIB s.d. Selesai' }}</span>
                </div>

                <div class="flex items-center gap-2">
                    <svg class="text-slate-600 shrink-0" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                    <span>{{ $agenda->lokasi_ruang ?? 'Daring / Ruang Virtual' }}</span>
                </div>

                <div class="flex items-center gap-2">
                    <svg class="text-slate-600 shrink-0" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                    <span>Penyelenggara: <b class="text-slate-950">{{ $agenda->creator?->name ?? 'Penyelenggara Rapat' }}</b></span>
                </div>
            </div>

            @if($agenda->surat_edaran_path || $agenda->is_surat_edaran_digital)
                <div class="pt-3 border-t border-slate-200">
                    <button 
                        type="button" 
                        onclick="openSuratEdaranModal('modal-surat-preview-{{ $agenda->id }}')" 
                        class="w-full min-h-[44px] py-2 px-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-900 border border-slate-300 font-bold text-xs flex items-center justify-center gap-2 transition cursor-pointer shadow-2xs"
                        title="Buka pratinjau surat undangan resmi rapat"
                    >
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y1="13"/><line x1="16" y1="17" x2="8" y1="17"/>
                        </svg>
                        <span>Lihat Surat Undangan Resmi</span>
                        <span class="px-1.5 py-0.2 rounded text-[10px] font-bold uppercase {{ ($agenda->is_surat_edaran_pdf || $agenda->is_surat_edaran_digital) ? 'bg-rose-100 text-rose-800' : 'bg-blue-100 text-blue-800' }}">
                            {{ $agenda->is_surat_edaran_digital ? 'PDF' : $agenda->surat_edaran_extension }}
                        </span>
                    </button>
                </div>
            @endif
        </div>

        <!-- Verification Guide Card -->
        <div class="panel p-5 space-y-3">
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-700">Ketentuan Presensi Sah</h4>
            <ul class="text-xs text-slate-800 space-y-2 leading-relaxed font-medium">
                <li class="flex items-start gap-2">
                    <span class="text-slate-900 font-bold mt-0.5">&bull;</span>
                    <span><strong class="text-slate-950">Selfie Wajah:</strong> Wajah tampak lurus menghadap kamera dan berada dalam bingkai oval panduan.</span>
                </li>
                <li class="flex items-start gap-2">
                    <span class="text-slate-900 font-bold mt-0.5">&bull;</span>
                    <span><strong class="text-slate-950">Tanda Tangan:</strong> Buat paraf atau tanda tangan asli Anda pada kotak canvas digital.</span>
                </li>
                <li class="flex items-start gap-2">
                    <span class="text-slate-900 font-bold mt-0.5">&bull;</span>
                    <span><strong class="text-slate-950">Integritas Data:</strong> Presensi tersimpan bersama stempel waktu (timestamp) dan alamat IP jaringan.</span>
                </li>
            </ul>
        </div>
    </div>
</div>

<script>
function initAttendanceCheckIn() {
    // --- 1. WebRTC CAMERA & COMPRESSION MODULE ---
    const video = document.getElementById('camera-stream');
    const canvas = document.getElementById('selfie-canvas');
    const preview = document.getElementById('selfie-preview');
    const guide = document.getElementById('camera-guide');
    const btnCapture = document.getElementById('btn-capture-selfie');
    const btnRetake = document.getElementById('btn-retake-selfie');
    const btnInspect = document.getElementById('btn-inspect-selfie');
    const actionsAfterCapture = document.getElementById('selfie-actions-after-capture');
    const selfieDataInput = document.getElementById('selfie_data');
    const selfieBadge = document.getElementById('selfie-status-badge');
    const fallbackFileInput = document.getElementById('fallback-selfie-file');
    const form = document.getElementById('attendance-form');
    const clientAlert = document.getElementById('attendance-client-alert');
    const clientAlertTitle = document.getElementById('attendance-client-alert-title');
    const clientAlertMessage = document.getElementById('attendance-client-alert-message');
    const btnDismissClientAlert = document.getElementById('btn-dismiss-attendance-alert');

    function showAttendanceAlert(title, message) {
        if (!clientAlert || !clientAlertTitle || !clientAlertMessage) return;
        clientAlertTitle.textContent = title;
        clientAlertMessage.textContent = message;
        clientAlert.classList.remove('hidden');
        clientAlert.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function hideAttendanceAlert() {
        if (!clientAlert) return;
        clientAlert.classList.add('hidden');
    }

    if (btnDismissClientAlert) {
        btnDismissClientAlert.addEventListener('click', hideAttendanceAlert);
    }

    if (!video || !canvas || !btnCapture || (form && form.dataset.siperapatInit === '1')) return;
    if (form) form.dataset.siperapatInit = '1';

    // Release any previously opened camera stream before re-initializing
    if (window.__siperapatCameraStream) {
        try {
            window.__siperapatCameraStream.getTracks().forEach(t => t.stop());
        } catch (e) {
            console.warn('Error releasing existing stream:', e);
        }
        window.__siperapatCameraStream = null;
    }

    let stream = null;

    async function initCamera() {
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'user',
                    width: { ideal: 640 },
                    height: { ideal: 480 }
                },
                audio: false
            });
            window.__siperapatCameraStream = stream;
            video.srcObject = stream;
        } catch (err) {
            console.warn('WebRTC camera stream not available:', err);
            if (guide) {
                guide.innerHTML = '<div class="text-center text-white p-4 text-xs">Akses kamera tidak diizinkan atau tidak didukung.<br>Silakan gunakan opsi unggah foto di bawah.</div>';
            }
        }
    }

    initCamera();

    // Client-side Canvas Compression (Max 600x800 proportional, JPEG quality <= 0.75, target <= 150 KB)
    function compressSelfieToDataUrl(source, sourceWidth, sourceHeight) {
        const maxWidth = 600;
        const maxHeight = 800;
        const scale = Math.min(1, maxWidth / sourceWidth, maxHeight / sourceHeight);
        const targetWidth = Math.max(1, Math.round(sourceWidth * scale));
        const targetHeight = Math.max(1, Math.round(sourceHeight * scale));

        canvas.width = targetWidth;
        canvas.height = targetHeight;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(source, 0, 0, targetWidth, targetHeight);

        const maxBytes = 150 * 1024;
        const qualities = [0.75, 0.65, 0.55, 0.45, 0.35];
        let dataUrl = canvas.toDataURL('image/jpeg', qualities[0]);

        for (let i = 1; i < qualities.length; i++) {
            const commaIdx = dataUrl.indexOf(',');
            const approxBytes = Math.ceil(((dataUrl.length - commaIdx - 1) * 3) / 4);
            if (approxBytes <= maxBytes) break;
            dataUrl = canvas.toDataURL('image/jpeg', qualities[i]);
        }

        return dataUrl;
    }

    function applyCapturedSelfie(dataUrl, badgeLabel) {
        selfieDataInput.value = dataUrl;

        preview.src = dataUrl;
        preview.classList.remove('hidden');
        video.classList.add('hidden');
        if (guide) guide.classList.add('hidden');

        btnCapture.classList.add('hidden');
        if (actionsAfterCapture) actionsAfterCapture.classList.remove('hidden');
        btnRetake.classList.remove('hidden');

        selfieBadge.textContent = badgeLabel;
        selfieBadge.className = 'text-[11px] font-bold text-emerald-600';
        hideAttendanceAlert();
    }

    btnCapture.addEventListener('click', () => {
        if (!video.videoWidth) {
            showAttendanceAlert(
                'Kamera Belum Siap',
                'Aliran kamera belum siap atau izin peramban dibatasi. Silakan gunakan opsi unggah berkas foto selfie di bawah.'
            );
            return;
        }

        const dataUrl = compressSelfieToDataUrl(video, video.videoWidth, video.videoHeight);
        if (fallbackFileInput) fallbackFileInput.value = '';
        applyCapturedSelfie(dataUrl, 'Foto Terverifikasi');
    });

    btnRetake.addEventListener('click', () => {
        selfieDataInput.value = '';
        if (fallbackFileInput) fallbackFileInput.value = '';
        preview.classList.add('hidden');
        video.classList.remove('hidden');
        if (guide) guide.classList.remove('hidden');

        btnCapture.classList.remove('hidden');
        if (actionsAfterCapture) actionsAfterCapture.classList.add('hidden');
        btnRetake.classList.add('hidden');

        selfieBadge.textContent = 'Belum Diambil';
        selfieBadge.className = 'text-[11px] font-semibold text-slate-400';
    });

    // Inspect/Preview Selfie in Standard Lightbox Modal
    function openSelfieInspection() {
        if (!preview.src || preview.classList.contains('hidden')) return;
        if (window.selfiePreviewModal) {
            window.selfiePreviewModal.open({
                url: preview.src,
                name: @json($user->name),
                nip: @json($user->nip ?? '-'),
                unit: @json($user->unit?->kode_unit ? $user->unit->kode_unit . ' — ' . $user->unit->nama_unit : 'Tingkat Lembaga'),
                signedAt: 'Pratinjau Foto Sebelum Dikirim',
                ip: 'Perekaman Lokal Perangkat'
            });
        }
    }

    if (btnInspect) {
        btnInspect.addEventListener('click', openSelfieInspection);
    }
    if (preview) {
        preview.addEventListener('click', openSelfieInspection);
        preview.style.cursor = 'pointer';
        preview.title = 'Klik untuk memperbesar atau memeriksa hasil foto';
    }

    // Fallback file input handler
    if (fallbackFileInput) {
        fallbackFileInput.addEventListener('change', (e) => {
            const file = e.target.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = (event) => {
                const img = new Image();
                img.onload = () => {
                    const dataUrl = compressSelfieToDataUrl(img, img.width, img.height);
                    applyCapturedSelfie(dataUrl, 'Berkas Foto Siap');
                    // Clear raw file input so oversized (>512 KB) original files are not submitted alongside compressed base64
                    fallbackFileInput.value = '';
                };
                img.onerror = () => {
                    fallbackFileInput.value = '';
                };
                img.src = event.target.result;
            };
            reader.readAsDataURL(file);
        });
    }

    // --- 2. HTML5 CANVAS SIGNATURE PAD MODULE ---
    const sigCanvas = document.getElementById('signature-canvas');
    const sigPlaceholder = document.getElementById('signature-placeholder');
    const btnClearSig = document.getElementById('btn-clear-signature');
    const sigDataInput = document.getElementById('signature_data');
    const sigBadge = document.getElementById('signature-status-badge');

    if (!sigCanvas) return;

    const sCtx = sigCanvas.getContext('2d');
    let isDrawing = false;
    let hasDrawn = false;

    function resizeSigCanvas() {
        if (!sigCanvas) return;
        const existingData = sigDataInput.value;
        const rect = sigCanvas.getBoundingClientRect();
        if (rect.width === 0) return;
        const dpr = window.devicePixelRatio || 1;
        sigCanvas.width = rect.width * dpr;
        sigCanvas.height = rect.height * dpr;
        sCtx.scale(dpr, dpr);
        sCtx.lineWidth = 2.5;
        sCtx.lineCap = 'round';
        sCtx.lineJoin = 'round';
        sCtx.strokeStyle = '#0f172a'; // Deep Navy Ink

        if (existingData) {
            const img = new Image();
            img.onload = () => {
                sCtx.drawImage(img, 0, 0, rect.width, rect.height);
            };
            img.src = existingData;
        }
    }

    window.addEventListener('resize', resizeSigCanvas);
    const resizeTimer = setTimeout(resizeSigCanvas, 50);

    window.__siperapatCleanup = window.__siperapatCleanup || [];
    window.__siperapatCleanup.push(() => {
        clearTimeout(resizeTimer);
        window.removeEventListener('resize', resizeSigCanvas);
        if (window.__siperapatCameraStream) {
            try {
                window.__siperapatCameraStream.getTracks().forEach((t) => t.stop());
            } catch (e) {}
            window.__siperapatCameraStream = null;
        }
        if (window.__siperapatAttendancePageLoadedHandler) {
            window.removeEventListener('page:loaded', window.__siperapatAttendancePageLoadedHandler);
            window.__siperapatAttendancePageLoadedHandler = null;
        }
    });

    function getCanvasCoordinates(e) {
        const rect = sigCanvas.getBoundingClientRect();
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return {
            x: clientX - rect.left,
            y: clientY - rect.top
        };
    }

    function startDrawing(e) {
        isDrawing = true;
        hasDrawn = true;
        hideAttendanceAlert();
        if (sigPlaceholder) sigPlaceholder.classList.add('hidden');
        if (sigBadge) {
            sigBadge.textContent = 'Tanda Tangan Terisi';
            sigBadge.className = 'text-[11px] font-bold text-emerald-600';
        }

        const coords = getCanvasCoordinates(e);
        sCtx.beginPath();
        sCtx.moveTo(coords.x, coords.y);
        if (e.touches) e.preventDefault();
    }

    function draw(e) {
        if (!isDrawing) return;
        const coords = getCanvasCoordinates(e);
        sCtx.lineTo(coords.x, coords.y);
        sCtx.stroke();
        if (e.touches) e.preventDefault();
    }

    function stopDrawing() {
        if (!isDrawing) return;
        isDrawing = false;
        // Save compressed signature PNG to hidden input
        sigDataInput.value = sigCanvas.toDataURL('image/png');
    }

    // Mouse Events
    sigCanvas.addEventListener('mousedown', startDrawing);
    sigCanvas.addEventListener('mousemove', draw);
    sigCanvas.addEventListener('mouseup', stopDrawing);
    sigCanvas.addEventListener('mouseleave', stopDrawing);

    // Touch Events for Mobile / Tablet
    sigCanvas.addEventListener('touchstart', startDrawing, { passive: false });
    sigCanvas.addEventListener('touchmove', draw, { passive: false });
    sigCanvas.addEventListener('touchend', stopDrawing);

    if (btnClearSig) {
        btnClearSig.addEventListener('click', () => {
            sCtx.clearRect(0, 0, sigCanvas.width, sigCanvas.height);
            sigDataInput.value = '';
            hasDrawn = false;
            if (sigPlaceholder) sigPlaceholder.classList.remove('hidden');
            if (sigBadge) {
                sigBadge.textContent = 'Belum Ditandatangani';
                sigBadge.className = 'text-[11px] font-semibold text-slate-400';
            }
        });
    }

    // --- 3. FORM VALIDATION BEFORE SUBMIT ---
    if (form) {
        form.addEventListener('submit', (e) => {
            if (!selfieDataInput.value && (!fallbackFileInput || !fallbackFileInput.files.length)) {
                e.preventDefault();
                showAttendanceAlert(
                    'Kondisi Belum Terpenuhi',
                    'Mohon ambil foto selfie wajah Anda terlebih dahulu menggunakan kamera atau unggah berkas foto.'
                );
                return false;
            }

            if (!hasDrawn || !sigDataInput.value) {
                e.preventDefault();
                showAttendanceAlert(
                    'Kondisi Belum Terpenuhi',
                    'Mohon bubuhkan tanda tangan digital Anda pada area kanvas yang tersedia.'
                );
                return false;
            }

            hideAttendanceAlert();

            const btnSubmit = document.getElementById('btn-submit-attendance');
            if (btnSubmit) {
                btnSubmit.disabled = true;
                btnSubmit.innerHTML = '<span>Memverifikasi & Menyimpan Data...</span>';
            }
        });
    }
}

// Auto-run on direct load and on dynamic seamless navigation swap without duplicate listeners
if (window.__siperapatAttendancePageLoadedHandler) {
    window.removeEventListener('page:loaded', window.__siperapatAttendancePageLoadedHandler);
}
window.__siperapatAttendancePageLoadedHandler = initAttendanceCheckIn;
window.addEventListener('page:loaded', window.__siperapatAttendancePageLoadedHandler);

if (document.readyState !== 'loading') {
    initAttendanceCheckIn();
} else {
    document.addEventListener('DOMContentLoaded', initAttendanceCheckIn, { once: true });
}
</script>

@if($agenda->surat_edaran_path || $agenda->is_surat_edaran_digital)
    @include('agendas.partials.surat_edaran_preview', ['agenda' => $agenda, 'modalOnly' => true])
@endif

@include('attendances.partials.selfie_preview_modal')
@endsection
