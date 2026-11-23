<!DOCTYPE html>
<html lang="id" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>429 Terlalu Banyak Permintaan — SIPERAPAT LLDIKTI Wilayah X</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <style>
            *, ::before, ::after { box-sizing: border-box; }
            body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #f8fafc; color: #0f172a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1rem; }
            .err-card { max-width: 28rem; width: 100%; background: #fff; border-radius: 1rem; border: 1px solid #cbd5e1; box-shadow: 0 20px 25px -5px rgba(15,23,42,.1); padding: 2rem; text-align: center; }
            .err-icon { width: 4rem; height: 4rem; border-radius: 9999px; background: #fffbeb; color: #78350f; border: 1px solid #fcd34d; display: flex; align-items: center; justify-content: center; margin: 0 auto 1rem; }
            .err-badge { display: inline-flex; padding: .125rem .625rem; border-radius: 9999px; font-size: .75rem; font-family: ui-monospace, monospace; font-weight: 700; background: #f1f5f9; color: #0f172a; border: 1px solid #cbd5e1; margin-bottom: .75rem; }
            .err-title { font-size: 1.25rem; font-weight: 800; color: #020617; margin: 0 0 .5rem; }
            .err-desc { font-size: .75rem; color: #334155; margin: 0 0 1.5rem; line-height: 1.6; font-weight: 500; }
            .err-actions { display: flex; flex-wrap: wrap; gap: .75rem; justify-content: center; }
            .button { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: .625rem 1.5rem; border-radius: .5rem; font-size: .75rem; font-weight: 700; text-decoration: none; cursor: pointer; background: #020617; color: #fff; border: 1px solid transparent; }
            .button.secondary { background: #f8fafc; color: #0f172a; border-color: #cbd5e1; }
        </style>
    @endif
</head>
<body class="bg-slate-50 text-slate-900 antialiased font-sans min-h-screen flex items-center justify-center p-4">
    <div class="err-card max-w-md w-full bg-white rounded-2xl border border-slate-300 shadow-xl p-8 text-center">
        <div class="err-icon w-16 h-16 rounded-full bg-amber-50 text-amber-900 border border-amber-300 flex items-center justify-center mx-auto mb-4">
            <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
        </div>
        <div class="err-badge inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-mono font-bold bg-slate-100 text-slate-900 border border-slate-300 mb-3">
            KODE ERROR 429
        </div>
        <h1 class="err-title text-xl font-extrabold text-slate-950 mb-2">Terlalu Banyak Permintaan</h1>
        <p class="err-desc text-xs text-slate-700 mb-6 leading-relaxed font-medium">
            Batas keamanan frekuensi permintaan sementara tercapai untuk melindungi kestabilan layanan SIPERAPAT. Mohon tunggu beberapa saat lalu coba kembali.
        </p>
        <div class="err-actions flex flex-col sm:flex-row gap-3 justify-center">
            <button type="button" onclick="window.location.reload()" class="button min-h-[44px] w-full sm:w-auto text-xs font-bold px-6 py-2.5 bg-slate-950 hover:bg-slate-800 text-white">
                Coba Kembali
            </button>
            <a href="{{ url('/') }}" class="button secondary min-h-[44px] w-full sm:w-auto text-xs font-bold px-6 py-2.5">
                Kembali ke Beranda
            </a>
        </div>
    </div>
</body>
</html>
