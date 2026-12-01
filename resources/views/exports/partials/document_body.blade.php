{{-- resources/views/exports/partials/document_body.blade.php --}}
{{-- Single Source of Truth untuk Berita Acara & Daftar Hadir Resmi --}}

@use('App\Support\DocumentLayout')

<!-- Kop Surat Resmi Instansi - definisi tunggal di resources/views/partials/kop_surat.blade.php -->
@include('partials.kop_surat', ['kopLogoSrc' => $logoBase64 ?? null, 'kopLogo' => $logoSize ?? null])

<!-- Judul Dokumen & Nomor Berita Acara -->
<div class="doc-title" style="text-align: center; margin: {{ DocumentLayout::DOC_TITLE_GAP_TOP_PT }}pt 0 {{ DocumentLayout::DOC_TITLE_GAP_BOTTOM_PT }}pt 0;">
    <h1 style="font-size: {{ DocumentLayout::DOCUMENT_TITLE_SIZE_PT }}pt; font-weight: bold; text-decoration: underline; margin: 0; text-transform: uppercase; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">{{ $config['document_title'] ?? 'BERITA ACARA DAN DAFTAR HADIR RAPAT' }}</h1>
    @if($config['show_document_number'] ?? true)
    <div style="font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; margin-top: 2px;">Nomor: {{ $config['document_number'] ?? ('BA-RAPAT/' . date('Y') . '/' . str_pad($agenda->id, 4, '0', STR_PAD_LEFT)) }}</div>
    @endif
</div>

<!-- Informasi Pelaksanaan Rapat -->
@if($config['show_meeting_info'] ?? true)
<table class="info-table" width="100%" border="0" cellspacing="0" cellpadding="0" style="width: 100%; table-layout: fixed; margin-bottom: {{ DocumentLayout::BLOCK_GAP_BOTTOM_PT }}pt; border-collapse: collapse; font-size: {{ DocumentLayout::INFO_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; border: none; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; word-wrap: break-word; overflow-wrap: break-word;">
    <tr>
        <td style="font-weight: bold; padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_LABEL_COLUMN }};">Perihal / Agenda</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_COLON_COLUMN }};">:</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; word-wrap: break-word; overflow-wrap: break-word; width: {{ DocumentLayout::DETAIL_VALUE_COLUMN }};"><strong>{{ $config['custom_agenda_title'] ?? $agenda->judul_rapat }}</strong></td>
    </tr>
    <tr>
        <td style="font-weight: bold; padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_LABEL_COLUMN }};">Hari / Tanggal</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_COLON_COLUMN }};">:</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_VALUE_COLUMN }};">{{ $agenda->waktu_mulai?->translatedFormat('l, d F Y') ?? '-' }}</td>
    </tr>
    <tr>
        <td style="font-weight: bold; padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_LABEL_COLUMN }};">Waktu Pelaksanaan</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_COLON_COLUMN }};">:</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_VALUE_COLUMN }};">{{ $agenda->waktu_mulai?->format('H:i') ?? '-' }} {{ $agenda->waktu_selesai ? 's.d. ' . $agenda->waktu_selesai->format('H:i') . ' WIB' : 'WIB s.d. Selesai' }}</td>
    </tr>
    <tr>
        <td style="font-weight: bold; padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_LABEL_COLUMN }};">Format &amp; Tempat</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_COLON_COLUMN }};">:</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; word-wrap: break-word; overflow-wrap: break-word; width: {{ DocumentLayout::DETAIL_VALUE_COLUMN }};">
            {{ ucfirst((string) ($agenda->tipe_rapat ?? 'offline')) }} &mdash;
            {{ $config['custom_location'] ?? ($agenda->lokasi_ruang ?? 'Daring (Online Meeting)') }}
        </td>
    </tr>
    <tr>
        <td style="font-weight: bold; padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_LABEL_COLUMN }};">Penyelenggara Rapat</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; width: {{ DocumentLayout::DETAIL_COLON_COLUMN }};">:</td>
        <td style="padding: {{ DocumentLayout::INFO_CELL_PAD_PT }}pt 0; vertical-align: top; border: none; word-wrap: break-word; overflow-wrap: break-word; width: {{ DocumentLayout::DETAIL_VALUE_COLUMN }};">{{ $agenda->creator?->name ?? 'Penyelenggara Rapat' }} ({{ $agenda->creator?->unit?->nama_unit ?? 'Tingkat Lembaga' }})</td>
    </tr>
