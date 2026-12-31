<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\ElementAudit\ElementNumericalConsistencyAnalyzer;

/**
 * Advanced Scientific Elements Auditor.
 *
 * Audits all scientific non-prose elements across DOCX, PDF, LaTeX, RTF, and text
 * manuscripts in Arabic and English:
 *   1. Figure, table, image, algorithm, and equation caption validation
 *   2. Missing figure/table/element references & uncited elements
 *   3. Incorrect numbering, sequence/letter/decimal gaps, ordering, and mixed styles
 *   4. Duplicate captions and duplicated elements (tables & visual media)
 *   5. Missing attribution, incomplete source declarations, and missing table notes
 *   6. Table-to-text numerical consistency & internal table sums
 *   7. Figure-to-text consistency (captions, DrawingML labels, DOCX charts, sub-panels)
 *   8. Equation numbering, display math tracking, and cross-reference validation
 *   9. Appendix references, letter/roman/decimal numbering, and placement checks
 *  10. Ambiguous unnumbered positional/demonstrative references ("table below", etc.)
 */
class ManuscriptElementAuditor
{
    /** @var string[] */
    public const ALL_TYPES = [
        'tables',
        'figures',
        'images',
        'equations',
        'appendices',
        'algorithms',
    ];

    /** @var array<string, string[]> */
    private const SINGULAR_PATTERNS = [
        'tables' => ['Table', 'Tab\.', 'الجدول', 'جدول'],
        'figures' => ['Figure', 'Fig\.', 'Chart', 'Diagram', 'Graph', 'Scheme', 'Plot', 'الرسم\s+البياني', 'رسم\s+بياني', 'المخطط', 'مخطط', 'الشكل', 'شكل'],
        'images' => ['Image', 'Photograph', 'Photo', 'Plate', 'Map', 'Illustration', 'الصورة', 'صورة', 'اللوحة', 'لوحة', 'الخريطة', 'خريطة', 'الخارطة', 'خارطة'],
        'equations' => ['Equation', 'Eq\.', 'Formula', 'المعادلة', 'معادلة', 'الصيغة', 'صيغة'],
        'appendices' => ['Appendix', 'Annex', 'Supplement', 'Supplementary\s+Appendix', 'الملحق', 'ملحق'],
        'algorithms' => ['Algorithm', 'Alg\.', 'Listing', 'Box', 'الخوارزمية', 'خوارزمية', 'الإطار', 'الاطار', 'إطار', 'اطار', 'المربع', 'مربع'],
    ];

    /** @var array<string, string[]> */
    private const PLURAL_PATTERNS = [
        'tables' => ['Tables', 'Tabs\.', 'Table', 'Tab\.', 'الجداول', 'جداول', 'الجدولان', 'الجدولين', 'جدولان', 'جدولين', 'الجدول', 'جدول'],
        'figures' => ['Figures', 'Figs\.', 'Charts', 'Diagrams', 'Graphs', 'Schemes', 'Plots', 'Figure', 'Fig\.', 'Chart', 'Diagram', 'Graph', 'Scheme', 'Plot', 'الرسوم\s+البيانية', 'رسوم\s+بيانية', 'الرسمين\s+البيانيين', 'الرسم\s+البياني', 'رسم\s+بياني', 'المخططات', 'مخططات', 'المخططان', 'المخططين', 'المخطط', 'مخطط', 'الأشكال', 'الاشكال', 'أشكال', 'اشكال', 'الشكلان', 'الشكلين', 'شكلان', 'شكلين', 'الشكل', 'شكل'],
        'images' => ['Images', 'Photographs', 'Photos', 'Plates', 'Maps', 'Illustrations', 'Image', 'Photograph', 'Photo', 'Plate', 'Map', 'Illustration', 'الصور', 'صور', 'الصورتان', 'الصورتين', 'صورتان', 'صورتين', 'الصورة', 'صورة', 'اللوحات', 'لوحات', 'اللوحتان', 'اللوحتين', 'اللوحة', 'لوحة', 'الخرائط', 'خرائط', 'الخريطتان', 'الخريطتين', 'الخريطة', 'خريطة', 'الخارطة', 'خارطة'],
        'equations' => ['Equations', 'Eqs\.', 'Formulas', 'Equation', 'Eq\.', 'Formula', 'المعادلات', 'معادلات', 'المعادلتان', 'المعادلتين', 'معادلتان', 'معادلتين', 'المعادلة', 'معادلة', 'الصيغ', 'صيغ', 'الصيغة', 'صيغة'],
        'appendices' => ['Appendices', 'Annexes', 'Supplements', 'Supplementary\s+Appendices', 'Appendix', 'Annex', 'Supplement', 'Supplementary\s+Appendix', 'الملاحق', 'ملاحق', 'الملحقان', 'الملحقين', 'ملحقان', 'ملحقين', 'الملحق', 'ملحق'],
        'algorithms' => ['Algorithms', 'Algs\.', 'Listings', 'Boxes', 'Algorithm', 'Alg\.', 'Listing', 'Box', 'الخوارزميات', 'خوارزميات', 'الخوارزميتان', 'الخوارزميتين', 'الخوارزمية', 'خوارزمية', 'الأطر', 'الاطر', 'أطر', 'اطر', 'الإطار', 'الاطار', 'إطار', 'اطار', 'المربعات', 'مربعات', 'المربع', 'مربع'],
    ];

    /** @var array<string, string> */
    private const ARABIC_LETTER_MAP = [
        'أ' => 'A',
        'ا' => 'A',
        'إ' => 'A',
        'آ' => 'A',
        'ب' => 'B',
        'ج' => 'C',
        'د' => 'D',
        'هـ' => 'E',
        'ه' => 'E',
        'و' => 'F',
        'ز' => 'G',
        'ح' => 'H',
    ];

    /** @var array<string, string> */
    private const ARABIC_ORDINAL_MAP = [
        'الاول' => '1', 'الأول' => '1', 'الاولى' => '1', 'الأولى' => '1', 'الاولي' => '1',
        'الثاني' => '2', 'الثانية' => '2', 'الثانيه' => '2',
        'الثالث' => '3', 'الثالثة' => '3', 'الثالثه' => '3',
        'الرابع' => '4', 'الرابعة' => '4', 'الرابعه' => '4',
        'الخامس' => '5', 'الخامسة' => '5', 'الخامسه' => '5',
        'السادس' => '6', 'السادسة' => '6', 'السادسه' => '6',
        'السابع' => '7', 'السابعة' => '7', 'السابعه' => '7',
        'الثامن' => '8', 'الثامنة' => '8', 'الثامنه' => '8',
        'التاسع' => '9', 'التاسعة' => '9', 'التاسعه' => '9',
        'العاشر' => '10', 'العاشرة' => '10', 'العاشره' => '10',
    ];

    /** @var array<string, int> */
    private const ROMAN_MAP = [
        'I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5,
        'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10,
        'XI' => 11, 'XII' => 12, 'XIII' => 13, 'XIV' => 14, 'XV' => 15,
        'XVI' => 16, 'XVII' => 17, 'XVIII' => 18, 'XIX' => 19, 'XX' => 20,
    ];

    private ElementNumericalConsistencyAnalyzer $numericalAnalyzer;

    public function __construct(?ElementNumericalConsistencyAnalyzer $numericalAnalyzer = null)
    {
        $this->numericalAnalyzer = $numericalAnalyzer ?? new ElementNumericalConsistencyAnalyzer();
    }

    /**
     * @param string[]|null $types
     * @return string[]
     */
    public static function sanitizeTypes(?array $types): array
    {
        if ($types === null) {
            return self::ALL_TYPES;
        }

        $normalized = [];
        foreach ($types as $t) {
            if (!is_string($t)) {
                continue;
            }
            $key = strtolower(trim($t));
            if ($key !== '' && in_array($key, self::ALL_TYPES, true)) {
                $normalized[$key] = true;
            }
        }

        $result = [];
        foreach (self::ALL_TYPES as $allowed) {
            if (isset($normalized[$allowed])) {
                $result[] = $allowed;
            }
        }
        return $result;
    }

