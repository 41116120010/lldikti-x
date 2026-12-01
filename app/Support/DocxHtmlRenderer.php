<?php

namespace App\Support;

use App\Services\WordExportService;
use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style;

/**
 * Shared HTML-to-PhpWord renderer for official LLDIKTI documents
 * (Berita Acara & Surat Edaran).
 */
final class DocxHtmlRenderer
{
    public const BULLET_LIST_STYLE = 'siperapat_bullet';

    public const DECIMAL_LIST_STYLE = 'siperapat_decimal';

    private const MAX_TABLE_SPAN = 50;

    private const MAX_LIST_DEPTH = 2;

    private const BLOCK_TAGS = [
        'p', 'div', 'h2', 'h3', 'h4', 'ul', 'ol', 'blockquote', 'hr', 'table', 'img',
    ];

    private const FONT_SIZE_MAP = [
        1 => 8.0,
        2 => 10.0,
        3 => 12.0,
        4 => 14.0,
        5 => 18.0,
        6 => 24.0,
        7 => 36.0,
    ];

    private const NAMED_COLORS = [
        'black' => '000000',
        'white' => 'FFFFFF',
        'red' => 'DC2626',
        'blue' => '1D4ED8',
        'navy' => '1E3A8A',
        'green' => '059669',
        'gray' => '64748B',
        'grey' => '64748B',
        'slate' => '334155',
    ];

    /**
     * Register native Word numbering styles (bullet & multilevel decimal) on the PhpWord instance.
     * Safe to invoke multiple times (PhpWord Style registry is idempotent by style name).
     */
    public static function registerNumberingStyles(PhpWord $word): void
    {
        $word->addNumberingStyle(self::BULLET_LIST_STYLE, self::bulletNumberingDefinition());
        $word->addNumberingStyle(self::DECIMAL_LIST_STYLE, self::decimalNumberingDefinition());
    }