</table>
@endif

@if(($config['show_dasar_surat'] ?? false) && trim((string) ($config['dasar_surat'] ?? '')) !== '')
<p style="margin: 4pt 0; text-align: justify; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; mso-line-height-rule: exactly; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
    <strong>Dasar:</strong> {{ $config['dasar_surat'] }}
</p>
@endif

@if(($config['show_opening_ba'] ?? true) && trim((string) ($config['opening_ba'] ?? '')) !== '')
<p style="margin: 4pt 0 6pt 0; text-align: justify; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; mso-line-height-rule: exactly; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
    {{ $config['opening_ba'] }}
</p>
@endif

<!-- Seksi I: Notulensi & Kesimpulan Rapat -->
@if(($config['show_notulensi'] ?? true) || ($config['show_kesimpulan'] ?? true))
<div style="margin-top: {{ DocumentLayout::SECTION_GAP_TOP_PT }}pt;">
    <div class="section-title" style="font-size: {{ DocumentLayout::SECTION_SIZE_PT }}pt; font-weight: bold; margin: 0 0 {{ DocumentLayout::SECTION_GAP_BOTTOM_PT }}pt 0; text-transform: uppercase; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; page-break-after: avoid; break-after: avoid;">I. NOTULENSI &amp; KESIMPULAN RAPAT</div>

    @if($config['show_notulensi'] ?? true)
    <div style="margin-bottom: {{ DocumentLayout::BLOCK_GAP_BOTTOM_PT }}pt;">
        <div style="font-weight: bold; font-size: {{ DocumentLayout::SUBHEADING_SIZE_PT }}pt; margin-bottom: {{ DocumentLayout::SUBHEADING_GAP_BOTTOM_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; page-break-after: avoid; break-after: avoid;">A. Catatan Jalannya Rapat (Notulensi):</div>
        <div class="prose-gov" style="border: {{ DocumentLayout::BORDER_PT }}pt solid #{{ DocumentLayout::BORDER_COLOR }}; padding: {{ DocumentLayout::PROSE_PAD_TOP_PT }}pt {{ DocumentLayout::PROSE_PAD_SIDE_PT }}pt; text-align: justify; word-wrap: break-word; overflow-wrap: break-word; word-break: break-word; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; mso-line-height-rule: exactly; background: #{{ DocumentLayout::PROSE_BOX_FILL }}; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
            {!! ($exportNotulensiHtml ?? $agenda->formatted_notulensi) ?: '<span style="color: #64748b; font-style: italic;">Tidak ada catatan notulensi khusus yang dicatat.</span>' !!}
        </div>
    </div>
    @endif

    @if($config['show_kesimpulan'] ?? true)
    <div>
        <div style="font-weight: bold; font-size: {{ DocumentLayout::SUBHEADING_SIZE_PT }}pt; margin-bottom: {{ DocumentLayout::SUBHEADING_GAP_BOTTOM_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; page-break-after: avoid; break-after: avoid;">B. Kesimpulan &amp; Rencana Tindak Lanjut (RTL):</div>
        <div class="prose-gov" style="border: {{ DocumentLayout::BORDER_PT }}pt solid #{{ DocumentLayout::BORDER_COLOR }}; padding: {{ DocumentLayout::PROSE_PAD_TOP_PT }}pt {{ DocumentLayout::PROSE_PAD_SIDE_PT }}pt; text-align: justify; word-wrap: break-word; overflow-wrap: break-word; word-break: break-word; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; mso-line-height-rule: exactly; background: #{{ DocumentLayout::PROSE_BOX_FILL }}; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
            {!! ($exportKesimpulanHtml ?? $agenda->formatted_kesimpulan) ?: '<span style="color: #64748b; font-style: italic;">Tidak ada catatan kesimpulan khusus yang dicatat.</span>' !!}
        </div>
    </div>
    @endif