    /**
     * Audits scientific elements and cross-references across tables, figures, images,
     * equations, appendices, and algorithms with exact manuscript location evidence.
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, array{id: string, type: string, text: string}> $footnotes
     * @param string[]|null $enabledTypes
     * @param array<string, mixed> $structuralCounts Optional extraction & options payload
     * @return array<string, mixed>
     */
    public function audit(
        array $bodyParagraphItems,
        array $postReferenceItems,
        array $footnotes = [],
        ?array $enabledTypes = null,
        array $structuralCounts = []
    ): array {
        $types = self::sanitizeTypes($enabledTypes);
        if ($types === []) {
            return [
                'enabled' => false,
                'enabled_types' => [],
                'summary' => [
                    'total_elements' => 0,
                    'cited_elements' => 0,
                    'uncited_elements' => 0,
                    'missing_targets_count' => 0,
                    'positional_warnings_count' => 0,
                    'numbering_issues_count' => 0,
                    'caption_issues_count' => 0,
                    'duplicate_elements_count' => 0,
                    'attribution_issues_count' => 0,
                    'numerical_consistency_issues_count' => 0,
                    'findings_count' => 0,
                    'deficiencies_count' => 0,
                    'advisories_count' => 0,
                    'total_issues_count' => 0,
                    'compliance_score' => 100,
                    'by_type' => [],
                    'docx_tables_detected' => (int) ($structuralCounts['docx_tables_count'] ?? 0),
                    'docx_images_detected' => (int) ($structuralCounts['docx_images_count'] ?? 0),
                    'docx_equations_detected' => (int) ($structuralCounts['docx_equations_count'] ?? 0),
                ],
                'elements' => [],
                'missing_targets' => [],
                'positional_warnings' => [],
                'structural_issues' => [],
                'findings' => [],
            ];
        }

        $format = (string) ($structuralCounts['format'] ?? '');
        $docxTablesCount = (int) ($structuralCounts['docx_tables_count'] ?? 0);
        $docxImagesCount = (int) ($structuralCounts['docx_images_count'] ?? 0);
        $docxEquationsCount = (int) ($structuralCounts['docx_equations_count'] ?? 0);
        $extractedTables = is_array($structuralCounts['tables'] ?? null) ? $structuralCounts['tables'] : [];
        $extractedCharts = is_array($structuralCounts['charts'] ?? null) ? $structuralCounts['charts'] : [];
        $mediaSignatures = is_array($structuralCounts['media_signatures'] ?? null) ? $structuralCounts['media_signatures'] : [];
        $requireSourceDecl = !empty($structuralCounts['require_element_source_declaration']);

        // Normalize all body and post-reference paragraphs with full structural metadata
        $allParagraphs = [];
        $seq = 0;
        $bodyCount = 0;
        foreach (['body' => $bodyParagraphItems, 'post_references' => $postReferenceItems] as $locType => $items) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $text = trim((string) ($item['text'] ?? ''));
                $hasDrawing = !empty($item['has_drawing']);
                $hasMath = !empty($item['has_math']);
                if ($text === '' && !$hasDrawing && !$hasMath) {
                    continue;
                }
                $allParagraphs[] = [
                    'idx' => $seq++,
                    'location' => $locType,
                    'raw' => $text,
                    'digits' => TextNormalizer::normalizeDigits($text),
                    'in_table' => !empty($item['in_table']),
                    'table_index' => $item['table_index'] ?? null,
                    'is_caption_style' => !empty($item['is_caption_style']),
                    'is_heading' => !empty($item['is_heading']),
                    'has_drawing' => $hasDrawing,
                    'drawing_texts' => is_array($item['drawing_texts'] ?? null) ? $item['drawing_texts'] : [],
                    'has_math' => $hasMath,
                    'is_caption' => false,
                ];
                if ($locType === 'body') {
                    $bodyCount++;
                }
            }
        }

        // Pre-detect Roman numeral II for appendices (to disambiguate single "I")
        $hasRomanAppendixTwo = false;
        if (in_array('appendices', $types, true)) {
            foreach ($allParagraphs as $p) {
                if (preg_match('/\b(?:Appendix|Annex|Supplement)\s+II\b/i', $p['digits'])) {
                    $hasRomanAppendixTwo = true;
                    break;
                }
            }
        }

        // ------------------------------------------------------------------
        // Step 1: Detect element declarations (captions, equations, appendices)
        // ------------------------------------------------------------------
        $elements = [];
        $declarationsByParagraph = [];
        $totalParas = count($allParagraphs);
        $unnumberedMathParas = [];

        for ($i = 0; $i < $totalParas; $i++) {
            $p = $allParagraphs[$i];
            $decl = $this->detectDeclaration($p, $types, $hasRomanAppendixTwo);

            if ($decl === null && in_array('equations', $types, true)) {
                $decl = $this->detectEquationFormulaLine($p);
                if ($decl === null && !empty($p['has_math']) && $this->looksLikeUnnumberedDisplayMath($p['digits'])) {
                    $unnumberedMathParas[] = $p;
                }
            }

            if ($decl === null) {
                continue;
            }

            $allParagraphs[$i]['is_caption'] = true;
            $caption = $decl['caption'];
            $captionTitle = $decl['caption_title'];
            if ($decl['needs_next_line_caption'] && ($i + 1) < $totalParas) {
                $nextP = $allParagraphs[$i + 1];
                if (
                    !$nextP['in_table']
                    && mb_strlen($nextP['raw'], 'UTF-8') <= 160
                    && $this->detectDeclaration($nextP, $types, $hasRomanAppendixTwo) === null
                ) {
                    $caption = trim($caption . ' ' . $nextP['raw']);
                    $captionTitle = trim($nextP['raw']);
                }
            }

            $key = $decl['type'] . ':' . $decl['canonical_id'];
            $declarationsByParagraph[$p['idx']][$key] = true;

            $elements[] = [
                'id' => count($elements) + 1,
                'type' => $decl['type'],
                'label' => $decl['label'],
                'canonical_id' => $decl['canonical_id'],
                'base_id' => $decl['base_id'],
                'display_number' => $decl['display_number'],
                'numbering_style' => $decl['numbering_style'],
                'caption' => mb_substr($caption, 0, 220, 'UTF-8'),
                'caption_title' => mb_substr($captionTitle, 0, 200, 'UTF-8'),
                'location' => $p['location'],
                'paragraph_index' => $p['idx'],
                'is_cited' => false,
                'mention_count' => 0,
                'first_mention_paragraph' => null,
                'mentions' => [],
                'issues' => [],
            ];
        }

        // Lookup indices (supports duplicates sharing a canonical_id)
        $exactLookup = [];
        $baseLookup = [];
        foreach ($elements as $offset => $el) {
            $exactLookup[$el['type'] . ':' . $el['canonical_id']][] = $offset;
            $baseLookup[$el['type'] . ':' . $el['base_id']][] = $offset;
        }

        // ------------------------------------------------------------------
        // Step 2: Scan body, post-references, and footnotes for citations & vague mentions
        // ------------------------------------------------------------------
        $missingTargets = [];
        $missingSeen = [];
        $positionalWarnings = [];
        $positionalSeen = [];

        $scanUnits = [];
        foreach ($allParagraphs as $p) {
            if ($p['raw'] === '') {
                continue;
            }
            $scanUnits[] = [
                'source' => $p['location'],
                'paragraph_index' => $p['idx'],
                'raw' => $p['raw'],
                'digits' => $p['digits'],
                'is_caption_para' => !empty($declarationsByParagraph[$p['idx']]),
            ];
        }
        foreach ($footnotes as $fn) {
            $fnText = trim((string) ($fn['text'] ?? ''));
            if ($fnText === '') {
                continue;
            }
            $scanUnits[] = [
                'source' => 'footnotes',
                'paragraph_index' => 1000000 + (int) ($fn['id'] ?? 0),
                'raw' => $fnText,
                'digits' => TextNormalizer::normalizeDigits($fnText),
                'is_caption_para' => false,
                'footnote_id' => (string) ($fn['id'] ?? ''),
            ];
        }

        foreach ($scanUnits as $unit) {
            $declKeysHere = $unit['source'] !== 'footnotes' ? ($declarationsByParagraph[$unit['paragraph_index']] ?? []) : [];

            $mentions = $this->extractMentionsInText($unit['digits'], $types, $hasRomanAppendixTwo);
            foreach ($mentions as $m) {
                $mKey = $m['type'] . ':' . $m['canonical_id'];
                $mBaseKey = $m['type'] . ':' . $m['base_id'];

                if (isset($declKeysHere[$mKey]) && $m['offset'] < 8) {
                    continue;
                }
                if (isset($declKeysHere[$mKey]) && $m['offset'] < 25) {
                    $prefix = mb_substr($unit['digits'], 0, $m['offset'], 'UTF-8');
                    if (preg_match('/^[\s\*\•\-\–\—\d\.]*$/u', $prefix)) {
                        continue;
                    }
                }

                $targetOffsets = $exactLookup[$mKey] ?? ($baseLookup[$mBaseKey] ?? []);
                $snippetText = $unit['source'] === 'footnotes'
                    ? '[FN ' . ($unit['footnote_id'] ?? '') . '] ' . mb_substr($unit['raw'], 0, 150, 'UTF-8')
                    : $this->makeSnippetByOffset($unit['digits'], $m['byte_offset'], $m['byte_len']);

                if ($targetOffsets !== []) {
                    foreach ($targetOffsets as $offset) {
                        $elements[$offset]['is_cited'] = true;
                        $elements[$offset]['mention_count']++;
                        if (
                            $unit['source'] === 'body'
                            && ($elements[$offset]['first_mention_paragraph'] === null || $unit['paragraph_index'] < $elements[$offset]['first_mention_paragraph'])
                        ) {
                            $elements[$offset]['first_mention_paragraph'] = $unit['paragraph_index'];
                        }
                        if (count($elements[$offset]['mentions']) < 3) {
                            $this->appendUniqueSnippet($elements[$offset]['mentions'], $unit['source'], $snippetText);
                        }
                    }
                } elseif (!isset($missingSeen[$mKey]) && count($missingTargets) < 40) {
                    $missingSeen[$mKey] = true;
                    $missingTargets[] = [
                        'type' => $m['type'],
                        'canonical_id' => $m['canonical_id'],
                        'mention' => $m['matched_text'],
                        'source' => $unit['source'],
                        'paragraph_index' => $unit['source'] === 'footnotes' ? null : (int) $unit['paragraph_index'],
                        'snippet' => $snippetText,
                    ];
                }
            }

            if (!$unit['is_caption_para']) {
                $posHits = $this->detectPositionalWarnings($unit['digits'], $types);
                foreach ($posHits as $ph) {
                    $pKey = $ph['type'] . ':' . mb_strtolower($ph['phrase'], 'UTF-8') . ':' . $unit['paragraph_index'];
                    if (!isset($positionalSeen[$pKey]) && count($positionalWarnings) < 40) {
                        $positionalSeen[$pKey] = true;
                        $snippetText = $unit['source'] === 'footnotes'
                            ? '[FN ' . ($unit['footnote_id'] ?? '') . '] ' . mb_substr($unit['raw'], 0, 150, 'UTF-8')
                            : $this->makeSnippetByOffset($unit['digits'], $ph['byte_offset'], $ph['byte_len']);
                        $positionalWarnings[] = [
                            'type' => $ph['type'],
                            'phrase' => $ph['phrase'],
                            'source' => $unit['source'],
                            'paragraph_index' => $unit['source'] === 'footnotes' ? null : (int) $unit['paragraph_index'],
                            'snippet' => $snippetText,
                        ];
                    }
                }
            }
        }

        // ------------------------------------------------------------------
        // Step 3: Per-type grouping, structural, caption, duplicate & attribution audits
        // ------------------------------------------------------------------
        $structuralIssues = [];
        $findings = [];
        $byType = [];
        foreach ($types as $t) {
            $byType[$t] = [
                'total' => 0,
                'cited' => 0,
                'uncited' => 0,
                'missing' => 0,
                'positional' => 0,
                'numbering_issues' => 0,
            ];
        }

        foreach ($missingTargets as $mt) {
            $t = $mt['type'];
            if (isset($byType[$t])) {
                $byType[$t]['missing']++;
            }
            $findings[] = $this->makeFinding(
                'missing_element_target',
                'missing_references',
                'deficiency',
                'high',
                $t,
                "In-text reference cites missing {$t} element \"{$mt['mention']}\", which is not declared anywhere in the manuscript.",
                "يشير النص إلى عنصر مفقود \"{$mt['mention']}\" غير مصرح عنه في المخطوطة.",
                ['section' => $mt['source'], 'paragraph_index' => $mt['paragraph_index'] ?? 0],
                (string) ($mt['snippet'] ?? ''),
                ['mention' => $mt['mention'], 'canonical_id' => $mt['canonical_id']]
            );
        }

        foreach ($positionalWarnings as $pw) {
            $t = $pw['type'];
            if (isset($byType[$t])) {
                $byType[$t]['positional']++;
            }
            $findings[] = $this->makeFinding(
                'ambiguous_positional_reference',
                'ambiguous_references',
                'advisory',
                'high',
                $t,
                "Ambiguous unnumbered positional reference detected: \"{$pw['phrase']}\". Replace with an explicit numbered label (e.g., Table 1 / Figure 2).",
                "إشارة مكانية مبهمة دون رقم: \"{$pw['phrase']}\". يُنصح باستبدالها برقم العنصر الصريح (مثل: الجدول 1 أو الشكل 2).",
                ['section' => $pw['source'], 'paragraph_index' => $pw['paragraph_index'] ?? 0],
                (string) ($pw['snippet'] ?? ''),
                ['phrase' => $pw['phrase']]
            );
        }

        $elementsByType = [];
        foreach ($elements as $offset => &$el) {
            $t = $el['type'];
            $byType[$t]['total']++;
            if ($el['is_cited']) {
                $byType[$t]['cited']++;
            } else {
                $byType[$t]['uncited']++;
                $el['issues'][] = 'uncited';
                $findings[] = $this->makeFinding(
                    'uncited_element',
                    'missing_references',
                    'deficiency',
                    'high',
                    $t,
                    ucfirst($t) . " element \"{$el['label']}\" is declared in the manuscript but never referenced in the body text or footnotes.",
                    "العنصر \"{$el['label']}\" مدرج في المخطوطة لكن لم تتم الإشارة إليه في المتن أو الحواشي.",
                    ['section' => $el['location'], 'paragraph_index' => $el['paragraph_index']],
                    (string) $el['caption'],
                    ['label' => $el['label'], 'canonical_id' => $el['canonical_id']]
                );
            }
            $elementsByType[$t][] = $offset;
        }
        unset($el);

        foreach ($elementsByType as $t => $offsets) {
            $this->auditTypeNumberingAndOrdering($t, $offsets, $elements, $structuralIssues, $findings, $byType, $bodyCount);
            $this->auditDuplicateCaptions($t, $offsets, $elements, $structuralIssues, $findings, $byType);
            $this->auditCaptionQualityAndAttribution($t, $offsets, $elements, $allParagraphs, $structuralIssues, $findings, $byType, $requireSourceDecl);
        }

        // Physical DOCX count vs caption count checks & unnumbered equations
        if ($format === 'docx') {
            if (in_array('tables', $types, true) && $docxTablesCount > 0 && ($byType['tables']['total'] ?? 0) === 0) {
                $structuralIssues[] = ['type' => 'tables', 'code' => 'uncaptioned_tables', 'detail' => (string) $docxTablesCount];
                $byType['tables']['numbering_issues']++;
                $findings[] = $this->makeFinding(
                    'uncaptioned_tables',
                    'caption_validation',
                    'deficiency',
                    'high',
                    'tables',
                    "Detected {$docxTablesCount} physical Word table(s) without any Table captions.",
                    "تم رصد {$docxTablesCount} جدول/جداول في ملف Word دون أي عناوين ترقيم للجداول.",
                    ['section' => 'body', 'paragraph_index' => 0],
                    "{$docxTablesCount} physical table(s) found",
                    ['count' => $docxTablesCount]
                );
            }

            $figOrImgEnabled = in_array('figures', $types, true) || in_array('images', $types, true);
            $figAndImgCount = ($byType['figures']['total'] ?? 0) + ($byType['images']['total'] ?? 0);
            if ($figOrImgEnabled && $docxImagesCount > 0 && $figAndImgCount === 0) {
                $targetType = in_array('figures', $types, true) ? 'figures' : 'images';
                $structuralIssues[] = ['type' => $targetType, 'code' => 'uncaptioned_images', 'detail' => (string) $docxImagesCount];
                $byType[$targetType]['numbering_issues']++;
                $findings[] = $this->makeFinding(
                    'uncaptioned_images',
                    'caption_validation',
                    'deficiency',
                    'high',
                    $targetType,
                    "Detected {$docxImagesCount} embedded figure/image object(s) without matching Figure/Image captions.",
                    "تم رصد {$docxImagesCount} شكل/صورة مدمجة في الملف دون عناوين أشكال أو صور مرقمة.",
                    ['section' => 'body', 'paragraph_index' => 0],
                    "{$docxImagesCount} embedded drawing/image object(s) found",
                    ['count' => $docxImagesCount]
                );
            }

            // Duplicate binary visual media check from DOCX word/media/*
            if ($figOrImgEnabled && count($mediaSignatures) >= 2) {
                $targetType = in_array('images', $types, true) ? 'images' : 'figures';
                $mediaSeen = [];
                foreach ($mediaSignatures as $ms) {
                    $hash = (string) ($ms['sha256'] ?? '');
                    if ($hash === '') {
                        continue;
                    }
                    if (isset($mediaSeen[$hash])) {
                        $findings[] = $this->makeFinding(
                            'duplicate_visual_element',
                            'duplicate_elements',
                            'deficiency',
                            'high',
                            $targetType,
                            "Duplicate embedded media file detected in manuscript archive ({$ms['path']} is byte-identical to {$mediaSeen[$hash]}).",
                            "تم رصد ملف صورة مكرر ومطابق رقمياً داخل المخطوطة ({$ms['path']} مطابق لـ {$mediaSeen[$hash]}).",
                            ['section' => 'body', 'paragraph_index' => 0],
                            "{$mediaSeen[$hash]} == {$ms['path']}",
                            ['media_a' => $mediaSeen[$hash], 'media_b' => $ms['path']]
                        );
                    } else {
                        $mediaSeen[$hash] = (string) ($ms['path'] ?? 'media');
                    }
                }
            }
        }

        // Unnumbered display equations
        if (in_array('equations', $types, true) && $unnumberedMathParas !== []) {
            foreach (array_slice($unnumberedMathParas, 0, 10) as $mp) {
                $findings[] = $this->makeFinding(
                    'unnumbered_equation',
                    'equation_validation',
                    'advisory',
                    'medium',
                    'equations',
                    'Display mathematical equation lacks an explicit equation number (e.g., (1)).',
                    'معادلة رياضية معروضة تفتقر إلى ترقيم صريح مثل (1).',
                    ['section' => $mp['location'], 'paragraph_index' => $mp['idx']],
                    mb_substr((string) ($mp['raw'] !== '' ? $mp['raw'] : '[OMML Display Math]'), 0, 120, 'UTF-8'),
                    ['paragraph_index' => $mp['idx']]
                );
            }
        }

        // ------------------------------------------------------------------
        // Step 4: Table-to-text & Figure-to-text consistency + duplicate tables
        // ------------------------------------------------------------------
        $consistencyResult = ['findings' => [], 'linked_tables_count' => 0, 'linked_charts_count' => 0];
        if (in_array('tables', $types, true) || in_array('figures', $types, true) || in_array('images', $types, true)) {
            $consistencyResult = $this->numericalAnalyzer->analyze(
                $allParagraphs,
                $elements,
                $extractedTables,
                $extractedCharts,
                $structuralCounts
            );
            foreach ($consistencyResult['findings'] as $cf) {
                // Only emit findings whose element_type is enabled
                if (in_array($cf['element_type'] ?? '', $types, true)) {
                    $findings[] = $cf;
                }
            }
        }

        // ------------------------------------------------------------------
        // Step 5: Summary metrics & Compliance Score (preserving original scoring)
        // ------------------------------------------------------------------
        $totalElements = count($elements);
        $citedElements = 0;
        $uncitedElements = 0;
        foreach ($elements as $el) {
            if ($el['is_cited']) {
                $citedElements++;
            } else {
                $uncitedElements++;
            }
        }

        $missingCount = count($missingTargets);
        $positionalCount = count($positionalWarnings);
        $numberingIssuesCount = count($structuralIssues);

        $captionIssuesCount = 0;
        $duplicateElementsCount = 0;
        $attributionIssuesCount = 0;
        $numericalIssuesCount = 0;
        $deficienciesCount = 0;
        $advisoriesCount = 0;

        foreach ($findings as $f) {
            if (($f['severity'] ?? '') === 'deficiency') {
                $deficienciesCount++;
            } else {
                $advisoriesCount++;
            }
            $cat = (string) ($f['category'] ?? '');
            if ($cat === 'caption_validation') {
                $captionIssuesCount++;
            } elseif ($cat === 'duplicate_elements') {
                $duplicateElementsCount++;
            } elseif ($cat === 'attribution_and_notes') {
                $attributionIssuesCount++;
            } elseif ($cat === 'table_consistency' || $cat === 'figure_consistency') {
                $numericalIssuesCount++;
            }
        }

        $extraFindingsPenaltyCount = $duplicateElementsCount + $numericalIssuesCount + $captionIssuesCount + $attributionIssuesCount;
        $totalIssues = $uncitedElements + $missingCount + $positionalCount + $numberingIssuesCount + $duplicateElementsCount + $numericalIssuesCount;

        if ($totalElements === 0 && $totalIssues === 0 && $findings === []) {
            $complianceScore = 100;
        } elseif ($totalElements > 0) {
            $base = ($citedElements / $totalElements) * 100.0;
            $penalty = ($missingCount * 10.0)
                + ($positionalCount * 5.0)
                + ($numberingIssuesCount * 6.0)
                + ($duplicateElementsCount * 8.0)
                + ($numericalIssuesCount * 8.0)
                + ($captionIssuesCount * 4.0)
                + ($attributionIssuesCount * 3.0);
            $complianceScore = (int) round(max(0.0, min(100.0, $base - $penalty)));
        } else {
            $penalty = ($missingCount * 12.0) + ($positionalCount * 6.0) + ($numberingIssuesCount * 10.0) + ($extraFindingsPenaltyCount * 8.0);
            $complianceScore = (int) round(max(0.0, min(100.0, 100.0 - $penalty)));
        }

        return [
            'enabled' => true,
            'enabled_types' => $types,
            'summary' => [
                'total_elements' => $totalElements,
                'cited_elements' => $citedElements,
                'uncited_elements' => $uncitedElements,
                'missing_targets_count' => $missingCount,
                'positional_warnings_count' => $positionalCount,
                'numbering_issues_count' => $numberingIssuesCount,
                'caption_issues_count' => $captionIssuesCount,
                'duplicate_elements_count' => $duplicateElementsCount,
                'attribution_issues_count' => $attributionIssuesCount,
                'numerical_consistency_issues_count' => $numericalIssuesCount,
                'findings_count' => count($findings),
                'deficiencies_count' => $deficienciesCount,
                'advisories_count' => $advisoriesCount,
                'total_issues_count' => $totalIssues,
                'compliance_score' => $complianceScore,
                'by_type' => $byType,
                'docx_tables_detected' => $docxTablesCount,
                'docx_images_detected' => $docxImagesCount,
                'docx_equations_detected' => $docxEquationsCount,
                'linked_tables_count' => $consistencyResult['linked_tables_count'],
                'linked_charts_count' => $consistencyResult['linked_charts_count'],
            ],
            'elements' => $elements,
            'missing_targets' => $missingTargets,
            'positional_warnings' => $positionalWarnings,
            'structural_issues' => $structuralIssues,
            'findings' => $findings,
        ];
    }

    /**
     * Checks duplicate IDs, integer/decimal/letter sequence gaps, declaration order,
     * first-mention order, mixed numbering styles, and appendix placement.
     *
     * @param int[] $offsets
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $structuralIssues
     * @param array<int, array<string, mixed>> $findings
     * @param array<string, array<string, int>> $byType
     */
    private function auditTypeNumberingAndOrdering(
        string $t,
        array $offsets,
        array &$elements,
        array &$structuralIssues,
        array &$findings,
        array &$byType,
        int $bodyCount
    ): void {
        $seenIds = [];
        $stylesSeen = [];
        $intNumbers = [];
        $firstMentionByNum = [];
        $prevDeclInt = null;
        $prevDeclLabel = '';
        $decimalGroups = [];
        $letterSeq = [];
        $subPanelGroups = [];

        foreach ($offsets as $off) {
            $el = &$elements[$off];
            $cid = (string) $el['canonical_id'];
            $pIdx = (int) $el['paragraph_index'];
            $loc = (string) $el['location'];
            $style = (string) ($el['numbering_style'] ?? 'integer');
            $stylesSeen[$style] = true;

            // Duplicate ID check
            if (isset($seenIds[$cid])) {
                $firstOff = $seenIds[$cid];
                if (!in_array('duplicate_number', $elements[$firstOff]['issues'], true)) {
                    $elements[$firstOff]['issues'][] = 'duplicate_number';
                }
                if (!in_array('duplicate_number', $el['issues'], true)) {
                    $el['issues'][] = 'duplicate_number';
                }
                $structuralIssues[] = ['type' => $t, 'code' => 'duplicate_number', 'detail' => $el['display_number']];
                $byType[$t]['numbering_issues']++;
                $findings[] = $this->makeFinding(
                    'duplicate_number',
                    'numbering_and_gaps',
                    'deficiency',
                    'high',
                    $t,
                    "Duplicate {$t} identifier \"{$el['label']}\" detected (already declared earlier at paragraph #" . ($elements[$firstOff]['paragraph_index'] + 1) . ').',
                    "تكرار ترقيم العنصر \"{$el['label']}\" (سبق التصريح عنه في الفقرة رقم " . ($elements[$firstOff]['paragraph_index'] + 1) . ').',
                    ['section' => $loc, 'paragraph_index' => $pIdx, 'first_paragraph_index' => $elements[$firstOff]['paragraph_index']],
                    (string) $el['caption'],
                    ['display_number' => $el['display_number']]
                );
            } else {
                $seenIds[$cid] = $off;
            }

            if (ctype_digit($cid)) {
                $num = (int) $cid;
                if ($num >= 1 && $num <= 100) {
                    $intNumbers[$num] = true;
                    $fmp = $el['first_mention_paragraph'];
                    if ($fmp !== null && (!isset($firstMentionByNum[$num]) || $fmp < $firstMentionByNum[$num])) {
                        $firstMentionByNum[$num] = $fmp;
                    }
                    if ($prevDeclInt !== null && $num < $prevDeclInt) {
                        if (!in_array('out_of_order_declaration', $el['issues'], true)) {
                            $el['issues'][] = 'out_of_order_declaration';
                        }
                        $structuralIssues[] = ['type' => $t, 'code' => 'out_of_order_declaration', 'detail' => (string) $num];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'out_of_order_declaration',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            "Declaration order violation: {$el['label']} appears after {$prevDeclLabel}.",
                            "خلل في ترتيب التصريح التسلسلي: ورد {$el['label']} بعد {$prevDeclLabel}.",
                            ['section' => $loc, 'paragraph_index' => $pIdx],
                            (string) $el['caption'],
                            ['declared' => $num, 'previous' => $prevDeclInt]
                        );
                    }
                    $prevDeclInt = $num;
                    $prevDeclLabel = (string) $el['label'];
                }
            } elseif (preg_match('/^([A-Z]|\d{1,2})\.(\d{1,2})$/', $cid, $dm)) {
                $decimalGroups[$dm[1]][] = (int) $dm[2];
            } elseif ($t === 'appendices' && preg_match('/^([A-H])$/', $cid)) {
                $letterSeq[ord($cid) - 64] = $cid;
            } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*([a-h])$/', $cid, $sm)) {
                $subPanelGroups[$sm[1]][] = ord($sm[2]) - 96;
            }

            // Appendix early placement check
            if ($t === 'appendices' && $loc === 'body' && $bodyCount >= 6 && $pIdx < (int) floor($bodyCount * 0.70)) {
                $findings[] = $this->makeFinding(
                    'appendix_placement_warning',
                    'appendix_validation',
                    'advisory',
                    'medium',
                    'appendices',
                    "Appendix declaration \"{$el['label']}\" appears early in the main body (paragraph #" . ($pIdx + 1) . ") rather than at the end of the manuscript.",
                    "ورد التصريح بالملحق \"{$el['label']}\" في وقت مبكر من متن البحث (الفقرة #" . ($pIdx + 1) . ') بدلاً من نهاية المخطوطة.',
                    ['section' => $loc, 'paragraph_index' => $pIdx],
                    (string) $el['caption'],
                    ['label' => $el['label']]
                );
            }
        }
        unset($el);

        // Integer sequence gaps
        if ($intNumbers !== []) {
            $nums = array_keys($intNumbers);
            sort($nums);
            $maxNum = end($nums);
            if (is_int($maxNum) && $maxNum >= 2 && $maxNum <= 100) {
                for ($k = 1; $k < $maxNum; $k++) {
                    if (!isset($intNumbers[$k])) {
                        $structuralIssues[] = ['type' => $t, 'code' => 'sequence_gap', 'detail' => (string) $k];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'sequence_gap',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            "Numbering gap in {$t}: element #{$k} is missing between #1 and #{$maxNum}.",
                            "فجوة في التسلسل الرقمي لفئة ({$t}): العنصر رقم ({$k}) مفقود قبل ({$maxNum}).",
                            ['section' => 'body', 'paragraph_index' => 0],
                            "Missing #{$k} before #{$maxNum}",
                            ['missing_number' => $k, 'max_number' => $maxNum]
                        );
                    }
                }
            }
        }

        // Decimal/section-scoped sequence gaps (e.g., 2.1, 2.3 or A.1, A.3)
        foreach ($decimalGroups as $prefix => $subs) {
            $uniq = array_values(array_unique($subs));
            sort($uniq);
            $maxSub = end($uniq);
            if (is_int($maxSub) && $maxSub >= 2 && $maxSub <= 50) {
                for ($k = 1; $k < $maxSub; $k++) {
                    if (!in_array($k, $uniq, true)) {
                        $miss = "{$prefix}.{$k}";
                        $structuralIssues[] = ['type' => $t, 'code' => 'decimal_sequence_gap', 'detail' => $miss];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'decimal_sequence_gap',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            "Hierarchical numbering gap in {$t}: {$miss} is missing.",
                            "فجوة في الترقيم الهرمي لفئة ({$t}): الرقم ({$miss}) مفقود.",
                            ['section' => 'body', 'paragraph_index' => 0],
                            "Missing {$miss}",
                            ['missing_id' => $miss]
                        );
                    }
                }
            }
        }

        // Letter sequence gaps (Appendix A, C -> missing B; Figure 1a, 1c -> missing 1b)
        if ($letterSeq !== []) {
            $ords = array_keys($letterSeq);
            sort($ords);
            $maxOrd = end($ords);
            if (is_int($maxOrd) && $maxOrd >= 2 && $maxOrd <= 15) {
                for ($k = 1; $k < $maxOrd; $k++) {
                    if (!isset($letterSeq[$k])) {
                        $missChar = chr(64 + $k);
                        $structuralIssues[] = ['type' => $t, 'code' => 'letter_sequence_gap', 'detail' => $missChar];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'letter_sequence_gap',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            "Appendix alphabetical sequence gap: Appendix {$missChar} is missing.",
                            "فجوة في تسلسل الملاحق الأبجدي: الملحق ({$missChar}) مفقود.",
                            ['section' => 'post_references', 'paragraph_index' => 0],
                            "Missing Appendix {$missChar}",
                            ['missing_letter' => $missChar]
                        );
                    }
                }
            }
        }
        foreach ($subPanelGroups as $base => $subOrds) {
            $uniq = array_values(array_unique($subOrds));
            sort($uniq);
            $maxSub = end($uniq);
            if (is_int($maxSub) && $maxSub >= 2 && $maxSub <= 12) {
                for ($k = 1; $k < $maxSub; $k++) {
                    if (!in_array($k, $uniq, true)) {
                        $miss = $base . chr(96 + $k);
                        $structuralIssues[] = ['type' => $t, 'code' => 'letter_sequence_gap', 'detail' => $miss];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'letter_sequence_gap',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            "Sub-panel sequence gap: element {$miss} is missing.",
                            "فجوة في تسلسل اللوحات الفرعية: العنصر ({$miss}) مفقود.",
                            ['section' => 'body', 'paragraph_index' => 0],
                            "Missing sub-panel {$miss}",
                            ['missing_subpanel' => $miss]
                        );
                    }
                }
            }
        }

        // Mixed numbering schemes within the same type (ignore legitimate Arabic vs Latin only across distinct integer/roman/letter schemes)
        if (count($stylesSeen) >= 2 && !(count($stylesSeen) === 2 && isset($stylesSeen['integer'], $stylesSeen['subpanel']))) {
            $stylesList = implode(', ', array_keys($stylesSeen));
            $structuralIssues[] = ['type' => $t, 'code' => 'mixed_numbering_style', 'detail' => $stylesList];
            $byType[$t]['numbering_issues']++;
            $findings[] = $this->makeFinding(
                'mixed_numbering_style',
                'numbering_and_gaps',
                'advisory',
                'high',
                $t,
                "Inconsistent numbering styles used within {$t} ({$stylesList}). Standardize to one sequence convention.",
                "خلط في أنماط الترقيم داخل فئة ({$t}) ({$stylesList}). يُنصح بتوحيد نمط الترقيم.",
                ['section' => 'body', 'paragraph_index' => 0],
                $stylesList,
                ['styles' => array_keys($stylesSeen)]
            );
        }

        // Out-of-sequence first mention in body text
        if (count($firstMentionByNum) >= 2) {
            ksort($firstMentionByNum);
            $ordered = array_keys($firstMentionByNum);
            $reportedOutOfOrder = [];
            for ($i = 0; $i < count($ordered); $i++) {
                $earlierNum = $ordered[$i];
                $earlierPara = $firstMentionByNum[$earlierNum];
                for ($j = $i + 1; $j < count($ordered); $j++) {
                    $laterNum = $ordered[$j];
                    $laterPara = $firstMentionByNum[$laterNum];
                    if ($laterPara < $earlierPara && !isset($reportedOutOfOrder[$laterNum])) {
                        $reportedOutOfOrder[$laterNum] = true;
                        $structuralIssues[] = ['type' => $t, 'code' => 'out_of_sequence_mention', 'detail' => $laterNum . '<' . $earlierNum];
                        $byType[$t]['numbering_issues']++;
                        $findings[] = $this->makeFinding(
                            'out_of_sequence_mention',
                            'numbering_and_gaps',
                            'deficiency',
                            'high',
                            $t,
                            ucfirst($t) . " #{$laterNum} is first cited in text (paragraph #" . ($laterPara + 1) . ") before #{$earlierNum} (paragraph #" . ($earlierPara + 1) . ').',
                            "وردت الإشارة إلى ({$t}) رقم {$laterNum} في المتن (فقرة #" . ($laterPara + 1) . ") قبل رقم {$earlierNum} (فقرة #" . ($earlierPara + 1) . ').',
                            ['section' => 'body', 'paragraph_index' => $laterPara],
                            "#{$laterNum} cited at P" . ($laterPara + 1) . " before #{$earlierNum} at P" . ($earlierPara + 1),
                            ['first_cited' => $laterNum, 'skipped_before' => $earlierNum]
                        );
                        break;
                    }
                }
            }
        }
    }

    /**
     * Detects identical or near-identical descriptive captions among elements of the same type.
     *
     * @param int[] $offsets
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $structuralIssues
     * @param array<int, array<string, mixed>> $findings
     * @param array<string, array<string, int>> $byType
     */
    private function auditDuplicateCaptions(
        string $t,
        array $offsets,
        array &$elements,
        array &$structuralIssues,
        array &$findings,
        array &$byType
    ): void {
        if ($t === 'equations') {
            return;
        }
        $seenCaptions = [];
        foreach ($offsets as $off) {
            $title = trim((string) ($elements[$off]['caption_title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $norm = TextNormalizer::normalizeForComparison($title);
            if (mb_strlen($norm, 'UTF-8') < 10) {
                continue;
            }
            $tokens = array_values(array_unique(array_filter(
                preg_split('/\s+/u', $norm) ?: [],
                static fn(string $w): bool => mb_strlen($w, 'UTF-8') >= 2
            )));

            $dupMatch = null;
            if (isset($seenCaptions[$norm])) {
                $dupMatch = $seenCaptions[$norm];
            } elseif (count($tokens) >= 4) {
                foreach ($seenCaptions as $prevEntry) {
                    if ($this->tokenJaccard($tokens, $prevEntry['tokens']) >= 0.88) {
                        $dupMatch = $prevEntry;
                        break;
                    }
                }
            }

            if ($dupMatch !== null) {
                $firstOff = $dupMatch['offset'];
                if (!in_array('duplicate_caption', $elements[$firstOff]['issues'], true)) {
                    $elements[$firstOff]['issues'][] = 'duplicate_caption';
                }
                if (!in_array('duplicate_caption', $elements[$off]['issues'], true)) {
                    $elements[$off]['issues'][] = 'duplicate_caption';
                }
                $structuralIssues[] = ['type' => $t, 'code' => 'duplicate_caption', 'detail' => $elements[$off]['display_number']];
                $byType[$t]['numbering_issues']++;
                $findings[] = $this->makeFinding(
                    'duplicate_caption',
                    'duplicate_elements',
                    'deficiency',
                    'high',
                    $t,
                    "Duplicate or near-identical caption detected: \"{$elements[$off]['label']}\" duplicates \"{$elements[$firstOff]['label']}\".",
                    "تكرار عنوان وصفي متطابق أو شبه متطابق بين \"{$elements[$off]['label']}\" و\"{$elements[$firstOff]['label']}\".",
                    ['section' => $elements[$off]['location'], 'paragraph_index' => $elements[$off]['paragraph_index'], 'first_paragraph_index' => $elements[$firstOff]['paragraph_index']],
                    (string) $elements[$off]['caption'],
                    ['element_a' => $elements[$firstOff]['label'], 'element_b' => $elements[$off]['label']]
                );
            } else {
                $seenCaptions[$norm] = ['offset' => $off, 'tokens' => $tokens];
            }
        }
    }

    /**
     * Validates caption completeness (empty / placeholder / too short) and attribution / source notes.
     *
     * @param int[] $offsets
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<int, array<string, mixed>> $structuralIssues
     * @param array<int, array<string, mixed>> $findings
     * @param array<string, array<string, int>> $byType
     */
    private function auditCaptionQualityAndAttribution(
        string $t,
        array $offsets,
        array &$elements,
        array $allParagraphs,
        array &$structuralIssues,
        array &$findings,
        array &$byType,
        bool $requireSourceDecl
    ): void {
        if ($t === 'equations') {
            return;
        }
        $totalParas = count($allParagraphs);

        foreach ($offsets as $off) {
            $el = &$elements[$off];
            $pIdx = (int) $el['paragraph_index'];
            $loc = (string) $el['location'];
            $title = trim((string) ($el['caption_title'] ?? ''));

            // 1. Caption validation (tables, figures, images, algorithms)
            if (in_array($t, ['tables', 'figures', 'images', 'algorithms'], true)) {
                if ($title === '') {
                    $el['issues'][] = 'empty_caption';
                    $structuralIssues[] = ['type' => $t, 'code' => 'empty_caption', 'detail' => $el['display_number']];
                    $findings[] = $this->makeFinding(
                        'empty_caption',
                        'caption_validation',
                        'deficiency',
                        'high',
                        $t,
                        ucfirst($t) . " label \"{$el['label']}\" lacks a descriptive caption title.",
                        "تسمية العنصر \"{$el['label']}\" خالية من عنوان وصفي توضيحي.",
                        ['section' => $loc, 'paragraph_index' => $pIdx],
                        (string) $el['caption'],
                        ['label' => $el['label']]
                    );
                } elseif (
                    preg_match('/^(?:tbd|n\/a|todo|caption\s+here|insert\s+caption|title\s+here|untitled|placeholder|\.{2,}|\x{0628}\x{062f}\x{0648}\x{0646}\s+\x{0639}\x{0646}\x{0648}\x{0627}\x{0646}|\x{0639}\x{0646}\x{0648}\x{0627}\x{0646}\s+\x{0627}\x{0644}\x{062c}\x{062f}\x{0648}\x{0644})$/iu', $title)
                    || count(preg_split('/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: []) < 2 && mb_strlen($title, 'UTF-8') < 10
                ) {
                    $el['issues'][] = 'short_or_placeholder_caption';
                    $findings[] = $this->makeFinding(
                        'short_or_placeholder_caption',
                        'caption_validation',
                        'advisory',
                        'medium',
                        $t,
                        ucfirst($t) . " \"{$el['label']}\" has an incomplete or placeholder caption: \"{$title}\".",
                        "عنوان العنصر \"{$el['label']}\" قصير جداً أو يحتوي نصاً مؤقتاً: \"{$title}\".",
                        ['section' => $loc, 'paragraph_index' => $pIdx],
                        (string) $el['caption'],
                        ['label' => $el['label']]
                    );
                }
            }

            // 2. Attribution & source declaration checks (for tables, figures, images)
            if (!in_array($t, ['tables', 'figures', 'images'], true)) {
                continue;
            }

            $contextText = $el['caption'];
            for ($j = $pIdx + 1; $j < min($totalParas, $pIdx + 5); $j++) {
                $adj = $allParagraphs[$j];
                if (!empty($adj['is_heading']) || !empty($adj['is_caption'])) {
                    break;
                }
                if (preg_match('/^(?:Source|Note|Notes|Adapted|Reproduced|Courtesy|Copyright|©|المصدر|ملاحظة|منقول|مقتبس)\b/iu', (string) ($adj['raw'] ?? ''))) {
                    $contextText .= ' ' . $adj['raw'];
                }
            }

            $hasCitationOrNamedSource = (bool) preg_match(
                '/\[\s*\d+(?:\s*[-–,]\s*\d+)*\s*\]|\(\s*[^)]{2,45},\s*(?:19|20)\d{2}[a-z]?\s*\)|https?:\/\/\S+|doi:\s*10\.|\b(?:WHO|UNESCO|UNICEF|World\s+Bank|FAO|CDC|NASA|NOAA|USGS|Ministry\s+of)\b|(?:منظمة\s+الصحة|البنك\s+الدولي|اليونسكو|وزارة\s+[\p{L}]+|الهيئة\s+العامة\s+للإحصاء|الجهاز\s+المركزي)/iu',
                $contextText
            );
            $hasAdaptedCue = (bool) preg_match(
                '/\b(?:adapted\s+from|modified\s+from|reproduced\s+from|redrawn\s+from|derived\s+from|courtesy\s+of|reprinted\s+from|source\s*:|copyright|©)\b|(?:منقول\s+عن|مقتبس\s+من|بتصرف\s+(?:عن|من)|مستمد\s+من|نقلاً\s+عن|المصدر\s*:)/iu',
                $contextText
            );
            $hasExternalDataCue = (bool) preg_match(
                '/\b(?:map\b|satellite|aerial|archival\s+photo|historical\s+photo|census|national\s+statistics|global\s+database|open\s+dataset)\b|(?:خريطة|خارطة|صورة\s+جوية|صورة\s+فضائية|أطلس|إحصاءات\s+رسمية|بيانات\s+مفتوحة)/iu',
                $contextText
            );

            if ($hasAdaptedCue) {
                $isPlaceholderSrc = (bool) preg_match('/(?:source|المصدر)\s*:\s*(?:tbd|n\/a|\.{2,}|unknown|author|غير\s+محدد|؟|\?|$)/iu', $contextText);
                if (!$hasCitationOrNamedSource || $isPlaceholderSrc) {
                    $el['issues'][] = 'incomplete_source_attribution';
                    $findings[] = $this->makeFinding(
                        'incomplete_source_attribution',
                        'attribution_and_notes',
                        'deficiency',
                        'high',
                        $t,
                        ucfirst($t) . " \"{$el['label']}\" indicates adapted/reproduced/sourced material but lacks a complete bibliographic citation, URL/DOI, or named institutional attribution.",
                        "يشير العنصر \"{$el['label']}\" إلى مادة مقتبسة أو منقولة أو يذكر كلمة (المصدر) دون توثيق مرجعي مكتمل (مؤلف/سنة أو رقم مرجع أو جهة موثوقة).",
                        ['section' => $loc, 'paragraph_index' => $pIdx],
                        mb_substr($contextText, 0, 180, 'UTF-8'),
                        ['label' => $el['label']]
                    );
                }
            } elseif (($requireSourceDecl || $hasExternalDataCue) && !$hasCitationOrNamedSource) {
                $sev = $requireSourceDecl ? 'deficiency' : 'advisory';
                $el['issues'][] = 'missing_source_declaration';
                $findings[] = $this->makeFinding(
                    'missing_source_declaration',
                    'attribution_and_notes',
                    $sev,
                    'medium',
                    $t,
                    ucfirst($t) . " \"{$el['label']}\" appears to present external/map/archival data without a visible Source/Attribution declaration.",
                    "يعرض العنصر \"{$el['label']}\" مادة أو خريطة أو بيانات خارجية محتملة دون تصريح واضح بالمصدر أو الإسناد.",
                    ['section' => $loc, 'paragraph_index' => $pIdx],
                    (string) $el['caption'],
                    ['label' => $el['label']]
                );
            }
        }
        unset($el);
    }

    /**
     * Detects whether a paragraph declares a scientific element caption at its start.
     *
     * @param array<string, mixed> $p
     * @param string[] $enabledTypes
     * @return array{type: string, label: string, canonical_id: string, base_id: string, display_number: string, numbering_style: string, caption: string, caption_title: string, needs_next_line_caption: bool}|null
     */
    private function detectDeclaration(array $p, array $enabledTypes, bool $hasRomanAppendixTwo): ?array
    {
        $digits = trim((string) $p['digits']);
        $raw = trim((string) $p['raw']);
        if ($digits === '' || mb_strlen($digits, 'UTF-8') > 420) {
            return null;
        }

        $subject = (string) preg_replace('/^[\s\•\-\–\—\*]+/u', '', $digits);
        $len = mb_strlen($subject, 'UTF-8');

        $narrativeVerbPattern = '/^(?:shows?|illustrates?|presents?|summarizes?|summarises?|compares?|lists?|demonstrates?|indicates?|reveals?|depicts?|displays?|provides?|contains?|reports?|describes?|highlights?|outlines?|defines?|gives?|represents?|is|are|was|were|can\s+be|may\s+be|will\s+be|also\s+shows?|further\s+shows?|يبين|تبين|يوضح|توضح|يشير|تشير|يظهر|تظهر|يعرض|تعرض|يلخص|تلخص|يقارن|تقارن|يحتوي|تحتوي|يتضمن|تتضمن|يمثل|تمثل|يصف|تصف|نلاحظ|يتضح|يتبين|يقدم|تقدم|تؤكد|يؤكد)\b/iu';

        $ordinalRegex = implode('|', array_keys(self::ARABIC_ORDINAL_MAP));

        foreach ($enabledTypes as $type) {
            $keywords = implode('|', self::SINGULAR_PATTERNS[$type]);
            $pattern = '/^(?<kw>' . $keywords . ')\s*(?:(?:رقم|no\.?|#)\s*)?(?:(?<id_paren>\(\s*(?:\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|(?:S|[A-H])(?:\.\d{1,2})?|[أإآابجدهـو])\s*\))|(?<id_plain>(?:(?:S|[A-H])\.\d{1,2}|S\d{1,2}|\d{1,3}(?:\.\d{1,2})?(?:\s*\([a-zأبج]\)|[a-zأبج])?|[IVXL]{1,5}\b|[A-H]\b(?=\s*[:\.\-\–\—]|$)|[أإآابجدهـوح](?=\s*[:\.\-\–\—]|$))))(?<sep>\s*[:\.\-\–\—])?(?<rest>.*)$/iu';

            $matched = null;
            if (preg_match($pattern, $subject, $m)) {
                $idRaw = !empty($m['id_paren'])
                    ? trim($m['id_paren'], "() \t")
                    : trim($m['id_plain']);
                $matched = [
                    'kw' => trim($m['kw']),
                    'id_raw' => $idRaw,
                    'sep' => trim($m['sep'] ?? ''),
                    'rest' => trim($m['rest'] ?? ''),
                ];
            } elseif (preg_match('/^(?<kw>' . $keywords . ')\s+(?<ord>' . $ordinalRegex . ')(?<sep>\s*[:\.\-\–\—])?(?<rest>.*)$/iu', $subject, $om)) {
                if (str_starts_with(trim($om['kw']), 'ال')) {
                    $matched = [
                        'kw' => trim($om['kw']),
                        'id_raw' => trim($om['ord']),
                        'sep' => trim($om['sep'] ?? ''),
                        'rest' => trim($om['rest'] ?? ''),
                    ];
                }
            }

            if ($matched === null) {
                continue;
            }

            $kw = $matched['kw'];
            $idRaw = $matched['id_raw'];
            $sep = $matched['sep'];
            $rest = $matched['rest'];

            if (!empty($p['in_table']) && empty($p['is_caption_style'])) {
                if ($sep === '' || $len > 180) {
                    return null;
                }
            }

            $normId = $this->normalizeIdentifier($idRaw, $type, $hasRomanAppendixTwo);
            if ($normId === null) {
                continue;
            }

            if (preg_match('/^[A-H]$/i', $idRaw) && $type !== 'appendices' && $sep === '' && $rest !== '') {
                continue;
            }

            if (empty($p['is_caption_style']) && empty($p['is_heading'])) {
                if ($rest === '') {
                    // Standalone caption header line
                } elseif ($sep !== '' && $len <= 320) {
                    // Explicit separator indicates caption
                } elseif ($sep === '') {
                    $isDefiniteArabic = str_starts_with($kw, 'ال');
                    $isEnglish = (bool) preg_match('/^[A-Za-z]/', $kw);
                    $startsWithNarrativeVerb = (bool) preg_match($narrativeVerbPattern, $rest);
                    if ($startsWithNarrativeVerb && ($isDefiniteArabic || $isEnglish || $len > 95)) {
                        return null;
                    }
                    if ($len > 180) {
                        return null;
                    }
                    if ($isDefiniteArabic && preg_match('/^(?:كما|وفي|في|عند|من|حيث|وذلك|وقد|يتم|تتم|تم|هو|هي)\b/u', $rest)) {
                        return null;
                    }
                } else {
                    return null;
                }
            }

            $captionTitle = $rest !== '' ? trim(ltrim($rest, ":.-\x{2013}\x{2014} ")) : '';
            $needsNext = ($captionTitle === '' && empty($p['in_table']));

            return [
                'type' => $type,
                'label' => $kw . ' ' . $normId['display'],
                'canonical_id' => $normId['canonical'],
                'base_id' => $normId['base'],
                'display_number' => $normId['display'],
                'numbering_style' => $normId['style'],
                'caption' => $captionTitle !== '' ? $captionTitle : $raw,
                'caption_title' => $captionTitle,
                'needs_next_line_caption' => $needsNext,
            ];
        }

        return null;
    }

    /**
     * Detects display equation lines like "E = mc^2   (1)" or OMML lines ending with "(2.1)".
     *
     * @param array<string, mixed> $p
     * @return array{type: string, label: string, canonical_id: string, base_id: string, display_number: string, numbering_style: string, caption: string, caption_title: string, needs_next_line_caption: bool}|null
     */
    private function detectEquationFormulaLine(array $p): ?array
    {
        $digits = trim((string) $p['digits']);
        $len = mb_strlen($digits, 'UTF-8');
        if ($len < 4 || $len > 180) {
            return null;
        }
        // Allow inside 1-row equation layout table only if math indicator is clearly present
        if (!empty($p['in_table']) && empty($p['has_math'])) {
            return null;
        }
        if (preg_match('/^(?:\[\s*\d+\s*\]|\d+\s*[\.\)])\s+/u', $digits)) {
            return null;
        }
        if (!preg_match('/^(?<formula>.+?)\s*(?:\(\s*(?<eqnum>\d{1,3}(?:\.\d{1,2})?)\s*\)|\\\\tag\{(?<eqtag>\d{1,3}(?:\.\d{1,2})?)\})$/u', $digits, $m)) {
            return null;
        }

        $formula = trim($m['formula']);
        $hasMathIndicator = !empty($p['has_math']) || (bool) preg_match('/[=\±\≤\≥\≠\≈\∑\∏\∫\√\∂\∆\×\÷\^]/u', $formula);
        if (!$hasMathIndicator) {
            return null;
        }

        preg_match_all('/\p{L}{3,}/u', $formula, $wordMatches);
        if (count($wordMatches[0] ?? []) >= 8) {
            return null;
        }

        $eqNum = trim(!empty($m['eqnum']) ? $m['eqnum'] : ($m['eqtag'] ?? ''));
        $normId = $this->normalizeIdentifier($eqNum, 'equations', false);
        if ($normId === null) {
            return null;
        }

        return [
            'type' => 'equations',
            'label' => 'Equation (' . $normId['display'] . ')',
            'canonical_id' => $normId['canonical'],
            'base_id' => $normId['base'],
            'display_number' => $normId['display'],
            'numbering_style' => $normId['style'],
            'caption' => $formula,
            'caption_title' => $formula,
            'needs_next_line_caption' => false,
        ];
    }

    private function looksLikeUnnumberedDisplayMath(string $digits): bool
    {
        $clean = trim($digits);
        if ($clean === '') {
            return true; // Empty text OMML math block without visible tag
        }
        if (preg_match('/\(\s*\d{1,3}(?:\.\d{1,2})?\s*\)\s*$/u', $clean)) {
            return false;
        }
        if (preg_match('/[=\≤\≥\∑\∏\∫\≈]|\\\\frac|\\\\sum/u', $clean)) {
            preg_match_all('/\p{L}{3,}/u', $clean, $wm);
            return count($wm[0] ?? []) < 10;
        }
        return false;
    }

    /**
     * Extracts all explicit references/mentions to scientific elements in a text unit.
     *
     * @param string[] $enabledTypes
     * @return array<int, array{type: string, canonical_id: string, base_id: string, display_number: string, matched_text: string, offset: int, byte_offset: int, byte_len: int}>
     */
    private function extractMentionsInText(string $digitsText, array $enabledTypes, bool $hasRomanAppendixTwo): array
    {
        $mentions = [];
        $ordinalRegex = implode('|', array_keys(self::ARABIC_ORDINAL_MAP));

        foreach ($enabledTypes as $type) {
            $keywords = implode('|', self::PLURAL_PATTERNS[$type]);

            $itemToken = '(?:\(\s*(?:\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|(?:S|[A-H])(?:\.\d{1,2})?|[أإآابجدهـو])\s*\)|\d{1,3}(?:\.\d{1,2})?(?:\([a-zأبج]\)|[a-zأبج])?|[IVXL]{1,5}|(?:S|[A-H])(?:\.\d{1,2})?|S\d{1,2}|[أإآابجدهـو])';
            $connector = '(?:\s*(?:[\-\x{2013}\x{2014},;\x{060C}\x{061B}&\/]|and|to|through|إلى|الى|حتى|و|أو)\s*)';

            $pattern = '/(?<![\p{L}\p{N}])(?:(?:وب|ول|وك|وف|و|ف|ب|ل|ك)(?=ال))?(?<kw>' . $keywords . ')\s*(?:(?:رقم|no\.?|#|من|from)\s+)?(?<expr>' . $itemToken . '(?:' . $connector . $itemToken . ')*)(?![\p{L}\p{N}])/iu';

            if (preg_match_all($pattern, $digitsText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $m) {
                    $fullText = $m[0][0];
                    $byteOffset = (int) $m[0][1];
                    $charOffset = mb_strlen(substr($digitsText, 0, $byteOffset), 'UTF-8');
                    $kw = trim($m['kw'][0]);
                    $expr = trim($m['expr'][0]);

                    $exprCheck = trim($expr, "() \t");
                    if (preg_match('/^[a-z]$/', $exprCheck)) {
                        continue;
                    }
                    if ($exprCheck === 'و' && preg_match('/^\s+[\p{L}]/u', substr($digitsText, $byteOffset + strlen($fullText)))) {
                        continue;
                    }
                    if ($expr === 'ا') {
                        continue;
                    }
                    if (preg_match('/^[A-H]$/', $expr) && $type !== 'appendices') {
                        continue;
                    }

                    $ids = $this->expandElementExpression($expr, $type, $hasRomanAppendixTwo);
                    foreach ($ids as $normId) {
                        $mentions[] = [
                            'type' => $type,
                            'canonical_id' => $normId['canonical'],
                            'base_id' => $normId['base'],
                            'display_number' => $normId['display'],
                            'matched_text' => trim($kw . ' ' . $normId['display']),
                            'offset' => $charOffset,
                            'byte_offset' => $byteOffset,
                            'byte_len' => strlen($fullText),
                        ];
                    }
                }
            }

            $ordPattern = '/(?<![\p{L}\p{N}])(?:(?:وب|ول|وك|وف|و|ف|ب|ل|ك)(?=ال))?(?<kw>' . implode('|', self::SINGULAR_PATTERNS[$type]) . ')\s+(?<ord>' . $ordinalRegex . ')(?![\p{L}\p{N}])/iu';
            if (preg_match_all($ordPattern, $digitsText, $oMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($oMatches as $om) {
                    $kw = trim($om['kw'][0]);
                    if (!str_starts_with($kw, 'ال')) {
                        continue;
                    }
                    $ord = trim($om['ord'][0]);
                    $normId = $this->normalizeIdentifier($ord, $type, $hasRomanAppendixTwo);
                    if ($normId === null) {
                        continue;
                    }
                    $fullText = $om[0][0];
                    $byteOffset = (int) $om[0][1];
                    $mentions[] = [
                        'type' => $type,
                        'canonical_id' => $normId['canonical'],
                        'base_id' => $normId['base'],
                        'display_number' => $normId['display'],
                        'matched_text' => trim($kw . ' ' . $ord),
                        'offset' => mb_strlen(substr($digitsText, 0, $byteOffset), 'UTF-8'),
                        'byte_offset' => $byteOffset,
                        'byte_len' => strlen($fullText),
                    ];
                }
            }
        }

        $unique = [];
        $seen = [];
        foreach ($mentions as $m) {
            $k = $m['type'] . ':' . $m['canonical_id'] . '@' . $m['byte_offset'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $unique[] = $m;
            }
        }

        return $unique;
    }

    /**
     * Detects ambiguous unnumbered positional references (EN & AR).
     *
     * @param string[] $enabledTypes
     * @return array<int, array{type: string, phrase: string, byte_offset: int, byte_len: int}>
     */
    private function detectPositionalWarnings(string $digitsText, array $enabledTypes): array
    {
        $warnings = [];
        $arabicPos = '(?:أدناه|ادناه|أعلاه|اعلاه|التالي|التالية|السابق|السابقة|الآتي|الاتي|الآتية|الاتية|المجاور|المجاورة|المقابل|المقابلة|المذكور|المذكورة|المشار\s+إليه|المشار\s+إليها)';
        $arabicKwMap = [
            'tables' => 'الجدول|الجداول',
            'figures' => 'الشكل|الأشكال|الاشكال|الرسم(?:\s+البياني)?|الرسوم\s+البيانية|المخطط|المخططات',
            'images' => 'الصورة|الصور|اللوحة|اللوحات|الخريطة|الخرائط|الخارطة',
            'equations' => 'المعادلة|المعادلات|الصيغة|الصيغ',
            'appendices' => 'الملحق|الملاحق',
            'algorithms' => 'الخوارزمية|الخوارزميات|الإطار|الاطار|المربع',
        ];
        $enKwMap = [
            'tables' => 'table|tables',
            'figures' => 'figure|figures|fig\.?|figs\.?|chart|charts|diagram|diagrams|graph|graphs',
            'images' => 'image|images|photo|photos|photograph|plate|plates|map|maps',
            'equations' => 'equation|equations|eq\.?|eqs\.?|formula|formulas',
            'appendices' => 'appendix|appendices|annex|annexes',
            'algorithms' => 'algorithm|algorithms|listing|box',
        ];

        foreach ($enabledTypes as $type) {
            if (isset($arabicKwMap[$type])) {
                $arPat = '/(?<!\d\s)(?:' . $arabicKwMap[$type] . ')\s+' . $arabicPos . '(?![\s\:\,\.\-\–\—]*(?:رقم\s*)?[\(\[]?\d)/u';
                if (preg_match_all($arPat, $digitsText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $m) {
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => trim($m[0][0]),
                            'byte_offset' => (int) $m[0][1],
                            'byte_len' => strlen($m[0][0]),
                        ];
                    }
                }
            }

            if (isset($enKwMap[$type])) {
                $enPat1 = '/\b(?:the\s+|see\s+|in\s+)?(?:following|preceding|previous|next|aforementioned|above|below|adjacent)\s+(?:' . $enKwMap[$type] . ')\b(?!\s*(?:no\.?\s*|#\s*)?[\(\[]?(?:\d|[IVX]+\b|[A-H]\b))/i';
                if (preg_match_all($enPat1, $digitsText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $m) {
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => trim($m[0][0]),
                            'byte_offset' => (int) $m[0][1],
                            'byte_len' => strlen($m[0][0]),
                        ];
                    }
                }

                $enPat2 = '/\b(?<!\d\s)(?:' . $enKwMap[$type] . ')\s+(?:below|above|shown\s+here|pictured\s+here)\b(?!\s*[\(\[]?\d)/i';
                if (preg_match_all($enPat2, $digitsText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $m) {
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => trim($m[0][0]),
                            'byte_offset' => (int) $m[0][1],
                            'byte_len' => strlen($m[0][0]),
                        ];
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * Expands an element list/range expression.
     *
     * @return array<int, array{canonical: string, base: string, display: string, style: string}>
     */
    private function expandElementExpression(string $expr, string $type, bool $hasRomanAppendixTwo): array
    {
        $results = [];
        $clean = trim($expr);

        $clean = (string) preg_replace('/\s*(?:to|through|إلى|الى|حتى)\s*/iu', '-', $clean);
        $clean = (string) preg_replace('/\s*(?:and|&|أو|و)\s*/iu', ',', $clean);
        $clean = (string) preg_replace('/\s*[;\x{060C}\x{061B}\/]\s*/u', ',', $clean);
        $clean = (string) preg_replace('/\(\s*(\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|(?:S|[A-H])(?:\.\d{1,2})?|[أإآابجدهـو])\s*\)/u', '$1', $clean);

        $parts = preg_split('/\s*,\s*/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(\d{1,3})\s*[\-\x{2013}\x{2014}]\s*(\d{1,3})$/u', $part, $rm)) {
                $start = (int) $rm[1];
                $end = (int) $rm[2];
                if ($start >= 1 && $end >= $start && ($end - $start) <= 30) {
                    for ($k = $start; $k <= $end; $k++) {
                        $s = (string) $k;
                        $results[] = ['canonical' => $s, 'base' => $s, 'display' => $s, 'style' => 'integer'];
                    }
                    continue;
                }
            }

            $norm = $this->normalizeIdentifier($part, $type, $hasRomanAppendixTwo);
            if ($norm !== null) {
                $results[] = $norm;
            }
        }

        $unique = [];
        $seen = [];
        foreach ($results as $r) {
            if (!isset($seen[$r['canonical']])) {
                $seen[$r['canonical']] = true;
                $unique[] = $r;
            }
        }
        return $unique;
    }

    /**
     * Normalizes an element identifier to canonical_id, base_id, display_number, and numbering_style.
     *
     * @return array{canonical: string, base: string, display: string, style: string}|null
     */
    private function normalizeIdentifier(string $rawId, string $type, bool $hasRomanAppendixTwo): ?array
    {
        $id = trim(TextNormalizer::normalizeDigits($rawId), "() \t");
        if ($id === '') {
            return null;
        }

        if (isset(self::ARABIC_ORDINAL_MAP[$id])) {
            $val = self::ARABIC_ORDINAL_MAP[$id];
            return ['canonical' => $val, 'base' => $val, 'display' => $val, 'style' => 'integer'];
        }

        if (isset(self::ARABIC_LETTER_MAP[$id])) {
            $mapped = self::ARABIC_LETTER_MAP[$id];
            if ($type !== 'appendices') {
                return null;
            }
            return ['canonical' => $mapped, 'base' => $mapped, 'display' => $id, 'style' => 'letter'];
        }

        if (preg_match('/^(\d{1,3}(?:\.\d{1,2})?)\s*\(?([a-z]|[أبجده])\)?$/iu', $id, $sm)) {
            $base = $sm[1];
            $sub = $sm[2];
            $subNorm = isset(self::ARABIC_LETTER_MAP[$sub]) ? strtolower(self::ARABIC_LETTER_MAP[$sub]) : strtolower($sub);
            $canonical = $base . $subNorm;
            return ['canonical' => $canonical, 'base' => $base, 'display' => $base . $sub, 'style' => 'subpanel'];
        }

        if (preg_match('/^([A-Z]\.\d{1,2}|S\d{1,2})$/i', $id, $pm)) {
            $up = strtoupper($pm[1]);
            $base = str_contains($up, '.') ? explode('.', $up)[0] : $up;
            return ['canonical' => $up, 'base' => $base, 'display' => $up, 'style' => 'section_decimal'];
        }

        if (preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $id)) {
            $isDec = str_contains($id, '.');
            $clean = $isDec ? $id : (string) (int) $id;
            if ($clean === '0') {
                return null;
            }
            $base = $isDec ? explode('.', $clean)[0] : $clean;
            return ['canonical' => $clean, 'base' => $base, 'display' => $clean, 'style' => $isDec ? 'decimal' : 'integer'];
        }

        $upper = strtoupper($id);
        if (isset(self::ROMAN_MAP[$upper])) {
            if ($type === 'appendices' && $upper === 'I' && !$hasRomanAppendixTwo) {
                return ['canonical' => 'I', 'base' => 'I', 'display' => 'I', 'style' => 'roman'];
            }
            if ($type === 'appendices' && strlen($upper) === 1 && $upper !== 'I' && $upper !== 'V') {
                return ['canonical' => $upper, 'base' => $upper, 'display' => $upper, 'style' => 'letter'];
            }
            $numStr = (string) self::ROMAN_MAP[$upper];
            return ['canonical' => $numStr, 'base' => $numStr, 'display' => $upper, 'style' => 'roman'];
        }

        if ($type === 'appendices' && preg_match('/^[A-H]$/', $upper)) {
            return ['canonical' => $upper, 'base' => $upper, 'display' => $upper, 'style' => 'letter'];
        }

        return null;
    }

    /**
     * @param string[] $a
     * @param string[] $b
     */
    private function tokenJaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $inter = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));
        return $union > 0 ? ($inter / $union) : 0.0;
    }

    /**
     * @param array<string, mixed> $location
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        string $elementType,
        string $messageEn,
        string $messageAr,
        array $location,
        string $evidence,
        array $details = []
    ): array {
        return [
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'element_type' => $elementType,
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'location' => $location,
            'evidence' => $evidence,
            'details' => $details,
        ];
    }

    /**
     * @param array<int, array{source: string, text: string}> $snippets
     */
    private function appendUniqueSnippet(array &$snippets, string $source, string $text): void
    {
        $clean = trim($text);
        if ($clean === '') {
            return;
        }
        foreach ($snippets as $existing) {
            if ($existing['text'] === $clean) {
                return;
            }
        }
        $snippets[] = [
            'source' => $source,
            'text' => $clean,
        ];
    }

    private function makeSnippetByOffset(string $text, int $byteOffset, int $byteLength): string
    {
        $prefix = substr($text, 0, $byteOffset);
        $charPos = mb_strlen($prefix, 'UTF-8');
        $charLen = mb_strlen(substr($text, $byteOffset, $byteLength), 'UTF-8');

        $start = max(0, $charPos - 55);
        $totalLen = mb_strlen($text, 'UTF-8');
        $windowLen = min($totalLen - $start, max(120, $charLen + 110));
        $snippet = mb_substr($text, $start, $windowLen, 'UTF-8');

        if ($start > 0) {
            $snippet = '…' . ltrim($snippet);
        }
        if ($start + $windowLen < $totalLen) {
            $snippet = rtrim($snippet) . '…';
        }
        return $snippet;
    }
}
