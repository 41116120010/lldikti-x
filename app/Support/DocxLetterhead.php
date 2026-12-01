<?php

namespace App\Support;

use App\Models\Agenda;
use App\Services\WordExportService;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\SimpleType\TblWidth;

/**
 * Shared editable Word letterhead (Kop Surat) builder rendered directly in the
 * Page 1 document body so users can click and edit every line cleanly in Word
 * and LibreOffice without negative table indent bleed.
 */
final class DocxLetterhead
{
    private const DEFAULT_MINISTRY_SINGLE_LINE = 'KEMENTERIAN PENDIDIKAN TINGGI, SAINS, DAN TEKNOLOGI';

    private const DEFAULT_MINISTRY_LINES = [
        'KEMENTERIAN PENDIDIKAN TINGGI,',
        'SAINS, DAN TEKNOLOGI',
    ];

    private const DEFAULT_AGENCY = 'LEMBAGA LAYANAN PENDIDIKAN TINGGI WILAYAH X';

    private const LEGACY_AGENCY = 'LEMBAGA LAYANAN PENDIDIKAN TINGGI (LLDIKTI) WILAYAH X';

    /**
     * Render the official Kop Surat table directly inside the Page 1 body.
     *
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $tempFiles
     */
    public static function render(
        Section $section,
        array $config,
        ?string $logoPath = null,
        array &$tempFiles = [],
    ): void {
        $totalWidthTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
        $showLogo = (bool) ($config['show_logo'] ?? true);

        $resolvedLogoPath = null;
        $logoDimsPt = null;

        if ($showLogo && $logoPath !== null && is_file($logoPath)) {
            $prepared = self::prepareLogoImage($logoPath, $tempFiles);
            if ($prepared !== null) {
                $resolvedLogoPath = $prepared['path'];
                $logoDimsPt = ['width' => $prepared['width'], 'height' => $prepared['height']];
            }
        }

        $table = $section->addTable([
            'unit' => TblWidth::TWIP,
            'width' => $totalWidthTwips,
            'layout' => 'fixed',
            'cellMarginTop' => 0,
            'cellMarginBottom' => 60,
            'cellMarginLeft' => 20,
            'cellMarginRight' => 20,
        ]);

        $row = $table->addRow(null, ['cantSplit' => true]);

        $cellStyle = [
            'borderBottomSize' => DocumentLayout::ptToBorderEighths(DocumentLayout::RULE_WEIGHT_PT),
            'borderBottomColor' => DocumentLayout::BORDER_COLOR,
            'vAlign' => 'center',
        ];

        if ($resolvedLogoPath !== null && $logoDimsPt !== null) {
            $logoColTwips = DocumentLayout::DOCX_KOP_LOGO_COL_TWIPS;
            $textColTwips = $totalWidthTwips - $logoColTwips;

            $logoCell = $row->addCell($logoColTwips, $cellStyle);
            $logoCell->addImage($resolvedLogoPath, [
                'width' => $logoDimsPt['width'],
                'height' => $logoDimsPt['height'],
                'alignment' => Jc::CENTER,
            ]);

            $textCell = $row->addCell($textColTwips, $cellStyle);
        } else {
            $textCell = $row->addCell($totalWidthTwips, $cellStyle);
        }

        foreach (self::resolveMinistryLines($config) as $indukLine) {
            $textCell->addText(
                self::xmlSafe(mb_strtoupper($indukLine)),
                [
                    'name' => DocumentLayout::KOP_FONT,
                    'size' => DocumentLayout::MINISTRY_SIZE_PT,
                    'bold' => false,
                ],
                [
                    'alignment' => Jc::CENTER,
                    'spaceBefore' => 0,
                    'spaceAfter' => 0,
                    'lineHeight' => 1.1,
                ]
            );
        }

        $textCell->addText(
            self::xmlSafe(mb_strtoupper(self::resolveAgencyName($config))),
            [
                'name' => DocumentLayout::KOP_FONT,
                'size' => DocumentLayout::DOCX_KOP_AGENCY_SIZE_PT,
                'bold' => true,
            ],
            [
                'alignment' => Jc::CENTER,
                'spaceBefore' => 20,
                'spaceAfter' => 20,
                'lineHeight' => 1.1,
            ]
        );

        foreach (self::resolveAddressLines($config) as $addrLine) {
            $textCell->addText(
                self::xmlSafeKeepSpaces($addrLine),
                [
                    'name' => DocumentLayout::KOP_FONT,
                    'size' => DocumentLayout::DOCX_KOP_ADDRESS_SIZE_PT,
                    'bold' => false,
                ],
                [
                    'alignment' => Jc::CENTER,
                    'spaceBefore' => 0,
                    'spaceAfter' => 0,
                    'lineHeight' => 1.15,
                ]
            );
        }

        $section->addText(
            '',
            ['name' => DocumentLayout::BODY_FONT, 'size' => 1],
            [
                'spaceBefore' => 0,
                'spaceAfter' => 140,
                'lineHeight' => 1.0,
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function resolveMinistryLines(array $config): array
    {
        $raw = trim((string) ($config['instansi_induk'] ?? implode("\n", self::DEFAULT_MINISTRY_LINES)));
        if ($raw === '') {
            return self::DEFAULT_MINISTRY_LINES;
        }

        if (mb_strtoupper($raw) === self::DEFAULT_MINISTRY_SINGLE_LINE) {
            return self::DEFAULT_MINISTRY_LINES;
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: [])));

        return $lines !== [] ? $lines : self::DEFAULT_MINISTRY_LINES;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function resolveAgencyName(array $config): string
    {
        $agency = trim((string) ($config['instansi_pelaksana'] ?? self::DEFAULT_AGENCY));
        if ($agency === '') {
            return self::DEFAULT_AGENCY;
        }

        if (mb_strtoupper($agency) === self::LEGACY_AGENCY) {
            return self::DEFAULT_AGENCY;
        }

        return $agency;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function resolveAddressLines(array $config): array
    {
        $raw = trim((string) ($config['alamat_kontak'] ?? Agenda::DEFAULT_REPORT_ALAMAT_KONTAK));
        if ($raw === '') {
            $raw = Agenda::DEFAULT_REPORT_ALAMAT_KONTAK;
        }

        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: [])));
    }