</div>
@endif

@if(($config['show_closing_ba'] ?? true) && trim((string) ($config['penutup'] ?? '')) !== '')
<p style="margin: {{ DocumentLayout::BLOCK_GAP_BOTTOM_PT }}pt 0 0 0; text-align: justify; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; mso-line-height-rule: exactly; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
    {{ $config['penutup'] }}
</p>
@endif

<!-- Tanda Tangan Pengesahan: kiri (Pimpinan) - tengah (Kepala LLDIKTI, hanya bila
     show_signer3 aktif) - kanan (Notulis). Urutan ini dipatok di sini. -->
@php
    $ttdThird = (bool) ($config['show_signer3'] ?? false);
    $ttdCell = $ttdThird ? '33.3%' : '50%';
    $ttdCellMid = '33.4%';
    $ttdInner = $ttdThird ? DocumentLayout::TTD_INNER_WIDTH_THREE_COLUMN : DocumentLayout::TTD_INNER_WIDTH_TWO_COLUMN;
    $ttdCellPad = $ttdThird ? '0 1pt' : '0 4pt';
@endphp
<div class="signature-block" style="margin-top: {{ DocumentLayout::TTD_GAP_PT }}pt; page-break-inside: avoid; break-inside: avoid; mso-yfti-row: cantSplit;">
    <table class="signature-table" width="100%" border="0" cellspacing="0" cellpadding="0" style="width: 100%; table-layout: fixed; border-collapse: collapse; border: none; margin: 8pt 0 4pt 0; page-break-inside: avoid; break-inside: avoid; mso-yfti-row: cantSplit; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
        <tr style="page-break-inside: avoid; break-inside: avoid; mso-yfti-row: cantSplit;">
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    @php $signer1Prefix = trim((string) ($config['signer1_prefix'] ?? 'Mengetahui,')); @endphp
                    @if($signer1Prefix !== ''){{ $signer1Prefix }}<br>@else&nbsp;<br>@endif
                    <strong>{{ $config['signer1_role'] ?? 'Pemimpin Rapat' }}</strong>
                </div>
            </td>
            @if($ttdThird)
            <td width="{{ $ttdCellMid }}" style="width: {{ $ttdCellMid }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    @php $signer3Prefix = trim((string) ($config['signer3_prefix'] ?? '')); @endphp
                    @if($signer3Prefix !== ''){{ $signer3Prefix }}<br>@else&nbsp;<br>@endif
                    <strong>{{ $config['signer3_role'] ?? 'Kepala LLDIKTI' }}</strong>
                </div>
            </td>
            @endif
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    {{ $config['signing_city'] ?? 'Padang' }}, {{ $config['signing_date'] ?? now()->translatedFormat('d F Y') }}<br>
                    <strong>{{ $config['signer2_role'] ?? 'Notulis Rapat' }}</strong>
                </div>
            </td>
        </tr>
        <tr style="page-break-inside: avoid; break-inside: avoid; mso-yfti-row: cantSplit;">
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; height: 36pt; text-align: center; vertical-align: middle; border: none; padding: 1pt 0;">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    @if(($config['show_signer1_signature'] ?? true) && isset($pimpinanSigBase64) && $pimpinanSigBase64)
                        <img src="{{ $pimpinanSigBase64 }}" alt="TTD Pimpinan" width="95" height="32" style="width: 95px; height: 32px; max-height: 34px; max-width: 100px; object-fit: contain; display: block; border: none;">
                    @endif
                </div>
            </td>
            @if($ttdThird)
            <td width="{{ $ttdCellMid }}" style="width: {{ $ttdCellMid }}; height: 36pt; text-align: center; vertical-align: middle; border: none; padding: 1pt 0;">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    @if(($config['show_signer3_signature'] ?? false) && !empty($config['signer3_user_id']) && isset($signer3SigBase64) && $signer3SigBase64)
                        <img src="{{ $signer3SigBase64 }}" alt="TTD Penandatangan 3" width="95" height="32" style="width: 95px; height: 32px; max-height: 34px; max-width: 100px; object-fit: contain; display: block; border: none;">
                    @endif
                </div>
            </td>
            @endif
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; height: 36pt; text-align: center; vertical-align: middle; border: none; padding: 1pt 0;">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    @if(($config['show_signer2_signature'] ?? true) && isset($notulisSigBase64) && $notulisSigBase64)
                        <img src="{{ $notulisSigBase64 }}" alt="TTD Notulis" width="95" height="32" style="width: 95px; height: 32px; max-height: 34px; max-width: 100px; object-fit: contain; display: block; border: none;">
                    @endif
                </div>
            </td>
        </tr>
        <tr style="page-break-inside: avoid; break-inside: avoid; mso-yfti-row: cantSplit;">
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    <strong>{{ $config['signer1_name'] ?? $agenda->nama_pimpinan }}</strong><br>
                    <span style="white-space: nowrap;">NIP {{ $config['signer1_nip'] ?? $agenda->nip_pimpinan }}</span>
                </div>
            </td>
            @if($ttdThird)
            <td width="{{ $ttdCellMid }}" style="width: {{ $ttdCellMid }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    <strong>{{ $config['signer3_name'] ?? '-' }}</strong><br>
                    <span style="white-space: nowrap;">NIP {{ $config['signer3_nip'] ?? '-' }}</span>
                </div>
            </td>
            @endif
            <td width="{{ $ttdCell }}" style="width: {{ $ttdCell }}; text-align: center; vertical-align: top; border: none; padding: {{ $ttdCellPad }}; font-size: {{ DocumentLayout::BODY_SIZE_PT }}pt; line-height: {{ DocumentLayout::BODY_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">
                <div style="display: inline-block; width: {{ $ttdInner }}; text-align: left;">
                    <strong>{{ $config['signer2_name'] ?? $agenda->nama_notulis }}</strong><br>
                    <span style="white-space: nowrap;">NIP {{ $config['signer2_nip'] ?? $agenda->nip_notulis }}</span>
                </div>
            </td>
        </tr>
    </table>
