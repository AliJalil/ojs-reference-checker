<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

class DocumentExtractor
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * Extracts structured text, footnotes, auto-numbered list indices, and embedded citations
     * from DOCX, PDF, DOC, RTF, LaTeX (.tex), or BibTeX (.bib) manuscript files.
     *
     * @param array<string, mixed> $options
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    public function extract(string $filePath, ?string $originalExtension = null, array $options = []): array
    {
        if (!is_file($filePath)) {
            return [
                'paragraphs' => [],
                'tables' => [],
                'charts' => [],
                'media_signatures' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => '',
                'format' => 'unknown',
                'warnings' => ['Manuscript file is missing or unreadable.'],
            ];
        }
        $fileSize = @filesize($filePath);
        if ($fileSize === false || $fileSize > SecurityGuard::MAX_UPLOAD_BYTES) {
            return [
                'paragraphs' => [],
                'tables' => [],
                'charts' => [],
                'media_signatures' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => '',
                'format' => 'oversized',
                'warnings' => ['Manuscript file exceeds maximum allowed audit size (50 MB).'],
            ];
        }

        $ext = strtolower(ltrim($originalExtension ?? pathinfo($filePath, PATHINFO_EXTENSION), '.'));

        if ($ext === 'docx' || $this->looksLikeDocx($filePath)) {
            $result = $this->extractDocx($filePath);
        } elseif ($ext === 'pdf' || $this->looksLikePdf($filePath)) {
            $enableOcr = array_key_exists('enable_ocr', $options) ? (bool) $options['enable_ocr'] : true;
            $result = $this->extractPdf($filePath, $enableOcr);
        } elseif ($ext === 'bib') {
            $result = $this->extractBibtex($filePath);
        } elseif ($ext === 'tex' || $ext === 'latex') {
            $result = $this->extractLatex($filePath);
        } elseif ($ext === 'rtf') {
            $result = $this->extractRtf($filePath);
        } elseif ($ext === 'doc') {
            $result = $this->extractLegacyDoc($filePath);
        } else {
            // Plain text fallback for .txt / .md fixtures
            $text = @file_get_contents($filePath);
            if (is_string($text) && $text !== '') {
                $text = TextNormalizer::normalizeArabicPresentationForms($text);
                $result = [
                    'paragraphs' => $this->splitTextIntoParagraphs($text),
                    'tables' => [],
                    'charts' => [],
                    'media_signatures' => [],
                    'footnotes' => [],
                    'embedded_citations' => [],
                    'structural_counts' => $this->emptyStructuralCounts(),
                    'raw_text' => $text,
                    'format' => $ext !== '' ? $ext : 'txt',
                    'warnings' => [],
                ];
            } else {
                $result = [
                    'paragraphs' => [],
                    'tables' => [],
                    'charts' => [],
                    'media_signatures' => [],
                    'footnotes' => [],
                    'embedded_citations' => [],
                    'structural_counts' => $this->emptyStructuralCounts(),
                    'raw_text' => '',
                    'format' => $ext !== '' ? $ext : 'unknown',
                    'warnings' => ['Unsupported or unreadable file format. Please upload a .docx or .pdf manuscript.'],
                ];
            }
        }

        if (!isset($result['header_authors'])) {
            $result['header_authors'] = $this->extractHeaderAuthors(is_array($result['paragraphs'] ?? null) ? $result['paragraphs'] : []);
        }
        return $result;
    }

    /**
     * @return array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int}
     */
    private function emptyStructuralCounts(): array
    {
        return [
            'docx_tables_count' => 0,
            'docx_images_count' => 0,
            'docx_equations_count' => 0,
        ];
    }

    private function looksLikeDocx(string $filePath): bool
    {
        if (!class_exists(ZipArchive::class) || !is_file($filePath)) {
            return false;
        }
        $fh = @fopen($filePath, 'rb');
        if (!$fh) {
            return false;
        }
        $magic = fread($fh, 4);
        fclose($fh);
        if ($magic !== "PK\x03\x04") {
            return false;
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return false;
        }
        $hasDocXml = $zip->locateName('word/document.xml') !== false;
        $zip->close();
        return $hasDocXml;
    }

    private function looksLikePdf(string $filePath): bool
    {
        if (!is_file($filePath)) {
            return false;
        }
        $fh = @fopen($filePath, 'rb');
        if (!$fh) {
            return false;
        }
        $magic = fread($fh, 5);
        fclose($fh);
        return $magic === '%PDF-';
    }

    /**
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractDocx(string $filePath): array
    {
        $warnings = [];
        $paragraphs = [];
        $tables = [];
        $charts = [];
        $mediaSignatures = [];
        $footnotes = [];
        $embeddedCitations = [];
        $structuralCounts = $this->emptyStructuralCounts();

        if (!class_exists(ZipArchive::class)) {
            return [
                'paragraphs' => [],
                'tables' => [],
                'charts' => [],
                'media_signatures' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $structuralCounts,
                'raw_text' => '',
                'format' => 'docx',
                'warnings' => ['PHP ZipArchive extension is required to read .docx files.'],
            ];
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return [
                'paragraphs' => [],
                'tables' => [],
                'charts' => [],
                'media_signatures' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $structuralCounts,
                'raw_text' => '',
                'format' => 'docx',
                'warnings' => ['Failed to open .docx archive. The file may be corrupted or password-protected.'],
            ];
        }

        if ($zip->numFiles > SecurityGuard::MAX_ZIP_ENTRIES) {
            $zip->close();
            return [
                'paragraphs' => [],
                'tables' => [],
                'charts' => [],
                'media_signatures' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $structuralCounts,
                'raw_text' => '',
                'format' => 'docx',
                'warnings' => ['DOCX archive aborted: entry count exceeds safety limit (' . SecurityGuard::MAX_ZIP_ENTRIES . ').'],
            ];
        }

        $cumulativeZipBytes = 0;

        // Load relationships for hyperlinks
        $relsXml = SecurityGuard::safeReadZipEntry($zip, 'word/_rels/document.xml.rels', $cumulativeZipBytes) ?? '';
        $rels = $this->parseDocxRelationships($relsXml);

        // Load numbering start values & formats (to track Word auto-numbered bibliography items)
        $numberingXml = SecurityGuard::safeReadZipEntry($zip, 'word/numbering.xml', $cumulativeZipBytes) ?? '';
        $numberingInfo = $this->parseDocxNumbering($numberingXml);
        $listCounters = [];

        // Parse main document body
        $documentXml = SecurityGuard::safeReadZipEntry($zip, 'word/document.xml', $cumulativeZipBytes);
        if (is_string($documentXml) && $documentXml !== '') {
            $dom = new DOMDocument();
            $prevErrors = libxml_use_internal_errors(true);
            $loaded = $dom->loadXML($documentXml, LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);

            if ($loaded) {
                $bodyNode = $dom->getElementsByTagNameNS(self::W_NS, 'body')->item(0);
                if ($bodyNode instanceof DOMElement) {
                    $pItems = [];
                    $this->collectBodyParagraphItems($bodyNode, $pItems, $structuralCounts, false, null, $tables, $rels);
                    $instrBuffer = '';

                    foreach ($pItems as $pItem) {
                        $pNode = $pItem['node'];
                        $inTable = $pItem['in_table'];
                        $tableIdx = $pItem['table_index'] ?? null;
                        $pData = $this->extractDocxParagraphData($pNode, $rels);
                        $style = $pData['style'];
                        $numId = $pData['num_id'];
                        $ilvl = $pData['ilvl'];

                        $listIndex = null;
                        if ($numId !== null && $numId !== '0') {
                            $fmt = $numberingInfo[$numId][$ilvl]['fmt'] ?? 'decimal';
                            $start = $numberingInfo[$numId][$ilvl]['start'] ?? 1;
                            if ($fmt !== 'bullet') {
                                $key = $numId . ':' . $ilvl;
                                if (!isset($listCounters[$key])) {
                                    $listCounters[$key] = $start;
                                } else {
                                    $listCounters[$key]++;
                                }
                                $listIndex = $listCounters[$key];
                            }
                        }

                        if ($pData['instr_text'] !== '') {
                            $instrBuffer .= $pData['instr_text'];
                            $extractedMeta = $this->parseEmbeddedFieldCitations($instrBuffer);
                            if ($extractedMeta !== []) {
                                $embeddedCitations = array_merge($embeddedCitations, $extractedMeta);
                                $instrBuffer = '';
                            }
                        }

                        $text = TextNormalizer::cleanWhitespace($pData['text']);
                        $hyperlinks = $pData['hyperlinks'];

                        if ($text === '' && $hyperlinks === [] && empty($pData['has_drawing']) && empty($pData['has_math'])) {
                            continue;
                        }

                        foreach ($hyperlinks as $url) {
                            if (preg_match('/10\.\d{4,9}\//', $url) && !str_contains($text, $url)) {
                                $text .= ' ' . $url;
                            }
                        }

                        $isHeading = (bool) preg_match('/^(heading|title|عنوان)/i', $style) || $pData['has_outline_lvl'];
                        $headingLevel = $pData['outline_level'];
                        if ($headingLevel === null && preg_match('/^(?:heading|عنوان)\s*([1-9])\b/iu', $style, $hm)) {
                            $headingLevel = (int) $hm[1];
                        } elseif ($headingLevel === null && preg_match('/^(?:title|العنوان)/iu', $style)) {
                            $headingLevel = 1;
                        }
                        $isCaptionStyle = (bool) preg_match('/(?:caption|تسمية)/iu', $style);

                        $paragraphs[] = [
                            'text' => $text,
                            'style' => $style,
                            'list_index' => $listIndex,
                            'num_id' => $numId,
                            'is_heading' => $isHeading,
                            'heading_level' => $headingLevel,
                            'hyperlinks' => array_values(array_unique($hyperlinks)),
                            'in_table' => $inTable,
                            'table_index' => $tableIdx,
                            'is_caption_style' => $isCaptionStyle,
                            'has_drawing' => $pData['has_drawing'],
                            'drawing_texts' => $pData['drawing_texts'],
                            'has_math' => $pData['has_math'],
                            'note_anchors' => $pData['note_anchors'],
                            'superscript_citations' => $pData['superscript_citations'],
                        ];
                    }
                }
            } else {
                $warnings[] = 'Failed to parse word/document.xml inside .docx file.';
            }
        } else {
            $warnings[] = 'Missing word/document.xml inside .docx archive.';
        }

        // Parse footnotes & endnotes
        $footnotesXml = SecurityGuard::safeReadZipEntry($zip, 'word/footnotes.xml', $cumulativeZipBytes) ?? '';
        $endnotesXml = SecurityGuard::safeReadZipEntry($zip, 'word/endnotes.xml', $cumulativeZipBytes) ?? '';
        $footnotes = array_merge(
            $this->parseDocxNotes($footnotesXml, 'footnote'),
            $this->parseDocxNotes($endnotesXml, 'endnote')
        );

        // Parse native Word bibliography XML (word/sources.xml or customXml/item*.xml)
        $sourcesXml = SecurityGuard::safeReadZipEntry($zip, 'word/sources.xml', $cumulativeZipBytes);
        if (is_string($sourcesXml) && $sourcesXml !== '') {
            $embeddedCitations = array_merge($embeddedCitations, $this->parseDocxSourcesXml($sourcesXml));
        }

        // Parse embedded Word charts (word/charts/chart*.xml) and binary media hashes (word/media/*)
        for ($zi = 0; $zi < $zip->numFiles; $zi++) {
            $entryName = $zip->getNameIndex($zi);
            if (!is_string($entryName) || str_contains($entryName, '..')) {
                continue;
            }
            if (preg_match('#^word/charts/chart\d+\.xml$#i', $entryName)) {
                $chartXml = SecurityGuard::safeReadZipIndex($zip, $zi, $cumulativeZipBytes);
                if (is_string($chartXml) && $chartXml !== '') {
                    $parsedChart = $this->parseDocxChartXml($chartXml, $entryName);
                    if ($parsedChart !== null) {
                        $charts[] = $parsedChart;
                    }
                }
            } elseif (preg_match('#^word/media/[^/]+$#i', $entryName)) {
                $mediaBytes = SecurityGuard::safeReadZipIndex($zip, $zi, $cumulativeZipBytes);
                if (is_string($mediaBytes) && $mediaBytes !== '') {
                    $mediaSignatures[] = [
                        'path' => $entryName,
                        'sha256' => hash('sha256', $mediaBytes),
                        'size' => strlen($mediaBytes),
                    ];
                }
            }
        }

        $zip->close();

        $rawParts = array_map(static fn(array $p): string => $p['text'], $paragraphs);
        if ($footnotes !== []) {
            $rawParts[] = "\n--- FOOTNOTES ---";
            foreach ($footnotes as $fn) {
                $rawParts[] = '[' . $fn['type'] . ' ' . $fn['id'] . '] ' . $fn['text'];
            }
        }

        return [
            'paragraphs' => $paragraphs,
            'tables' => $tables,
            'charts' => $charts,
            'media_signatures' => $mediaSignatures,
            'footnotes' => $footnotes,
            'embedded_citations' => $embeddedCitations,
            'structural_counts' => $structuralCounts,
            'raw_text' => implode("\n", $rawParts),
            'format' => 'docx',
            'warnings' => $warnings,
        ];
    }

    /**
     * Walks w:body via direct DOM child traversal, skipping nested text boxes (w:txbxContent),
     * mc:Fallback, deleted revisions, and counting physical tables, drawings/images, and equations.
     *
     * @param array<int, array{node: DOMElement, in_table: bool, table_index: ?int}> $out
     * @param array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int} $structuralCounts
     * @param array<int, array<string, mixed>> $tables
     * @param array<string, string> $rels
     */
    private function collectBodyParagraphItems(
        DOMElement $node,
        array &$out,
        array &$structuralCounts,
        bool $inTable = false,
        ?int $activeTableIdx = null,
        array &$tables = [],
        array $rels = []
    ): void {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $name = $child->localName;
            if ($name === 'Fallback' || $name === 'del' || $name === 'moveFrom' || $name === 'txbxContent') {
                continue;
            }
            if ($name === 'tbl') {
                $structuralCounts['docx_tables_count']++;
                $tblIndex = $structuralCounts['docx_tables_count'];
                $tables[] = $this->extractDocxTableData($child, $tblIndex, $rels);
                $this->collectBodyParagraphItems($child, $out, $structuralCounts, true, $tblIndex, $tables, $rels);
                continue;
            }
            if ($name === 'p') {
                $this->countStructuralNodesInsideParagraph($child, $structuralCounts);
                $out[] = ['node' => $child, 'in_table' => $inTable, 'table_index' => $activeTableIdx];
                continue;
            }
            if ($name === 'drawing' || $name === 'imagedata') {
                $structuralCounts['docx_images_count']++;
                continue;
            }
            if ($name === 'oMathPara') {
                $structuralCounts['docx_equations_count']++;
                continue;
            }
            $this->collectBodyParagraphItems($child, $out, $structuralCounts, $inTable, $activeTableIdx, $tables, $rels);
        }
    }

    /**
     * Extracts structured rows and cells from a Word <w:tbl> element.
     *
     * @param array<string, string> $rels
     * @return array{table_index: int, rows: array<int, string[]>, caption: string}
     */
    private function extractDocxTableData(DOMElement $tblNode, int $tableIndex, array $rels): array
    {
        $rows = [];
        foreach ($tblNode->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->localName !== 'tr') {
                continue;
            }
            $cells = [];
            foreach ($child->childNodes as $cellNode) {
                if (!$cellNode instanceof DOMElement || $cellNode->localName !== 'tc') {
                    continue;
                }
                $cellParts = [];
                foreach ($cellNode->childNodes as $pNode) {
                    if ($pNode instanceof DOMElement && $pNode->localName === 'p') {
                        $t = TextNormalizer::cleanWhitespace($this->extractDocxParagraphData($pNode, $rels)['text']);
                        if ($t !== '') {
                            $cellParts[] = $t;
                        }
                    }
                }
                $cells[] = implode(' ', $cellParts);
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }

        $rowSig = '';
        if (count($rows) >= 2) {
            $flatCells = [];
            foreach ($rows as $r) {
                $rowJoin = strtolower(trim(preg_replace('/\s+/u', ' ', implode('|', $r)) ?? ''));
                if ($rowJoin !== '' && $rowJoin !== '|') {
                    $flatCells[] = $rowJoin;
                }
            }
            if (count($flatCells) >= 2) {
                $rowSig = hash('sha256', implode("\n", $flatCells));
            }
        }

        return [
            'table_index' => $tableIndex,
            'rows' => $rows,
            'caption' => '',
            'row_signature' => $rowSig,
        ];
    }

    /**
     * Parses a word/charts/chart*.xml entry to extract series names, category labels, and numeric values.
     *
     * @return array{chart_path: string, labels: string[], values: float[]}|null
     */
    private function parseDocxChartXml(string $xml, string $chartPath): ?array
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$loaded) {
            return null;
        }

        $labels = [];
        $values = [];
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*[local-name()="t"]') ?: [] as $tNode) {
            $t = TextNormalizer::cleanWhitespace($tNode->textContent);
            if ($t !== '' && !in_array($t, $labels, true)) {
                $labels[] = $t;
            }
        }
        foreach ($xpath->query('//*[local-name()="v"]') ?: [] as $vNode) {
            $v = trim(TextNormalizer::normalizeDigits($vNode->textContent));
            if ($v === '') {
                continue;
            }
            if (is_numeric($v)) {
                $values[] = (float) $v;
            } elseif (!in_array($v, $labels, true)) {
                $labels[] = $v;
            }
        }

        if ($labels === [] && $values === []) {
            return null;
        }

        return [
            'chart_path' => $chartPath,
            'labels' => array_slice($labels, 0, 80),
            'values' => array_slice($values, 0, 120),
        ];
    }

    /**
     * Counts physical drawings/images and display equations inside a w:p element
     * while skipping mc:Fallback and deleted revision nodes.
     *
     * @param array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int} $structuralCounts
     */
    private function countStructuralNodesInsideParagraph(DOMElement $node, array &$structuralCounts): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $name = $child->localName;
            if ($name === 'Fallback' || $name === 'del' || $name === 'moveFrom' || $name === 'txbxContent') {
                continue;
            }
            if ($name === 'drawing' || $name === 'imagedata') {
                $structuralCounts['docx_images_count']++;
                continue;
            }
            if ($name === 'oMathPara') {
                $structuralCounts['docx_equations_count']++;
                continue;
            }
            $this->countStructuralNodesInsideParagraph($child, $structuralCounts);
        }
    }

    /**
     * Single-pass extractor for a w:p element: properties, text, superscript citations,
     * hyperlinks, embedded field instructions, math flags, and drawing flags.
     *
     * @param array<string, string> $rels
     * @return array{text: string, style: string, num_id: ?string, ilvl: int, has_outline_lvl: bool, hyperlinks: string[], instr_text: string, has_drawing: bool, has_math: bool, note_anchors: array<int, array{type: string, id: string, char_offset: int}>, superscript_citations: string[]}
     */
    private function extractDocxParagraphData(DOMElement $pNode, array $rels): array
    {
        $style = '';
        $numId = null;
        $ilvl = 0;
        $hasOutlineLvl = false;
        $outlineLevel = null;
        $hyperlinks = [];
        $instrText = '';
        $text = '';
        $hasDrawing = false;
        $drawingTexts = [];
        $hasMath = false;
        $noteAnchors = [];
        $superscriptCitations = [];

        $walk = function (DOMElement $parent, bool $isSuperscript = false) use (&$walk, &$style, &$numId, &$ilvl, &$hasOutlineLvl, &$outlineLevel, &$hyperlinks, &$instrText, &$text, &$hasDrawing, &$drawingTexts, &$hasMath, &$noteAnchors, &$superscriptCitations, $rels): void {
            foreach ($parent->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                $name = $child->localName;

                if ($name === 'pPr') {
                    foreach ($child->childNodes as $prop) {
                        if (!$prop instanceof DOMElement) {
                            continue;
                        }
                        if ($prop->localName === 'pStyle') {
                            $style = trim($prop->getAttributeNS(self::W_NS, 'val'));
                        } elseif ($prop->localName === 'outlineLvl') {
                            $hasOutlineLvl = true;
                            $rawOl = trim($prop->getAttributeNS(self::W_NS, 'val'));
                            if (is_numeric($rawOl)) {
                                $outlineLevel = max(1, min(9, ((int) $rawOl) + 1));
                            }
                        } elseif ($prop->localName === 'numPr') {
                            foreach ($prop->childNodes as $np) {
                                if (!$np instanceof DOMElement) {
                                    continue;
                                }
                                if ($np->localName === 'numId') {
                                    $numId = trim($np->getAttributeNS(self::W_NS, 'val'));
                                } elseif ($np->localName === 'ilvl') {
                                    $ilvl = (int) $np->getAttributeNS(self::W_NS, 'val');
                                }
                            }
                        }
                    }
                    continue;
                }

                if ($name === 'Fallback' || $name === 'del' || $name === 'moveFrom' || $name === 'txbxContent') {
                    continue;
                }

                if ($name === 'drawing' || $name === 'pict' || $name === 'imagedata') {
                    $hasDrawing = true;
                    $drawingTexts = array_merge($drawingTexts, $this->collectDescendantTextNodes($child));
                    continue;
                }

                if ($name === 'oMath' || $name === 'oMathPara') {
                    $hasMath = true;
                    $walk($child, $isSuperscript);
                    continue;
                }

                if ($name === 'r') {
                    $runSuper = $isSuperscript;
                    $runText = '';
                    foreach ($child->childNodes as $rChild) {
                        if (!$rChild instanceof DOMElement) {
                            continue;
                        }
                        $rName = $rChild->localName;
                        if ($rName === 'rPr') {
                            foreach ($rChild->childNodes as $rp) {
                                if ($rp instanceof DOMElement && $rp->localName === 'vertAlign') {
                                    $runSuper = strtolower($rp->getAttributeNS(self::W_NS, 'val')) === 'superscript';
                                }
                            }
                        } elseif ($rName === 'drawing' || $rName === 'pict' || $rName === 'imagedata') {
                            $hasDrawing = true;
                            $drawingTexts = array_merge($drawingTexts, $this->collectDescendantTextNodes($rChild));
                        } elseif ($rName === 't') {
                            $runText .= $rChild->textContent;
                        } elseif ($rName === 'tab') {
                            $runText .= ' ';
                        } elseif ($rName === 'br') {
                            $runText .= "\n";
                        } elseif ($rName === 'instrText') {
                            $instrText .= $rChild->textContent;
                        } elseif ($rName === 'footnoteReference' || $rName === 'endnoteReference') {
                            $id = $rChild->getAttributeNS(self::W_NS, 'id');
                            if ($id !== '' && (int) $id > 0) {
                                $noteAnchors[] = [
                                    'type' => $rName === 'endnoteReference' ? 'endnote' : 'footnote',
                                    'id' => $id,
                                    'char_offset' => mb_strlen($text, 'UTF-8'),
                                ];
                                $runText .= ' ';
                            }
                        }
                    }

                    if ($runSuper && $runText !== '') {
                        $normRun = TextNormalizer::normalizeDigits(trim($runText));
                        if (preg_match('/^\d{1,3}(?:\s*[,;\x{060C}\-\x{2013}\x{2014}]\s*\d{1,3})*$/u', $normRun)) {
                            $superscriptCitations[] = $normRun;
                            $text .= ' [' . $normRun . '] ';
                            continue;
                        }
                    }

                    $text .= $runText;
                    continue;
                }

                if ($name === 't') {
                    $text .= $child->textContent;
                    continue;
                }

                if ($name === 'hyperlink') {
                    $rid = $child->getAttributeNS(self::R_NS, 'id');
                    if ($rid !== '' && isset($rels[$rid])) {
                        $hyperlinks[] = $rels[$rid];
                    }
                    $walk($child, $isSuperscript);
                    continue;
                }

                $walk($child, $isSuperscript);
            }
        };

        $walk($pNode);

        return [
            'text' => $text,
            'style' => $style,
            'num_id' => $numId,
            'ilvl' => $ilvl,
            'has_outline_lvl' => $hasOutlineLvl,
            'outline_level' => $outlineLevel,
            'hyperlinks' => $hyperlinks,
            'instr_text' => $instrText,
            'has_drawing' => $hasDrawing,
            'drawing_texts' => array_values(array_unique(array_filter($drawingTexts, static fn(string $s): bool => $s !== ''))),
            'has_math' => $hasMath,
            'note_anchors' => $noteAnchors,
            'superscript_citations' => $superscriptCitations,
        ];
    }

    /**
     * Collects DrawingML/VML shape text (<a:t> or nested <w:t> inside drawings) for figure consistency checks.
     *
     * @return string[]
     */
    private function collectDescendantTextNodes(DOMElement $node): array
    {
        $texts = [];
        $stack = [$node];
        while ($stack !== []) {
            $cur = array_pop($stack);
            foreach ($cur->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                if ($child->localName === 'Fallback' || $child->localName === 'del') {
                    continue;
                }
                if ($child->localName === 't') {
                    $clean = TextNormalizer::cleanWhitespace($child->textContent);
                    if ($clean !== '') {
                        $texts[] = $clean;
                    }
                } else {
                    $stack[] = $child;
                }
            }
        }
        return $texts;
    }

    private function extractDocxParagraphText(DOMElement $pNode): string
    {
        return $this->extractDocxParagraphData($pNode, [])['text'];
    }

    /**
     * @return array<string, string>
     */
    private function parseDocxRelationships(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $rels = [];
        $nodes = $dom->getElementsByTagName('Relationship');
        foreach ($nodes as $node) {
            $id = $node->getAttribute('Id');
            $target = $node->getAttribute('Target');
            $mode = $node->getAttribute('TargetMode');
            if ($id !== '' && $target !== '' && (strtolower($mode) === 'external' || str_starts_with($target, 'http'))) {
                $rels[$id] = $target;
            }
        }
        return $rels;
    }

    /**
     * @return array<string, array<int, array{fmt: string, start: int}>>
     */
    private function parseDocxNumbering(string $xml): array
    {
        if ($xml === '') {
            return [];
        }

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::W_NS);

        $abstracts = [];
        $absNodes = $xpath->query('//w:abstractNum');
        if ($absNodes !== false) {
            foreach ($absNodes as $absNode) {
                if (!$absNode instanceof DOMElement) {
                    continue;
                }
                $absId = $absNode->getAttributeNS(self::W_NS, 'abstractNumId');
                $lvls = $xpath->query('./w:lvl', $absNode);
                if ($lvls === false) {
                    continue;
                }
                foreach ($lvls as $lvl) {
                    if (!$lvl instanceof DOMElement) {
                        continue;
                    }
                    $ilvl = (int) $lvl->getAttributeNS(self::W_NS, 'ilvl');
                    $fmtNode = $xpath->query('./w:numFmt/@w:val', $lvl);
                    $startNode = $xpath->query('./w:start/@w:val', $lvl);
                    $fmt = ($fmtNode !== false && $fmtNode->length > 0) ? (string) $fmtNode->item(0)->nodeValue : 'decimal';
                    $start = ($startNode !== false && $startNode->length > 0) ? (int) $startNode->item(0)->nodeValue : 1;
                    $abstracts[$absId][$ilvl] = ['fmt' => $fmt, 'start' => max(1, $start)];
                }
            }
        }

        $result = [];
        $numNodes = $xpath->query('//w:num');
        if ($numNodes !== false) {
            foreach ($numNodes as $numNode) {
                if (!$numNode instanceof DOMElement) {
                    continue;
                }
                $numId = $numNode->getAttributeNS(self::W_NS, 'numId');
                $absRef = $xpath->query('./w:abstractNumId/@w:val', $numNode);
                if ($absRef !== false && $absRef->length > 0) {
                    $absId = (string) $absRef->item(0)->nodeValue;
                    if (isset($abstracts[$absId])) {
                        $result[$numId] = $abstracts[$absId];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return array<int, array{id: string, type: string, text: string}>
     */
    private function parseDocxNotes(string $xml, string $type): array
    {
        if ($xml === '') {
            return [];
        }

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::W_NS);
        $tag = $type === 'endnote' ? 'endnote' : 'footnote';

        $notes = [];
        $nodes = $xpath->query("//w:{$tag}");
        if ($nodes === false) {
            return [];
        }

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $noteType = $node->getAttributeNS(self::W_NS, 'type');
            if ($noteType === 'separator' || $noteType === 'continuationSeparator') {
                continue;
            }
            $id = $node->getAttributeNS(self::W_NS, 'id');
            if ($id === '' || (int) $id < 0) {
                continue;
            }

            $parts = [];
            $pNodes = $xpath->query('.//w:p', $node);
            if ($pNodes !== false) {
                foreach ($pNodes as $pNode) {
                    if ($pNode instanceof DOMElement) {
                        $pText = TextNormalizer::cleanWhitespace($this->extractDocxParagraphText($pNode));
                        if ($pText !== '') {
                            $parts[] = $pText;
                        }
                    }
                }
            }

            $text = trim(implode(' ', $parts));
            if ($text !== '') {
                $notes[] = [
                    'id' => $id,
                    'type' => $type,
                    'text' => $text,
                ];
            }
        }

        return $notes;
    }

    /**
     * Parses embedded Zotero, Mendeley, and generic CSL_CITATION JSON field instructions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseEmbeddedFieldCitations(string $instr): array
    {
        $results = [];
        $tool = null;
        if (str_contains($instr, 'ZOTERO_ITEM') && str_contains($instr, 'CSL_CITATION')) {
            $tool = 'zotero';
        } elseif (str_contains($instr, 'MENDELEY_CITATION') || str_contains($instr, 'CSL_CITATION')) {
            $tool = str_contains($instr, 'MENDELEY') ? 'mendeley' : 'csl';
        }

        if ($tool === null) {
            return [];
        }

        $jsonStart = strpos($instr, '{');
        if ($jsonStart === false) {
            return [];
        }
        $jsonEnd = strrpos($instr, '}');
        $jsonStr = $jsonEnd !== false && $jsonEnd > $jsonStart
            ? substr($instr, $jsonStart, $jsonEnd - $jsonStart + 1)
            : substr($instr, $jsonStart);

        $decoded = json_decode($jsonStr, true);
        if (!is_array($decoded) || !isset($decoded['citationItems']) || !is_array($decoded['citationItems'])) {
            return [];
        }

        foreach ($decoded['citationItems'] as $item) {
            $data = $item['itemData'] ?? null;
            if (!is_array($data)) {
                continue;
            }
            $authors = [];
            foreach (($data['author'] ?? []) as $a) {
                if (is_array($a)) {
                    $name = trim(((string) ($a['given'] ?? '')) . ' ' . ((string) ($a['family'] ?? ($a['literal'] ?? ''))));
                    if ($name !== '') {
                        $authors[] = $name;
                    }
                }
            }
            $year = null;
            $yearPart = $data['issued']['date-parts'][0][0] ?? null;
            if (is_numeric($yearPart)) {
                $year = (int) $yearPart;
            }
            $doi = isset($data['DOI']) ? trim((string) $data['DOI']) : null;
            if ($doi !== null && $doi !== '') {
                $doi = (string) preg_replace('/^(?:https?:\/\/(?:dx\.)?doi\.org\/|doi\s*:\s*)/i', '', $doi);
            } else {
                $doi = null;
            }
            $title = trim((string) ($data['title'] ?? ''));
            $venue = trim((string) ($data['container-title'] ?? ''));
            $url = isset($data['URL']) ? trim((string) $data['URL']) : null;
            $isbn = isset($data['ISBN']) ? (string) preg_replace('/[^\dXx]/', '', (string) $data['ISBN']) : null;

            if ($title === '' && $doi === null) {
                continue;
            }

            $results[] = [
                'title' => TextNormalizer::cleanWhitespace($title),
                'authors' => $authors,
                'year' => $year,
                'venue' => TextNormalizer::cleanWhitespace($venue),
                'doi' => $doi,
                'url' => $url !== '' ? $url : null,
                'isbn' => $isbn !== '' ? $isbn : null,
                'source_tool' => $tool,
            ];
        }

        return $results;
    }

    /**
     * Parses Word's native Bibliography Sources XML (word/sources.xml, b:Source elements).
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseDocxSourcesXml(string $xml): array
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[local-name()="Source"]');
        if ($nodes === false) {
            return [];
        }

        $results = [];
        foreach ($nodes as $sourceNode) {
            if (!$sourceNode instanceof DOMElement) {
                continue;
            }
            $getChildText = static function (string $local) use ($xpath, $sourceNode): string {
                $n = $xpath->query('./*[local-name()="' . $local . '"]', $sourceNode);
                return ($n !== false && $n->length > 0) ? trim((string) $n->item(0)->textContent) : '';
            };

            $title = $getChildText('Title');
            $yearRaw = $getChildText('Year');
            $year = preg_match('/((?:19|20)\d{2})/', TextNormalizer::normalizeDigits($yearRaw), $ym) ? (int) $ym[1] : null;
            $venue = $getChildText('JournalName');
            if ($venue === '') {
                $venue = $getChildText('Publisher');
            }
            $url = $getChildText('URL');
            $stdNum = $getChildText('StandardNumber');
            $doi = null;
            $isbn = null;
            if ($stdNum !== '') {
                if (preg_match('/(10\.\d{4,9}\/[^\s,;"<>]+)/i', $stdNum, $dm)) {
                    $doi = rtrim($dm[1], '.,;)');
                } elseif (preg_match('/((?:97[89][-\s]?)?\d[-\s\d]{8,15}[\dXx])/', $stdNum, $im)) {
                    $isbn = (string) preg_replace('/[^\dXx]/', '', $im[1]);
                }
            }
            $comments = $getChildText('Comments');
            if ($doi === null && $comments !== '' && preg_match('/(10\.\d{4,9}\/[^\s,;"<>]+)/i', $comments, $dm)) {
                $doi = rtrim($dm[1], '.,;)');
            }

            $authors = [];
            $personNodes = $xpath->query('.//*[local-name()="Author"]//*[local-name()="Person"]', $sourceNode);
            if ($personNodes !== false) {
                foreach ($personNodes as $person) {
                    if (!$person instanceof DOMElement) {
                        continue;
                    }
                    $last = $xpath->query('./*[local-name()="Last"]', $person);
                    $first = $xpath->query('./*[local-name()="First"]', $person);
                    $lastStr = ($last !== false && $last->length > 0) ? trim((string) $last->item(0)->textContent) : '';
                    $firstStr = ($first !== false && $first->length > 0) ? trim((string) $first->item(0)->textContent) : '';
                    $name = trim($firstStr . ' ' . $lastStr);
                    if ($name !== '') {
                        $authors[] = $name;
                    }
                }
            }

            if ($title === '' && $doi === null) {
                continue;
            }

            $results[] = [
                'title' => TextNormalizer::cleanWhitespace($title),
                'authors' => $authors,
                'year' => $year,
                'venue' => TextNormalizer::cleanWhitespace($venue),
                'doi' => $doi,
                'url' => $url !== '' ? $url : null,
                'isbn' => $isbn,
                'source_tool' => 'word_sources',
            ];
        }

        return $results;
    }

    /**
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractPdf(string $filePath, bool $enableOcr = true): array
    {
        $pdfExtractor = new PdfTextExtractor();
        $result = $pdfExtractor->extract($filePath, $enableOcr);

        return [
            'paragraphs' => $this->splitTextIntoParagraphs($result['text']),
            'tables' => [],
            'charts' => [],
            'media_signatures' => [],
            'footnotes' => [],
            'embedded_citations' => [],
            'structural_counts' => $this->emptyStructuralCounts(),
            'raw_text' => $result['text'],
            'format' => 'pdf',
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * Parses a BibTeX (.bib) bibliography file into structured paragraphs and embedded citation metadata.
     *
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractBibtex(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if (!is_string($raw) || trim($raw) === '') {
            return [
                'paragraphs' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => '',
                'format' => 'bib',
                'warnings' => ['Unable to read BibTeX (.bib) file.'],
            ];
        }

        $entries = $this->parseBibtexEntries($raw);
        $paragraphs = [[
            'text' => 'References',
            'style' => 'Heading1',
            'list_index' => null,
            'num_id' => null,
            'is_heading' => true,
            'hyperlinks' => [],
            'in_table' => false,
            'is_caption_style' => false,
            'has_drawing' => false,
            'has_math' => false,
        ]];

        $rawLines = ['References'];
        foreach ($entries as $idx => $entry) {
            $num = $idx + 1;
            $authorStr = $entry['authors'] !== [] ? implode(', ', $entry['authors']) : '';
            $yearStr = $entry['year'] !== null ? '(' . $entry['year'] . ')' : '';
            $parts = [];
            if ($authorStr !== '') {
                $parts[] = $authorStr;
            }
            if ($yearStr !== '') {
                $parts[] = $yearStr . '.';
            }
            if ($entry['title'] !== '') {
                $parts[] = $entry['title'] . '.';
            }
            if ($entry['venue'] !== '') {
                $parts[] = $entry['venue'] . '.';
            }
            if ($entry['doi'] !== null) {
                $parts[] = 'https://doi.org/' . $entry['doi'];
            } elseif ($entry['url'] !== null) {
                $parts[] = $entry['url'];
            }
            $line = '[' . $num . '] ' . TextNormalizer::cleanWhitespace(implode(' ', $parts));
            $hyperlinks = [];
            if ($entry['doi'] !== null) {
                $hyperlinks[] = 'https://doi.org/' . $entry['doi'];
            }
            if ($entry['url'] !== null) {
                $hyperlinks[] = $entry['url'];
            }
            $paragraphs[] = [
                'text' => $line,
                'style' => '',
                'list_index' => $num,
                'num_id' => 'bib',
                'is_heading' => false,
                'hyperlinks' => $hyperlinks,
                'in_table' => false,
                'is_caption_style' => false,
                'has_drawing' => false,
                'has_math' => false,
            ];
            $rawLines[] = $line;
        }

        return [
            'paragraphs' => $paragraphs,
            'footnotes' => [],
            'embedded_citations' => $entries,
            'structural_counts' => $this->emptyStructuralCounts(),
            'raw_text' => implode("\n", $rawLines),
            'format' => 'bib',
            'warnings' => $entries === [] ? ['No valid BibTeX entries found in .bib file.'] : ['Standalone BibTeX (.bib) file audited; in-text citation check requires the accompanying .tex manuscript.'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseBibtexEntries(string $bibContent): array
    {
        $entries = [];
        $len = strlen($bibContent);
        $offset = 0;

        while (($atPos = strpos($bibContent, '@', $offset)) !== false) {
            if (!preg_match('/@([A-Za-z]+)\s*\{\s*([^,\s]+)\s*,/s', $bibContent, $m, 0, $atPos)) {
                $offset = $atPos + 1;
                continue;
            }
            $type = strtolower($m[1]);
            if (in_array($type, ['comment', 'preamble', 'string'], true)) {
                $offset = $atPos + strlen($m[0]);
                continue;
            }
            $key = trim($m[2]);
            $bodyStart = $atPos + strlen($m[0]);
            $braceDepth = 1;
            $pos = $bodyStart;
            while ($pos < $len && $braceDepth > 0) {
                $ch = $bibContent[$pos];
                if ($ch === '{') {
                    $braceDepth++;
                } elseif ($ch === '}') {
                    $braceDepth--;
                }
                $pos++;
            }
            $body = substr($bibContent, $bodyStart, max(0, $pos - $bodyStart - 1));
            $offset = $pos;

            $fields = $this->parseBibtexFields($body);
            $title = $this->cleanLatexText($fields['title'] ?? '');
            $authorRaw = $this->cleanLatexText($fields['author'] ?? '');
            $authors = $authorRaw !== ''
                ? array_values(array_filter(array_map('trim', preg_split('/\s+and\s+/i', $authorRaw) ?: [])))
                : [];
            $year = isset($fields['year']) && preg_match('/((?:19|20)\d{2})/', $fields['year'], $ym) ? (int) $ym[1] : null;
            $venue = $this->cleanLatexText($fields['journal'] ?? ($fields['booktitle'] ?? ($fields['publisher'] ?? '')));
            $doi = isset($fields['doi']) ? trim($fields['doi']) : '';
            if ($doi !== '') {
                $doi = (string) preg_replace('/^(?:https?:\/\/(?:dx\.)?doi\.org\/|doi\s*:\s*)/i', '', $doi);
            }
            $url = isset($fields['url']) ? trim($this->cleanLatexText($fields['url'])) : '';
            $isbn = isset($fields['isbn']) ? (string) preg_replace('/[^\dXx]/', '', $fields['isbn']) : '';

            if ($title === '' && $doi === '') {
                continue;
            }

            $entries[] = [
                'bibtex_key' => $key,
                'title' => $title,
                'authors' => $authors,
                'year' => $year,
                'venue' => $venue,
                'doi' => $doi !== '' ? $doi : null,
                'url' => $url !== '' ? $url : null,
                'isbn' => $isbn !== '' ? $isbn : null,
                'source_tool' => 'bibtex',
            ];
        }

        return $entries;
    }

    /**
     * @return array<string, string>
     */
    private function parseBibtexFields(string $body): array
    {
        $fields = [];
        $len = strlen($body);
        $i = 0;

        while ($i < $len) {
            while ($i < $len && (ctype_space($body[$i]) || $body[$i] === ',')) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $nameStart = $i;
            while ($i < $len && (ctype_alnum($body[$i]) || $body[$i] === '_' || $body[$i] === '-')) {
                $i++;
            }
            $fieldName = strtolower(substr($body, $nameStart, $i - $nameStart));
            while ($i < $len && ctype_space($body[$i])) {
                $i++;
            }
            if ($i >= $len || $body[$i] !== '=' || $fieldName === '') {
                while ($i < $len && $body[$i] !== ',') {
                    $i++;
                }
                continue;
            }
            $i++; // skip '='
            while ($i < $len && ctype_space($body[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            $val = '';
            if ($body[$i] === '{') {
                $depth = 1;
                $i++;
                $valStart = $i;
                while ($i < $len && $depth > 0) {
                    if ($body[$i] === '{' && $body[$i - 1] !== '\\') {
                        $depth++;
                    } elseif ($body[$i] === '}' && $body[$i - 1] !== '\\') {
                        $depth--;
                    }
                    $i++;
                }
                $val = substr($body, $valStart, max(0, $i - $valStart - 1));
            } elseif ($body[$i] === '"') {
                $i++;
                $valStart = $i;
                $depth = 0;
                while ($i < $len) {
                    if ($body[$i] === '{') {
                        $depth++;
                    } elseif ($body[$i] === '}' && $depth > 0) {
                        $depth--;
                    } elseif ($body[$i] === '"' && $depth === 0 && $body[$i - 1] !== '\\') {
                        break;
                    }
                    $i++;
                }
                $val = substr($body, $valStart, max(0, $i - $valStart));
                if ($i < $len && $body[$i] === '"') {
                    $i++;
                }
            } else {
                $valStart = $i;
                while ($i < $len && $body[$i] !== ',' && !ctype_space($body[$i])) {
                    $i++;
                }
                $val = substr($body, $valStart, $i - $valStart);
            }

            $fields[$fieldName] = trim($val);
        }

        return $fields;
    }

    /**
     * Parses a LaTeX (.tex) manuscript: resolves \cite/\bibitem, \label/\ref/\eqref,
     * \caption environments (tables, figures, equations, algorithms), and \footnote blocks.
     *
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractLatex(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if (!is_string($raw) || trim($raw) === '') {
            return [
                'paragraphs' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => '',
                'format' => 'tex',
                'warnings' => ['Unable to read LaTeX (.tex) file.'],
            ];
        }

        // Strip unescaped LaTeX comments
        $text = (string) preg_replace('/(?<!\\\\)%.*$/m', '', $raw);

        // Extract document body if \begin{document} exists
        if (preg_match('/\\\\begin\{document\}(.*)\\\\end\{document\}/s', $text, $dm)) {
            $text = $dm[1];
        }

        // Extract \footnote{...} and \endnote{...} with balanced braces
        $footnotes = [];
        $fnCounter = 1;
        $text = $this->extractLatexBracedCommand($text, 'footnote', static function (string $inner) use (&$footnotes, &$fnCounter): string {
            $clean = trim((string) preg_replace('/\s+/', ' ', $inner));
            if ($clean !== '') {
                $footnotes[] = [
                    'id' => (string) $fnCounter++,
                    'type' => 'footnote',
                    'text' => $clean,
                ];
            }
            return ' ';
        });
        $enCounter = 1;
        $text = $this->extractLatexBracedCommand($text, 'endnote', static function (string $inner) use (&$footnotes, &$enCounter): string {
            $clean = trim((string) preg_replace('/\s+/', ' ', $inner));
            if ($clean !== '') {
                $footnotes[] = [
                    'id' => (string) $enCounter++,
                    'type' => 'endnote',
                    'text' => $clean,
                ];
            }
            return ' ';
        });

        // Split bibliography section (\begin{thebibliography} ... \end{thebibliography})
        $bibBlock = '';
        $body = $text;
        if (preg_match('/\\\\begin\{thebibliography\}(?:\{[^}]*\})?(.*)\\\\end\{thebibliography\}/s', $text, $bm)) {
            $bibBlock = $bm[1];
            $body = str_replace($bm[0], '', $text);
        }

        // Map \bibitem keys to sequential numbers 1..N
        $citeKeyMap = [];
        $bibItems = [];
        if ($bibBlock !== '') {
            $chunks = preg_split('/\\\\bibitem(?:\[[^\]]*\])?\{([^}]+)\}/s', $bibBlock, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $num = 1;
            for ($k = 1; $k + 1 < count($chunks); $k += 2) {
                $citeKey = trim($chunks[$k]);
                $itemText = $this->cleanLatexText($chunks[$k + 1]);
                if ($citeKey !== '' && $itemText !== '') {
                    $citeKeyMap[$citeKey] = $num;
                    $bibItems[] = '[' . $num . '] ' . $itemText;
                    $num++;
                }
            }
        }

        // Map \begin{table|figure|equation|algorithm} labels, extract LaTeX tabular rows & preserve unnumbered math
        $labelMap = [];
        $texTables = [];
        $envCounters = ['table' => 0, 'figure' => 0, 'equation' => 0, 'algorithm' => 0];
        $envLabels = ['table' => 'Table', 'figure' => 'Figure', 'equation' => 'Equation', 'algorithm' => 'Algorithm'];
        $body = (string) preg_replace_callback(
            '/\\\\begin\{(table|figure|equation|algorithm)(\*?)\}(.*?)\\\\end\{\1\2\}/s',
            function (array $m) use (&$envCounters, &$labelMap, &$texTables, $envLabels): string {
                $env = strtolower($m[1]);
                $isStar = $m[2] === '*';
                $inner = $m[3];
                if ($env === 'equation' && $isStar) {
                    $eqBody = trim((string) preg_replace('/\\\\label\{[^}]+\}/', '', $inner));
                    return "\n\n__MATH_BLOCK__ " . $this->cleanLatexText($eqBody) . "\n\n";
                }
                $envCounters[$env]++;
                $n = $envCounters[$env];
                $display = $env === 'equation'
                    ? 'Equation (' . $n . ')'
                    : $envLabels[$env] . ' ' . $n;

                if (preg_match('/\\\\label\{([^}]+)\}/', $inner, $lm)) {
                    $labelMap[trim($lm[1])] = $display;
                }

                $caption = '';
                if (preg_match('/\\\\caption\{((?:[^{}]|\{[^{}]*\})*)\}/s', $inner, $cm)) {
                    $caption = $this->cleanLatexText($cm[1]);
                }

                if ($env === 'table' && preg_match('/\\\\begin\{tabular\}\{[^}]*\}(.*?)\\\\end\{tabular\}/s', $inner, $tm)) {
                    $rawRows = preg_split('/\\\\\\\\/', $tm[1]) ?: [];
                    $rows = [];
                    foreach ($rawRows as $rr) {
                        $rrClean = trim((string) preg_replace('/\\\\(?:hline|toprule|midrule|bottomrule|cline\{[^}]*\})/', '', $rr));
                        if ($rrClean === '') {
                            continue;
                        }
                        $cells = array_map(fn(string $c): string => $this->cleanLatexText($c), explode('&', $rrClean));
                        if ($cells !== []) {
                            $rows[] = $cells;
                        }
                    }
                    if ($rows !== []) {
                        $sigParts = array_map(static fn(array $r): string => strtolower(trim(implode('|', $r))), $rows);
                        $texTables[] = [
                            'table_index' => $n,
                            'rows' => $rows,
                            'caption' => $caption,
                            'row_signature' => count($rows) >= 2 ? hash('sha256', implode("\n", $sigParts)) : '',
                        ];
                    }
                }

                if ($env === 'equation') {
                    $eqBody = trim((string) preg_replace('/\\\\label\{[^}]+\}/', '', $inner));
                    return "\n\n__MATH_BLOCK__ " . $this->cleanLatexText($eqBody) . ' (' . $n . ")\n\n";
                }

                return "\n\n" . $display . ': ' . ($caption !== '' ? $caption : '') . "\n\n";
            },
            $body
        );
        $body = (string) preg_replace('/\$\$(.+?)\$\$/s', "\n\n__MATH_BLOCK__ $1\n\n", $body);

        // Replace \ref / \eqref / \autoref / \cref with resolved labels
        $body = (string) preg_replace_callback(
            '/\\\\(?:auto|c|C|eq)?ref\{([^}]+)\}/',
            static function (array $m) use ($labelMap): string {
                $key = trim($m[1]);
                if (isset($labelMap[$key])) {
                    return $labelMap[$key];
                }
                return $key;
            },
            $body
        );

        // Replace \cite / \citep / \citet / \parencite / \autocite with [n] indices
        $unknownCounter = 0;
        $body = (string) preg_replace_callback(
            '/\\\\(?:cite|citep|citet|parencite|autocite|textcite)\*?(?:\[[^\]]*\])*\{([^}]+)\}/',
            static function (array $m) use ($citeKeyMap, &$unknownCounter): string {
                $keys = array_filter(array_map('trim', explode(',', $m[1])));
                $nums = [];
                $unknowns = [];
                foreach ($keys as $k) {
                    if (isset($citeKeyMap[$k])) {
                        $nums[] = $citeKeyMap[$k];
                    } else {
                        $unknownCounter++;
                        $unknowns[] = '(' . $k . ', 2020)';
                    }
                }
                $out = [];
                if ($nums !== []) {
                    $out[] = '[' . implode(', ', $nums) . ']';
                }
                if ($unknowns !== []) {
                    $out[] = implode(' ', $unknowns);
                }
                return implode(' ', $out);
            },
            $body
        );

        // Clean LaTeX sectioning and formatting commands
        $body = (string) preg_replace('/\\\\(?:sub)*section\*?\{([^}]+)\}/', "\n\n$1\n\n", $body);
        $body = $this->cleanLatexText($body);

        $blocks = preg_split('/\n{2,}/', $body) ?: [];
        $paragraphs = [];
        foreach ($blocks as $block) {
            $isMath = str_contains($block, '__MATH_BLOCK__');
            $clean = TextNormalizer::cleanWhitespace(str_replace('__MATH_BLOCK__', '', $block));
            if ($clean === '') {
                continue;
            }
            $isCaption = (bool) preg_match('/^(?:Table|Figure|Algorithm)\s+\d+:/i', $clean);
            $paragraphs[] = [
                'text' => $clean,
                'style' => $isCaption ? 'Caption' : '',
                'list_index' => null,
                'num_id' => null,
                'is_heading' => false,
                'hyperlinks' => [],
                'in_table' => false,
                'is_caption_style' => $isCaption,
                'has_drawing' => false,
                'has_math' => $isMath,
            ];
        }

        if ($bibItems !== []) {
            $paragraphs[] = [
                'text' => 'References',
                'style' => 'Heading1',
                'list_index' => null,
                'num_id' => null,
                'is_heading' => true,
                'hyperlinks' => [],
                'in_table' => false,
                'is_caption_style' => false,
                'has_drawing' => false,
                'has_math' => false,
            ];
            foreach ($bibItems as $i => $item) {
                $paragraphs[] = [
                    'text' => $item,
                    'style' => '',
                    'list_index' => $i + 1,
                    'num_id' => 'texbib',
                    'is_heading' => false,
                    'hyperlinks' => [],
                    'in_table' => false,
                    'is_caption_style' => false,
                    'has_drawing' => false,
                    'has_math' => false,
                ];
            }
        }

        $rawLines = array_map(static fn(array $p): string => $p['text'], $paragraphs);
        return [
            'paragraphs' => $paragraphs,
            'tables' => $texTables,
            'charts' => [],
            'media_signatures' => [],
            'footnotes' => $footnotes,
            'embedded_citations' => [],
            'structural_counts' => $this->emptyStructuralCounts(),
            'raw_text' => implode("\n", $rawLines),
            'format' => 'tex',
            'warnings' => $bibItems === [] ? ['No \\begin{thebibliography} block found in .tex file. If references are stored in a separate .bib file, upload the .bib file as well.'] : [],
        ];
    }

    private function extractLatexBracedCommand(string $text, string $command, callable $replacer): string
    {
        $needle = '\\' . $command . '{';
        $result = '';
        $offset = 0;
        $len = strlen($text);

        while (($pos = strpos($text, $needle, $offset)) !== false) {
            $result .= substr($text, $offset, $pos - $offset);
            $innerStart = $pos + strlen($needle);
            $depth = 1;
            $i = $innerStart;
            while ($i < $len && $depth > 0) {
                if ($text[$i] === '{' && $text[$i - 1] !== '\\') {
                    $depth++;
                } elseif ($text[$i] === '}' && $text[$i - 1] !== '\\') {
                    $depth--;
                }
                $i++;
            }
            $inner = substr($text, $innerStart, max(0, $i - $innerStart - 1));
            $result .= (string) $replacer($inner);
            $offset = $i;
        }

        $result .= substr($text, $offset);
        return $result;
    }

    private function cleanLatexText(string $text): string
    {
        $text = (string) preg_replace('/\\\\href\{([^}]+)\}\{([^}]+)\}/', '$2 $1', $text);
        $text = (string) preg_replace('/\\\\(?:textbf|textit|emph|underline|textrm|textsf|texttt|textsc|url|doi)\{([^}]*)\}/', '$1', $text);
        $text = (string) preg_replace('/\\\\[a-zA-Z]+\*?(?:\[[^\]]*\])?/', ' ', $text);
        $text = str_replace(['{', '}', '~'], ['', '', ' '], $text);
        $text = str_replace(['\\&', '\\%', '\\_', '\\$'], ['&', '%', '_', '$'], $text);
        return TextNormalizer::cleanWhitespace($text);
    }

    /**
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractRtf(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if (!is_string($raw) || $raw === '') {
            return [
                'paragraphs' => [],
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => '',
                'format' => 'rtf',
                'warnings' => ['Unable to read RTF file.'],
            ];
        }

        // Convert RTF unicode escapes \uN? to UTF-8
        $text = (string) preg_replace_callback(
            '/\\\\u(-?\d+)\??/',
            static function (array $m): string {
                $code = (int) $m[1];
                if ($code < 0) {
                    $code += 65536;
                }
                return mb_chr($code, 'UTF-8') ?: '';
            },
            $raw
        );

        // Paragraph breaks
        $text = (string) preg_replace('/\\\\par[d]?\b/', "\n", $text);
        $text = (string) preg_replace('/\\\\line\b/', "\n", $text);
        $text = (string) preg_replace('/\\\\tab\b/', ' ', $text);
        // Strip remaining RTF control groups & commands
        $text = (string) preg_replace('/\{\\\\(?:fonttbl|colortbl|stylesheet|info|pict|object)[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/s', '', $text);
        $text = (string) preg_replace('/\\\\[a-z]+-?\d* ?/i', '', $text);
        $text = str_replace(['{', '}'], '', $text);
        $text = TextNormalizer::cleanWhitespace($text);

        return [
            'paragraphs' => $this->splitTextIntoParagraphs($text),
            'footnotes' => [],
            'embedded_citations' => [],
            'structural_counts' => $this->emptyStructuralCounts(),
            'raw_text' => $text,
            'format' => 'rtf',
            'warnings' => ['RTF extracted using basic text parser. For footnotes and best accuracy, uploading .docx is recommended.'],
        ];
    }

    /**
     * @return array{
     *     paragraphs: array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[], in_table: bool, is_caption_style: bool, has_drawing: bool, has_math: bool}>,
     *     footnotes: array<int, array{id: string, type: string, text: string}>,
     *     embedded_citations: array<int, array<string, mixed>>,
     *     structural_counts: array{docx_tables_count: int, docx_images_count: int, docx_equations_count: int},
     *     raw_text: string,
     *     format: string,
     *     warnings: string[]
     * }
     */
    private function extractLegacyDoc(string $filePath): array
    {
        $warnings = [];
        $cliText = $this->tryLegacyDocCli($filePath);
        if ($cliText !== null && trim($cliText) !== '') {
            $cleaned = TextNormalizer::cleanWhitespace($cliText);
            return [
                'paragraphs' => $this->splitTextIntoParagraphs($cleaned),
                'footnotes' => [],
                'embedded_citations' => [],
                'structural_counts' => $this->emptyStructuralCounts(),
                'raw_text' => $cleaned,
                'format' => 'doc',
                'warnings' => ['Legacy .doc file converted via server CLI utility. Uploading .docx is recommended for footnote extraction.'],
            ];
        }

        // Pure-PHP best-effort fallback: extract UTF-16LE readable segments from binary .doc
        $bin = @file_get_contents($filePath);
        $extracted = '';
        if (is_string($bin) && $bin !== '') {
            $utf16 = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16LE');
            if (is_string($utf16)) {
                preg_match_all('/[\x{0600}-\x{06FF}A-Za-z0-9][^\x00-\x08\x0B\x0C\x0E-\x1F]{12,}/u', $utf16, $matches);
                $extracted = implode("\n", $matches[0] ?? []);
            }
        }

        $warnings[] = 'Legacy binary .doc format has limited support without antiword/catdoc/libreoffice on the server. Please convert the manuscript to .docx or .pdf for accurate verification.';

        return [
            'paragraphs' => $this->splitTextIntoParagraphs($extracted),
            'footnotes' => [],
            'embedded_citations' => [],
            'structural_counts' => $this->emptyStructuralCounts(),
            'raw_text' => $extracted,
            'format' => 'doc',
            'warnings' => $warnings,
        ];
    }

    private function tryLegacyDocCli(string $filePath): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $disabled = (string) ini_get('disable_functions');
        if (stripos($disabled, 'proc_open') !== false) {
            return null;
        }

        foreach (['antiword', 'catdoc'] as $bin) {
            $cmd = escapeshellcmd($bin) . ' ' . escapeshellarg($filePath);
            $process = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                continue;
            }
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            if ($exitCode === 0 && is_string($output) && trim($output) !== '') {
                return $output;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[]}>
     */
    private function splitTextIntoParagraphs(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $paragraphs = [];

        foreach ($lines as $line) {
            $trimmed = TextNormalizer::cleanWhitespace($line);
            if ($trimmed === '') {
                continue;
            }
            $paragraphs[] = [
                'text' => $trimmed,
                'style' => '',
                'list_index' => null,
                'num_id' => null,
                'is_heading' => false,
                'hyperlinks' => [],
                'in_table' => false,
                'is_caption_style' => false,
                'has_drawing' => false,
                'has_math' => false,
            ];
        }

        return $paragraphs;
    }

    /**
     * Performs preliminary automatic extraction of manuscript author names from header
     * paragraphs preceding Abstract/Introduction (supporting Arabic & English formats).
     *
     * @param array<int, array<string, mixed>> $paragraphs
     * @return string[]
     */
    public function extractHeaderAuthors(array $paragraphs): array
    {
        if ($paragraphs === []) {
            return [];
        }

        $stopPattern = '/^(?:abstract|summary|keywords?|introduction|background|المستخلص|ملخص(?:\s+البحث|\s+الدراسة)?|الكلمات\s+المفتاحية|المقدمة)\b/iu';
        $prefixPattern = '/^(?:authors?|by|prepared\s+by|تأليف|إعداد|بقلم|المؤلف(?:ون)?|الباحث(?:ون)?)\s*[:：]\s*/iu';
        $affiliationPattern = '/\b(?:university|department|faculty|institute|college|hospital|center|centre|ministry|school|laboratory|lab|journal|volume|issue|received|accepted|published|copyright|doi|issn|e-mail|email|corresponding)\b|(?:جامعة|كلية|قسم|معهد|مركز|وزارة|مستشفى|مختبر|مجلة|المجلد|العدد|تاريخ\s+الاستلام|تاريخ\s+القبول|البريد\s+الإلكتروني)/iu';
        $honorificPattern = '/^(?:(?:assoc\.?|asst\.?)\s+prof\.?|prof\.?|dr\.?|mr\.?|ms\.?|mrs\.?|eng\.?|أ\.د\.|أ\.م\.د\.|د\.|أ\.|م\.|الأستاذ\s+الدكتور|الأستاذة\s+الدكتورة|الأستاذ|الدكتور|الدكتورة|الباحث|الباحثة)\s*/iu';

        $authors = [];
        $limit = min(14, count($paragraphs));

        for ($i = 0; $i < $limit; $i++) {
            $p = $paragraphs[$i];
            if (!empty($p['in_table'])) {
                continue;
            }
            $raw = trim((string) ($p['text'] ?? ''));
            if ($raw === '') {
                continue;
            }
            if (preg_match($stopPattern, $raw)) {
                break;
            }

            $hasExplicitPrefix = (bool) preg_match($prefixPattern, $raw);
            $hasHonorific = (bool) preg_match('/(?:^|\s|,|،)(?:prof\.|dr\.|أ\.د\.|د\.|الدكتور|الدكتورة)/iu', $raw);

            // Skip likely manuscript title on first heading/paragraph unless explicitly marked as author line
            if ($i === 0 && !$hasExplicitPrefix && !$hasHonorific) {
                $style = strtolower((string) ($p['style'] ?? ''));
                $wordCnt = count(preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: []);
                if (!empty($p['is_heading']) || str_contains($style, 'title') || ($wordCnt >= 6 && !preg_match('/[,،;؛]/u', $raw))) {
                    continue;
                }
            }

            if (!$hasExplicitPrefix && preg_match($affiliationPattern, $raw)) {
                continue;
            }

            $clean = $hasExplicitPrefix ? (string) preg_replace($prefixPattern, '', $raw) : $raw;
            $clean = (string) preg_replace('/https?:\/\/\S+|\S+@\S+/iu', ' ', $clean);
            $clean = (string) preg_replace('/[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}*†‡§]+/u', '', $clean);
            $clean = (string) preg_replace('/[\(\[]\s*\d+(?:\s*,\s*\d+)*\s*[\)\]]/u', '', $clean);
            $clean = trim($clean);
            if ($clean === '' || mb_strlen($clean, 'UTF-8') > 220) {
                continue;
            }

            $parts = preg_split('/\s*(?:,|،|;|؛|\band\b|\s+&\s+|\s+و\s+)\s*/iu', $clean) ?: [];
            foreach ($parts as $part) {
                $cand = (string) preg_replace($honorificPattern, '', trim($part));
                $cand = (string) preg_replace('/\s*\d+\s*$/', '', $cand);
                $cand = trim($cand, " \t\n\r\0\x0B.,:;،؛-*•");
                if ($cand === '' || preg_match('/\d/', $cand) || preg_match($affiliationPattern, $cand)) {
                    continue;
                }
                $len = mb_strlen($cand, 'UTF-8');
                if ($len < 4 || $len > 60) {
                    continue;
                }
                $words = preg_split('/\s+/u', $cand, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $wc = count($words);
                if ($wc < 2 || $wc > 5) {
                    continue;
                }
                $allValidWords = true;
                foreach ($words as $w) {
                    if (!preg_match('/^[\p{Arabic}\p{Latin}\'’\-\.]{1,30}$/u', $w)) {
                        $allValidWords = false;
                        break;
                    }
                }
                if ($allValidWords) {
                    $authors[] = $cand;
                }
            }
        }

        return array_values(array_unique(array_slice($authors, 0, 15)));
    }
}