    /**
     * Validate logo dimensions, convert WebP via GD when needed, and fit inside
     * the editable letterhead box proportionally.
     *
     * @param  array<int, string>  $tempFiles
     * @return array{path: string, width: float, height: float}|null
     */
    private static function prepareLogoImage(string $logoPath, array &$tempFiles): ?array
    {
        $detected = @getimagesize($logoPath);
        $imageType = is_array($detected) ? ($detected[2] ?? null) : null;
        $mime = is_array($detected) ? ($detected['mime'] ?? '') : '';

        if (
            $imageType === IMAGETYPE_WEBP
            || $mime === 'image/webp'
            || str_ends_with(strtolower($logoPath), '.webp')
        ) {
            $converted = self::convertWebpToTempPng($logoPath, $tempFiles);
            if ($converted === null) {
                return null;
            }
            $logoPath = $converted;
            $detected = @getimagesize($logoPath);
        }

        if (! is_array($detected) || ($detected[0] ?? 0) <= 0 || ($detected[1] ?? 0) <= 0) {
            return null;
        }

        $scale = min(
            1.0,
            DocumentLayout::DOCX_KOP_LOGO_WIDTH_PT / $detected[0],
            DocumentLayout::DOCX_KOP_LOGO_HEIGHT_PT / $detected[1]
        );

        return [
            'path' => $logoPath,
            'width' => round($detected[0] * $scale, 1),
            'height' => round($detected[1] * $scale, 1),
        ];
    }

    /**
     * @param  array<int, string>  $tempFiles
     */
    private static function convertWebpToTempPng(string $sourcePath, array &$tempFiles): ?string
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatefromwebp')) {
            return null;
        }

        $raw = @file_get_contents($sourcePath);
        if ($raw === false || $raw === '') {
            return null;
        }

        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return null;
        }

        ob_start();
        imagepng($img);
        $pngBytes = ob_get_clean();
        imagedestroy($img);

        if ($pngBytes === false || $pngBytes === '') {
            return null;
        }

        $base = WordExportService::createTempFile('siperapat_kop_', $tempFiles);
        if ($base === null) {
            return null;
        }

        $pngPath = $base.'.png';
        if (@file_put_contents($pngPath, $pngBytes) === false) {
            return null;
        }
        $tempFiles[] = $pngPath;

        return $pngPath;
    }

    private static function xmlSafe(string $text): string
    {
        return htmlspecialchars(
            DocxHtmlRenderer::stripInvalidXmlControlChars($text),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    private static function xmlSafeKeepSpaces(string $text): string
    {
        $normalized = preg_replace('/[\r\n\t]+/u', ' ', trim($text)) ?? trim($text);

        return self::xmlSafe($normalized);
    }
}
