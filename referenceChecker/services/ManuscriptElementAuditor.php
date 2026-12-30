<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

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
        'appendices' => ['Appendix', 'Annex', 'Supplement', 'الملحق', 'ملحق'],
        'algorithms' => ['Algorithm', 'Alg\.', 'Listing', 'Box', 'الخوارزمية', 'خوارزمية', 'الإطار', 'الاطار', 'إطار', 'اطار', 'المربع', 'مربع'],
    ];

    /** @var array<string, string[]> */
    private const PLURAL_PATTERNS = [
        'tables' => ['Tables', 'Tabs\.', 'Table', 'Tab\.', 'الجداول', 'جداول', 'الجدولان', 'الجدولين', 'جدولان', 'جدولين', 'الجدول', 'جدول'],
        'figures' => ['Figures', 'Figs\.', 'Charts', 'Diagrams', 'Graphs', 'Schemes', 'Plots', 'Figure', 'Fig\.', 'Chart', 'Diagram', 'Graph', 'Scheme', 'Plot', 'الرسوم\s+البيانية', 'رسوم\s+بيانية', 'الرسمين\s+البيانيين', 'الرسم\s+البياني', 'رسم\s+بياني', 'المخططات', 'مخططات', 'المخططان', 'المخططين', 'المخطط', 'مخطط', 'الأشكال', 'الاشكال', 'أشكال', 'اشكال', 'الشكلان', 'الشكلين', 'شكلان', 'شكلين', 'الشكل', 'شكل'],
        'images' => ['Images', 'Photographs', 'Photos', 'Plates', 'Maps', 'Illustrations', 'Image', 'Photograph', 'Photo', 'Plate', 'Map', 'Illustration', 'الصور', 'صور', 'الصورتان', 'الصورتين', 'صورتان', 'صورتين', 'الصورة', 'صورة', 'اللوحات', 'لوحات', 'اللوحتان', 'اللوحتين', 'اللوحة', 'لوحة', 'الخرائط', 'خرائط', 'الخريطتان', 'الخريطتين', 'الخريطة', 'خريطة', 'الخارطة', 'خارطة'],
        'equations' => ['Equations', 'Eqs\.', 'Formulas', 'Equation', 'Eq\.', 'Formula', 'المعادلات', 'معادلات', 'المعادلتان', 'المعادلتين', 'معادلتان', 'معادلتين', 'المعادلة', 'معادلة', 'الصيغ', 'صيغ', 'الصيغة', 'صيغة'],
        'appendices' => ['Appendices', 'Annexes', 'Supplements', 'Appendix', 'Annex', 'Supplement', 'الملاحق', 'ملاحق', 'الملحقان', 'الملحقين', 'ملحقان', 'ملحقين', 'الملحق', 'ملحق'],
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
     * Audits in-text cross-references to scientific elements (tables, figures, images, equations, appendices, algorithms).
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, array{id: string, type: string, text: string}> $footnotes
     * @param string[]|null $enabledTypes
     * @param array<string, mixed> $structuralCounts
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
                    'total_issues_count' => 0,
                    'compliance_score' => 100,
                    'by_type' => [],
                    'docx_tables_detected' => (int) ($structuralCounts['docx_tables_count'] ?? 0),
                    'docx_images_detected' => (int) ($structuralCounts['docx_images_count'] ?? 0),
                ],
                'elements' => [],
                'missing_targets' => [],
                'positional_warnings' => [],
                'structural_issues' => [],
            ];
        }

        $format = (string) ($structuralCounts['format'] ?? '');
        $docxTablesCount = (int) ($structuralCounts['docx_tables_count'] ?? 0);
        $docxImagesCount = (int) ($structuralCounts['docx_images_count'] ?? 0);

        // Combine body + post-reference paragraphs with location metadata and sequential indices
        $allParagraphs = [];
        $seq = 0;
        foreach ($bodyParagraphItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $allParagraphs[] = [
                'idx' => $seq++,
                'location' => 'body',
                'raw' => $text,
                'digits' => TextNormalizer::normalizeDigits($text),
                'in_table' => !empty($item['in_table']),
                'is_caption_style' => !empty($item['is_caption_style']),
                'is_heading' => !empty($item['is_heading']),
                'has_drawing' => !empty($item['has_drawing']),
                'has_math' => !empty($item['has_math']),
            ];
        }
        foreach ($postReferenceItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $allParagraphs[] = [
                'idx' => $seq++,
                'location' => 'post_references',
                'raw' => $text,
                'digits' => TextNormalizer::normalizeDigits($text),
                'in_table' => !empty($item['in_table']),
                'is_caption_style' => !empty($item['is_caption_style']),
                'is_heading' => !empty($item['is_heading']),
                'has_drawing' => !empty($item['has_drawing']),
                'has_math' => !empty($item['has_math']),
            ];
        }

        // Pre-detect whether Roman numeral "II" appears for appendices (to disambiguate single "I")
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
        // Step 1: Detect element declarations (captions & numbered equations)
        // ------------------------------------------------------------------
        $elements = [];
        $declarationsByParagraph = []; // idx => ['type:canonical_id' => true]
        $totalParas = count($allParagraphs);

        for ($i = 0; $i < $totalParas; $i++) {
            $p = $allParagraphs[$i];
            $decl = $this->detectDeclaration($p, $types, $hasRomanAppendixTwo);

            if ($decl === null && in_array('equations', $types, true)) {
                $decl = $this->detectEquationFormulaLine($p);
            }

            if ($decl === null) {
                continue;
            }

            $caption = $decl['caption'];
            // If paragraph is just the label header (e.g., "جدول (1)" or "Figure 1:"), append short next line
            if ($decl['needs_next_line_caption'] && ($i + 1) < $totalParas) {
                $nextP = $allParagraphs[$i + 1];
                if (
                    !$nextP['in_table']
                    && mb_strlen($nextP['raw'], 'UTF-8') <= 140
                    && $this->detectDeclaration($nextP, $types, $hasRomanAppendixTwo) === null
                ) {
                    $caption = trim($caption . ' ' . $nextP['raw']);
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
                'caption' => mb_substr($caption, 0, 220, 'UTF-8'),
                'location' => $p['location'],
                'paragraph_index' => $p['idx'],
                'is_cited' => false,
                'mention_count' => 0,
                'first_mention_paragraph' => null,
                'mentions' => [],
                'issues' => [],
            ];
        }

        // Build lookup indices (supporting duplicate declarations sharing a canonical_id)
        $exactLookup = []; // type:canonical_id => int[] (offsets into $elements)
        $baseLookup = [];  // type:base_id => int[]
        foreach ($elements as $offset => $el) {
            $eKey = $el['type'] . ':' . $el['canonical_id'];
            $exactLookup[$eKey][] = $offset;
            $bKey = $el['type'] . ':' . $el['base_id'];
            $baseLookup[$bKey][] = $offset;
        }

        // ------------------------------------------------------------------
        // Step 2: Scan body, post-references, and footnotes for mentions
        //         and vague positional warnings
        // ------------------------------------------------------------------
        $missingTargets = [];
        $missingSeen = [];
        $positionalWarnings = [];
        $positionalSeen = [];

        $scanUnits = [];
        foreach ($allParagraphs as $p) {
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

                // Do not count a declaration header on its own paragraph as a mention of itself
                if (isset($declKeysHere[$mKey]) && $m['offset'] < 8) {
                    continue;
                }
                // Even if shifted by leading marker, skip first exact declaration match when it sits in the caption header prefix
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
                } else {
                    if (!isset($missingSeen[$mKey]) && count($missingTargets) < 40) {
                        $missingSeen[$mKey] = true;
                        $missingTargets[] = [
                            'type' => $m['type'],
                            'canonical_id' => $m['canonical_id'],
                            'mention' => $m['matched_text'],
                            'source' => $unit['source'],
                            'snippet' => $snippetText,
                        ];
                    }
                }
            }

            // Vague positional references (e.g., "الجدول أدناه", "see the figure below")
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
                            'snippet' => $snippetText,
                        ];
                    }
                }
            }
        }

        // ------------------------------------------------------------------
        // Step 3: Structural & numbering integrity audits
        // ------------------------------------------------------------------
        $structuralIssues = [];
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
            if (isset($byType[$mt['type']])) {
                $byType[$mt['type']]['missing']++;
            }
        }
        foreach ($positionalWarnings as $pw) {
            if (isset($byType[$pw['type']])) {
                $byType[$pw['type']]['positional']++;
            }
        }

        // Flag uncited elements and build per-type groupings
        $elementsByType = [];
        foreach ($elements as $offset => &$el) {
            $t = $el['type'];
            $byType[$t]['total']++;
            if ($el['is_cited']) {
                $byType[$t]['cited']++;
            } else {
                $byType[$t]['uncited']++;
                $el['issues'][] = 'uncited';
            }
            $elementsByType[$t][] = $offset;
        }
        unset($el);

        foreach ($elementsByType as $t => $offsets) {
            // 3a. Duplicate numbers within the same category
            $seenIds = [];
            foreach ($offsets as $off) {
                $cid = $elements[$off]['canonical_id'];
                if (isset($seenIds[$cid])) {
                    $firstOff = $seenIds[$cid];
                    if (!in_array('duplicate_number', $elements[$firstOff]['issues'], true)) {
                        $elements[$firstOff]['issues'][] = 'duplicate_number';
                    }
                    if (!in_array('duplicate_number', $elements[$off]['issues'], true)) {
                        $elements[$off]['issues'][] = 'duplicate_number';
                    }
                    $structuralIssues[] = [
                        'type' => $t,
                        'code' => 'duplicate_number',
                        'detail' => $elements[$off]['display_number'],
                    ];
                    $byType[$t]['numbering_issues']++;
                } else {
                    $seenIds[$cid] = $off;
                }
            }

            // 3b. Sequence gaps for integer-numbered elements (1..max)
            $intNumbers = [];
            $firstMentionByNum = [];
            foreach ($offsets as $off) {
                $cid = $elements[$off]['canonical_id'];
                if (ctype_digit($cid)) {
                    $num = (int) $cid;
                    if ($num >= 1 && $num <= 100) {
                        $intNumbers[$num] = true;
                        $fmp = $elements[$off]['first_mention_paragraph'];
                        if ($fmp !== null && (!isset($firstMentionByNum[$num]) || $fmp < $firstMentionByNum[$num])) {
                            $firstMentionByNum[$num] = $fmp;
                        }
                    }
                }
            }

            if ($intNumbers !== []) {
                $nums = array_keys($intNumbers);
                sort($nums);
                $maxNum = end($nums);
                if (is_int($maxNum) && $maxNum >= 2 && $maxNum <= 100) {
                    for ($k = 1; $k < $maxNum; $k++) {
                        if (!isset($intNumbers[$k])) {
                            $structuralIssues[] = [
                                'type' => $t,
                                'code' => 'sequence_gap',
                                'detail' => (string) $k,
                            ];
                            $byType[$t]['numbering_issues']++;
                        }
                    }
                }
            }

            // 3c. Out-of-sequence first mention in body text (e.g. Table 2 mentioned before Table 1)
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
                            $structuralIssues[] = [
                                'type' => $t,
                                'code' => 'out_of_sequence_mention',
                                'detail' => $laterNum . '<' . $earlierNum,
                            ];
                            $byType[$t]['numbering_issues']++;
                            break;
                        }
                    }
                }
            }
        }

        // 3d. Physical DOCX elements detected with zero captions
        if ($format === 'docx') {
            if (in_array('tables', $types, true) && $docxTablesCount > 0 && ($byType['tables']['total'] ?? 0) === 0) {
                $structuralIssues[] = [
                    'type' => 'tables',
                    'code' => 'uncaptioned_tables',
                    'detail' => (string) $docxTablesCount,
                ];
                $byType['tables']['numbering_issues']++;
            }

            $figOrImgEnabled = in_array('figures', $types, true) || in_array('images', $types, true);
            $figAndImgCount = ($byType['figures']['total'] ?? 0) + ($byType['images']['total'] ?? 0);
            if ($figOrImgEnabled && $docxImagesCount > 0 && $figAndImgCount === 0) {
                $targetType = in_array('figures', $types, true) ? 'figures' : 'images';
                $structuralIssues[] = [
                    'type' => $targetType,
                    'code' => 'uncaptioned_images',
                    'detail' => (string) $docxImagesCount,
                ];
                $byType[$targetType]['numbering_issues']++;
            }
        }

        // ------------------------------------------------------------------
        // Step 4: Summary & Compliance Score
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
        $totalIssues = $uncitedElements + $missingCount + $positionalCount + $numberingIssuesCount;

        if ($totalElements === 0 && $totalIssues === 0) {
            $complianceScore = 100;
        } elseif ($totalElements > 0) {
            $base = ($citedElements / $totalElements) * 100.0;
            $penalty = ($missingCount * 10.0) + ($positionalCount * 5.0) + ($numberingIssuesCount * 6.0);
            $complianceScore = (int) round(max(0.0, min(100.0, $base - $penalty)));
        } else {
            $penalty = ($missingCount * 12.0) + ($positionalCount * 6.0) + ($numberingIssuesCount * 10.0);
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
                'total_issues_count' => $totalIssues,
                'compliance_score' => $complianceScore,
                'by_type' => $byType,
                'docx_tables_detected' => $docxTablesCount,
                'docx_images_detected' => $docxImagesCount,
            ],
            'elements' => $elements,
            'missing_targets' => $missingTargets,
            'positional_warnings' => $positionalWarnings,
            'structural_issues' => $structuralIssues,
        ];
    }

    /**
     * Detects whether a paragraph declares a scientific element caption at its start.
     *
     * @param array<string, mixed> $p
     * @param string[] $enabledTypes
     * @return array{type: string, label: string, canonical_id: string, base_id: string, display_number: string, caption: string, needs_next_line_caption: bool}|null
     */
    private function detectDeclaration(array $p, array $enabledTypes, bool $hasRomanAppendixTwo): ?array
    {
        $digits = trim((string) $p['digits']);
        $raw = trim((string) $p['raw']);
        if ($digits === '' || mb_strlen($digits, 'UTF-8') > 420) {
            return null;
        }

        // Ignore markdown/list bullet prefix only when very short
        $subject = (string) preg_replace('/^[\s\•\-\–\—\*]+/u', '', $digits);
        $len = mb_strlen($subject, 'UTF-8');

        $narrativeVerbPattern = '/^(?:shows?|illustrates?|presents?|summarizes?|summarises?|compares?|lists?|demonstrates?|indicates?|reveals?|depicts?|displays?|provides?|contains?|reports?|describes?|highlights?|outlines?|defines?|gives?|represents?|is|are|was|were|can\s+be|may\s+be|will\s+be|also\s+shows?|further\s+shows?|يبين|تبين|يوضح|توضح|يشير|تشير|يظهر|تظهر|يعرض|تعرض|يلخص|تلخص|يقارن|تقارن|يحتوي|تحتوي|يتضمن|تتضمن|يمثل|تمثل|يصف|تصف|نلاحظ|يتضح|يتبين|يقدم|تقدم|تؤكد|يؤكد)\b/iu';

        $ordinalRegex = implode('|', array_keys(self::ARABIC_ORDINAL_MAP));

        foreach ($enabledTypes as $type) {
            $keywords = implode('|', self::SINGULAR_PATTERNS[$type]);

            // Pattern A: Keyword + optional No./رقم/# + identifier (numeric, decimal, sub-panel, Roman, Latin A-H, Arabic letter أ-ح)
            $pattern = '/^(?<kw>' . $keywords . ')\s*(?:(?:رقم|no\.?|#)\s*)?(?:(?<id_paren>\(\s*(?:\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|[A-H](?:\.\d{1,2})?|[أإآابجدهـو])\s*\))|(?<id_plain>(?:[A-Z]\.\d{1,2}|\d{1,3}(?:\.\d{1,2})?(?:\s*\([a-zأبج]\)|[a-zأبج])?|[IVXL]{1,5}\b|[A-H]\b(?=\s*[:\.\-\–\—]|$)|[أإآابجدهـوح](?=\s*[:\.\-\–\—]|$))))(?<sep>\s*[:\.\-\–\—])?(?<rest>.*)$/iu';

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
                // Pattern B: Definite Arabic singular + ordinal word ("الجدول الأول:", "الملحق الثاني")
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

            // Guard: inside a table cell, require explicit caption style or explicit punctuation separator and concise text
            if (!empty($p['in_table']) && empty($p['is_caption_style'])) {
                if ($sep === '' || $len > 180) {
                    return null;
                }
            }

            $normId = $this->normalizeIdentifier($idRaw, $type, $hasRomanAppendixTwo);
            if ($normId === null) {
                continue;
            }

            // Reject accidental matches where a single letter is just an English word like "Table a study"
            if (preg_match('/^[A-H]$/i', $idRaw) && $type !== 'appendices' && $sep === '' && $rest !== '') {
                continue;
            }

            // Guard: differentiate caption header from narrative start-of-paragraph mention
            if (empty($p['is_caption_style']) && empty($p['is_heading'])) {
                if ($rest === '') {
                    // Standalone caption header line
                } elseif ($sep !== '' && $len <= 320) {
                    // Explicit separator (:, ., -, —) indicates a caption
                } elseif ($sep === '') {
                    $isDefiniteArabic = str_starts_with($kw, 'ال');
                    $isEnglish = (bool) preg_match('/^[A-Za-z]/', $kw);
                    $startsWithNarrativeVerb = (bool) preg_match($narrativeVerbPattern, $rest);
                    if ($startsWithNarrativeVerb && ($isDefiniteArabic || $isEnglish || $len > 95)) {
                        return null;
                    }
                    // Also reject sentence-length prose paragraphs without a caption separator
                    if ($len > 180) {
                        return null;
                    }
                    // Definite Arabic phrases starting with preposition/verb ("الجدول (1) يمثل" already handled, also catch "الجدول (1) كما")
                    if ($isDefiniteArabic && preg_match('/^(?:كما|وفي|في|عند|من|حيث|وذلك|وقد|يتم|تتم|تم|هو|هي)\b/u', $rest)) {
                        return null;
                    }
                } else {
                    return null;
                }
            }

            $captionText = $rest !== '' ? ltrim($rest, ":.-\x{2013}\x{2014} ") : '';
            $needsNext = ($captionText === '' && empty($p['in_table']));

            return [
                'type' => $type,
                'label' => $kw . ' ' . $normId['display'],
                'canonical_id' => $normId['canonical'],
                'base_id' => $normId['base'],
                'display_number' => $normId['display'],
                'caption' => $captionText !== '' ? $captionText : $raw,
                'needs_next_line_caption' => $needsNext,
            ];
        }

        return null;
    }

    /**
     * Detects display equation lines like "E = mc^2   (1)" or OMML lines ending with "(2.1)".
     *
     * @param array<string, mixed> $p
     * @return array{type: string, label: string, canonical_id: string, base_id: string, display_number: string, caption: string, needs_next_line_caption: bool}|null
     */
    private function detectEquationFormulaLine(array $p): ?array
    {
        if (!empty($p['in_table'])) {
            return null;
        }
        $digits = trim((string) $p['digits']);
        $len = mb_strlen($digits, 'UTF-8');
        if ($len < 4 || $len > 160) {
            return null;
        }
        // Must not start with a bibliography/list index like [1] or 1.
        if (preg_match('/^(?:\[\s*\d+\s*\]|\d+\s*[\.\)])\s+/u', $digits)) {
            return null;
        }
        // Must end with (1) or (2.1)
        if (!preg_match('/^(?<formula>.+?)\s*\(\s*(?<eqnum>\d{1,3}(?:\.\d{1,2})?)\s*\)$/u', $digits, $m)) {
            return null;
        }

        $formula = trim($m['formula']);
        $hasMathIndicator = !empty($p['has_math']) || (bool) preg_match('/[=\±\≤\≥\≠\≈\∑\∏\∫\√\∂\∆\×\÷\^]/u', $formula);
        if (!$hasMathIndicator) {
            return null;
        }

        // Must have fewer than 8 prose words (words of 3+ letters)
        preg_match_all('/\p{L}{3,}/u', $formula, $wordMatches);
        if (count($wordMatches[0] ?? []) >= 8) {
            return null;
        }

        $eqNum = trim($m['eqnum']);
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
            'caption' => $formula,
            'needs_next_line_caption' => false,
        ];
    }

    /**
     * Extracts all explicit references/mentions to scientific elements in a text unit,
     * expanding ranges (1-4, 1 to 4, من 1 إلى 4) and lists (1, 2, and 3, (1) و(2)).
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

            // Match keyword + optional (رقم|No.|#|من|from) + list/range expression
            $itemToken = '(?:\(\s*(?:\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|[A-H](?:\.\d{1,2})?|[أإآابجدهـو])\s*\)|\d{1,3}(?:\.\d{1,2})?(?:\([a-zأبج]\)|[a-zأبج])?|[IVXL]{1,5}|[A-H](?:\.\d{1,2})?|[أإآابجدهـو])';
            $connector = '(?:\s*(?:[\-\x{2013}\x{2014},;\x{060C}\x{061B}&\/]|and|to|through|إلى|الى|حتى|و|أو)\s*)';

            $pattern = '/(?<![\p{L}\p{N}])(?:(?:وب|ول|وك|وف|و|ف|ب|ل|ك)(?=ال))?(?<kw>' . $keywords . ')\s*(?:(?:رقم|no\.?|#|من|from)\s+)?(?<expr>' . $itemToken . '(?:' . $connector . $itemToken . ')*)(?![\p{L}\p{N}])/iu';

            if (preg_match_all($pattern, $digitsText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $m) {
                    $fullText = $m[0][0];
                    $byteOffset = (int) $m[0][1];
                    $charOffset = mb_strlen(substr($digitsText, 0, $byteOffset), 'UTF-8');
                    $kw = trim($m['kw'][0]);
                    $expr = trim($m['expr'][0]);

                    // Guard: reject single standalone Latin letter unless uppercase A-H (e.g., avoid "table a lot" or "figure s")
                    $exprCheck = trim($expr, "() \t");
                    if (preg_match('/^[a-z]$/', $exprCheck)) {
                        continue;
                    }
                    // Guard: avoid Arabic preposition "و" colliding as appendix letter in "الملحق و" when not followed by punctuation/end
                    if ($exprCheck === 'و' && preg_match('/^\s+[\p{L}]/u', substr($digitsText, $byteOffset + strlen($fullText)))) {
                        continue;
                    }
                    // Guard: for Arabic single letter "ا" (alif) without parens, avoid false hits unless "أ" or parenthesized
                    if ($expr === 'ا') {
                        continue;
                    }
                    // Guard: avoid single letter A-H without parens for non-appendices (e.g., "Table A" is rare, "table a" is English article)
                    if (preg_match('/^[A-H]$/', $expr) && $type !== 'appendices') {
                        continue;
                    }
                    // Guard: reject "box 2020" / "figure 2023" years mistakenly parsed (already capped to 3 digits, double check)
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

            // Arabic definite singular + ordinal mentions ("الجدول الأول", "الملحق الثاني")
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

        // Deduplicate identical mentions at the exact same offset & target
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
     * Detects vague unnumbered positional references such as "الجدول أدناه" or "see the figure below".
     *
     * @param string[] $enabledTypes
     * @return array<int, array{type: string, phrase: string, byte_offset: int, byte_len: int}>
     */
    private function detectPositionalWarnings(string $digitsText, array $enabledTypes): array
    {
        $warnings = [];
        $arabicPos = '(?:أدناه|ادناه|أعلاه|اعلاه|التالي|التالية|السابق|السابقة|الآتي|الاتي|الآتية|الاتية|المجاور|المجاورة|المقابل|المقابلة)';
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
            'figures' => 'figure|figures|fig\.?|figs\.?|chart|charts|diagram|diagrams',
            'images' => 'image|images|photo|photos|photograph|plate|plates|map|maps',
            'equations' => 'equation|equations|eq\.?|eqs\.?|formula|formulas',
            'appendices' => 'appendix|appendices|annex|annexes',
            'algorithms' => 'algorithm|algorithms|listing|box',
        ];

        foreach ($enabledTypes as $type) {
            if (isset($arabicKwMap[$type])) {
                $arPat = '/(?<!\d\s)(?:' . $arabicKwMap[$type] . ')\s+' . $arabicPos . '(?![\s\:\,\.\-\–\—]*(?:رقم\s*)?[\(\[]?\d)/u';
                if (preg_match_all($arPat, $digitsText, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as $m) {
                        $phrase = trim($m[0]);
                        $byteOffset = (int) $m[1];
                        // Double check not preceded right before by a number like "الجدول (1) أدناه" (already separated) or "(1) الجدول أدناه"
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => $phrase,
                            'byte_offset' => $byteOffset,
                            'byte_len' => strlen($m[0]),
                        ];
                    }
                }
            }

            if (isset($enKwMap[$type])) {
                $enPat1 = '/\b(?:the\s+|see\s+|in\s+)?(?:following|preceding|above|below)\s+(?:' . $enKwMap[$type] . ')\b(?!\s*(?:no\.?\s*|#\s*)?[\(\[]?(?:\d|[IVX]+\b|[A-H]\b))/i';
                if (preg_match_all($enPat1, $digitsText, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as $m) {
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => trim($m[0]),
                            'byte_offset' => (int) $m[1],
                            'byte_len' => strlen($m[0]),
                        ];
                    }
                }

                $enPat2 = '/\b(?<!\d\s)(?:' . $enKwMap[$type] . ')\s+(?:below|above)\b(?!\s*[\(\[]?\d)/i';
                if (preg_match_all($enPat2, $digitsText, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as $m) {
                        $warnings[] = [
                            'type' => $type,
                            'phrase' => trim($m[0]),
                            'byte_offset' => (int) $m[1],
                            'byte_len' => strlen($m[0]),
                        ];
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * Expands an element list/range expression such as "1-3", "(1) و(2)", "1, 2, and 4", "from 1 to 3", "1a".
     *
     * @return array<int, array{canonical: string, base: string, display: string}>
     */
    private function expandElementExpression(string $expr, string $type, bool $hasRomanAppendixTwo): array
    {
        $results = [];
        $clean = trim($expr);

        // Normalize connector words into commas or range hyphens
        $clean = (string) preg_replace('/\s*(?:to|through|إلى|الى|حتى)\s*/iu', '-', $clean);
        $clean = (string) preg_replace('/\s*(?:and|&|أو|و)\s*/iu', ',', $clean);
        $clean = (string) preg_replace('/\s*[;\x{060C}\x{061B}\/]\s*/u', ',', $clean);

        // Keep sub-panel parens like 1(a) intact while stripping outer parens around numbers (1)-(3)
        $clean = (string) preg_replace('/\(\s*(\d{1,3}(?:\.\d{1,2})?[a-zأبجده]?|[IVXL]{1,5}|[A-H](?:\.\d{1,2})?|[أإآابجدهـو])\s*\)/u', '$1', $clean);

        $parts = preg_split('/\s*,\s*/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            // Integer range like 1-4 or 1–4
            if (preg_match('/^(\d{1,3})\s*[\-\x{2013}\x{2014}]\s*(\d{1,3})$/u', $part, $rm)) {
                $start = (int) $rm[1];
                $end = (int) $rm[2];
                if ($start >= 1 && $end >= $start && ($end - $start) <= 30) {
                    for ($k = $start; $k <= $end; $k++) {
                        $s = (string) $k;
                        $results[] = ['canonical' => $s, 'base' => $s, 'display' => $s];
                    }
                    continue;
                }
            }

            // Single identifier
            $norm = $this->normalizeIdentifier($part, $type, $hasRomanAppendixTwo);
            if ($norm !== null) {
                $results[] = $norm;
            }
        }

        // Deduplicate preserving order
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
     * Normalizes an element identifier to canonical_id, base_id, and display_number.
     *
     * @return array{canonical: string, base: string, display: string}|null
     */
    private function normalizeIdentifier(string $rawId, string $type, bool $hasRomanAppendixTwo): ?array
    {
        $id = trim(TextNormalizer::normalizeDigits($rawId), "() \t");
        if ($id === '') {
            return null;
        }

        // Arabic ordinal word (الأول .. العاشر)
        if (isset(self::ARABIC_ORDINAL_MAP[$id])) {
            $val = self::ARABIC_ORDINAL_MAP[$id];
            return ['canonical' => $val, 'base' => $val, 'display' => $val];
        }

        // Arabic appendix letter (أ/ا -> A, ب -> B, ...)
        if (isset(self::ARABIC_LETTER_MAP[$id])) {
            $mapped = self::ARABIC_LETTER_MAP[$id];
            if ($type !== 'appendices') {
                return null;
            }
            return ['canonical' => $mapped, 'base' => $mapped, 'display' => $id];
        }

        // Sub-panel pattern like 1a, 2b, 1(a), 1أ, 2.1a
        if (preg_match('/^(\d{1,3}(?:\.\d{1,2})?)\s*\(?([a-z]|[أبجده])\)?$/iu', $id, $sm)) {
            $base = $sm[1];
            $sub = $sm[2];
            $subNorm = isset(self::ARABIC_LETTER_MAP[$sub]) ? strtolower(self::ARABIC_LETTER_MAP[$sub]) : strtolower($sub);
            // Ignore unit/multiplier letters only if uppercase non-panel; allow a-z
            $canonical = $base . $subNorm;
            return ['canonical' => $canonical, 'base' => $base, 'display' => $base . $sub];
        }

        // Section-prefixed ID like A.1, S1
        if (preg_match('/^([A-Z]\.\d{1,2}|S\d{1,2})$/i', $id, $pm)) {
            $up = strtoupper($pm[1]);
            $base = str_contains($up, '.') ? explode('.', $up)[0] : $up;
            return ['canonical' => $up, 'base' => $base, 'display' => $up];
        }

        // Plain integer or decimal (1, 12, 2.3)
        if (preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $id)) {
            $clean = str_contains($id, '.')
                ? $id
                : (string) (int) $id;
            if ($clean === '0') {
                return null;
            }
            $base = str_contains($clean, '.') ? explode('.', $clean)[0] : $clean;
            return ['canonical' => $clean, 'base' => $base, 'display' => $clean];
        }

        // Roman numeral I..XX (for appendices, single "I" is Roman only when II exists; otherwise A..H treated as letter)
        $upper = strtoupper($id);
        if (isset(self::ROMAN_MAP[$upper])) {
            if ($type === 'appendices' && $upper === 'I' && !$hasRomanAppendixTwo) {
                return ['canonical' => 'I', 'base' => 'I', 'display' => 'I'];
            }
            if ($type === 'appendices' && strlen($upper) === 1 && $upper !== 'I' && $upper !== 'V') {
                return ['canonical' => $upper, 'base' => $upper, 'display' => $upper];
            }
            $numStr = (string) self::ROMAN_MAP[$upper];
            return ['canonical' => $numStr, 'base' => $numStr, 'display' => $upper];
        }

        // Latin appendix letters A..H
        if ($type === 'appendices' && preg_match('/^[A-H]$/', $upper)) {
            return ['canonical' => $upper, 'base' => $upper, 'display' => $upper];
        }

        return null;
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
