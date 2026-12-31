<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\StructureProfiles\StructureProfileRegistry;

/**
 * Advanced Manuscript Structure and Completeness Auditor.
 *
 * Inspects manuscript paragraphs (DOCX native styles/outline levels + PDF/text
 * numbered & canonical headings) in English and Arabic to:
 *   1. Build a hierarchical section & subsection outline
 *   2. Detect missing mandatory/recommended & incorrectly ordered sections
 *   3. Recognize alternative & combined academic section names
 *   4. Support IMRaD + 6 configurable discipline profiles & custom journal templates
 *   5. Analyze abstract structure (structured vs unstructured) & keyword bounds
 *   6. Check conclusions, limitations/threats to validity, and future work where applicable
 *   7. Detect empty or excessively short leaf sections (avoiding parent false positives)
 *   8. Detect duplicate section headings
 *   9. Validate heading hierarchy levels and hierarchical numbering sequences
 */
class ManuscriptStructureAuditor
{
    /** @var array<string, array{level: int, labels: string[]}> */
    private const CANONICAL_HEADINGS = [
        'abstract' => [
            'aliases' => [
                'abstract', 'summary', 'executive summary', 'structured abstract',
                'ملخص', 'ملخص البحث', 'ملخص الدراسة', 'المستخلص',
            ],
        ],
        'keywords' => [
            'aliases' => [
                'keywords', 'key words', 'index terms', 'key terms',
                'الكلمات المفتاحية', 'كلمات مفتاحية', 'الكلمات الدالة',
            ],
        ],
        'introduction' => [
            'aliases' => [
                'introduction', 'background', 'background and significance', 'problem statement',
                'research problem', 'overview', 'rationale', 'introduction and background',
                'المقدمة', 'مقدمة', 'مقدمة الدراسة', 'خلفية الدراسة', 'مشكلة الدراسة', 'مدخل', 'الإطار العام',
            ],
        ],
        'literature_review' => [
            'aliases' => [
                'literature review', 'related work', 'related works', 'theoretical framework',
                'conceptual framework', 'previous studies', 'prior work', 'state of the art', 'background and related work',
                'الدراسات السابقة', 'الإطار النظري', 'مراجعة الأدبيات', 'الأدبيات ذات الصلة', 'الخلفيه النظرية', 'الدراسات ذات الصلة',
            ],
        ],
        'methods' => [
            'aliases' => [
                'methods', 'methodology', 'materials and methods', 'patients and methods', 'participants and methods',
                'research methodology', 'research design', 'study design', 'experimental setup', 'experimental design',
                'proposed method', 'proposed methodology', 'proposed approach', 'proposed system', 'proposed framework',
                'proposed architecture', 'architecture', 'system architecture', 'system design', 'system overview',
                'implementation', 'data and methodology', 'materials and methodology', 'approach',
                'المنهجية', 'منهجية البحث', 'منهجية الدراسة', 'المواد والطرق', 'المرضى والطرق', 'إجراءات الدراسة',
                'منهج الدراسة', 'أدوات الدراسة', 'عينة الدراسة وأدواتها', 'تصميم الدراسة', 'النظام المقترح', 'الطريقة المقترحة',
            ],
        ],
        'results' => [
            'aliases' => [
                'results', 'findings', 'experimental results', 'empirical results', 'empirical findings',
                'evaluation', 'experiments', 'experiments and evaluation', 'experiments and results',
                'performance evaluation', 'results and analysis', 'analysis of results', 'data analysis',
                'النتائج', 'نتائج الدراسة', 'عرض النتائج', 'النتائج والتحليل', 'تحليل النتائج', 'تقييم الأداء', 'التجارب والنتائج',
            ],
        ],
        'discussion' => [
            'aliases' => [
                'discussion', 'interpretation', 'general discussion', 'analysis and discussion', 'critical discussion',
                'المناقشة', 'مناقشة النتائج', 'تفسير النتائج',
            ],
        ],
        'limitations' => [
            'aliases' => [
                'limitations', 'study limitations', 'limitations of the study', 'threats to validity',
                'scope and limitations', 'methodological limitations', 'weaknesses and limitations',
                'محددات الدراسة', 'حدود الدراسة', 'قيود الدراسة', 'تهديدات الصدق',
            ],
        ],
        'conclusion' => [
            'aliases' => [
                'conclusion', 'conclusions', 'concluding remarks', 'summary and conclusions',
                'final remarks', 'synthesis and conclusion', 'closing remarks',
                'الخاتمة', 'الاستنتاجات', 'الخلاصة', 'الاستنتاج', 'الخاتمة والتوصيات', 'خلاصة الدراسة',
            ],
        ],
        'future_work' => [
            'aliases' => [
                'future work', 'future directions', 'future research', 'recommendations and future work',
                'further research', 'outlook', 'future scope',
                'الأعمال المستقبلية', 'الآفاق المستقبلية', 'الدراسات المستقبلية', 'التوصيات والمقترحات', 'مقترحات مستقبلية',
            ],
        ],
        'declarations' => [
            'aliases' => [
                'declarations', 'acknowledgements', 'acknowledgments', 'funding', 'conflict of interest',
                'conflicts of interest', 'competing interests', 'ethics approval', 'data availability',
                'author contributions', 'ethics statement',
                'الشكر والتقدير', 'الإفصاحات', 'التمويل', 'تضارب المصالح', 'الموافقة الأخلاقية', 'إتاحة البيانات', 'إسهامات المؤلفين',
            ],
        ],
        'references' => [
            'aliases' => [
                'references', 'bibliography', 'works cited', 'reference list', 'literature cited',
                'المصادر والمراجع', 'المراجع', 'قائمة المراجع', 'المصادر',
            ],
        ],
        'appendix' => [
            'aliases' => [
                'appendix', 'appendices', 'supplementary material', 'supplementary materials', 'annex',
                'الملاحق', 'الملحق', 'ملاحق البحث',
            ],
        ],
    ];