</div>

<!-- Catatan kaki dokumen resmi. Hanya memuat apa yang ditulis petugas:
     tidak ada kalimat bawaan dari sistem dan tidak ada stempel waktu cetak,
     karena keduanya muncul di kertas tanpa diminta. Blok juga dilewati
     sama sekali bila kolomnya kosong, supaya tidak tersisa garis pemisah
     tanpa teks di bawahnya. -->
@if(($config['show_footer_note'] ?? false) && trim((string) ($config['footer_note'] ?? '')) !== '')
<div class="document-footer-note" style="margin: {{ DocumentLayout::FOOTER_NOTE_GAP_PT }}pt 0 0 0; padding-top: {{ DocumentLayout::FOOTER_NOTE_PAD_TOP_PT }}pt; border-top: {{ DocumentLayout::FOOTER_NOTE_RULE_PT }}pt solid #{{ DocumentLayout::FOOTER_NOTE_RULE_COLOR }}; font-size: {{ DocumentLayout::FOOTER_NOTE_SIZE_PT }}pt; color: #{{ DocumentLayout::FOOTER_NOTE_COLOR }}; text-align: center; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; page-break-inside: avoid; break-inside: avoid;">
    <span id="sheet-footer-note">{{ $config['footer_note'] ?? '' }}</span>
</div>
@endif

