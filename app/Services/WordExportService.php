<?php

namespace App\Services;

use App\Models\Agenda;
use App\Models\Attendance;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WordExportService
{
    /**
     * Upper bound on the pixel dimensions accepted from an uploaded source image.
     * Anything larger is refused before it is handed to GD.
     */
    private const MAX_SOURCE_DIMENSION = 4000;

    /**
     * Raise PHP memory_limit only when the configured ceiling is below $minMegabytes,
     * never downgrading an unlimited (-1) or larger server allocation.
     */
    public static function applyRuntimeLimits(int $minMegabytes = 512, int $timeLimitSeconds = 120): void
    {
        $raw = trim((string) @ini_get('memory_limit'));
        $bytes = null;

        if ($raw === '-1') {
            $bytes = -1;
        } elseif ($raw !== '' && preg_match('/^(\d+)\s*([KMG])?$/i', $raw, $m)) {
            $value = (int) $m[1];
            $bytes = match (strtoupper($m[2] ?? '')) {
                'G' => $value * 1024 * 1024 * 1024,
                'M' => $value * 1024 * 1024,
                'K' => $value * 1024,
                default => $value,
            };
        }

        if ($bytes !== -1 && ($bytes === null || $bytes < $minMegabytes * 1024 * 1024)) {
            @ini_set('memory_limit', $minMegabytes.'M');
        }

        @set_time_limit($timeLimitSeconds);
    }

    public function ensureExportRuntimeLimits(int $minMegabytes = 512, int $timeLimitSeconds = 120): void
    {
        self::applyRuntimeLimits($minMegabytes, $timeLimitSeconds);
    }

    /**
     * Resolve an application-writable temporary directory for PhpWord / media spilling,
     * falling back to sys_get_temp_dir() if storage is not writable.
     */
    public static function resolveDocxTempDir(): string
    {
        $dir = storage_path('framework/cache/docx');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }

        return sys_get_temp_dir();
    }

    /**
     * Create a temporary file in the resolved writable directory and register it for cleanup.
     *
     * @param  array<int, string>  $tracked
     */
    public static function createTempFile(string $prefix, array &$tracked = []): ?string
    {
        $tempDir = self::resolveDocxTempDir();
        $file = @tempnam($tempDir, $prefix);

        if ($file === false && $tempDir !== sys_get_temp_dir()) {
            $file = @tempnam(sys_get_temp_dir(), $prefix);
        }

        if ($file === false) {
            return null;
        }

        $tracked[] = $file;

        return $file;
    }

    /**
     * Prepare resolved data and optimized base64 media for document export.
     * Shared across Word export, Binary PDF export, and Web preview.
     *
     * @param  array<string,mixed>  $config  Report-config overrides for this single export.
     * @param  string  $pageMode  'named' emits "@page Section1" for Word and the
     *                           LibreOffice fallback; 'plain' emits a bare
     *                           "@page", which is the only form Dompdf reads.
     * @return array<string,mixed>
     */
    public function prepareViewData(Agenda $agenda, array $config = [], string $pageMode = 'named'): array
    {
        $this->ensureExportRuntimeLimits(512, 120);

        $agenda->load([
            'creator.unit',
            'pimpinan.unit',
            'notulis.unit',
            'units',
            'attendances.user.unit',
            'documentations',
        ]);

        $resolvedConfig = array_replace($agenda->resolved_report_config, $config);

        // Process Logo Base64 (Custom logo or default Tut Wuri Handayani)
        $logoBase64 = null;
        // Pixel dimensions of the source logo, so the template can render it at
        // its true aspect ratio. Word's HTML importer ignores object-fit, so a
        // fixed width/height pair that does not match the source would stretch
        // the emblem - the most visible element on the letterhead.
        $logoSize = null;
        if ($resolvedConfig['show_logo'] ?? true) {
            try {
                $customLogo = $resolvedConfig['custom_logo_path'] ?? null;
                if ($customLogo && Storage::disk('public')->exists($customLogo)) {
                    $raw = Storage::disk('public')->get($customLogo);
                    $logoSize = $this->assertSafeImageBinary($raw);
                    $logoBase64 = $this->optimizeAndEncodeImage($raw, 300, 'png');
                } elseif (file_exists(public_path('images/tut-wuri-handayani-kop.png'))) {
                    $raw = file_get_contents(public_path('images/tut-wuri-handayani-kop.png'));
                    $logoSize = $this->assertSafeImageBinary($raw);
                    $logoBase64 = $this->optimizeAndEncodeImage($raw, 300, 'png');
                } elseif (file_exists(public_path('images/tut-wuri-handayani.png'))) {
                    $raw = file_get_contents(public_path('images/tut-wuri-handayani.png'));
                    $logoSize = $this->assertSafeImageBinary($raw);
                    $logoBase64 = $this->optimizeAndEncodeImage($raw, 300, 'png');
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to load institution logo for document export: ' . $e->getMessage());
            }
        }

        $currentUser = Auth::user();
        $canViewAttendanceBiometrics = static function (?Attendance $att) use ($agenda, $currentUser): bool {
            if (! $att) {
                return false;
            }

            $att->setRelation('agenda', $agenda);

            if (! $currentUser) {
                return true;
            }

            return Gate::forUser($currentUser)->allows('view', $att);
        };

        // Embed media into optimized base64 data URIs (only when authorized by AttendancePolicy::view)
        $attendancesWithMedia = $agenda->attendances->map(function ($att) use ($canViewAttendanceBiometrics) {
            if (! $canViewAttendanceBiometrics($att)) {
                return [
                    'model' => $att,
                    'sig_base64' => null,
                    'selfie_base64' => null,
                ];
            }

            $sigBase64 = $this->encodeBiometricSignature($att->signature_path, "signature for attendance {$att->id}");

            $selfieBase64 = null;
            try {
                $raw = $this->readBiometricFile($att->selfie_path);
                if ($raw !== null) {
                    $selfieBase64 = $this->optimizeAndEncodeImage($raw, 160, 'jpeg', 85, true);
                }
            } catch (\Throwable $e) {
                Log::warning("Failed to process selfie for attendance {$att->id}: " . $e->getMessage());
            }

            return [
                'model' => $att,
                'sig_base64' => $sigBase64,
                'selfie_base64' => $selfieBase64,
            ];
        });

        // Pimpinan digital signature base64 (if attended and authorized)
        $pimpinanAtt = $agenda->pimpinan_attendance;
        $pimpinanSigBase64 = $canViewAttendanceBiometrics($pimpinanAtt)
            ? $this->encodeBiometricSignature($pimpinanAtt?->signature_path, 'meeting leader signature')
            : null;

        // Notulis digital signature base64 (if attended and authorized)
        $notulisAtt = $agenda->notulis_attendance;
        $notulisSigBase64 = $canViewAttendanceBiometrics($notulisAtt)
            ? $this->encodeBiometricSignature($notulisAtt?->signature_path, 'minute taker signature')
            : null;

        // Third signer digital signature base64 (if assigned to an attended ASN and enabled)
        $signer3SigBase64 = null;
        if (($resolvedConfig['show_signer3'] ?? false) && ($resolvedConfig['show_signer3_signature'] ?? false) && ! empty($resolvedConfig['signer3_user_id'])) {
            $signer3Entry = $attendancesWithMedia->first(
                fn (array $entry): bool => (int) $entry['model']->user_id === (int) $resolvedConfig['signer3_user_id']
            );
            $signer3SigBase64 = $signer3Entry['sig_base64'] ?? null;
        }

        // Documentation photos with optimized base64 for Word/PDF
        $documentationsWithMedia = $agenda->documentations->map(function ($doc) {
            $base64 = null;
            try {
                if ($doc->file_path && Storage::disk('public')->exists($doc->file_path)) {
                    $raw = Storage::disk('public')->get($doc->file_path);
                    $base64 = $this->optimizeAndEncodeImage($raw, 500, 'jpeg', 80);
                }
            } catch (\Throwable $e) {
                Log::warning("Failed to process documentation photo {$doc->id}: " . $e->getMessage());
            }

            return [
                'model' => $doc,
                'base64' => $base64,
            ];
        });

        return [
            'agenda' => $agenda,
            'config' => $resolvedConfig,
            'pageMode' => $pageMode,
            'logoBase64' => $logoBase64,
            'logoSize' => $logoSize,
            'attendances' => $attendancesWithMedia,
            'documentations' => $documentationsWithMedia,
            'pimpinanSigBase64' => $pimpinanSigBase64,
            'notulisSigBase64' => $notulisSigBase64,
            'signer3SigBase64' => $signer3SigBase64,
            'exportNotulensiHtml' => $this->embedInlineNotulenImages($agenda->formatted_notulensi),
            'exportKesimpulanHtml' => $this->embedInlineNotulenImages($agenda->formatted_kesimpulan),
            'generatedAt' => now(),
        ];
    }

    /**
     * Generate HTML document content with optimized media for Word or headless PDF conversion.
     *
     * @param  array<string,mixed>  $config  Report-config overrides for this single export.
     * @param  string  $pageMode  'named' or 'plain'; see prepareViewData().
     */
    public function generateDocumentContent(Agenda $agenda, array $config = [], string $pageMode = 'named'): string
    {
        $data = $this->prepareViewData($agenda, $config, $pageMode);

        return view('exports.word_berita_acara', $data)->render();
    }

    /**
     * Generate Microsoft Word-compatible document (.doc) for an Agenda.
     *
     * @param  array<string,mixed>  $config  Report-config overrides for this single export.
     */
    public function exportBeritaAcara(Agenda $agenda, array $config = []): Response
    {
        $content = $this->generateDocumentContent($agenda, $config);
        $safeSlug = Str::slug((string) ($agenda->slug ?: $agenda->judul_rapat)) ?: 'Rapat_' . ($agenda->id ?? 'Resmi');
        $filename = 'Berita_Acara_' . $safeSlug . '.doc';

        return response("\xef\xbb\xbf" . $content, 200, [
            'Content-Type' => 'application/vnd.ms-word; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'max-age=0',
            'X-Accel-Buffering' => 'no', // Bypass Nginx FastCGI buffer proxy caching
        ]);
    }

    /**
     * Downscale and optimize raw image binary, returning a chunked RFC 2397 Data URI.
     * Guarantees zero line-buffer overflow in MS Word / LibreOffice HTML parsers.
     *
     * Returns null when the payload is not a genuine, within-limits raster image.
     * Callers treat null as "omit this image" so a malformed or hostile upload can
     * never reach GD, nor bloat the generated document.
     */
    protected function optimizeAndEncodeImage(?string $binary, int $maxDim = 160, string $format = 'png', int $quality = 80, bool $cropSquare = false): ?string
    {
        if (!$binary) {
            return null;
        }

        if ($this->assertSafeImageBinary($binary) === null) {
            return null;
        }

        $mime = $format === 'jpeg' ? 'image/jpeg' : 'image/png';
        $encode = function (?string $payload) use ($mime): string {
            return 'data:' . $mime . ';base64,' . "\n" . rtrim(chunk_split(base64_encode($payload), 1000, "\n"));
        };

        // GD unavailable: the binary is already verified above, so embedding it
        // verbatim is safe. It simply will not be downscaled.
        if (! extension_loaded('gd')) {
            return $encode($binary);
        }

        try {
            $src = @imagecreatefromstring($binary);
            if (!$src) {
                return null;
            }

            // Always ensure alpha preservation on source image
            imagealphablending($src, false);
            imagesavealpha($src, true);

            $origW = imagesx($src);
            $origH = imagesy($src);

            if ($cropSquare) {
                $minDim = min($origW, $origH);
                $srcX = (int) round(($origW - $minDim) / 2);
                $srcY = (int) round(($origH - $minDim) / 2);
                $targetDim = min($maxDim, $minDim);

                $dst = imagecreatetruecolor($targetDim, $targetDim);
                if ($format === 'png') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                    imagefilledrectangle($dst, 0, 0, $targetDim, $targetDim, $transparent);
                } else {
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $targetDim, $targetDim, $white);
                }

                imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $targetDim, $targetDim, $minDim, $minDim);
                imagedestroy($src);
                $src = $dst;
            } elseif ($origW > $maxDim || $origH > $maxDim) {
                $ratio = min($maxDim / $origW, $maxDim / $origH);
                $targetW = max(1, (int) round($origW * $ratio));
                $targetH = max(1, (int) round($origH * $ratio));

                $dst = imagecreatetruecolor($targetW, $targetH);

                if ($format === 'png') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                    imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $transparent);
                } else {
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $white);
                }

                imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);
                imagedestroy($src);
                $src = $dst;
            }

            ob_start();
            if ($format === 'jpeg') {
                imagejpeg($src, null, $quality);
            } else {
                imagesavealpha($src, true);
                // Level 6 is the practical sweet spot; 9 costs a lot of CPU for
                // a few percent of size across hundreds of signatures.
                imagepng($src, null, 6);
            }
            $processed = ob_get_clean();
            imagedestroy($src);

            return $encode($processed ?: $binary);
        } catch (\Throwable $e) {
            Log::warning('Image optimization failed, embedding verified original: ' . $e->getMessage());
            return $encode($binary);
        }
    }

    /**
     * Verify that a binary blob really is a supported raster image of sane dimensions.
     *
     * The binary originates from user uploads, so it is treated as hostile: it is
     * sniffed rather than trusted, restricted to a known set of decoders, and capped
     * in pixel count so a crafted header cannot trigger a huge allocation.
     *
     * @return array{0:int,1:int}|null Decoded width/height, or null when rejected.
     */
    private function assertSafeImageBinary(string $binary): ?array
    {
        // getimagesizefromstring() lives in ext/standard and does not require GD,
        // but guard anyway so a stripped-down build degrades to "reject" instead
        // of raising a fatal Error.
        if (! function_exists('getimagesizefromstring')) {
            Log::warning('Image header inspection unavailable; refusing to embed unverified media.', [
                'bytes' => strlen($binary),
            ]);
            return null;
        }

        $info = @getimagesizefromstring($binary);
        if ($info === false || ! isset($info[0], $info[1], $info[2])) {
            Log::warning('Rejected non-image binary from document export', [
                'bytes' => strlen($binary),
            ]);
            return null;
        }

        [$width, $height, $type] = $info;

        $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
        if (! in_array($type, $allowedTypes, true)) {
            Log::warning('Rejected unsupported image type from document export', [
                'type' => $type,
                'bytes' => strlen($binary),
            ]);
            return null;
        }

        // Reject absurd pixel counts (decompression-bomb / GD CVE mitigation).
        if ($width <= 0 || $height <= 0 || $width > self::MAX_SOURCE_DIMENSION || $height > self::MAX_SOURCE_DIMENSION) {
            Log::warning('Rejected out-of-bounds image dimensions from document export', [
                'width' => $width,
                'height' => $height,
            ]);
            return null;
        }

        return [$width, $height];
    }

    /**
     * Read attendance biometric file from private local disk with legacy public disk fallback.
     */
    private function readBiometricFile(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->get($path);
            }
        }

        return null;
    }

    /**
     * Load and encode an attendance signature image for document export.
     */
    private function encodeBiometricSignature(?string $path, string $context): ?string
    {
        try {
            $raw = $this->readBiometricFile($path);

            return $raw !== null ? $this->optimizeAndEncodeImage($raw, 140, 'png') : null;
        } catch (\Throwable $e) {
            Log::warning("Failed to process {$context}: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Resolve local /storage/agendas/{id}/notulen_images/... <img> sources in-memory
     * to optimized RFC 2397 data URIs so Dompdf (with remote requests disabled) and
     * Word HTML exports render inline notulensi images cleanly without storing base64 in DB.
     */
    protected function embedInlineNotulenImages(?string $html): ?string
    {
        if ($html === null || trim($html) === '' || stripos($html, '<img') === false) {
            return $html;
        }

        $result = preg_replace_callback(
            '/<img\b([^>]*)>/i',
            function (array $matches): string {
                $attrs = $matches[1] ?? '';
                if (! preg_match('/\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attrs, $srcMatch)) {
                    return '';
                }

                $rawSrc = $srcMatch[1] !== '' ? $srcMatch[1] : ($srcMatch[2] ?? '');
                $safeSrc = \App\Support\Html::normalizeSafeImageSrc($rawSrc);
                if ($safeSrc === null) {
                    return '';
                }

                $diskRelPath = ltrim(substr($safeSrc, strlen('/storage/')), '/');
                if (! Storage::disk('public')->exists($diskRelPath)) {
                    return '';
                }

                $raw = Storage::disk('public')->get($diskRelPath);
                $format = str_ends_with(strtolower($diskRelPath), '.png') ? 'png' : 'jpeg';
                $dataUri = $this->optimizeAndEncodeImage($raw, 900, $format, 82);

                if ($dataUri === null) {
                    return '';
                }

                $updatedAttrs = preg_replace(
                    '/\bsrc\s*=\s*(?:"[^"]*"|\'[^\']*\')/i',
                    'src="'.e($dataUri).'"',
                    $attrs,
                    1
                );

                return '<img'.$updatedAttrs.'>';
            },
            $html
        );

        return is_string($result) ? $result : $html;
    }
}