    /**
     * @param array<int, array<string, mixed>> $allParagraphs Unfiltered extraction paragraphs (includes references & post-refs)
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(array $allParagraphs, array $options = []): array
    {
        $enabled = !array_key_exists('enable_structure_audit', $options) || !empty($options['enable_structure_audit']);
        if (!$enabled) {
            return [
                'enabled' => false,
                'status' => 'disabled',
                'discipline' => 'disabled',
                'template' => 'disabled',
                'outline' => [],
                'abstract_analysis' => [],
                'keywords_analysis' => [],
                'findings' => [],
                'summary' => [
                    'completeness_score' => 100,
                    'sections_count' => 0,
                    'subsections_count' => 0,
                    'missing_mandatory_count' => 0,
                    'issues_count' => 0,
                ],
            ];
        }

        // 1. Identify headings, build outline tree metrics & abstract/keywords signals
        $parsedDoc = $this->extractOutlineAndStats($allParagraphs);
        $outline = $parsedDoc['outline'];
        $fullText = $parsedDoc['full_text'];
        $absAnalysis = $parsedDoc['abstract_analysis'];
        $kwAnalysis = $parsedDoc['keywords_analysis'];

        $detectedTypes = [];
        foreach ($outline as $node) {
            foreach ($node['canonical_types'] as $ct) {
                if (!in_array($ct, $detectedTypes, true)) {
                    $detectedTypes[] = $ct;
                }
            }
        }
        if ($absAnalysis['present'] && !in_array('abstract', $detectedTypes, true)) {
            $detectedTypes[] = 'abstract';
        }
        if ($kwAnalysis['present'] && !in_array('keywords', $detectedTypes, true)) {
            $detectedTypes[] = 'keywords';
        }

        // 2. Resolve configurable discipline structural profile & journal template
        $profile = StructureProfileRegistry::resolveProfile($fullText, $detectedTypes, $options);
        $sectionLabels = StructureProfileRegistry::getSectionLabels();

        $findings = [];

        // 3. Check missing mandatory & recommended sections (discipline-sensitive!)
        $findings = array_merge($findings, $this->checkSectionCompleteness($outline, $detectedTypes, $profile, $sectionLabels, $absAnalysis, $kwAnalysis));

        // 4. Check section ordering
        $findings = array_merge($findings, $this->checkSectionOrder($outline, $profile, $sectionLabels));

        // 5. Analyze Abstract structure & Keywords count
        $findings = array_merge($findings, $this->checkAbstractAndKeywords($absAnalysis, $kwAnalysis, $profile));

        // 6. Check empty or excessively short leaf sections
        $findings = array_merge($findings, $this->checkSectionLengths($outline, $profile));

        // 7. Check duplicated section headings
        $findings = array_merge($findings, $this->checkDuplicateHeadings($outline));

        // 8. Validate heading hierarchy levels & hierarchical numbering
        $findings = array_merge($findings, $this->checkHierarchyAndNumbering($outline));

        // Summary metrics
        $defCount = count(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'deficiency'));
        $advCount = count(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') !== 'deficiency'));
        $missingMandCount = count(array_filter($findings, static fn(array $f): bool => ($f['code'] ?? '') === 'missing_mandatory_section'));
        $topSectionsCnt = count(array_filter($outline, static fn(array $n): bool => (int) $n['level'] === 1));
        $subSectionsCnt = count($outline) - $topSectionsCnt;

        $penalty = ($defCount * 14) + ($advCount * 5);
        $score = max(0, min(100, 100 - $penalty));
        $status = $defCount > 0 ? 'structural_deficiencies' : ($advCount > 0 ? 'advisory_notes' : 'complete_and_valid');

        return [
            'enabled' => true,
            'status' => $status,
            'discipline' => $profile['discipline_id'],
            'discipline_label_en' => $profile['label_en'],
            'discipline_label_ar' => $profile['label_ar'],
            'requested_discipline' => $profile['requested_discipline'],
            'detected_discipline' => $profile['detected_discipline'],
            'template' => $profile['template_id'],
            'structure_style' => $profile['structure_style'],
            'detected_section_types' => $detectedTypes,
            'outline' => $outline,
            'abstract_analysis' => $absAnalysis,
            'keywords_analysis' => $kwAnalysis,
            'findings' => $findings,
            'summary' => [
                'completeness_score' => $score,
                'sections_count' => $topSectionsCnt,
                'subsections_count' => $subSectionsCnt,
                'missing_mandatory_count' => $missingMandCount,
                'deficiencies_count' => $defCount,
                'advisories_count' => $advCount,
                'issues_count' => count($findings),
            ],
        ];
    }

    /**
     * Extracts headings, hierarchical levels, numbering sequences, word counts per section,
     * and abstract/keywords metrics.
     *
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array<string, mixed>
     */
    private function extractOutlineAndStats(array $paragraphs): array
    {
        $rawNodes = [];
        $allTexts = [];

        $absPresent = false;
        $absWordCount = 0;
        $absStructuredCues = 0;
        $inInlineAbsBlock = false;

        $kwPresent = false;
        $kwItems = [];

        $nParas = count($paragraphs);
        for ($i = 0; $i < $nParas; $i++) {
            $p = $paragraphs[$i];
            $text = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace((string) ($p['text'] ?? '')));
            if ($text === '' || !empty($p['in_table'])) {
                continue;
            }
            $allTexts[] = $text;

            // Detect inline Keywords paragraph anywhere early in the manuscript
            if (preg_match('/^(?:keywords?|key\s+words|index\s+terms|الكلمات\s+المفتاحية|كلمات\s+مفتاحية|الكلمات\s+الدالة)\s*[:：\-–—]\s*(.+)$/iu', $text, $km)) {
                $kwPresent = true;
                $parts = preg_split('/[,;،؛•·\|]+/u', trim($km[1])) ?: [];
                foreach ($parts as $kw) {
                    $kClean = trim($kw, " \t\n\r.");
                    if ($kClean !== '') {
                        $kwItems[] = $kClean;
                    }
                }
                $inInlineAbsBlock = false;
                continue;
            }

            // Detect inline "Abstract: ..." paragraph
            if (preg_match('/^(?:abstract|summary|ملخص(?:\s+البحث|\s+الدراسة)?|المستخلص)\s*[:：\-–—]\s*(.+)$/iu', $text, $am)) {
                $absPresent = true;
                $inInlineAbsBlock = true;
                $absBody = trim($am[1]);
                $absWordCount += $this->countWords($absBody);
                $absStructuredCues += $this->countStructuredAbstractLabels($absBody);
                $rawNodes[] = [
                    'paragraph_index' => $i,
                    'raw_heading' => 'Abstract',
                    'clean_title' => 'Abstract',
                    'canonical_types' => ['abstract'],
                    'level' => 1,
                    'numbering_tokens' => null,
                    'numbering_style' => 'none',
                    'inline_words' => $this->countWords($absBody),
                ];
                continue;
            }

            $headingInfo = $this->parseHeading($p, $text);
            if ($headingInfo !== null) {
                // If currently inside a structured abstract and hit an inline label (Objectives:/Methods:/Results:/Conclusion:), stay in abstract body rather than starting top-level body headings
                if ($inInlineAbsBlock && preg_match('/^(?:Background|Objectives?|Aims?|Purpose|Methods?|Methodology|Results?|Findings?|Conclusions?|الخلفية|الأهداف|المنهجية|النتائج|الاستنتاج(?:ات)?)\s*[:：]/iu', $text)) {
                    $absWordCount += $this->countWords($text);
                    $absStructuredCues += $this->countStructuredAbstractLabels($text);
                    continue;
                }

                $inInlineAbsBlock = in_array('abstract', $headingInfo['canonical_types'], true);
                if ($inInlineAbsBlock) {
                    $absPresent = true;
                }

                $rawNodes[] = array_merge($headingInfo, [
                    'paragraph_index' => $i,
                    'inline_words' => 0,
                ]);
                continue;
            }

            if ($inInlineAbsBlock) {
                $absWordCount += $this->countWords($text);
                $absStructuredCues += $this->countStructuredAbstractLabels($text);
            }
        }

