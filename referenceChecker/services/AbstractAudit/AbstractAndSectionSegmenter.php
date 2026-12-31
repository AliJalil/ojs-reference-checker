<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\AbstractAudit;

use APP\plugins\generic\referenceChecker\services\CitationContextAnalyzer;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Segments a manuscript into its Abstract (structured or unstructured, Arabic or
 * English) and main body sections (Introduction, Methods, Results, Discussion/Conclusion),
 * preserving exact paragraph & sentence locations for cross-comparison.
 */
class AbstractAndSectionSegmenter
{
    private CitationContextAnalyzer $sentenceSplitter;

    public function __construct(?CitationContextAnalyzer $sentenceSplitter = null)
    {
        $this->sentenceSplitter = $sentenceSplitter ?? new CitationContextAnalyzer();
    }

    /**
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @return array<string, mixed>
     */
    public function segment(array $bodyParagraphItems, array $postReferenceItems = []): array
    {
        $items = [];
        foreach ($bodyParagraphItems as $idx => $p) {
            $raw = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace((string) ($p['text'] ?? '')));
            if ($raw === '') {
                continue;
            }
            $items[] = [
                'paragraph_index' => (int) $idx,
                'text' => $raw,
                'is_heading' => !empty($p['is_heading']),
                'in_table' => !empty($p['in_table']),
                'stream' => 'body',
            ];
        }

        // 1. Locate Abstract span (handling standalone heading OR inline "Abstract: ..." paragraph)
        $abstractUnits = [];
        $abstractStartIdx = null;
        $abstractEndIdx = null; // exclusive index in $items
        $inAbstract = false;

        foreach ($items as $pos => $it) {
            $t = $it['text'];

            if (!$inAbstract) {
                if ($this->isAbstractHeadingOnly($t)) {
                    $inAbstract = true;
                    $abstractStartIdx = $pos;
                    continue;
                }
                if (preg_match('/^(?:abstract|summary|ملخص(?:\s+البحث|\s+الدراسة)?|المستخلص)\s*[:：\-–—]\s*(.+)$/iu', $t, $m)) {
                    $inAbstract = true;
                    $abstractStartIdx = $pos;
                    $content = trim($m[1]);
                    if ($content !== '') {
                        $abstractUnits[] = [
                            'paragraph_index' => $it['paragraph_index'],
                            'text' => $content,
                        ];
                    }
                    // Continue collecting subsequent structured/unstructured abstract lines until Keywords or Intro
                    continue;
                }
                // Stop scanning for an abstract once Introduction/Methods explicitly begins
                if ($this->classifyBodySectionHeading($t) !== null && $pos > 8) {
                    break;
                }
                continue;
            }

            // Inside abstract: stop at Keywords / Intro / another major section heading
            if ($this->isAbstractTerminator($t, $it['is_heading']) && $abstractUnits !== []) {
                $abstractEndIdx = $pos;
                break;
            }
            $abstractUnits[] = [
                'paragraph_index' => $it['paragraph_index'],
                'text' => $t,
            ];
            if (count($abstractUnits) >= 12) {
                $abstractEndIdx = $pos + 1;
                break;
            }
        }

        if ($inAbstract && $abstractEndIdx === null) {
            $abstractEndIdx = count($items);
        }

        // Handle bilingual abstracts (e.g., Arabic abstract immediately followed by English "Abstract" section, or vice versa)
        // Only treat primary abstract paragraphs as the abstract under test; split into roles.
        $abstractType = 'not_found';
        $abstractSentences = [];
        if ($abstractUnits !== []) {
            $parsedAbs = $this->parseAbstractStructure($abstractUnits);
            $abstractType = $parsedAbs['type'];
            $abstractSentences = $parsedAbs['sentences'];
        }

        // 2. Assign major body sections to remaining manuscript items
        $sections = [
            'introduction' => [],
            'methods' => [],
            'results' => [],
            'discussion' => [],
            'other' => [],
        ];