@if(($config['show_tembusan'] ?? false) && trim((string) ($config['tembusan'] ?? '')) !== '')
<div style="margin-top: 8pt; font-size: {{ DocumentLayout::BODY_SIZE_PT - 1 }}pt; line-height: 15pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; text-align: left; page-break-inside: avoid; break-inside: avoid;">
    <strong>Tembusan:</strong><br>
    {!! nl2br(e(trim((string) $config['tembusan']))) !!}
</div>
@endif

<!-- Seksi II: Daftar Hadir Peserta (Halaman Lampiran Baru Setelah Tanda Tangan) -->
@if($config['show_attendees'] ?? true)
@php
    $attendanceCols = DocumentLayout::attendanceColumns();
    $attSelfiePx = DocumentLayout::ATTENDANCE_SELFIE_PX;
    $attSigW = DocumentLayout::ATTENDANCE_SIGNATURE_WIDTH_PX;
    $attSigH = DocumentLayout::ATTENDANCE_SIGNATURE_HEIGHT_PX;
    $attHeadPadText = DocumentLayout::ATTENDANCE_HEAD_PAD_Y_PT.'pt '.DocumentLayout::ATTENDANCE_TEXT_PAD_X_PT.'pt';
    $attHeadPadCompact = DocumentLayout::ATTENDANCE_HEAD_PAD_Y_PT.'pt '.DocumentLayout::ATTENDANCE_COMPACT_PAD_X_PT.'pt';
    $attCellPadText = DocumentLayout::ATTENDANCE_CELL_PAD_Y_PT.'pt '.DocumentLayout::ATTENDANCE_TEXT_PAD_X_PT.'pt';
    $attCellPadCompact = DocumentLayout::ATTENDANCE_CELL_PAD_Y_PT.'pt '.DocumentLayout::ATTENDANCE_COMPACT_PAD_X_PT.'pt';