        // Compute own_word_count between consecutive headings, plus total_word_count including nested subsections
        $nodeCount = count($rawNodes);
        for ($idx = 0; $idx < $nodeCount; $idx++) {
            $startP = (int) $rawNodes[$idx]['paragraph_index'] + 1;
            $endP = ($idx + 1 < $nodeCount) ? (int) $rawNodes[$idx + 1]['paragraph_index'] : $nParas;

            $ownWords = (int) ($rawNodes[$idx]['inline_words'] ?? 0);
            for ($pIdx = $startP; $pIdx < $endP; $pIdx++) {
                $pt = TextNormalizer::cleanWhitespace((string) ($paragraphs[$pIdx]['text'] ?? ''));
                if ($pt !== '' && !preg_match('/^(?:keywords?|الكلمات\s+المفتاحية)\s*[:：]/iu', $pt)) {
                    $ownWords += $this->countWords($pt);
                }
            }
            $rawNodes[$idx]['own_word_count'] = $ownWords;
        }

        for ($idx = 0; $idx < $nodeCount; $idx++) {
            $lvl = (int) $rawNodes[$idx]['level'];
            $total = (int) $rawNodes[$idx]['own_word_count'];
            $hasChildren = false;
            for ($j = $idx + 1; $j < $nodeCount; $j++) {
                if ((int) $rawNodes[$j]['level'] <= $lvl) {
                    break;
                }
                $hasChildren = true;
                $total += (int) $rawNodes[$j]['own_word_count'];
            }
            $rawNodes[$idx]['has_subsections'] = $hasChildren;
            $rawNodes[$idx]['total_word_count'] = $total;
            unset($rawNodes[$idx]['inline_words']);
        }

        // Extract standalone Keywords inside an explicit Keywords section if needed
        if ($kwItems === []) {
            foreach ($rawNodes as $nIdx => $node) {
                if (in_array('keywords', $node['canonical_types'], true)) {
                    $kwPresent = true;
                    $startP = (int) $node['paragraph_index'] + 1;
                    $endP = ($nIdx + 1 < $nodeCount) ? (int) $rawNodes[$nIdx + 1]['paragraph_index'] : $nParas;
                    for ($pIdx = $startP; $pIdx < $endP; $pIdx++) {
                        $kt = trim((string) ($paragraphs[$pIdx]['text'] ?? ''));
                        if ($kt !== '') {
                            foreach (preg_split('/[,;،؛•·\|]+/u', $kt) ?: [] as $part) {
                                $pc = trim($part, " \t\n\r.");
                                if ($pc !== '') {
                                    $kwItems[] = $pc;
                                }
                            }
                        }
                    }
                    break;
                }
            }
        }