        $activeSec = 'other';
        foreach ($items as $pos => $it) {
            if ($abstractStartIdx !== null && $pos >= $abstractStartIdx && ($abstractEndIdx === null || $pos < $abstractEndIdx)) {
                continue;
            }
            $t = $it['text'];

            // Skip secondary translation abstract block (e.g., "Abstract" after Arabic الملخص) before Intro starts
            if ($activeSec === 'other' && $abstractUnits !== [] && $this->isAbstractHeadingOnly($t)) {
                $activeSec = 'secondary_abstract';
                continue;
            }
            if ($activeSec === 'secondary_abstract') {
                if ($this->classifyBodySectionHeading($t) === null) {
                    continue;
                }
            }

            $headingSec = $this->classifyBodySectionHeading($t);
            if ($headingSec !== null) {
                $activeSec = $headingSec;
                // Check inline section content after colon like "Methods: This randomized study..."
                if (preg_match('/^(?:[^:：]{2,55})\s*[:：]\s*(.+)$/u', $t, $im) && mb_strlen($im[1], 'UTF-8') > 15) {
                    $t = trim($im[1]);
                } else {
                    continue;
                }
            }

            if ($activeSec === 'other' && !$it['in_table']) {
                // Heuristic sentence-level hint if document omitted explicit headings
                $inferred = $this->inferSectionFromContent($t);
                $targetSec = $inferred ?? 'other';
            } else {
                $targetSec = $activeSec === 'secondary_abstract' ? 'other' : $activeSec;
            }

            $sents = $this->sentenceSplitter->splitSentences($t);
            if ($sents === []) {
                $sents = [['index' => 0, 'text' => $t]];
            }
            foreach ($sents as $s) {
                $sTxt = trim((string) ($s['text'] ?? ''));
                if ($sTxt === '') {
                    continue;
                }
                $sections[$targetSec][] = [
                    'section' => $targetSec,
                    'paragraph_index' => $it['paragraph_index'],
                    'sentence_index' => (int) ($s['index'] ?? 0),
                    'in_table' => $it['in_table'],
                    'text' => $sTxt,
                ];
            }
        }