@endphp
<div class="sheet-attendance-annex" style="page-break-before: always; break-before: page; margin: 0; padding: 0;">
<div class="section-title" style="font-size: {{ DocumentLayout::SECTION_SIZE_PT }}pt; font-weight: bold; margin: 0 0 {{ DocumentLayout::SECTION_GAP_BOTTOM_PT }}pt 0; text-transform: uppercase; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; page-break-after: avoid; break-after: avoid;">II. DAFTAR KEHADIRAN PESERTA ({{ $agenda->attendances->count() }} Orang)</div>
<table class="attendance-table" width="100%" border="1" cellspacing="0" cellpadding="0" bordercolor="#{{ DocumentLayout::BORDER_COLOR }}" style="width: 100%; table-layout: fixed; border-collapse: collapse; border: {{ DocumentLayout::BORDER_PT }}px solid #{{ DocumentLayout::BORDER_COLOR }}; margin: 0; font-size: {{ DocumentLayout::ATTENDANCE_SIZE_PT }}pt; line-height: {{ DocumentLayout::ATTENDANCE_LINE_PT }}pt; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; word-wrap: break-word; overflow-wrap: break-word;">
    <thead>
        <tr style="background-color: #{{ DocumentLayout::ATTENDANCE_HEADER_FILL }}; mso-yfti-tblheader: yes; page-break-inside: avoid; break-inside: avoid;">
            <th style="border: 1px solid #000000; padding: {{ $attHeadPadCompact }}; text-align: center; vertical-align: middle; width: {{ $attendanceCols[0] }}; font-weight: bold;">No</th>
            <th style="border: 1px solid #000000; padding: {{ $attHeadPadText }}; text-align: left; vertical-align: middle; font-weight: bold;">Nama Lengkap</th>
            @if($config['show_nip'] ?? true)
                <th style="border: 1px solid #000000; padding: {{ $attHeadPadText }}; text-align: left; vertical-align: middle; width: {{ $attendanceCols[1] }}; font-weight: bold; white-space: nowrap;">NIP</th>
            @endif
            @if($config['show_unit'] ?? true)
                <th style="border: 1px solid #000000; padding: {{ $attHeadPadText }}; text-align: left; vertical-align: middle; width: {{ $attendanceCols[2] }}; font-weight: bold;">Unit Kerja / Pokja</th>
            @endif
            @if($config['show_attendance_time'] ?? true)
                <th style="border: 1px solid #000000; padding: {{ $attHeadPadCompact }}; text-align: center; vertical-align: middle; width: {{ $attendanceCols[3] }}; font-weight: bold;">Waktu</th>
            @endif
            @if($config['show_selfie_photos'] ?? true)
                <th style="border: 1px solid #000000; padding: {{ $attHeadPadCompact }}; text-align: center; vertical-align: middle; width: {{ $attendanceCols[4] }}; font-weight: bold;">Foto Kehadiran</th>
            @endif
            <th style="border: 1px solid #000000; padding: {{ $attHeadPadCompact }}; text-align: center; vertical-align: middle; width: {{ $attendanceCols[5] }}; font-weight: bold;">Tanda Tangan</th>
        </tr>
    </thead>
    <tbody>
        @forelse($attendances as $index => $item)
            <tr style="mso-yfti-row: cantSplit; page-break-inside: avoid; break-inside: avoid;">
                <td style="border: 1px solid #000000; text-align: center; padding: {{ $attCellPadCompact }}; vertical-align: middle;">{{ $index + 1 }}</td>
                <td style="border: 1px solid #000000; text-align: left; padding: {{ $attCellPadText }}; vertical-align: middle; overflow-wrap: break-word; word-break: break-word;"><strong>{{ $item['model']->user?->name ?? 'Peserta (Anonim)' }}</strong></td>
                @if($config['show_nip'] ?? true)
                    <td style="border: 1px solid #000000; text-align: left; padding: {{ $attCellPadText }}; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; font-size: {{ DocumentLayout::ATTENDANCE_SIZE_PT }}pt; vertical-align: middle; white-space: nowrap;">{{ $item['model']->user?->nip ?? '-' }}</td>
                @endif
                @if($config['show_unit'] ?? true)
                    <td style="border: 1px solid #000000; text-align: left; padding: {{ $attCellPadText }}; vertical-align: middle; font-size: {{ DocumentLayout::ATTENDANCE_SIZE_PT }}pt; overflow-wrap: break-word; word-break: break-word;">{{ $item['model']->user?->unit?->kode_unit ?? 'Pusat' }}</td>
                @endif
                @if($config['show_attendance_time'] ?? true)
                    <td style="border: 1px solid #000000; text-align: center; padding: {{ $attCellPadCompact }}; font-size: {{ DocumentLayout::ATTENDANCE_SIZE_PT }}pt; vertical-align: middle; white-space: nowrap;">{{ $item['model']->signed_at?->format('H:i') ?? '-' }}</td>
                @endif
                @if($config['show_selfie_photos'] ?? true)
                    <td style="border: 1px solid #000000; text-align: center; vertical-align: middle; padding: {{ $attCellPadCompact }};">
                        @if(!empty($item['selfie_base64']))
                            <img src="{{ $item['selfie_base64'] }}" alt="Selfie" width="{{ $attSelfiePx }}" height="{{ $attSelfiePx }}" style="width: {{ $attSelfiePx }}px; height: {{ $attSelfiePx }}px; max-width: {{ $attSelfiePx }}px; max-height: {{ $attSelfiePx }}px; object-fit: cover; border-radius: 2px; border: 0.75pt solid #cbd5e1; display: block; margin: 0 auto;">
                        @else
                            <span style="font-size: 7pt; color: #94a3b8; font-style: italic;">Tanpa Foto</span>
                        @endif
                    </td>
                @endif
                <td style="border: 1px solid #000000; text-align: center; vertical-align: middle; padding: {{ $attCellPadCompact }};">
                    @if(($config['show_attendee_signatures'] ?? true) && $item['sig_base64'])
                        <img src="{{ $item['sig_base64'] }}" alt="TTD" style="max-width: {{ $attSigW }}px; max-height: {{ $attSigH }}px; width: auto; height: auto; object-fit: contain; display: block; margin: 0 auto; border: none;">
                    @else
                        <span style="font-size: 7.5pt; color: #166534; font-weight: bold;">(HADIR)</span>
                    @endif
                </td>
            </tr>
        @empty
            @php
                $colCount = 3; // No, Nama Lengkap, Tanda Tangan
                if ($config['show_nip'] ?? true) $colCount++;
                if ($config['show_unit'] ?? true) $colCount++;
                if ($config['show_attendance_time'] ?? true) $colCount++;
                if ($config['show_selfie_photos'] ?? true) $colCount++;
            @endphp
            <tr>
                <td colspan="{{ $colCount }}" style="border: 1px solid #000000; text-align: center; padding: 8px; font-style: italic; color: #64748b;">
                    Tidak ada data kehadiran peserta yang tercatat.
                </td>
            </tr>
        @endforelse
    </tbody>