        return [
            'outline' => $rawNodes,
            'full_text' => implode("\n", $allTexts),
            'abstract_analysis' => [
                'present' => $absPresent,
                'word_count' => $absWordCount,
                'type' => !$absPresent ? 'not_found' : ($absStructuredCues >= 2 ? 'structured' : 'unstructured'),
                'structured_cues_count' => $absStructuredCues,
            ],
            'keywords_analysis' => [
                'present' => $kwPresent,
                'count' => count($kwItems),
                'items' => $kwItems,
            ],
        ];
    }

    /**
     * Parses a paragraph into heading metadata if it represents a structural heading/subheading.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>|null
     */
    private function parseHeading(array $p, string $text): ?array
    {
        if (mb_strlen($text, 'UTF-8') > 130) {
            return null;
        }
        // Exclude caption lines from section headings
        if (!empty($p['is_caption_style']) || preg_match('/^(?:Table|Tab\.|Figure|Fig\.|Image|Algorithm|الجدول|جدول|الشكل|شكل|صورة|خوارزمية)\s*[\(\[]?\s*\d+/iu', $text)) {
            return null;
        }

        $hasExplicitWordHeading = !empty($p['is_heading']);
        $explicitLevel = isset($p['heading_level']) && is_int($p['heading_level']) ? $p['heading_level'] : null;

        // 1. Hierarchical decimal numbering: e.g. "2.1.3 Data Cleaning" or "1. Introduction"
        if (preg_match('/^(\d+(?:\.\d+){0,3})[\.\)]?\s+(.{2,100})$/u', $text, $nm)) {
            $numStr = $nm[1];
            $title = trim($nm[2]);
            // Avoid bibliography entries like "1. Smith, J. (2022)..."
            if (preg_match('/\((?:19|20)\d{2}\)|https?:\/\/|10\.\d{4,9}\//', $title)) {
                return null;
            }
            $tokens = array_map('intval', explode('.', $numStr));
            // Single big integer > 30 is likely not a section heading
            if (count($tokens) === 1 && $tokens[0] > 30) {
                return null;
            }
            $canonical = $this->matchCanonicalTypes($title);
            if ($hasExplicitWordHeading || count($tokens) >= 2 || $canonical !== [] || mb_strlen($title, 'UTF-8') <= 65) {
                return [
                    'paragraph_index' => 0,
                    'raw_heading' => $text,
                    'clean_title' => $title,
                    'canonical_types' => $canonical,
                    'level' => $explicitLevel ?? count($tokens),
                    'numbering_tokens' => $tokens,
                    'numbering_style' => 'decimal',
                ];
            }
        }

        // 2. Roman numeral section headings: "I. Introduction", "IV. Experimental Setup"
        if (preg_match('/^(I{1,3}|IV|V|VI{0,3}|IX|X)[\.\)]\s+(.{2,90})$/u', $text, $rm)) {
            $romanVal = $this->romanToInt($rm[1]);
            $title = trim($rm[2]);
            if ($romanVal > 0) {
                return [
                    'paragraph_index' => 0,
                    'raw_heading' => $text,
                    'clean_title' => $title,
                    'canonical_types' => $this->matchCanonicalTypes($title),
                    'level' => $explicitLevel ?? 1,
                    'numbering_tokens' => [$romanVal],
                    'numbering_style' => 'roman',
                ];
            }
        }

        // 3. Arabic ordinal headings: "أولاً: المقدمة", "ثانياً - منهجية البحث"
        if (preg_match('/^(أولا|أولاً|ثانيا|ثانياً|ثالثا|ثالثاً|رابعا|رابعاً|خامسا|خامساً|سادسا|سادساً|سابعا|سابعاً)\s*[:：\-–—]\s*(.{2,90})$/iu', $text, $am)) {
            $ordMap = ['أول' => 1, 'ثان' => 2, 'ثالث' => 3, 'رابع' => 4, 'خامس' => 5, 'سادس' => 6, 'سابع' => 7];
            $ordNum = 1;
            foreach ($ordMap as $stem => $val) {
                if (mb_strpos($am[1], $stem, 0, 'UTF-8') !== false) {
                    $ordNum = $val;
                    break;
                }
            }
            $title = trim($am[2]);
            return [
                'paragraph_index' => 0,
                'raw_heading' => $text,
                'clean_title' => $title,
                'canonical_types' => $this->matchCanonicalTypes($title),
                'level' => $explicitLevel ?? 1,
                'numbering_tokens' => [$ordNum],
                'numbering_style' => 'arabic_ordinal',
            ];
        }

        // 4. Unnumbered canonical academic headings OR Word Heading-styled paragraphs
        $canonical = $this->matchCanonicalTypes($text);
        if ($canonical !== [] || ($hasExplicitWordHeading && mb_strlen($text, 'UTF-8') <= 85)) {
            return [
                'paragraph_index' => 0,
                'raw_heading' => $text,
                'clean_title' => trim($text, " \t\n\r:：."),
                'canonical_types' => $canonical,
                'level' => $explicitLevel ?? 1,
                'numbering_tokens' => null,
                'numbering_style' => 'none',
            ];
        }

        return null;
    }

    /**
     * Recognizes canonical section types including alternative names and combined headings
     * (e.g., "Results and Discussion", "Conclusions and Future Work").
     *
     * @return string[]
     */
    private function matchCanonicalTypes(string $title): array
    {
        $norm = TextNormalizer::normalizeForComparison($title);
        if ($norm === '') {
            return [];
        }

        $matched = [];
        // Split combined headings on "and", "&", "و" while also testing full normalized title
        foreach (self::CANONICAL_HEADINGS as $canon => $spec) {
            foreach ($spec['aliases'] as $alias) {
                $aliasNorm = TextNormalizer::normalizeForComparison($alias);
                if ($aliasNorm !== '' && $norm === $aliasNorm) {
                    $matched[$canon] = true;
                }
            }
        }

        if ($matched === []) {
            $parts = preg_split('/(?:\s+(?:and|&|with|و)\s+|\s+و(?=\p{Arabic}))/iu', $norm) ?: [$norm];
            foreach ($parts as $part) {
                $pNorm = trim($part);
                if ($pNorm === '') {
                    continue;
                }
                foreach (self::CANONICAL_HEADINGS as $canon => $spec) {
                    foreach ($spec['aliases'] as $alias) {
                        $aliasNorm = TextNormalizer::normalizeForComparison($alias);
                        if ($aliasNorm !== '' && ($pNorm === $aliasNorm || str_contains($pNorm, $aliasNorm))) {
                            $matched[$canon] = true;
                        }
                    }
                }
            }
        }

        // Combined fallback phrases in full normalized title
        if (str_contains($norm, 'threat') && str_contains($norm, 'validit')) {
            $matched['limitations'] = true;
        }
        if ((str_contains($norm, 'future') && str_contains($norm, 'work')) || str_contains($norm, 'الدراسات المستقبلية') || str_contains($norm, 'الافاق المستقبلية')) {
            $matched['future_work'] = true;
        }
        if (str_contains($norm, 'limitation') || str_contains($norm, 'محددات') || str_contains($norm, 'حدود الدراسة')) {
            $matched['limitations'] = true;
        }

        return array_keys($matched);
    }

    /**
     * @param array<int, array<string, mixed>> $outline
     * @param string[] $detectedTypes
     * @param array<string, mixed> $profile
     * @param array<string, array{en: string, ar: string}> $labels
     * @param array<string, mixed> $absAnalysis
     * @param array<string, mixed> $kwAnalysis
     * @return array<int, array<string, mixed>>
     */
    private function checkSectionCompleteness(
        array $outline,
        array $detectedTypes,
        array $profile,
        array $labels,
        array $absAnalysis,
        array $kwAnalysis
    ): array {
        $findings = [];
        $mandatory = is_array($profile['mandatory_sections'] ?? null) ? $profile['mandatory_sections'] : [];
        $recommended = is_array($profile['recommended_sections'] ?? null) ? $profile['recommended_sections'] : [];
        $mergeConc = !empty($profile['conclusion_can_merge_into_discussion']);

        foreach ($mandatory as $sec) {
            if (in_array($sec, $detectedTypes, true)) {
                continue;
            }
            if ($sec === 'conclusion' && $mergeConc && in_array('discussion', $detectedTypes, true)) {
                continue;
            }
            $lblEn = $labels[$sec]['en'] ?? $sec;
            $lblAr = $labels[$sec]['ar'] ?? $sec;
            $findings[] = $this->makeFinding(
                'missing_mandatory_section',
                'missing_section',
                'deficiency',
                'high',
                "Missing mandatory section for {$profile['label_en']}: {$lblEn}.",
                "قسم إلزامي مفقود وفق تخصص ({$profile['label_ar']}): {$lblAr}.",
                ['section_type' => $sec, 'discipline' => $profile['discipline_id']],
                0,
                $lblEn
            );
        }

        foreach ($recommended as $sec) {
            if (in_array($sec, $detectedTypes, true)) {
                continue;
            }
            if ($sec === 'conclusion' && $mergeConc && in_array('discussion', $detectedTypes, true)) {
                continue;
            }
            $lblEn = $labels[$sec]['en'] ?? $sec;
            $lblAr = $labels[$sec]['ar'] ?? $sec;
            $findings[] = $this->makeFinding(
                'missing_recommended_section',
                'missing_recommended_section',
                'advisory',
                'medium',
                "Recommended section/subsection for {$profile['label_en']} not detected as a dedicated heading: {$lblEn}.",
                "قسم موصى به وفق تخصص ({$profile['label_ar']}) غير مرصود بعنوان مستقل: {$lblAr}.",
                ['section_type' => $sec, 'discipline' => $profile['discipline_id']],
                0,
                $lblEn
            );
        }

        // Humanities / Thematic profile: verify at least 2 substantive body sections exist instead of forcing IMRaD
        if (!empty($profile['allow_thematic_body'])) {
            $thematicBodySections = array_filter($outline, static function (array $n): bool {
                if ((int) $n['level'] !== 1) {
                    return false;
                }
                $excluded = ['abstract', 'keywords', 'introduction', 'conclusion', 'references', 'appendix', 'declarations'];
                return array_intersect($n['canonical_types'], $excluded) === [];
            });
            $minThematic = (int) ($profile['min_thematic_body_sections'] ?? 2);
            if (count($thematicBodySections) < $minThematic) {
                $findings[] = $this->makeFinding(
                    'insufficient_thematic_body_sections',
                    'completeness',
                    'advisory',
                    'medium',
                    "Thematic scholarship manuscript has fewer than {$minThematic} main analytical body sections/chapters between Introduction and Conclusion.",
                    "عدد المحاور التحليلية الرئيسية بين المقدمة والخاتمة أقل من {$minThematic}.",
                    ['thematic_sections_count' => count($thematicBodySections)],
                    0,
                    ''
                );
            }
        }

        return $findings;
    }

    /**
     * @param array<int, array<string, mixed>> $outline
     * @param array<string, mixed> $profile
     * @param array<string, array{en: string, ar: string}> $labels
     * @return array<int, array<string, mixed>>
     */
    private function checkSectionOrder(array $outline, array $profile, array $labels): array
    {
        $expectedOrder = is_array($profile['expected_order'] ?? null) ? $profile['expected_order'] : [];
        if ($expectedOrder === []) {
            return [];
        }
        $orderRank = array_flip($expectedOrder);
        $firstSeen = [];
        foreach ($outline as $node) {
            if ((int) $node['level'] !== 1) {
                continue;
            }
            foreach ($node['canonical_types'] as $ct) {
                if (isset($orderRank[$ct]) && !isset($firstSeen[$ct])) {
                    $firstSeen[$ct] = [
                        'rank' => $orderRank[$ct],
                        'paragraph_index' => (int) $node['paragraph_index'],
                        'heading' => (string) $node['raw_heading'],
                    ];
                }
            }
        }

        $findings = [];
        $prevRank = -1;
        $prevType = '';
        $prevHeading = '';
        foreach ($firstSeen as $ct => $info) {
            if ($info['rank'] < $prevRank) {
                $curLbl = $labels[$ct]['en'] ?? $ct;
                $prevLbl = $labels[$prevType]['en'] ?? $prevType;
                $findings[] = $this->makeFinding(
                    'incorrect_section_order',
                    'section_order',
                    'deficiency',
                    'high',
                    "Section order deviation: \"{$info['heading']}\" ({$curLbl}) appears after \"{$prevHeading}\" ({$prevLbl}), reversing standard {$profile['structure_style']} sequence.",
                    "خلل في ترتيب الأقسام: ورد \"{$info['heading']}\" بعد \"{$prevHeading}\" خلافاً للتسلسل القياسي ({$profile['structure_style']}).",
                    ['current_section' => $ct, 'previous_section' => $prevType],
                    $info['paragraph_index'],
                    $info['heading']
                );
            }
            if ($info['rank'] > $prevRank) {
                $prevRank = $info['rank'];
                $prevType = $ct;
                $prevHeading = $info['heading'];
            }
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $absAnalysis
     * @param array<string, mixed> $kwAnalysis
     * @param array<string, mixed> $profile
     * @return array<int, array<string, mixed>>
     */
    private function checkAbstractAndKeywords(array $absAnalysis, array $kwAnalysis, array $profile): array
    {
        $findings = [];
        if (!empty($absAnalysis['present'])) {
            $wc = (int) ($absAnalysis['word_count'] ?? 0);
            $minAbs = (int) ($profile['min_abstract_words'] ?? 60);
            $maxAbs = (int) ($profile['max_abstract_words'] ?? 380);
            if (!empty($profile['require_structured_abstract']) && ($absAnalysis['type'] ?? '') !== 'structured') {
                $findings[] = $this->makeFinding(
                    'unstructured_abstract_for_structured_profile',
                    'abstract_structure',
                    'advisory',
                    'high',
                    "{$profile['label_en']} normally expects a structured abstract (Background/Objectives, Methods, Results, Conclusion), whereas an unstructured abstract was detected.",
                    "توصي سياسة ({$profile['label_ar']}) بمستخلص مهيكل (الأهداف، المنهجية، النتائج، الخاتمة) بينما المستخلص الحالي غير مهيكل.",
                    ['abstract_type' => $absAnalysis['type'], 'word_count' => $wc],
                    0,
                    'Abstract'
                );
            }
            if ($wc > 0 && $wc < $minAbs) {
                $findings[] = $this->makeFinding(
                    'abstract_too_short',
                    'abstract_structure',
                    'advisory',
                    'medium',
                    "Abstract is very concise ({$wc} words; typical minimum is {$minAbs} words).",
                    "المستخلص قصير جداً ({$wc} كلمة؛ الحد المعتاد {$minAbs} كلمة على الأقل).",
                    ['word_count' => $wc, 'min_words' => $minAbs],
                    0,
                    'Abstract'
                );
            } elseif ($wc > $maxAbs) {
                $findings[] = $this->makeFinding(
                    'abstract_too_long',
                    'abstract_structure',
                    'advisory',
                    'medium',
                    "Abstract exceeds typical length ({$wc} words; profile limit ~{$maxAbs} words).",
                    "يتجاوز المستخلص الطول المعتاد ({$wc} كلمة؛ الحد الموصى به ~{$maxAbs} كلمة).",
                    ['word_count' => $wc, 'max_words' => $maxAbs],
                    0,
                    'Abstract'
                );
            }
        }

        if (!empty($kwAnalysis['present'])) {
            $kCnt = (int) ($kwAnalysis['count'] ?? 0);
            $minKw = (int) ($profile['min_keywords'] ?? 3);
            $maxKw = (int) ($profile['max_keywords'] ?? 8);
            if ($kCnt < $minKw) {
                $findings[] = $this->makeFinding(
                    'insufficient_keywords',
                    'keywords',
                    'deficiency',
                    'high',
                    "Too few keywords provided ({$kCnt}; minimum required is {$minKw}).",
                    "عدد الكلمات المفتاحية قليل ({$kCnt}؛ الحد الأدنى المطلوب {$minKw}).",
                    ['keywords_count' => $kCnt, 'min_keywords' => $minKw],
                    0,
                    'Keywords'
                );
            } elseif ($kCnt > $maxKw) {
                $findings[] = $this->makeFinding(
                    'excessive_keywords',
                    'keywords',
                    'advisory',
                    'medium',
                    "Keyword count ({$kCnt}) exceeds typical journal limit ({$maxKw}).",
                    "عدد الكلمات المفتاحية ({$kCnt}) يتجاوز الحد المعتاد ({$maxKw}).",
                    ['keywords_count' => $kCnt, 'max_keywords' => $maxKw],
                    0,
                    'Keywords'
                );
            }
        }

        return $findings;
    }

    /**
     * @param array<int, array<string, mixed>> $outline
     * @param array<string, mixed> $profile
     * @return array<int, array<string, mixed>>
     */
    private function checkSectionLengths(array $outline, array $profile): array
    {
        $minWords = (int) ($profile['min_section_words'] ?? 15);
        $exemptTypes = ['abstract', 'keywords', 'references', 'appendix', 'declarations'];
        $findings = [];

        foreach ($outline as $node) {
            if (array_intersect($node['canonical_types'], $exemptTypes) !== []) {
                continue;
            }
            $totalWords = (int) ($node['total_word_count'] ?? 0);
            $ownWords = (int) ($node['own_word_count'] ?? 0);
            $hasChildren = !empty($node['has_subsections']);

            if ($totalWords === 0) {
                $findings[] = $this->makeFinding(
                    'empty_section',
                    'section_completeness',
                    'deficiency',
                    'high',
                    "Empty section detected with zero body words: \"{$node['raw_heading']}\".",
                    "قسم فارغ بدون أي نص تابع: \"{$node['raw_heading']}\".",
                    ['heading' => $node['raw_heading'], 'word_count' => 0],
                    (int) $node['paragraph_index'],
                    (string) $node['raw_heading']
                );
            } elseif (!$hasChildren && $ownWords > 0 && $ownWords < $minWords) {
                $findings[] = $this->makeFinding(
                    'excessively_short_section',
                    'section_completeness',
                    'advisory',
                    'medium',
                    "Excessively short section ({$ownWords} words < {$minWords}): \"{$node['raw_heading']}\".",
                    "قسم قصير جداً ({$ownWords} كلمة، أقل من {$minWords}): \"{$node['raw_heading']}\".",
                    ['heading' => $node['raw_heading'], 'word_count' => $ownWords, 'min_words' => $minWords],
                    (int) $node['paragraph_index'],
                    (string) $node['raw_heading']
                );
            }
        }

        return $findings;
    }

    /**
     * @param array<int, array<string, mixed>> $outline
     * @return array<int, array<string, mixed>>
     */
    private function checkDuplicateHeadings(array $outline): array
    {
        $seenHeadings = [];
        $seenCanonicalSingletons = [];
        $singletons = ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'];
        $findings = [];

        foreach ($outline as $node) {
            $normTitle = TextNormalizer::normalizeForComparison((string) $node['clean_title']);
            $lvl = (int) $node['level'];
            $pIdx = (int) $node['paragraph_index'];
            if ($normTitle !== '') {
                if (isset($seenHeadings[$lvl . ':' . $normTitle])) {
                    $findings[] = $this->makeFinding(
                        'duplicate_section_heading',
                        'duplicate_heading',
                        'deficiency',
                        'high',
                        "Duplicated section heading detected: \"{$node['raw_heading']}\" already appeared at paragraph #" . ($seenHeadings[$lvl . ':' . $normTitle] + 1) . '.',
                        "عنوان قسم مكرر: \"{$node['raw_heading']}\" ورد مسبقاً في الفقرة رقم " . ($seenHeadings[$lvl . ':' . $normTitle] + 1) . '.',
                        ['heading' => $node['raw_heading'], 'first_paragraph_index' => $seenHeadings[$lvl . ':' . $normTitle]],
                        $pIdx,
                        (string) $node['raw_heading']
                    );
                    continue;
                }
                $seenHeadings[$lvl . ':' . $normTitle] = $pIdx;
            }

            if ($lvl === 1) {
                foreach ($node['canonical_types'] as $ct) {
                    if (in_array($ct, $singletons, true)) {
                        if (isset($seenCanonicalSingletons[$ct])) {
                            $findings[] = $this->makeFinding(
                                'duplicate_canonical_section',
                                'duplicate_heading',
                                'advisory',
                                'medium',
                                "Canonical section '{$ct}' appears multiple times at top level (\"{$node['raw_heading']}\"); consider merging or converting duplicates into numbered subsections.",
                                "تكرر نفس القسم الأساسي '{$ct}' في المستوى الأول (\"{$node['raw_heading']}\")؛ يُفضّل دمجها أو ترقيمها كأقسام فرعية.",
                                ['canonical_type' => $ct, 'heading' => $node['raw_heading']],
                                $pIdx,
                                (string) $node['raw_heading']
                            );
                        } else {
                            $seenCanonicalSingletons[$ct] = $pIdx;
                        }
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * @param array<int, array<string, mixed>> $outline
     * @return array<int, array<string, mixed>>
     */
    private function checkHierarchyAndNumbering(array $outline): array
    {
        $findings = [];
        $prevLevel = 0;
        $topNumberExpected = 1;
        $topStyles = [];
        $currentTopNumber = null;
        $subExpected = []; // keyed by parent prefix string e.g. '2' => next expected child int

        foreach ($outline as $node) {
            $lvl = (int) $node['level'];
            $pIdx = (int) $node['paragraph_index'];
            $raw = (string) $node['raw_heading'];

            // 1. Heading level skip (e.g., level 1 jumping straight to level 3)
            if ($prevLevel > 0 && ($lvl - $prevLevel) > 1) {
                $findings[] = $this->makeFinding(
                    'heading_hierarchy_level_skip',
                    'hierarchy_and_numbering',
                    'deficiency',
                    'high',
                    "Heading hierarchy skip: \"{$raw}\" is level {$lvl} immediately after level {$prevLevel} (missing intermediate level " . ($prevLevel + 1) . ').',
                    "فجوة في التسلسل الهرمي للعناوين: العنوان \"{$raw}\" من المستوى {$lvl} بعد المستوى {$prevLevel} دون مستوى وسيط.",
                    ['previous_level' => $prevLevel, 'current_level' => $lvl],
                    $pIdx,
                    $raw
                );
            }
            $prevLevel = $lvl;

            // 2. Numbering consistency & gaps
            $tokens = $node['numbering_tokens'] ?? null;
            $style = (string) ($node['numbering_style'] ?? 'none');
            if (!is_array($tokens) || $tokens === []) {
                continue;
            }

            if (count($tokens) === 1) {
                $topStyles[$style] = true;
                $num = (int) $tokens[0];
                if ($num !== $topNumberExpected) {
                    $findings[] = $this->makeFinding(
                        'top_heading_numbering_gap',
                        'hierarchy_and_numbering',
                        'deficiency',
                        'high',
                        "Top-level heading numbering sequence issue on \"{$raw}\": expected #{$topNumberExpected} but found #{$num}.",
                        "خلل في تسلسل ترقيم العنوان الرئيسي \"{$raw}\": المتوقع #{$topNumberExpected} بينما الموجود #{$num}.",
                        ['expected' => $topNumberExpected, 'found' => $num],
                        $pIdx,
                        $raw
                    );
                }
                $currentTopNumber = $num;
                $topNumberExpected = $num + 1;
                $subExpected[(string) $num] = 1;
            } elseif (count($tokens) >= 2) {
                $parentNum = (int) $tokens[0];
                if ($currentTopNumber !== null && $parentNum !== $currentTopNumber) {
                    $findings[] = $this->makeFinding(
                        'subsection_parent_mismatch',
                        'hierarchy_and_numbering',
                        'deficiency',
                        'high',
                        "Subsection numbering mismatch: \"{$raw}\" begins with {$parentNum} inside section #{$currentTopNumber}.",
                        "عدم تطابق ترقيم العنوان الفرعي \"{$raw}\" الذي يبدأ بـ {$parentNum} داخل القسم الرئيسي رقم {$currentTopNumber}.",
                        ['parent_section' => $currentTopNumber, 'subsection_prefix' => $parentNum],
                        $pIdx,
                        $raw
                    );
                }

                if (count($tokens) === 2) {
                    $pKey = (string) $parentNum;
                    $expChild = $subExpected[$pKey] ?? 1;
                    $childNum = (int) $tokens[1];
                    if ($childNum !== $expChild) {
                        $findings[] = $this->makeFinding(
                            'subsection_numbering_gap',
                            'hierarchy_and_numbering',
                            'advisory',
                            'medium',
                            "Subsection numbering gap/sequence irregularity in \"{$raw}\": expected {$parentNum}.{$expChild} but found {$parentNum}.{$childNum}.",
                            "فجوة أو خلل في تسلسل الترقيم الفرعي \"{$raw}\": المتوقع {$parentNum}.{$expChild} بينما الموجود {$parentNum}.{$childNum}.",
                            ['expected' => "{$parentNum}.{$expChild}", 'found' => "{$parentNum}.{$childNum}"],
                            $pIdx,
                            $raw
                        );
                    }
                    $subExpected[$pKey] = $childNum + 1;
                }
            }
        }

        if (count($topStyles) >= 2) {
            $findings[] = $this->makeFinding(
                'mixed_heading_numbering_styles',
                'hierarchy_and_numbering',
                'advisory',
                'high',
                'Mixed top-level heading numbering styles detected (' . implode(', ', array_keys($topStyles)) . '); standardize section numbering throughout.',
                'تم رصد خلط في أنماط ترقيم العناوين الرئيسية (' . implode('، ', array_keys($topStyles)) . ')؛ يُوصى بتوحيد نمط الترقيم.',
                ['styles' => array_keys($topStyles)],
                0,
                ''
            );
        }

        return $findings;
    }

    private function countStructuredAbstractLabels(string $text): int
    {
        return (int) preg_match_all(
            '/(?:Background|Introduction|Objectives?|Aims?|Purpose|Methods?|Methodology|Patients?\s+and\s+Methods?|Results?|Findings?|Conclusions?|Implications?|الخلفية|المقدمة|الأهداف|هدف\s+الدراسة|الهدف|المنهجية|الطرق|النتائج|الاستنتاج(?:ات)?|التوصيات)\s*[:：]/iu',
            $text
        );
    }

    private function countWords(string $text): int
    {
        $parts = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        return is_array($parts) ? count($parts) : 0;
    }

    private function romanToInt(string $roman): int
    {
        $map = ['M' => 1000, 'D' => 500, 'C' => 100, 'L' => 50, 'X' => 10, 'V' => 5, 'I' => 1];
        $r = strtoupper(trim($roman));
        $total = 0;
        $prev = 0;
        for ($i = strlen($r) - 1; $i >= 0; $i--) {
            $val = $map[$r[$i]] ?? 0;
            $total += ($val < $prev) ? -$val : $val;
            $prev = $val;
        }
        return $total;
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        string $msgEn,
        string $msgAr,
        array $details,
        int $paragraphIndex,
        string $headingExcerpt
    ): array {
        return [
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'paragraph_index' => $paragraphIndex,
            'heading' => $headingExcerpt,
            'details' => $details,
        ];
    }
}
