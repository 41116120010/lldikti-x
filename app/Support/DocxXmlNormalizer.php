<?php

namespace App\Support;

use App\Services\WordExportService;
use DOMDocument;
use DOMElement;
use ZipArchive;

/**
 * Post-processes PhpWord-generated OOXML packages so every emitted XML part
 * conforms cleanly to WordprocessingML schema ordering and Microsoft Word /
 * LibreOffice compatibility rules.
 */
final class DocxXmlNormalizer
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const WORD_URI = 'http://schemas.microsoft.com/office/word';

    /**
     * Strict WordprocessingML CT_SectPr child element sequence.
     *
     * @var list<string>
     */
    private const SECT_PR_ORDER = [
        'headerReference',
        'footerReference',
        'type',
        'pgSz',
        'pgMar',
        'paperSrc',
        'pgBorders',
        'lnNumType',
        'pgNumType',
        'cols',
        'formProt',
        'vAlign',
        'noEndnote',
        'titlePg',
        'textDirection',
        'bidi',
        'rtlGutter',
        'docGrid',
    ];

    /**
     * Normalize OOXML XML entries inside raw .docx bytes.
     * Falls back gracefully to the original bytes/entry on any I/O or XML failure.
     */
    public static function normalize(string $docxBytes): string
    {
        if ($docxBytes === '') {
            return $docxBytes;
        }

        $tracked = [];
        $tmpFile = WordExportService::createTempFile('siperapat_norm_', $tracked);
        if ($tmpFile === null) {
            return $docxBytes;
        }

        try {
            if (@file_put_contents($tmpFile, $docxBytes) === false) {
                return $docxBytes;
            }

            $zip = new ZipArchive();
            if ($zip->open($tmpFile) !== true) {
                return $docxBytes;
            }

            $targetNames = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && self::isTargetXmlEntry($name)) {
                    $targetNames[] = $name;
                }
            }

            foreach ($targetNames as $name) {
                $rawXml = $zip->getFromName($name);
                if (! is_string($rawXml) || $rawXml === '') {
                    continue;
                }

                $normalized = self::normalizeXmlPart($name, $rawXml);
                if ($normalized !== null && $normalized !== $rawXml) {
                    $zip->addFromString($name, $normalized);
                }
            }

            if ($zip->close() !== true) {
                return $docxBytes;
            }

            $result = @file_get_contents($tmpFile);

            return is_string($result) && $result !== '' ? $result : $docxBytes;
        } catch (\Throwable) {
            return $docxBytes;
        } finally {
            foreach ($tracked as $path) {
                if (is_string($path) && file_exists($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private static function isTargetXmlEntry(string $name): bool
    {
        return $name === 'word/document.xml'
            || $name === 'word/settings.xml'
            || $name === 'word/styles.xml'
            || preg_match('/^word\/(?:header|footer)\d*\.xml$/', $name) === 1;
    }

    private static function normalizeXmlPart(string $entryName, string $rawXml): ?string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $previousErrorState = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($rawXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorState);

        if (! $loaded || ! ($dom->documentElement instanceof DOMElement)) {
            return null;
        }

        if ($entryName === 'word/settings.xml') {
            self::normalizeSettings($dom);
        } elseif ($entryName === 'word/styles.xml') {
            self::normalizeJustifications($dom);
            self::normalizeStyles($dom);
        } else {
            self::normalizeTables($dom);
            self::normalizeSectionProperties($dom);
            self::normalizeJustifications($dom);
        }

        $saved = $dom->saveXML();

        return is_string($saved) && $saved !== '' ? $saved : null;
    }

    private static function normalizeTables(DOMDocument $dom): void
    {
        $tables = iterator_to_array($dom->getElementsByTagNameNS(self::W_NS, 'tbl'));

        foreach ($tables as $tbl) {
            if (! $tbl instanceof DOMElement) {
                continue;
            }

            $tblPr = [];
            $tblGrid = [];
            $others = [];

            foreach (iterator_to_array($tbl->childNodes) as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS) {
                    if ($child->localName === 'tblPr') {
                        $tblPr[] = $child;

                        continue;
                    }
                    if ($child->localName === 'tblGrid') {
                        $tblGrid[] = $child;

                        continue;
                    }
                }
                $others[] = $child;
            }

            foreach (array_merge($tblPr, $tblGrid, $others) as $node) {
                $tbl->appendChild($node);
            }
        }

        $gridCols = iterator_to_array($dom->getElementsByTagNameNS(self::W_NS, 'gridCol'));
        foreach ($gridCols as $gridCol) {
            if (! $gridCol instanceof DOMElement) {
                continue;
            }

            if ($gridCol->hasAttributeNS(self::W_NS, 'type')) {
                $gridCol->removeAttributeNS(self::W_NS, 'type');
            }
            if ($gridCol->hasAttribute('w:type')) {
                $gridCol->removeAttribute('w:type');
            }
            if ($gridCol->hasAttribute('type')) {
                $gridCol->removeAttribute('type');
            }
        }
    }

    private static function normalizeSectionProperties(DOMDocument $dom): void
    {
        $sections = iterator_to_array($dom->getElementsByTagNameNS(self::W_NS, 'sectPr'));

        foreach ($sections as $sectPr) {
            if (! $sectPr instanceof DOMElement) {
                continue;
            }

            $buckets = [];
            $trailing = [];

            foreach (iterator_to_array($sectPr->childNodes) as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS && in_array($child->localName, self::SECT_PR_ORDER, true)) {
                    $buckets[$child->localName][] = $child;
                } else {
                    $trailing[] = $child;
                }
            }

            foreach (self::SECT_PR_ORDER as $localName) {
                foreach ($buckets[$localName] ?? [] as $node) {
                    $sectPr->appendChild($node);
                }
            }

            foreach ($trailing as $node) {
                $sectPr->appendChild($node);
            }
        }
    }

    private static function normalizeJustifications(DOMDocument $dom): void
    {
        $justifications = iterator_to_array($dom->getElementsByTagNameNS(self::W_NS, 'jc'));

        foreach ($justifications as $jc) {
            if (! $jc instanceof DOMElement) {
                continue;
            }

            $val = $jc->getAttributeNS(self::W_NS, 'val');
            if ($val === '') {
                $val = $jc->getAttribute('w:val');
            }

            $mapped = match ($val) {
                'start' => 'left',
                'end' => 'right',
                default => null,
            };

            if ($mapped !== null) {
                self::setWAttr($jc, 'val', $mapped);
            }
        }
    }

    private static function normalizeSettings(DOMDocument $dom): void
    {
        $root = $dom->documentElement;
        if (! $root instanceof DOMElement) {
            return;
        }

        $compat = self::findDirectChild($root, 'compat');
        if ($compat === null) {
            $compat = $dom->createElementNS(self::W_NS, 'w:compat');
            $root->appendChild($compat);
        }

        $compatSetting = null;
        foreach (iterator_to_array($compat->childNodes) as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS && $child->localName === 'compatSetting') {
                $name = $child->getAttributeNS(self::W_NS, 'name') ?: $child->getAttribute('w:name');
                if ($name === 'compatibilityMode') {
                    $compatSetting = $child;
                    break;
                }
            }
        }

        if ($compatSetting === null) {
            $compatSetting = $dom->createElementNS(self::W_NS, 'w:compatSetting');
            self::setWAttr($compatSetting, 'name', 'compatibilityMode');
            self::setWAttr($compatSetting, 'uri', self::WORD_URI);
            $compat->appendChild($compatSetting);
        }

        self::setWAttr($compatSetting, 'val', '15');
    }

    private static function normalizeStyles(DOMDocument $dom): void
    {
        $root = $dom->documentElement;
        if (! $root instanceof DOMElement) {
            return;
        }

        // 1. docDefaults -> rPrDefault -> rPr -> lang[w:val="id-ID"]
        $docDefaults = self::findDirectChild($root, 'docDefaults');
        if ($docDefaults === null) {
            $docDefaults = $dom->createElementNS(self::W_NS, 'w:docDefaults');
            if ($root->firstChild !== null) {
                $root->insertBefore($docDefaults, $root->firstChild);
            } else {
                $root->appendChild($docDefaults);
            }
        }

        $rPrDefault = self::findDirectChild($docDefaults, 'rPrDefault');
        if ($rPrDefault === null) {
            $rPrDefault = $dom->createElementNS(self::W_NS, 'w:rPrDefault');
            if ($docDefaults->firstChild !== null) {
                $docDefaults->insertBefore($rPrDefault, $docDefaults->firstChild);
            } else {
                $docDefaults->appendChild($rPrDefault);
            }
        }

        $defaultRPr = self::findDirectChild($rPrDefault, 'rPr');
        if ($defaultRPr === null) {
            $defaultRPr = $dom->createElementNS(self::W_NS, 'w:rPr');
            $rPrDefault->appendChild($defaultRPr);
        }

        $lang = self::findDirectChild($defaultRPr, 'lang');
        if ($lang === null) {
            $lang = $dom->createElementNS(self::W_NS, 'w:lang');
            $defaultRPr->appendChild($lang);
        }
        self::setWAttr($lang, 'val', 'id-ID');

        // 2. Style "Normal" -> Arial 12pt (sz=24) & proportional 1.15 auto line spacing (line=276)
        $normalStyle = null;
        foreach (iterator_to_array($root->childNodes) as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS && $child->localName === 'style') {
                $styleId = $child->getAttributeNS(self::W_NS, 'styleId') ?: $child->getAttribute('w:styleId');
                if ($styleId === 'Normal') {
                    $normalStyle = $child;
                    break;
                }
            }
        }

        if ($normalStyle === null) {
            $normalStyle = $dom->createElementNS(self::W_NS, 'w:style');
            self::setWAttr($normalStyle, 'type', 'paragraph');
            self::setWAttr($normalStyle, 'default', '1');
            self::setWAttr($normalStyle, 'styleId', 'Normal');
            $nameEl = $dom->createElementNS(self::W_NS, 'w:name');
            self::setWAttr($nameEl, 'val', 'Normal');
            $normalStyle->appendChild($nameEl);
            $root->appendChild($normalStyle);
        }

        $normalRPr = self::findDirectChild($normalStyle, 'rPr');
        $normalPPr = self::findDirectChild($normalStyle, 'pPr');
        if ($normalPPr === null) {
            $normalPPr = $dom->createElementNS(self::W_NS, 'w:pPr');
            if ($normalRPr !== null) {
                $normalStyle->insertBefore($normalPPr, $normalRPr);
            } else {
                $normalStyle->appendChild($normalPPr);
            }
        }

        $spacing = self::findDirectChild($normalPPr, 'spacing');
        if ($spacing === null) {
            $spacing = $dom->createElementNS(self::W_NS, 'w:spacing');
            $normalPPr->appendChild($spacing);
        }
        self::setWAttr($spacing, 'line', '276');
        self::setWAttr($spacing, 'lineRule', 'auto');

        if ($normalRPr === null) {
            $normalRPr = $dom->createElementNS(self::W_NS, 'w:rPr');
            $normalStyle->appendChild($normalRPr);
        }

        $rFonts = self::findDirectChild($normalRPr, 'rFonts');
        if ($rFonts === null) {
            $rFonts = $dom->createElementNS(self::W_NS, 'w:rFonts');
            if ($normalRPr->firstChild !== null) {
                $normalRPr->insertBefore($rFonts, $normalRPr->firstChild);
            } else {
                $normalRPr->appendChild($rFonts);
            }
        }
        self::setWAttr($rFonts, 'ascii', DocumentLayout::BODY_FONT);
        self::setWAttr($rFonts, 'hAnsi', DocumentLayout::BODY_FONT);
        self::setWAttr($rFonts, 'eastAsia', DocumentLayout::BODY_FONT);
        self::setWAttr($rFonts, 'cs', DocumentLayout::BODY_FONT);

        $sz = self::findDirectChild($normalRPr, 'sz');
        if ($sz === null) {
            $sz = $dom->createElementNS(self::W_NS, 'w:sz');
            $normalRPr->appendChild($sz);
        }
        self::setWAttr($sz, 'val', '24');

        $szCs = self::findDirectChild($normalRPr, 'szCs');
        if ($szCs === null) {
            $szCs = $dom->createElementNS(self::W_NS, 'w:szCs');
            $normalRPr->appendChild($szCs);
        }
        self::setWAttr($szCs, 'val', '24');
    }

    private static function findDirectChild(DOMElement $parent, string $localName): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS && $child->localName === $localName) {
                return $child;
            }
        }

        return null;
    }

    private static function setWAttr(DOMElement $element, string $name, string $value): void
    {
        if ($element->hasAttribute('w:'.$name)) {
            $element->setAttribute('w:'.$name, $value);

            return;
        }

        $element->setAttributeNS(self::W_NS, 'w:'.$name, $value);
    }
}