        // Include post-reference table items in 'results' as supporting numerical context
        foreach ($postReferenceItems as $idx => $p) {
            $raw = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace((string) ($p['text'] ?? '')));
            if ($raw === '' || empty($p['in_table'])) {
                continue;
            }
            $sections['results'][] = [
                'section' => 'table',
                'paragraph_index' => (int) $idx,
                'sentence_index' => 0,
                'in_table' => true,
                'text' => $raw,
            ];
        }

        return [
            'abstract_found' => $abstractSentences !== [],
            'abstract_type' => $abstractType,
            'abstract_sentences' => $abstractSentences,
            'abstract_full_text' => implode(' ', array_map(static fn(array $s): string => $s['text'], $abstractSentences)),
            'sections' => $sections,
        ];
    }

    /**
     * Parses both structured abstracts (explicit Background/Objective/Methods/Results/Conclusion labels)
     * and unstructured abstracts (classifying individual sentences by rhetorical cues).
     *
     * @param array<int, array{paragraph_index: int, text: string}> $units
     * @return array{type: string, sentences: array<int, array<string, mixed>>}
     */
    private function parseAbstractStructure(array $units): array
    {
        $combined = implode("\n", array_map(static fn(array $u): string => $u['text'], $units));
        $structuredCueCount = preg_match_all(
            '/(?:^|\n|\.\s+)(?:Background|Introduction|Objectives?|Aims?|Purpose|Methods?|Methodology|Patients?\s+and\s+Methods?|Results?|Findings?|Conclusions?|Discussion|Implications?|الخلفية|المقدمة|الأهداف|هدف\s+الدراسة|الهدف|المنهجية|المنهج|الطرق|المرضى\s+والطرق|النتائج|الاستنتاج(?:ات)?|التوصيات)\s*[:：]/iu',
            $combined
        );

        $isStructured = $structuredCueCount >= 2;
        $sentencesOut = [];
        $currentRole = 'background';

        foreach ($units as $u) {
            $pIdx = (int) $u['paragraph_index'];
            $text = $u['text'];

            // Split inline structured tags onto separate segments if packed into one paragraph
            $segments = preg_split(
                '/(?=(?:Background|Introduction|Objectives?|Aims?|Purpose|Methods?|Methodology|Patients?\s+and\s+Methods?|Results?|Findings?|Conclusions?|Discussion|Implications?|الخلفية|المقدمة|الأهداف|هدف\s+الدراسة|الهدف|المنهجية|المنهج|الطرق|المرضى\s+والطرق|النتائج|الاستنتاج(?:ات)?|التوصيات)\s*[:：])/iu',
                $text
            ) ?: [$text];

            foreach ($segments as $seg) {
                $segTrim = trim($seg);
                if ($segTrim === '') {
                    continue;
                }
                if (preg_match('/^(Background|Introduction|Objectives?|Aims?|Purpose|Methods?|Methodology|Patients?\s+and\s+Methods?|Results?|Findings?|Conclusions?|Discussion|Implications?|الخلفية|المقدمة|الأهداف|هدف\s+الدراسة|الهدف|المنهجية|المنهج|الطرق|المرضى\s+والطرق|النتائج|الاستنتاج(?:ات)?|التوصيات)\s*[:：]\s*(.*)$/iu', $segTrim, $lm)) {
                    $currentRole = $this->mapAbstractHeadingRole($lm[1]);
                    $segTrim = trim($lm[2]);
                    if ($segTrim === '') {
                        continue;
                    }
                }

                $split = $this->sentenceSplitter->splitSentences($segTrim);
                if ($split === []) {
                    $split = [['index' => 0, 'text' => $segTrim]];
                }
                foreach ($split as $sent) {
                    $sTxt = trim((string) ($sent['text'] ?? ''));
                    if ($sTxt === '') {
                        continue;
                    }
                    $role = $isStructured ? $currentRole : $this->classifyAbstractSentenceRole($sTxt);
                    $sentencesOut[] = [
                        'subsection' => $role,
                        'paragraph_index' => $pIdx,
                        'sentence_index' => (int) ($sent['index'] ?? 0),
                        'text' => $sTxt,
                    ];
                }
            }
        }

        // Positional refinement for unstructured abstracts when role stayed 'general'
        $totalSents = count($sentencesOut);
        if (!$isStructured && $totalSents > 0) {
            foreach ($sentencesOut as $i => &$sent) {
                if ($sent['subsection'] !== 'general') {
                    continue;
                }
                $frac = $totalSents > 1 ? ($i / ($totalSents - 1)) : 0.0;
                if ($frac <= 0.25) {
                    $sent['subsection'] = 'objective';
                } elseif ($frac <= 0.55) {
                    $sent['subsection'] = 'methods';
                } elseif ($frac <= 0.80) {
                    $sent['subsection'] = 'results';
                } else {
                    $sent['subsection'] = 'conclusion';
                }
            }
            unset($sent);
        }

        return [
            'type' => $isStructured ? 'structured' : 'unstructured',
            'sentences' => $sentencesOut,
        ];
    }

    private function mapAbstractHeadingRole(string $label): string
    {
        $l = mb_strtolower(trim($label), 'UTF-8');
        if (preg_match('/objective|aim|purpose|هدف|أهداف|الهدف|الأهداف/iu', $l)) {
            return 'objective';
        }
        if (preg_match('/method|methodology|منهج|طرق/iu', $l)) {
            return 'methods';
        }
        if (preg_match('/result|finding|نتائج/iu', $l)) {
            return 'results';
        }
        if (preg_match('/conclusion|implication|discussion|استنتاج|توصيات/iu', $l)) {
            return 'conclusion';
        }
        return 'background';
    }

    private function classifyAbstractSentenceRole(string $text): string
    {
        if (preg_match('/\b(?:this\s+(?:study|paper|research|trial|work)\s+(?:aims?|aimed|sought|investigated|examined|evaluates?|explored|assesses?|assessed)|our\s+objective|the\s+purpose\s+of\s+this|we\s+aimed\s+to|to\s+(?:evaluate|assess|investigate|examine|determine|compare))\b|(?:تهدف\s+(?:هذه\s+)?الدراسة|هدف\s+(?:هذا\s+)?البحث|سعت\s+الدراسة\s+إلى|استهدف\s+البحث)/iu', $text)) {
            return 'objective';
        }
        if (preg_match('/\b(?:in\s+conclusion|we\s+conclude|these\s+findings\s+(?:demonstrate|suggest|indicate|prove|confirm|support)|overall,?\s+(?:this|the)|our\s+results\s+(?:confirm|prove|establish)|therefore|consequently|clinicians\s+should)\b|(?:في\s+الختام|نستنتج|خلصت\s+الدراسة\s+إلى|تؤكد\s+النتائج\s+أن|تثبت\s+الدراسة|يوصى\s+بـ|وعليه\s+فإن)/iu', $text)) {
            return 'conclusion';
        }
        if (preg_match('/\b(?:results?\s+showed|we\s+found|revealed|demonstrated\s+a|significant(?:ly)?|non[\-\s]?significant|p\s*[<>=]\s*0\.\d+|\d+(?:\.\d+)?\s*[%٪]|odds\s+ratio|\bOR\b|\bAUC\b|\bHR\b|\bCI\b|increased\s+by|decreased\s+by|outperformed)\b|(?:أظهرت\s+النتائج|كشفت\s+النتائج|بلغت\s+نسبة|بدلالة\s+إحصائية|تحسن\s+بنسبة|انخفض\s+بنسبة|غير\s+دال\s+إحصائياً)/iu', $text)) {
            return 'results';
        }
        if (preg_match('/\b(?:we\s+(?:conducted|performed|enrolled|recruited|analyzed|evaluated|trained|collected|used)|patients?\s+(?:were|with)|participants?\s+(?:completed|were)|using\s+(?:a|an|the)|randomi[sz]ed|cross[\-\s]?sectional|cohort|retrospective|prospective|questionnaire|ANOVA|t[\-\s]?test|regression|systematic\s+review|meta[\-\s]?analysis|between\s+20\d{2}\s+and\s+20\d{2})\b|(?:أُجريت\s+الدراسة|استخدم\s+الباحث|تم\s+تطبيق|العينة|تكونت\s+العينة|شملت\s+العينة|المنهج\s+(?:الوصفي|التجريبي|شبه\s+التجريبي)|استبيان|اختبار\s+ت|تحليل\s+التباين)/iu', $text)) {
            return 'methods';
        }
        return 'general';
    }

    private function isAbstractHeadingOnly(string $text): bool
    {
        return (bool) preg_match('/^(?:\d+[\.\)]\s*)?(?:abstract|summary|ملخص(?:\s+البحث|\s+الدراسة)?|المستخلص)\s*$/iu', trim($text));
    }

    private function isAbstractTerminator(string $text, bool $isHeading): bool
    {
        $t = trim($text);
        if (preg_match('/^(?:keywords?|index\s+terms|الكلمات\s+المفتاحية|كلمات\s+مفتاحية)\s*[:：\-]/iu', $t)) {
            return true;
        }
        // Standalone or explicit Introduction heading always ends the abstract
        if (preg_match('/^(?:\d+[\.\)]\s*)?(?:introduction|مقدمة(?:\s+الدراسة)?|المقدمة)\b/iu', $t) && mb_strlen($t, 'UTF-8') < 70) {
            return true;
        }
        // Inline structured-abstract sub-headings (e.g., "Methods: ...", "Results: ...") remain inside the abstract
        $isInlineAbstractSubheading = (bool) preg_match('/^(?:Background|Objectives?|Aims?|Purpose|Methods?|Methodology|Patients?\s+and\s+Methods?|Results?|Findings?|Conclusions?|Discussion|Implications?|الخلفية|الأهداف|هدف\s+الدراسة|الهدف|المنهجية|المنهج|الطرق|المرضى\s+والطرق|النتائج|الاستنتاج(?:ات)?|التوصيات)\s*[:：]\s*\S+/iu', $t);
        if (!$isInlineAbstractSubheading && $this->classifyBodySectionHeading($t) !== null) {
            return true;
        }
        if ($isHeading && mb_strlen($t, 'UTF-8') < 50 && preg_match('/^(?:1[\.\)]\s*)?(?:introduction|background|مقدمة|المقدمة)/iu', $t)) {
            return true;
        }
        return false;
    }

    private function classifyBodySectionHeading(string $text): ?string
    {
        $t = trim($text);
        if (mb_strlen($t, 'UTF-8') > 110) {
            if (!preg_match('/^(?:\d+[\.\)]\s*)?(?:introduction|background|methods?|materials?\s+and\s+methods?|methodology|results?|findings?|discussion|conclusions?|المقدمة|خلفية\s+الدراسة|أهداف\s+الدراسة|منهجية\s+البحث|المنهجية|المواد\s+والطرق|النتائج|المناقشة|الخاتمة|الاستنتاجات)\s*[:：\-]/iu', $t)) {
                return null;
            }
        }

        $map = [
            'introduction' => '/^(?:\d+[\.\)]\s*)?(?:introduction|background(?:\s+and\s+objectives?)?|objectives?|aims?\s+of\s+(?:the\s+)?study|مقدمة(?:\s+الدراسة)?|المقدمة|مشكلة\s+الدراسة|أهداف\s+الدراسة|خلفية\s+الدراسة)\b/iu',
            'methods' => '/^(?:\d+[\.\)]\s*)?(?:materials?\s+and\s+methods?|methods?(?:\s+and\s+materials?)?|methodology|study\s+design|participants?\s+and\s+methods?|patients?\s+and\s+methods?|experimental(?:\s+setup|\s+design)?|إجراءات\s+الدراسة|منهجية\s+(?:البحث|الدراسة)|المنهجية|المواد\s+والطرق|المرضى\s+والطرق|عينة\s+الدراسة|أداة\s+الدراسة)\b/iu',
            'results' => '/^(?:\d+[\.\)]\s*)?(?:results?(?:\s+and\s+(?:analysis|discussion))?|findings?|experimental\s+results?|النتائج(?:\s+والتحليل)?|نتائج\s+الدراسة|عرض\s+النتائج)\b/iu',
            'discussion' => '/^(?:\d+[\.\)]\s*)?(?:discussion(?:\s+and\s+conclusions?)?|conclusions?(?:\s+and\s+recommendations?)?|general\s+discussion|limitations?\s+and\s+conclusions?|المناقشة|مناقشة\s+النتائج|الخاتمة|الاستنتاجات(?:\s+والتوصيات)?)\b/iu',
        ];

        foreach ($map as $sec => $rx) {
            if (preg_match($rx, $t)) {
                return $sec;
            }
        }
        return null;
    }

    private function inferSectionFromContent(string $t): ?string
    {
        if (preg_match('/\b(?:this\s+study\s+aim(?:s|ed)|the\s+objective\s+of\s+this)\b|(?:تهدف\s+هذه\s+الدراسة)/iu', $t)) {
            return 'introduction';
        }
        if (preg_match('/\b(?:participants?\s+(?:were|completed)|ethics\s+committee|sample\s+size\s+(?:of|was)|SPSS|ANOVA|regression\s+model)\b|(?:تكونت\s+عينة\s+الدراسة|استخدم\s+الباحث\s+المنهج)/iu', $t)) {
            return 'methods';
        }
        if (preg_match('/\b(?:table\s+\d+\s+shows|results?\s+revealed|p\s*[<>=]\s*0\.\d+)\b|(?:توضح\s+نتائج|يبين\s+الجدول)/iu', $t)) {
            return 'results';
        }
        return null;
    }
}