    /**
     * @return array<string,mixed>
     */
    private static function bulletNumberingDefinition(): array
    {
        return [
            'type' => 'multilevel',
            'levels' => [
                [
                    'format' => 'bullet',
                    'text' => '•',
                    'left' => 360,
                    'hanging' => 360,
                    'tabPos' => 360,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
                [
                    'format' => 'bullet',
                    'text' => '◦',
                    'left' => 720,
                    'hanging' => 360,
                    'tabPos' => 720,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
                [
                    'format' => 'bullet',
                    'text' => '▪',
                    'left' => 1080,
                    'hanging' => 360,
                    'tabPos' => 1080,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function decimalNumberingDefinition(): array
    {
        return [
            'type' => 'multilevel',
            'levels' => [
                [
                    'format' => 'decimal',
                    'text' => '%1.',
                    'left' => 360,
                    'hanging' => 360,
                    'tabPos' => 360,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
                [
                    'format' => 'lowerLetter',
                    'text' => '%2.',
                    'left' => 720,
                    'hanging' => 360,
                    'tabPos' => 720,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
                [
                    'format' => 'lowerRoman',
                    'text' => '%3.',
                    'left' => 1080,
                    'hanging' => 360,
                    'tabPos' => 1080,
                    'font' => 'Arial',
                    'alignment' => 'left',
                ],
            ],
        ];
    }

    private static function ensureNumberingStyleRegistered(string $styleName): void
    {
        if (Style::getStyle($styleName) !== null) {
            return;
        }

        if ($styleName === self::BULLET_LIST_STYLE) {
            Style::addNumberingStyle(self::BULLET_LIST_STYLE, self::bulletNumberingDefinition());
        } elseif ($styleName === self::DECIMAL_LIST_STYLE) {
            Style::addNumberingStyle(self::DECIMAL_LIST_STYLE, self::decimalNumberingDefinition());
        }
    }

    /**
     * Split sanitised HTML into sequential segments: prose blocks vs top-level tables.
     * Ensures <table> elements never end up nested inside a bordered prose box table.
     *
     * @return list<array{type: 'prose'|'table', nodes?: list<DOMNode>, node?: DOMElement}>
     */
    public static function segmentBlocks(?string $html): array
    {
        $clean = trim((string) $html);
        if ($clean === '') {
            return [];
        }

        $root = self::parseRoot($clean);
        if ($root === null) {
            return [];
        }

        $flattened = [];
        self::collectTopLevelBlocks($root, $flattened);

        $segments = [];
        $proseBuffer = [];

        foreach ($flattened as $node) {
            if ($node instanceof DOMElement && strtolower($node->tagName) === 'table') {
                if ($proseBuffer !== []) {
                    $segments[] = ['type' => 'prose', 'nodes' => $proseBuffer];
                    $proseBuffer = [];
                }
                $segments[] = ['type' => 'table', 'node' => $node];

                continue;
            }

            if ($node->nodeType === XML_TEXT_NODE && trim($node->nodeValue ?? '') === '') {
                if ($proseBuffer === []) {
                    continue;
                }
            }

            $proseBuffer[] = $node;
        }

        if ($proseBuffer !== []) {
            $segments[] = ['type' => 'prose', 'nodes' => $proseBuffer];
        }

        return $segments;
    }

    /**
     * Render raw/sanitised HTML directly into a PhpWord container (Section or Cell).
     *
     * @param  array<string,mixed>  $options
     */
    public static function renderHtml(mixed $container, ?string $html, array $options = []): void
    {
        $clean = trim((string) $html);
        if ($clean === '') {
            return;
        }

        $root = self::parseRoot($clean);
        if ($root === null) {
            $fallback = self::xmlSafe(trim(strip_tags($clean)));
            if ($fallback !== '') {
                $container->addText($fallback, self::baseFontStyle($options), self::paragraphStyle($options));
            }

            return;
        }

        $nodes = [];
        foreach ($root->childNodes as $child) {
            $nodes[] = $child;
        }

        self::renderNodes($container, $nodes, $options);
    }

    /**
     * Render a list of DOMNodes into a PhpWord container (Section or Cell).
     *
     * @param  list<DOMNode>  $nodes
     * @param  array<string,mixed>  $options
     */
    public static function renderNodes(mixed $container, array $nodes, array $options = []): void
    {
        $inlineBuffer = [];
        $renderedAny = false;

        $flushInline = static function () use (&$inlineBuffer, $container, $options, &$renderedAny): void {
            if ($inlineBuffer === []) {
                return;
            }

            if (self::hasVisibleInlineContent($inlineBuffer)) {
                $run = $container->addTextRun(self::paragraphStyle($options));
                $font = self::baseFontStyle($options);
                foreach ($inlineBuffer as $inlineNode) {
                    self::appendInlineNode($run, $inlineNode, $font, $options);
                }
                $renderedAny = true;
            }

            $inlineBuffer = [];
        };

        $total = count($nodes);
        foreach ($nodes as $index => $node) {
            if ($node instanceof DOMElement) {
                $tag = strtolower($node->tagName);

                if (in_array($tag, self::BLOCK_TAGS, true)) {
                    $flushInline();
                    $isLast = self::isEffectivelyLastBlock($nodes, $index, $total);

                    if ($tag === 'table') {
                        // Tables inside a prose container should only appear via segmentBlocks() at section level,
                        // or flattened as text rows when nested inside a cell.
                        if (! ($options['allowNestedTables'] ?? false)) {
                            self::renderTableAsFallbackParagraphs($container, $node, $options);
                            $renderedAny = true;
                        }
                    } else {
                        self::renderBlockElement($container, $node, $tag, $options, $isLast);
                        $renderedAny = true;
                    }

                    continue;
                }
            }

            $inlineBuffer[] = $node;
        }

        $flushInline();

        if (! $renderedAny && ($options['requireParagraph'] ?? false)) {
            $container->addText('', self::baseFontStyle($options), self::paragraphStyle($options, spaceAfterPt: 0));
        }
    }

    /**
     * Render a DOM <table> as a top-level full-width fixed-grid PhpWord table.
     *
     * @param  array<string,mixed>  $options
     */
    public static function renderTable(mixed $section, DOMElement $tableNode, float $contentWidthCm, array $options = []): void
    {
        $rows = self::collectTableRows($tableNode);
        if ($rows === []) {
            return;
        }

        $maxCols = 1;
        foreach ($rows as $rowMeta) {
            $colSum = 0;
            foreach ($rowMeta['cells'] as $cell) {
                $colSum += min(self::MAX_TABLE_SPAN, max(1, (int) ($cell->getAttribute('colspan') ?: 1)));
            }
            $maxCols = max($maxCols, $colSum);
        }

        $totalTwips = DocumentLayout::cmToTwips($contentWidthCm);
        $colTwips = self::computeTableColumnWidths($rows, $maxCols, $totalTwips);

        $tableStyle = [
            'unit' => TblWidth::TWIP,
            'width' => $totalTwips,
            'layout' => 'fixed',
            'borderSize' => DocumentLayout::ptToBorderEighths(DocumentLayout::BORDER_PT),
            'borderColor' => DocumentLayout::BORDER_COLOR,
            'cellMarginTop' => 60,
            'cellMarginBottom' => 60,
            'cellMarginLeft' => 80,
            'cellMarginRight' => 80,
        ];

        $table = $section->addTable($tableStyle);

        $activeRowSpans = array_fill(0, $maxCols, 0);

        foreach ($rows as $rowIndex => $rowMeta) {
            $rowStyle = ['cantSplit' => true];
            $isHeaderRow = $rowMeta['isHeader'] || ($rowIndex === 0 && self::rowIsAllTh($rowMeta['cells']));
            if ($isHeaderRow) {
                $rowStyle['tblHeader'] = true;
            }

            $phpRow = $table->addRow(null, $rowStyle);
            $domCells = $rowMeta['cells'];
            $domIdx = 0;
            $colCursor = 0;

            while ($colCursor < $maxCols) {
                if ($activeRowSpans[$colCursor] > 0) {
                    $activeRowSpans[$colCursor]--;
                    $phpRow->addCell($colTwips[$colCursor], [
                        'vMerge' => 'continue',
                        'vAlign' => 'center',
                    ])->addText('', self::baseFontStyle($options), self::paragraphStyle($options, spaceAfterPt: 0));
                    $colCursor++;

                    continue;
                }

                if (! isset($domCells[$domIdx])) {
                    $phpRow->addCell($colTwips[$colCursor], ['vAlign' => 'top'])
                        ->addText('', self::baseFontStyle($options), self::paragraphStyle($options, spaceAfterPt: 0));
                    $colCursor++;

                    continue;
                }

                $domCell = $domCells[$domIdx++];
                $colSpan = min(self::MAX_TABLE_SPAN, max(1, (int) ($domCell->getAttribute('colspan') ?: 1)));
                $colSpan = min($colSpan, $maxCols - $colCursor);
                $rowSpan = min(self::MAX_TABLE_SPAN, max(1, (int) ($domCell->getAttribute('rowspan') ?: 1)));

                $cellWidthTwips = 0;
                for ($i = 0; $i < $colSpan; $i++) {
                    $cellWidthTwips += $colTwips[$colCursor + $i];
                    if ($rowSpan > 1) {
                        $activeRowSpans[$colCursor + $i] = $rowSpan - 1;
                    }
                }

                $isTh = strtolower($domCell->tagName) === 'th';
                $cellStyle = [
                    'vAlign' => $isTh ? 'center' : 'top',
                ];
                if ($colSpan > 1) {
                    $cellStyle['gridSpan'] = $colSpan;
                }
                if ($rowSpan > 1) {
                    $cellStyle['vMerge'] = 'restart';
                }
                if ($isTh) {
                    $cellStyle['shading'] = ['fill' => DocumentLayout::ATTENDANCE_HEADER_FILL];
                }

                $phpCell = $phpRow->addCell($cellWidthTwips, $cellStyle);

                $cellOptions = array_merge($options, [
                    'fontSizePt' => min((float) ($options['fontSizePt'] ?? 12.0), 11.0),
                    'lineHeight' => (float) ($options['lineHeight'] ?? 1.15),
                    'defaultAlign' => self::extractAlignment($domCell, 'left'),
                    'defaultBold' => $isTh,
                    'spaceAfterPt' => 0.0,
                    'requireParagraph' => true,
                    'allowNestedTables' => false,
                    'useNativeLists' => false,
                    'maxImageWidthCm' => max(2.0, round(($cellWidthTwips / 566.929) - 0.35, 2)),
                ]);
                unset($cellOptions['linePt']);

                $cellChildren = [];
                foreach ($domCell->childNodes as $child) {
                    $cellChildren[] = $child;
                }
                self::renderNodes($phpCell, $cellChildren, $cellOptions);

                $colCursor += $colSpan;
            }
        }
    }

    private static function parseRoot(string $html): ?DOMElement
    {
        if (! class_exists(DOMDocument::class)) {
            return null;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $wrapped = '<?xml encoding="utf-8" ?><div id="docx-html-root">'.$html.'</div>';
        $loaded = $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        foreach ($dom->getElementsByTagName('div') as $div) {
            if ($div->getAttribute('id') === 'docx-html-root') {
                return $div;
            }
        }

        return $dom->documentElement instanceof DOMElement ? $dom->documentElement : null;
    }

    /**
     * Flatten blocks containing nested <table> so tables always surface at top level.
     *
     * @param  list<DOMNode>  $out
     */
    private static function collectTopLevelBlocks(DOMNode $parent, array &$out): void
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) !== 'table' && self::containsTableDescendant($child)) {
                self::collectTopLevelBlocks($child, $out);

                continue;
            }

            $out[] = $child;
        }
    }

    private static function containsTableDescendant(DOMElement $element): bool
    {
        return $element->getElementsByTagName('table')->length > 0;
    }

    /**
     * @param  array<string,mixed>  $options
     */
    private static function renderBlockElement(mixed $container, DOMElement $element, string $tag, array $options, bool $isLast): void
    {
        if ($tag === 'img') {
            self::renderImageElement($container, $element, $options, null, $isLast);

            return;
        }

        if ($tag === 'hr') {
            $container->addText(
                '',
                ['name' => $options['fontName'] ?? 'Arial', 'size' => 2],
                [
                    'borderBottomSize' => 6,
                    'borderBottomColor' => '94A3B8',
                    'spaceBefore' => 40,
                    'spaceAfter' => $isLast ? 0 : 80,
                ]
            );

            return;
        }

        if ($tag === 'ul' || $tag === 'ol') {
            self::renderList($container, $element, $tag, 0, $options, $isLast);

            return;
        }

        if ($tag === 'blockquote') {
            $pStyle = self::paragraphStyle($options, align: self::extractAlignment($element, 'left'), spaceBeforePt: 2, spaceAfterPt: $isLast ? 0 : 4);
            $pStyle['indentation'] = ['left' => 360];
            $run = $container->addTextRun($pStyle);
            $font = array_merge(self::baseFontStyle($options), ['italic' => true, 'color' => '334155']);
            self::appendInlineChildren($run, $element, $font);

            return;
        }

        if (in_array($tag, ['h2', 'h3', 'h4'], true)) {
            $basePt = (float) ($options['fontSizePt'] ?? 12.0);
            $sizePt = match ($tag) {
                'h2' => $basePt + 2.0,
                'h3' => $basePt + 1.0,
                default => $basePt,
            };
            $align = self::extractAlignment($element, 'left');
            $pStyle = self::paragraphStyle($options, align: $align, spaceBeforePt: 4, spaceAfterPt: $isLast ? 0 : 3);
            $pStyle['keepNext'] = true;
            $font = array_merge(self::baseFontStyle($options), ['size' => $sizePt, 'bold' => true]);
            $run = $container->addTextRun($pStyle);
            self::appendInlineChildren($run, $element, $font);

            return;
        }

        // <p> or <div>: if it contains child block elements, recurse; otherwise emit one paragraph run.
        if (self::hasDirectBlockChild($element)) {
            $children = [];
            foreach ($element->childNodes as $child) {
                $children[] = $child;
            }
            $explicitAlign = '';
            if ($element->hasAttribute('style') && preg_match('/text-align\s*:\s*(left|center|right|justify|both)/i', $element->getAttribute('style'), $m)) {
                $explicitAlign = strtolower($m[1]);
            } elseif ($element->hasAttribute('align')) {
                $explicitAlign = strtolower(trim($element->getAttribute('align')));
            }
            $nextOptions = $options;
            if ($explicitAlign !== '') {
                $normalizedExplicit = self::normalizeAlignment($explicitAlign);
                $nextOptions['defaultAlign'] = $normalizedExplicit;
                $nextOptions['explicitBlockAlign'] = $normalizedExplicit;
            }
            self::renderNodes($container, $children, $nextOptions);

            return;
        }

        if (! self::hasVisibleInlineContent(iterator_to_array($element->childNodes))) {
            return;
        }

        $align = self::extractAlignment($element, $options['defaultAlign'] ?? 'both');
        $spaceAfter = $isLast ? 0.0 : (float) ($options['spaceAfterPt'] ?? 4.0);
        $pStyle = self::paragraphStyle($options, align: $align, spaceBeforePt: 0.0, spaceAfterPt: $spaceAfter);
        $font = self::applyElementStyles(self::baseFontStyle($options), $element);
        $run = $container->addTextRun($pStyle);
        self::appendInlineChildren($run, $element, $font, $options);
    }

    /**
     * @param  array<string,mixed>  $options
     */
    private static function renderList(mixed $container, DOMElement $listNode, string $listTag, int $level, array $options, bool $isLast): void
    {
        $items = [];
        foreach ($listNode->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'li') {
                $items[] = $child;
            }
        }

        $useNativeLists = (bool) ($options['useNativeLists'] ?? true)
            && ($container instanceof AbstractContainer || method_exists($container, 'addListItemRun'));
        $listStyleName = $listTag === 'ol' ? self::DECIMAL_LIST_STYLE : self::BULLET_LIST_STYLE;
        if ($useNativeLists) {
            self::ensureNumberingStyleRegistered($listStyleName);
        }

        $bullets = ['• ', '◦ ', '▪ '];
        $bullet = $bullets[$level % count($bullets)];
        $itemCount = count($items);
        $num = 1;

        foreach ($items as $idx => $li) {
            $prefix = $listTag === 'ol' ? ($num++.'. ') : $bullet;
            $inlineChildren = [];
            $nestedLists = [];

            foreach ($li->childNodes as $liChild) {
                if ($liChild instanceof DOMElement && in_array(strtolower($liChild->tagName), ['ul', 'ol'], true)) {
                    $nestedLists[] = $liChild;
                } else {
                    $inlineChildren[] = $liChild;
                }
            }

            $isVeryLast = $isLast && ($idx === $itemCount - 1) && $nestedLists === [];
            $itemSpaceAfter = $isVeryLast ? 0.0 : (float) ($options['listSpaceAfterPt'] ?? 2.0);
            $pStyle = self::paragraphStyle(
                $options,
                align: self::extractAlignment($li, $options['defaultAlign'] ?? 'both'),
                spaceBeforePt: 0.0,
                spaceAfterPt: $itemSpaceAfter
            );

            $font = self::applyElementStyles(self::baseFontStyle($options), $li);
            $hasInline = self::hasVisibleInlineContent($inlineChildren);

            if ($hasInline || $nestedLists === []) {
                if ($useNativeLists) {
                    $clampedDepth = min(self::MAX_LIST_DEPTH, max(0, $level));
                    $run = $container->addListItemRun($clampedDepth, $listStyleName, $pStyle);
                    if ($hasInline) {
                        foreach ($inlineChildren as $inlineChild) {
                            self::appendInlineNode($run, $inlineChild, $font, $options);
                        }
                    } else {
                        $run->addText('', $font);
                    }
                } else {
                    $leftStep = (int) ($options['listLeftStepTwips'] ?? 360);
                    $hanging = (int) ($options['listHangingTwips'] ?? 220);
                    $pStyle['indentation'] = [
                        'left' => $leftStep * ($level + 1),
                        'hanging' => $hanging,
                    ];

                    $run = $container->addTextRun($pStyle);
                    $run->addText(self::xmlSafe($prefix), $font);
                    foreach ($inlineChildren as $inlineChild) {
                        self::appendInlineNode($run, $inlineChild, $font, $options);
                    }
                }
            }

            $nestedCount = count($nestedLists);
            foreach ($nestedLists as $nIdx => $nested) {
                self::renderList(
                    $container,
                    $nested,
                    strtolower($nested->tagName),
                    $level + 1,
                    $options,
                    $isLast && ($idx === $itemCount - 1) && ($nIdx === $nestedCount - 1)
                );
            }
        }
    }

    /**
     * @param  array<string,mixed>  $fontStyle
     * @param  array<string,mixed>  $options
     */
    private static function appendInlineChildren(mixed $run, DOMNode $parent, array $fontStyle, array $options = []): void
    {
        foreach ($parent->childNodes as $child) {
            self::appendInlineNode($run, $child, $fontStyle, $options);
        }
    }

    /**
     * @param  array<string,mixed>  $fontStyle
     * @param  array<string,mixed>  $options
     */
    private static function appendInlineNode(mixed $run, DOMNode $node, array $fontStyle, array $options = []): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $raw = $node->nodeValue ?? '';
            $normalized = preg_replace('/[ \t\r\n]+/u', ' ', $raw) ?? '';
            if ($normalized !== '') {
                $run->addText(self::xmlSafe($normalized), $fontStyle);
            }

            return;
        }

        if (! $node instanceof DOMElement) {
            return;
        }

        $tag = strtolower($node->tagName);

        if ($tag === 'br') {
            $run->addTextBreak();

            return;
        }

        if ($tag === 'img') {
            $resolved = self::resolveRenderableImage($node, $options);
            if ($resolved !== null) {
                try {
                    $run->addImage($resolved['path'], [
                        'width' => $resolved['widthPt'],
                        'height' => $resolved['heightPt'],
                    ]);
                } catch (\Throwable) {
                    // Omit unreadable image gracefully without aborting DOCX generation.
                }
            }

            return;
        }

        $nextStyle = self::applyElementStyles($fontStyle, $node);

        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            $label = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            if ($label === '') {
                $label = $href;
            }

            if ($href !== '' && self::isSafeExternalLink($href)) {
                $linkStyle = array_merge($nextStyle, [
                    'color' => '1D4ED8',
                    'underline' => 'single',
                ]);
                $run->addLink(self::xmlSafe($href), self::xmlSafe($label), $linkStyle);

                return;
            }
        }

        self::appendInlineChildren($run, $node, $nextStyle, $options);
    }

    /**
     * Render a standalone <img> block (including <p><img ...></p>) with aligned container paragraph.
     *
     * @param  array<string,mixed>  $options
     */
    private static function renderImageElement(mixed $container, DOMElement $imgNode, array $options, ?string $parentAlign = null, bool $isLast = false): void
    {
        $resolved = self::resolveRenderableImage($imgNode, $options);
        if ($resolved === null) {
            return;
        }

        $align = $parentAlign
            ?? ($options['explicitBlockAlign'] ?? null)
            ?? self::extractImageAlignment($imgNode);

        if ($align === 'both') {
            $align = 'center';
        }

        $pStyle = self::paragraphStyle(
            $options,
            align: $align,
            spaceBeforePt: 2.0,
            spaceAfterPt: $isLast ? 0.0 : (float) ($options['spaceAfterPt'] ?? 6.0)
        );
        $pStyle['keepLines'] = true;

        try {
            $run = $container->addTextRun($pStyle);
            $run->addImage($resolved['path'], [
                'width' => $resolved['widthPt'],
                'height' => $resolved['heightPt'],
            ]);
        } catch (\Throwable) {
            // Omit unreadable image gracefully without breaking document export.
        }
    }

    /**
     * Resolve a local public disk image path and scaled dimensions in points.
     *
     * @param  array<string,mixed>  $options
     * @return array{path: string, widthPt: float, heightPt: float}|null
     */
    private static function resolveRenderableImage(DOMElement $imgNode, array $options): ?array
    {
        $safeSrc = Html::normalizeSafeImageSrc($imgNode->getAttribute('src'));
        if ($safeSrc === null) {
            return null;
        }

        $diskRelPath = ltrim(substr($safeSrc, strlen('/storage/')), '/');
        if (! Storage::disk('public')->exists($diskRelPath)) {
            return null;
        }

        $fullPath = Storage::disk('public')->path($diskRelPath);
        if (! is_string($fullPath) || ! is_file($fullPath)) {
            return null;
        }

        $info = @getimagesize($fullPath);
        if (! is_array($info) || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0) {
            return null;
        }

        [$origW, $origH, $imageType] = $info;
        if (! in_array($imageType, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }

        $renderPath = $fullPath;
        if ($imageType === IMAGETYPE_WEBP) {
            if (! extension_loaded('gd') || ! function_exists('imagecreatefromwebp')) {
                return null;
            }
            $gdImg = @imagecreatefromwebp($fullPath);
            if (! $gdImg) {
                return null;
            }
            $tracked = [];
            $tmpBase = WordExportService::createTempFile('siperapat_docx_webp_', $tracked);
            if ($tmpBase === null) {
                imagedestroy($gdImg);

                return null;
            }
            $pngPath = $tmpBase.'.png';
            imagesavealpha($gdImg, true);
            $saved = @imagepng($gdImg, $pngPath, 6);
            imagedestroy($gdImg);
            @unlink($tmpBase);

            if (! $saved || ! is_file($pngPath)) {
                return null;
            }

            if (isset($options['tempFileCollector']) && is_callable($options['tempFileCollector'])) {
                ($options['tempFileCollector'])($pngPath);
            }
            $renderPath = $pngPath;
        }

        $maxContentWidthCm = (float) ($options['maxImageWidthCm'] ?? $options['contentWidthCm'] ?? DocumentLayout::contentWidthCm());
        $maxWidthPt = DocumentLayout::cmToPt($maxContentWidthCm);
        $targetWidthPt = $maxWidthPt * 0.65;

        $style = $imgNode->getAttribute('style');
        if ($style !== '' && preg_match('/(?:^|;)\s*width\s*:\s*(\d{1,3}(?:\.\d+)?)%/i', $style, $m)) {
            $pct = max(15.0, min(100.0, (float) $m[1]));
            $targetWidthPt = $maxWidthPt * ($pct / 100.0);
        } elseif ($style !== '' && preg_match('/(?:^|;)\s*width\s*:\s*(\d{2,4})px/i', $style, $m)) {
            $targetWidthPt = min($maxWidthPt, max(45.0, DocumentLayout::pxToPt((float) $m[1])));
        } elseif ($imgNode->hasAttribute('width') && preg_match('/^\d{2,4}$/', trim($imgNode->getAttribute('width')))) {
            $targetWidthPt = min($maxWidthPt, max(45.0, DocumentLayout::pxToPt((float) $imgNode->getAttribute('width'))));
        }

        $targetWidthPt = min($maxWidthPt, max(36.0, $targetWidthPt));
        $targetHeightPt = $targetWidthPt * ($origH / $origW);

        // Keep tall portrait images inside a printable A4 page frame
        $maxHeightPt = 500.0;
        if ($targetHeightPt > $maxHeightPt) {
            $scale = $maxHeightPt / $targetHeightPt;
            $targetHeightPt = $maxHeightPt;
            $targetWidthPt *= $scale;
        }

        return [
            'path' => $renderPath,
            'widthPt' => round($targetWidthPt, 1),
            'heightPt' => round($targetHeightPt, 1),
        ];
    }

    private static function extractImageAlignment(DOMElement $imgNode): string
    {
        $style = strtolower($imgNode->getAttribute('style'));
        if (preg_match('/(?:^|;)\s*margin\s*:\s*([^;]+)/', $style, $m)) {
            $parts = preg_split('/\s+/', trim($m[1])) ?: [];
            if (count($parts) === 2 && $parts[1] === 'auto') {
                return 'center';
            }
            if (count($parts) >= 4) {
                $right = $parts[1];
                $left = $parts[3];
                if ($right === 'auto' && $left === 'auto') {
                    return 'center';
                }
                if ($left === 'auto' && $right !== 'auto') {
                    return 'right';
                }
                if ($right === 'auto' && $left !== 'auto') {
                    return 'left';
                }
            }
        }

        return 'center';
    }

    /**
     * @param  array<string,mixed>  $baseStyle
     * @return array<string,mixed>
     */
    private static function applyElementStyles(array $baseStyle, DOMElement $element): array
    {
        $tag = strtolower($element->tagName);
        $style = $baseStyle;

        match ($tag) {
            'b', 'strong' => $style['bold'] = true,
            'i', 'em' => $style['italic'] = true,
            'u' => $style['underline'] = 'single',
            's', 'del', 'strike' => $style['strikethrough'] = true,
            'sup' => $style['superScript'] = true,
            'sub' => $style['subScript'] = true,
            default => null,
        };

        if ($tag === 'font') {
            if ($element->hasAttribute('color')) {
                $hex = self::parseColor($element->getAttribute('color'));
                if ($hex !== null) {
                    $style['color'] = $hex;
                }
            }
            if ($element->hasAttribute('size')) {
                $sizeKey = (int) $element->getAttribute('size');
                if (isset(self::FONT_SIZE_MAP[$sizeKey])) {
                    $style['size'] = self::FONT_SIZE_MAP[$sizeKey];
                }
            }
        }

        if ($element->hasAttribute('style')) {
            foreach (explode(';', $element->getAttribute('style')) as $decl) {
                if (! str_contains($decl, ':')) {
                    continue;
                }
                [$prop, $val] = array_map('trim', explode(':', $decl, 2));
                $prop = strtolower($prop);
                $valLower = strtolower($val);

                if ($prop === 'color') {
                    $hex = self::parseColor($val);
                    if ($hex !== null) {
                        $style['color'] = $hex;
                    }
                } elseif ($prop === 'font-weight' && in_array($valLower, ['bold', 'bolder', '600', '700', '800'], true)) {
                    $style['bold'] = true;
                } elseif ($prop === 'font-style' && $valLower === 'italic') {
                    $style['italic'] = true;
                } elseif ($prop === 'text-decoration') {
                    if (str_contains($valLower, 'underline')) {
                        $style['underline'] = 'single';
                    }
                    if (str_contains($valLower, 'line-through')) {
                        $style['strikethrough'] = true;
                    }
                } elseif ($prop === 'font-size') {
                    if (preg_match('/^(\d+(?:\.\d+)?)\s*(pt|px)$/i', $valLower, $m)) {
                        $num = (float) $m[1];
                        $pt = $m[2] === 'px' ? round($num * 0.75, 1) : $num;
                        if ($pt >= 6.0 && $pt <= 48.0) {
                            $style['size'] = $pt;
                        }
                    }
                }
            }
        }

        return $style;
    }

    private static function extractAlignment(DOMElement $element, string $fallback = 'both'): string
    {
        $raw = '';
        if ($element->hasAttribute('style') && preg_match('/text-align\s*:\s*(left|center|right|justify|both)/i', $element->getAttribute('style'), $m)) {
            $raw = strtolower($m[1]);
        } elseif ($element->hasAttribute('align')) {
            $raw = strtolower(trim($element->getAttribute('align')));
        }

        return self::normalizeAlignment($raw, $fallback);
    }

    private static function normalizeAlignment(?string $raw, string $fallback = 'both'): string
    {
        $normalizedFallback = match (strtolower(trim($fallback))) {
            'left' => 'left',
            'center' => 'center',
            'right' => 'right',
            default => 'both',
        };

        return match (strtolower(trim((string) $raw))) {
            'left' => 'left',
            'center' => 'center',
            'right' => 'right',
            'justify', 'both' => 'both',
            default => $normalizedFallback,
        };
    }

    private static function parseColor(string $value): ?string
    {
        $v = trim($value);
        if (preg_match('/^#([0-9a-f]{6})$/i', $v, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/^#([0-9a-f]{3})$/i', $v, $m)) {
            $h = strtoupper($m[1]);

            return $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
        }
        if (preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/i', $v, $m)) {
            return sprintf('%02X%02X%02X', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }

        return self::NAMED_COLORS[strtolower($v)] ?? null;
    }

    private static function isSafeExternalLink(string $href): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $href)) {
            return false;
        }
        $scheme = parse_url($href, PHP_URL_SCHEME);
        if ($scheme === null || $scheme === false || $scheme === '') {
            return true;
        }

        return in_array(strtolower($scheme), ['http', 'https', 'mailto', 'tel'], true);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private static function baseFontStyle(array $options): array
    {
        $font = [
            'name' => $options['fontName'] ?? 'Times New Roman',
            'size' => (float) ($options['fontSizePt'] ?? 12.0),
        ];

        if (! empty($options['defaultBold'])) {
            $font['bold'] = true;
        }

        return $font;
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private static function paragraphStyle(
        array $options,
        ?string $align = null,
        float $spaceBeforePt = 0.0,
        ?float $spaceAfterPt = null,
    ): array {
        $resolvedAfterPt = $spaceAfterPt ?? (float) ($options['spaceAfterPt'] ?? 0.0);
        $beforeTwips = DocumentLayout::ptToTwips($spaceBeforePt);
        $afterTwips = DocumentLayout::ptToTwips($resolvedAfterPt);
        $resolvedAlign = self::normalizeAlignment($align ?? ($options['defaultAlign'] ?? 'both'));

        return [
            'alignment' => $resolvedAlign,
            'spaceBefore' => $beforeTwips,
            'spaceAfter' => $afterTwips,
            'lineHeight' => (float) ($options['lineHeight'] ?? 1.15),
        ];
    }

    /**
     * Compute smart proportional column widths (in twips) based on header/body text length
     * so narrow columns (No, Kode, %, short numbers) stay compact while prose columns expand,
     * with exact sum === $totalTwips (zero overflow) and full colspan/rowspan awareness.
     *
     * @param  list<array{isHeader: bool, cells: list<DOMElement>}>  $rows
     * @return list<int>
     */
    private static function computeTableColumnWidths(array $rows, int $maxCols, int $totalTwips): array
    {
        if ($maxCols <= 1) {
            return [$totalTwips];
        }

        $maxLen = array_fill(0, $maxCols, 0);
        $headerLen = array_fill(0, $maxCols, 0);
        $headerText = array_fill(0, $maxCols, '');
        $spanFloor = array_fill(0, $maxCols, 0);
        $activeRowSpans = array_fill(0, $maxCols, 0);

        foreach ($rows as $rowIndex => $rowMeta) {
            $isHeaderRow = $rowMeta['isHeader'] || ($rowIndex === 0 && self::rowIsAllTh($rowMeta['cells']));
            $domCells = $rowMeta['cells'];
            $domIdx = 0;
            $colCursor = 0;

            while ($colCursor < $maxCols) {
                if ($activeRowSpans[$colCursor] > 0) {
                    $activeRowSpans[$colCursor]--;
                    $colCursor++;

                    continue;
                }

                if (! isset($domCells[$domIdx])) {
                    $colCursor++;

                    continue;
                }

                $domCell = $domCells[$domIdx++];
                $colSpan = min(self::MAX_TABLE_SPAN, max(1, (int) ($domCell->getAttribute('colspan') ?: 1)));
                $colSpan = min($colSpan, $maxCols - $colCursor);
                $rowSpan = min(self::MAX_TABLE_SPAN, max(1, (int) ($domCell->getAttribute('rowspan') ?: 1)));

                $text = trim(preg_replace('/\s+/u', ' ', $domCell->textContent) ?? '');
                $len = mb_strlen($text, 'UTF-8');

                if ($colSpan === 1) {
                    $maxLen[$colCursor] = max($maxLen[$colCursor], $len);
                    if ($isHeaderRow || strtolower($domCell->tagName) === 'th') {
                        if ($headerText[$colCursor] === '') {
                            $headerText[$colCursor] = mb_strtolower($text, 'UTF-8');
                        }
                        $headerLen[$colCursor] = max($headerLen[$colCursor], $len);
                    }
                } else {
                    $perCol = (int) ceil($len / $colSpan);
                    for ($i = 0; $i < $colSpan; $i++) {
                        $spanFloor[$colCursor + $i] = max($spanFloor[$colCursor + $i], $perCol);
                    }
                }

                if ($rowSpan > 1) {
                    for ($i = 0; $i < $colSpan; $i++) {
                        $activeRowSpans[$colCursor + $i] = $rowSpan - 1;
                    }
                }

                $colCursor += $colSpan;
            }
        }

        $shortHeaders = ['no', 'no.', '#', '%', 'kode', 'jml', 'qty', 'id', 'status'];
        $weights = [];
        $minFractions = [];

        for ($c = 0; $c < $maxCols; $c++) {
            $effLen = $maxLen[$c] > 0 ? $maxLen[$c] : max(1, $spanFloor[$c]);
            $isCompactCol = ($effLen <= 8 && ($headerLen[$c] <= 6 || in_array($headerText[$c], $shortHeaders, true)));

            if ($isCompactCol) {
                $weights[$c] = max(1.0, sqrt((float) min(12, max(2, $effLen))) * 0.75);
                $minFractions[$c] = min(0.07, 0.5 / $maxCols);
            } else {
                // Smooth square-root scaling prevents a very long prose column from crushing sibling columns
                $clamped = min(140, max(6, $effLen));
                $weights[$c] = sqrt((float) $clamped) + ($headerLen[$c] > 0 ? sqrt((float) min(30, $headerLen[$c])) * 0.25 : 0.0);
                $minFractions[$c] = min(0.11, 0.75 / $maxCols);
            }
        }

        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0.0) {
            $base = (int) floor($totalTwips / $maxCols);
            $colTwips = array_fill(0, $maxCols, $base);
            $colTwips[$maxCols - 1] += $totalTwips - ($base * $maxCols);

            return $colTwips;
        }

        // Apply floor fractions, then normalize so all fractions sum to exactly 1.0
        $fractions = [];
        for ($c = 0; $c < $maxCols; $c++) {
            $fractions[$c] = max($minFractions[$c], $weights[$c] / $totalWeight);
        }

        $fractionSum = array_sum($fractions);
        $colTwips = [];
        $widestIdx = 0;
        $widestVal = -1;

        for ($c = 0; $c < $maxCols; $c++) {
            $twip = max(360, (int) round(($fractions[$c] / $fractionSum) * $totalTwips));
            $colTwips[$c] = $twip;
            if ($twip > $widestVal) {
                $widestVal = $twip;
                $widestIdx = $c;
            }
        }

        $diff = $totalTwips - array_sum($colTwips);
        if ($diff !== 0) {
            // Adjust widest column so total sum matches $totalTwips exactly (zero overflow)
            if ($colTwips[$widestIdx] + $diff >= 360) {
                $colTwips[$widestIdx] += $diff;
            } else {
                $colTwips[$maxCols - 1] += $diff;
            }
        }

        return $colTwips;
    }

    /**
     * @return list<array{isHeader: bool, cells: list<DOMElement>}>
     */
    private static function collectTableRows(DOMElement $tableNode): array
    {
        $rows = [];
        foreach ($tableNode->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $cells = self::extractRowCells($child);
                if ($cells !== []) {
                    $rows[] = ['isHeader' => false, 'cells' => $cells];
                }
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                $isHead = $tag === 'thead';
                foreach ($child->childNodes as $sub) {
                    if ($sub instanceof DOMElement && strtolower($sub->tagName) === 'tr') {
                        $cells = self::extractRowCells($sub);
                        if ($cells !== []) {
                            $rows[] = ['isHeader' => $isHead, 'cells' => $cells];
                        }
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<DOMElement>
     */
    private static function extractRowCells(DOMElement $tr): array
    {
        $cells = [];
        foreach ($tr->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['td', 'th'], true)) {
                $cells[] = $child;
            }
        }

        return $cells;
    }

    /**
     * @param  list<DOMElement>  $cells
     */
    private static function rowIsAllTh(array $cells): bool
    {
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $cell) {
            if (strtolower($cell->tagName) !== 'th') {
                return false;
            }
        }

        return true;
    }

    /**
     * Fallback when a <table> appears nested inside another table cell.
     *
     * @param  array<string,mixed>  $options
     */
    private static function renderTableAsFallbackParagraphs(mixed $container, DOMElement $tableNode, array $options): void
    {
        foreach (self::collectTableRows($tableNode) as $rowMeta) {
            $parts = [];
            foreach ($rowMeta['cells'] as $cell) {
                $text = trim(preg_replace('/\s+/u', ' ', $cell->textContent) ?? '');
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            if ($parts !== []) {
                $container->addText(
                    self::xmlSafe(implode(' | ', $parts)),
                    self::baseFontStyle($options),
                    self::paragraphStyle($options, align: 'left', spaceAfterPt: 2.0)
                );
            }
        }
    }

    private static function hasDirectBlockChild(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCK_TAGS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<DOMNode>  $nodes
     */
    private static function hasVisibleInlineContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE && trim($node->nodeValue ?? '') !== '') {
                return true;
            }
            if ($node instanceof DOMElement) {
                $tag = strtolower($node->tagName);
                if ($tag === 'br' || $tag === 'img' || trim($node->textContent) !== '' || $node->getElementsByTagName('img')->length > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<DOMNode>  $nodes
     */
    private static function isEffectivelyLastBlock(array $nodes, int $index, int $total): bool
    {
        for ($i = $index + 1; $i < $total; $i++) {
            $next = $nodes[$i];
            if ($next instanceof DOMElement) {
                return false;
            }
            if ($next->nodeType === XML_TEXT_NODE && trim($next->nodeValue ?? '') !== '') {
                return false;
            }
        }

        return true;
    }

    public static function stripInvalidXmlControlChars(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
    }

    public static function xmlSafe(string $text): string
    {
        return htmlspecialchars(self::stripInvalidXmlControlChars($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