</table>
</div>
@endif

<!-- Seksi III: Lampiran Foto Dokumentasi Kegiatan (Annex Resmi) -->
<!-- Lampiran selalu dimulai di halaman baru. Lampiran adalah bahan
     pendukung, bukan bagian dari naskah; bila ia berbagi halaman dengan blok
     tanda tangan, halaman terakhir terlihat setengah kosong dan terpisah dari
     isinya.
     Garis pemisah atas sengaja dihapus: gunanya memisahkan lampiran dari
     konten sebelumnya, dan pemisah halaman sudah itu. Di halaman tersendiri
     garis itu hanya menjadi garis yatim yang melayang di atas. -->
@if(($config['show_documentation'] ?? true) && count($documentations) > 0)
<div class="sheet-documentation-annex" style="page-break-before: always; break-before: page; margin: 0; padding: 0; border: none; page-break-inside: avoid; break-inside: avoid;">
    <div class="section-title" style="font-size: {{ DocumentLayout::SECTION_SIZE_PT }}pt; font-weight: bold; margin-bottom: {{ DocumentLayout::BLOCK_GAP_BOTTOM_PT }}pt; text-transform: uppercase; font-family: {{ DocumentLayout::BODY_FONT_CSS }}; text-align: center; page-break-after: avoid; break-after: avoid;">
        III. LAMPIRAN FOTO DOKUMENTASI KEGIATAN
    </div>
    <table width="100%" border="0" cellspacing="0" cellpadding="4" style="width: 100%; border-collapse: collapse;">
        @foreach($documentations->chunk(2) as $docRow)
        <tr style="page-break-inside: avoid; break-inside: avoid;">
            @foreach($docRow as $docItem)
            <td width="50%" align="center" valign="top" style="width: 50%; padding: 4pt; border: none;">
                <div style="border: 1px solid #94a3b8; padding: 3pt; background: #ffffff; text-align: center;">
                    @if(!empty($docItem['base64']))
                        <img src="{{ $docItem['base64'] }}" alt="Dokumentasi" width="220" height="135" style="width: 220px; height: 135px; max-height: 140px; max-width: 220px; object-fit: contain; margin: 0 auto; display: block; border: none;">
                    @endif
                    @if(!empty($docItem['model']->caption))
                        <div style="font-size: {{ DocumentLayout::PHOTO_CAPTION_SIZE_PT }}pt; color: #334155; margin-top: 2pt; font-style: italic; font-family: {{ DocumentLayout::BODY_FONT_CSS }};">{{ $docItem['model']->caption }}</div>
                    @endif
                </div>
            </td>
            @endforeach
            @if($docRow->count() === 1)
            <td width="50%" style="width: 50%; border: none;">&nbsp;</td>
            @endif
        </tr>
        @endforeach
    </table>
</div>
@endif
