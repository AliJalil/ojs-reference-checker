<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\AbstractAudit\AbstractAndSectionSegmenter;
use APP\plugins\generic\referenceChecker\services\TextReuse\TextSimilarityEngine;

/**
 * Text Reuse and Internal Similarity Auditor.
 *
 * Analyzes bilingual (Arabic & English) manuscripts for:
 *   1. Repeated paragraphs
 *   2. Duplicate sentences
 *   3. Similar sections with substantial textual overlap
 *   4. Abstract-to-main-text duplication
 *   5. Repeated methodology descriptions
 *   6. Unusual textual repetition (high-frequency repeated phrases/templates)
 *   7. Similarity between different manuscript versions
 *   8. Normalized Arabic/English comparison using Exact, N-gram, TF-IDF,
 *      Jaccard, and optional local semantic embeddings
 *
 * Epistemic & ethical safeguard: NEVER labels internal overlap as plagiarism,
 * and NEVER downloads or indexes external copyrighted publications.
 */
class TextReuseAuditor
{
    private TextSimilarityEngine $similarity;
    private CitationContextAnalyzer $sentenceSplitter;
    private AbstractAndSectionSegmenter $segmenter;

    public function __construct(
        ?TextSimilarityEngine $similarity = null,
        ?CitationContextAnalyzer $sentenceSplitter = null,
        ?AbstractAndSectionSegmenter $segmenter = null
    ) {
        $this->similarity = $similarity ?? new TextSimilarityEngine();
        $this->sentenceSplitter = $sentenceSplitter ?? new CitationContextAnalyzer();
        $this->segmenter = $segmenter ?? new AbstractAndSectionSegmenter($this->sentenceSplitter);
    }

    /**
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(
        array $bodyParagraphItems,
        array $postReferenceItems = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_text_reuse_audit', $options) || !empty($options['enable_text_reuse_audit']);
        if (!$enabled) {
            return $this->disabledReport();
        }

        // 1. Segment paragraphs by manuscript section & build normalized unit representations
        $units = $this->prepareParagraphUnits($bodyParagraphItems, $postReferenceItems);
        $sentenceUnits = $this->prepareSentenceUnits($units);

        // Optional local semantic embedding client (strictly local open-source endpoint)
        $llmClient = $this->resolveEmbeddingClient($options);
        $embeddingsUsed = false;
        $paraEmbeddings = [];

        // Build local in-memory TF-IDF corpus over paragraph & sentence units
        $paraTokenMap = [];
        foreach ($units as $u) {
            $paraTokenMap['p_' . $u['unit_id']] = $u['content_tokens'];
        }
        foreach ($sentenceUnits as $s) {
            $paraTokenMap['s_' . $s['unit_id']] = $s['content_tokens'];
        }

        // Include comparison version paragraphs in TF-IDF index if provided (strictly in-memory)
        $versionUnits = $this->loadComparisonVersionUnits($options);
        foreach ($versionUnits as $vu) {
            $paraTokenMap['v_' . $vu['unit_id']] = $vu['content_tokens'];
        }
        $tfidfVectors = $this->similarity->buildTfIdfVectors($paraTokenMap);

        // Pre-fetch embeddings for top units when local embedding endpoint is configured
        if ($llmClient !== null) {
            $embedTargets = array_slice($units, 0, 24);
            foreach ($embedTargets as $eu) {
                $vec = $llmClient->getEmbedding($eu['raw'], (string) ($options['local_embedding_model'] ?? ''));
                if ($vec !== null) {
                    $paraEmbeddings['p_' . $eu['unit_id']] = $vec;
                    $embeddingsUsed = true;
                }
            }
            if ($versionUnits !== [] && $embeddingsUsed) {
                foreach (array_slice($versionUnits, 0, 16) as $veu) {
                    $vec = $llmClient->getEmbedding($veu['raw'], (string) ($options['local_embedding_model'] ?? ''));
                    if ($vec !== null) {
                        $paraEmbeddings['v_' . $veu['unit_id']] = $vec;
                    }
                }
            }
        }

        $findings = [];

        // Check 1 & 4 & 5: Paragraph-level internal reuse (Abstract-to-body, Repeated Methodology, Repeated Paragraphs)
        $paraFindings = $this->detectParagraphLevelReuse($units, $tfidfVectors, $paraEmbeddings);
        $findings = array_merge($findings, $paraFindings);

        // Check 2 & 4b & 5b: Sentence-level duplication (excluding exact duplicates inside already-flagged repeated paragraph pairs)
        $flaggedParaPairs = [];
        foreach ($paraFindings as $pf) {
            $pA = (int) ($pf['source_location']['paragraph_index'] ?? -1);
            $pB = (int) ($pf['matched_location']['paragraph_index'] ?? -1);
            if ($pA >= 0 && $pB >= 0) {
                $flaggedParaPairs[$pA . ':' . $pB] = true;
                $flaggedParaPairs[$pB . ':' . $pA] = true;
            }
        }
        $sentFindings = $this->detectSentenceLevelReuse($sentenceUnits, $tfidfVectors, $flaggedParaPairs);
        $findings = array_merge($findings, $sentFindings);

        // Check 3: Section-to-section substantial textual overlap
        $sectionOverlapFindings = $this->detectSectionOverlap($units);
        $findings = array_merge($findings, $sectionOverlapFindings);

        // Check 6: Unusual textual repetition (repeated n-gram templates / recurring boilerplate phrases)
        $repetitionFindings = $this->detectUnusualRepetition($units);
        $findings = array_merge($findings, $repetitionFindings);

        // Check 7: Similarity between different manuscript versions (optional user-supplied comparison document/text)
        $versionComparison = $this->compareManuscriptVersions($units, $versionUnits, $tfidfVectors, $paraEmbeddings, $options);
        if (!empty($versionComparison['compared'])) {
            foreach ($versionComparison['matched_segments'] as $vm) {
                $findings[] = $this->makeFinding(
                    'version_to_version_overlap',
                    'version_comparison',
                    'advisory',
                    (float) ($vm['metrics']['overall_similarity_pct'] ?? 0) >= 85 ? 'high' : 'medium',
                    $vm['metrics'],
                    'Manuscript revision retains or reuses text from comparison version (' . ($vm['metrics']['overall_similarity_pct'] ?? 0) . '% similarity).',
                    'تطابق نصي بين المخطوطة الحالية والنسخة المرجعية المقارنة (' . ($vm['metrics']['overall_similarity_pct'] ?? 0) . '%).',
                    $vm['current_location'],
                    $vm['version_location'],
                    $vm['current_excerpt'],
                    $vm['version_excerpt'],
                    'Verify revision scope and update phrasing if major rewriting was expected between versions.',
                    'يرجى مراجعة نطاق التعديل بين النسختين إذا كان المطلوب إعادة صياغة جوهرية.'
                );
            }
        }

        // Compute summary metrics & score
        $counts = [
            'repeated_paragraphs_count' => 0,
            'duplicate_sentences_count' => 0,
            'overlapping_sections_count' => 0,
            'abstract_duplication_count' => 0,
            'repeated_methodology_count' => 0,
            'unusual_repetition_count' => 0,
            'version_overlap_count' => 0,
        ];
        $maxSimPct = 0.0;
        $deficiencies = 0;
        $advisories = 0;

        foreach ($findings as $f) {
            $code = (string) ($f['code'] ?? '');
            if ($code === 'repeated_paragraph') {
                $counts['repeated_paragraphs_count']++;
            } elseif ($code === 'duplicate_sentence') {
                $counts['duplicate_sentences_count']++;
            } elseif ($code === 'overlapping_sections') {
                $counts['overlapping_sections_count']++;
            } elseif ($code === 'abstract_body_duplication') {
                $counts['abstract_duplication_count']++;
            } elseif ($code === 'repeated_methodology') {
                $counts['repeated_methodology_count']++;
            } elseif ($code === 'unusual_textual_repetition') {
                $counts['unusual_repetition_count']++;
            } elseif ($code === 'version_to_version_overlap') {
                $counts['version_overlap_count']++;
            }

            if (($f['severity'] ?? '') === 'review_recommended') {
                $deficiencies++;
            } else {
                $advisories++;
            }

            if ($code !== 'version_to_version_overlap') {
                $pct = (float) ($f['similarity']['overall_similarity_pct'] ?? 0.0);
                if ($pct > $maxSimPct) {
                    $maxSimPct = $pct;
                }
            }
        }

        $internalFindingsCount = count($findings) - $counts['version_overlap_count'];
        $penalty = ($counts['repeated_paragraphs_count'] * 14)
            + ($counts['duplicate_sentences_count'] * 6)
            + ($counts['overlapping_sections_count'] * 16)
            + ($counts['abstract_duplication_count'] * 8)
            + ($counts['repeated_methodology_count'] * 12)
            + ($counts['unusual_repetition_count'] * 7);
        $originalityScore = max(0, min(100, 100 - $penalty));

        $status = $deficiencies > 0
            ? 'repetition_detected'
            : ($advisories > 0 ? 'advisory_notes' : 'clean_internal_text');

        return [
            'enabled' => true,
            'status' => $status,
            'methods_used' => array_values(array_filter([
                'exact',
                'ngram',
                'tfidf',
                'jaccard',
                $embeddingsUsed ? 'local_semantic_embeddings' : null,
            ])),
            'local_semantic_embeddings_used' => $embeddingsUsed,
            'editorial_disclaimer_en' => 'Internal similarity and text-reuse findings measure textual overlap strictly within this manuscript (and optional author-supplied manuscript versions) to improve clarity and eliminate redundancy. They do NOT diagnose plagiarism or research misconduct.',
            'editorial_disclaimer_ar' => 'تقيس فحوصات التشابه الداخلي وإعادة استخدام النص التطابق النصي داخل المخطوطة نفسها (أو بين نسخها المرفوعة) لتحسين الصياغة ومنع الحشو، ولا تمثل اتهاماً بالانتحال (Plagiarism) أو مخالفة علمية.',
            'findings' => $findings,
            'version_comparison' => $versionComparison,
            'summary' => array_merge($counts, [
                'paragraphs_analyzed' => count($units),
                'sentences_analyzed' => count($sentenceUnits),
                'total_findings_count' => count($findings),
                'internal_findings_count' => $internalFindingsCount,
                'review_recommended_count' => $deficiencies,
                'advisory_count' => $advisories,
                'max_internal_similarity_pct' => round($maxSimPct, 1),
                'internal_originality_score' => $originalityScore,
            ]),
        ];
    }

    /**
     * Prepares normalized paragraph units with section classification from AbstractAndSectionSegmenter.
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @return array<int, array<string, mixed>>
     */
    private function prepareParagraphUnits(array $bodyParagraphItems, array $postReferenceItems): array
    {
        $segmented = $this->segmenter->segment($bodyParagraphItems, $postReferenceItems);
        $paraSectionMap = [];

        foreach ($segmented['abstract_sentences'] ?? [] as $as) {
            $loc = is_array($as['location'] ?? null) ? $as['location'] : [];
            $pIdx = $as['paragraph_index'] ?? ($loc['paragraph_index'] ?? null);
            if ($pIdx !== null) {
                $paraSectionMap[(int) $pIdx] = 'abstract';
            }
        }
        foreach (['introduction', 'methods', 'results', 'discussion', 'other'] as $secKey) {
            foreach ($segmented['sections'][$secKey] ?? [] as $item) {
                if (isset($item['paragraph_index']) && !isset($paraSectionMap[(int) $item['paragraph_index']])) {
                    $paraSectionMap[(int) $item['paragraph_index']] = $secKey;
                }
            }
        }

        $units = [];
        $uid = 1;
        foreach ($bodyParagraphItems as $idx => $item) {
            if (!empty($item['in_table']) || !empty($item['is_heading'])) {
                continue;
            }
            $raw = trim((string) ($item['text'] ?? ''));
            if ($raw === '' || preg_match('/^(?:keywords?|كلمات\s+مفتاحية|الكلمات\s+المفتاحية)\s*[:：]/iu', $raw)) {
                continue;
            }
            // Strip leading "Abstract:" prefix so verbatim copy detection isn't skewed by the label
            $cleanBody = (string) preg_replace('/^(?:abstract|summary|ملخص(?:\s+البحث|\s+الدراسة)?|المستخلص)\s*[:：\-–—]\s*/iu', '', $raw);
            $norm = $this->similarity->normalizeText($cleanBody);
            $rawTokens = $this->similarity->tokenize($norm, false);
            $contentTokens = $this->similarity->tokenize($norm, true);
            if (count($rawTokens) < 12) {
                continue;
            }

            $units[] = [
                'unit_id' => $uid++,
                'stream' => 'body',
                'section' => $paraSectionMap[(int) $idx] ?? 'other',
                'paragraph_index' => (int) $idx,
                'raw' => $raw,
                'norm' => $norm,
                'raw_tokens' => $rawTokens,
                'content_tokens' => $contentTokens !== [] ? $contentTokens : $rawTokens,
            ];
        }

        foreach ($postReferenceItems as $idx => $item) {
            if (!empty($item['in_table']) || !empty($item['is_heading'])) {
                continue;
            }
            $raw = trim((string) ($item['text'] ?? ''));
            if ($raw === '') {
                continue;
            }
            $norm = $this->similarity->normalizeText($raw);
            $rawTokens = $this->similarity->tokenize($norm, false);
            $contentTokens = $this->similarity->tokenize($norm, true);
            if (count($rawTokens) < 12) {
                continue;
            }

            $units[] = [
                'unit_id' => $uid++,
                'stream' => 'post_references',
                'section' => 'post_references',
                'paragraph_index' => (int) $idx,
                'raw' => $raw,
                'norm' => $norm,
                'raw_tokens' => $rawTokens,
                'content_tokens' => $contentTokens !== [] ? $contentTokens : $rawTokens,
            ];
        }

        return $units;
    }

    /**
     * @param array<int, array<string, mixed>> $paragraphUnits
     * @return array<int, array<string, mixed>>
     */
    private function prepareSentenceUnits(array $paragraphUnits): array
    {
        $sentUnits = [];
        $sid = 1;
        foreach ($paragraphUnits as $pu) {
            $cleanBody = (string) preg_replace('/^(?:abstract|summary|ملخص(?:\s+البحث|\s+الدراسة)?|المستخلص)\s*[:：\-–—]\s*/iu', '', (string) $pu['raw']);
            $sentences = $this->sentenceSplitter->splitSentences($cleanBody);
            foreach ($sentences as $sent) {
                $sText = trim((string) ($sent['text'] ?? ''));
                $norm = $this->similarity->normalizeText($sText);
                $rawTokens = $this->similarity->tokenize($norm, false);
                $contentTokens = $this->similarity->tokenize($norm, true);
                if (count($rawTokens) < 8) {
                    continue;
                }
                $sentUnits[] = [
                    'unit_id' => $sid++,
                    'stream' => $pu['stream'],
                    'section' => $pu['section'],
                    'paragraph_index' => $pu['paragraph_index'],
                    'sentence_index' => (int) ($sent['index'] ?? 0),
                    'raw' => $sText,
                    'norm' => $norm,
                    'raw_tokens' => $rawTokens,
                    'content_tokens' => $contentTokens !== [] ? $contentTokens : $rawTokens,
                ];
            }
        }
        return $sentUnits;
    }

    /**
     * Detects repeated paragraphs, abstract-to-body verbatim duplication, and repeated methodology blocks.
     *
     * @param array<int, array<string, mixed>> $units
     * @param array<string, array<string, float>> $tfidfVectors
     * @param array<string, float[]> $embeddings
     * @return array<int, array<string, mixed>>
     */
    private function detectParagraphLevelReuse(array $units, array $tfidfVectors, array $embeddings): array
    {
        $findings = [];
        $n = count($units);
        $gramsById = [];
        $contentSetById = [];
        foreach ($units as $idx => $u) {
            $gramsById[$idx] = array_fill_keys($this->similarity->buildNgrams($u['raw_tokens'], 3), true);
            $contentSetById[$idx] = array_fill_keys($u['content_tokens'], true);
        }

        for ($i = 0; $i < $n; $i++) {
            $uA = $units[$i];
            $setA = $contentSetById[$i];
            $vecA = $tfidfVectors['p_' . $uA['unit_id']] ?? [];
            $embA = $embeddings['p_' . $uA['unit_id']] ?? null;
            for ($j = $i + 1; $j < $n; $j++) {
                $uB = $units[$j];
                // Fast pre-filter: if neither embeddings nor >=2 shared content words exist, similarity cannot reach thresholds
                if ($embA === null) {
                    $sharedTok = 0;
                    foreach ($uB['content_tokens'] as $tok) {
                        if (isset($setA[$tok])) {
                            $sharedTok++;
                            if ($sharedTok >= 2) {
                                break;
                            }
                        }
                    }
                    if ($sharedTok < 2 && $uA['norm'] !== $uB['norm']) {
                        continue;
                    }
                }
                $vecB = $tfidfVectors['p_' . $uB['unit_id']] ?? [];
                $embB = $embeddings['p_' . $uB['unit_id']] ?? null;

                $metrics = $this->similarity->comparePair(
                    $uA['norm'],
                    $uB['norm'],
                    $uA['raw_tokens'],
                    $uB['raw_tokens'],
                    $uA['content_tokens'],
                    $uB['content_tokens'],
                    $vecA,
                    $vecB,
                    $embA,
                    $embB,
                    $gramsById[$i],
                    $gramsById[$j]
                );

                $isAbsPair = ($uA['section'] === 'abstract' && $uB['section'] !== 'abstract')
                    || ($uB['section'] === 'abstract' && $uA['section'] !== 'abstract');
                $isMethodsPair = $uA['section'] === 'methods' || $uB['section'] === 'methods';

                $matched = $metrics['exact_pct'] >= 98.0
                    || $metrics['overall_similarity_pct'] >= 62.0
                    || ($metrics['tfidf_pct'] >= 68.0 && $metrics['ngram_pct'] >= 42.0);

                if (!$matched) {
                    continue;
                }

                $locA = ['section' => $uA['section'], 'stream' => $uA['stream'], 'paragraph_index' => $uA['paragraph_index'], 'sentence_index' => null];
                $locB = ['section' => $uB['section'], 'stream' => $uB['stream'], 'paragraph_index' => $uB['paragraph_index'], 'sentence_index' => null];
                $simPct = $metrics['overall_similarity_pct'];
                $sev = $simPct >= 82.0 ? 'review_recommended' : 'advisory';
                $conf = ($metrics['exact_pct'] >= 95.0 || $simPct >= 78.0) ? 'high' : 'medium';

                if ($isAbsPair) {
                    $findings[] = $this->makeFinding(
                        'abstract_body_duplication',
                        'abstract_to_body_reuse',
                        $sev,
                        $conf,
                        $metrics,
                        "Abstract text shows substantial verbatim/near-verbatim overlap ({$simPct}%) with main-text paragraph in section '{$uB['section']}'. Paraphrase instead of copying abstract prose word-for-word.",
                        "تطابق نصي مرتفع ({$simPct}%) بين فقرة من المستخلص وفقرة في المتن (قسم: {$uB['section']})؛ يُنصح بإعادة الصياغة بدل النسخ الحرفي.",
                        $locA,
                        $locB,
                        $uA['raw'],
                        $uB['raw'],
                        'Rewrite either the Abstract summary or the corresponding main-text passage so they convey consistent findings in distinct wording.',
                        'يُنصح بإعادة صياغة المستخلص أو الفقرة المقابلة في المتن لضمان التلخيص دون تكرار حرفي.'
                    );
                } elseif ($isMethodsPair) {
                    $findings[] = $this->makeFinding(
                        'repeated_methodology',
                        'methodology_repetition',
                        $sev,
                        $conf,
                        $metrics,
                        "Repeated methodology description detected ({$simPct}% similarity) between '{$uA['section']}' (P" . ($uA['paragraph_index'] + 1) . ") and '{$uB['section']}' (P" . ($uB['paragraph_index'] + 1) . ').',
                        "تكرار لوصف المنهجية ({$simPct}% تشابه) بين قسم ({$uA['section']}) وقسم ({$uB['section']}).",
                        $locA,
                        $locB,
                        $uA['raw'],
                        $uB['raw'],
                        'Consolidate repeated methodological details into a single Methods passage and cross-reference it cleanly.',
                        'يُنصح بدمج تفاصيل المنهجية المكررة في موضع واحد والإشارة إليها في باقي الأقسام.'
                    );
                } else {
                    $findings[] = $this->makeFinding(
                        'repeated_paragraph',
                        'repeated_paragraphs',
                        $sev,
                        $conf,
                        $metrics,
                        "Repeated or highly overlapping paragraph detected ({$simPct}% similarity; Exact {$metrics['exact_pct']}%, N-gram {$metrics['ngram_pct']}%, TF-IDF {$metrics['tfidf_pct']}%).",
                        "فقرة مكررة أو شديدة التطابق داخل المخطوطة ({$simPct}% تشابه؛ تطابق حرفي {$metrics['exact_pct']}%، ثلاثي كلمات {$metrics['ngram_pct']}%).",
                        $locA,
                        $locB,
                        $uA['raw'],
                        $uB['raw'],
                        'Remove or synthesize duplicated paragraph content to improve manuscript conciseness.',
                        'يُنصح بحذف الفقرة المكررة أو تلخيصها لتعزيز إحكام النص.'
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Detects duplicate/near-duplicate sentences across distinct locations.
     *
     * @param array<int, array<string, mixed>> $sentenceUnits
     * @param array<string, array<string, float>> $tfidfVectors
     * @param array<string, bool> $flaggedParaPairs
     * @return array<int, array<string, mixed>>
     */
    private function detectSentenceLevelReuse(array $sentenceUnits, array $tfidfVectors, array $flaggedParaPairs): array
    {
        $findings = [];
        $n = min(count($sentenceUnits), 260);
        $reportedPairs = [];
        $gramsById = [];
        $contentSetById = [];
        for ($k = 0; $k < $n; $k++) {
            $gramsById[$k] = array_fill_keys($this->similarity->buildNgrams($sentenceUnits[$k]['raw_tokens'], 3), true);
            $contentSetById[$k] = array_fill_keys($sentenceUnits[$k]['content_tokens'], true);
        }

        for ($i = 0; $i < $n; $i++) {
            $sA = $sentenceUnits[$i];
            $setA = $contentSetById[$i];
            $vecA = $tfidfVectors['s_' . $sA['unit_id']] ?? [];
            for ($j = $i + 1; $j < $n; $j++) {
                $sB = $sentenceUnits[$j];

                $pPairKey = $sA['paragraph_index'] . ':' . $sB['paragraph_index'];
                if ($sA['stream'] === $sB['stream'] && isset($flaggedParaPairs[$pPairKey])) {
                    continue;
                }

                // Fast length ratio & token overlap prefilter before full n-gram/TF-IDF calculation
                $cntA = count($sA['raw_tokens']);
                $cntB = count($sB['raw_tokens']);
                if (max($cntA, $cntB) > (min($cntA, $cntB) * 2.5) && $sA['norm'] !== $sB['norm']) {
                    continue;
                }
                $sharedTok = 0;
                foreach ($sB['content_tokens'] as $tok) {
                    if (isset($setA[$tok])) {
                        $sharedTok++;
                        if ($sharedTok >= 3) {
                            break;
                        }
                    }
                }
                if ($sharedTok < 3 && $sA['norm'] !== $sB['norm']) {
                    continue;
                }

                $vecB = $tfidfVectors['s_' . $sB['unit_id']] ?? [];
                $metrics = $this->similarity->comparePair(
                    $sA['norm'],
                    $sB['norm'],
                    $sA['raw_tokens'],
                    $sB['raw_tokens'],
                    $sA['content_tokens'],
                    $sB['content_tokens'],
                    $vecA,
                    $vecB,
                    null,
                    null,
                    $gramsById[$i],
                    $gramsById[$j]
                );

                $isMatch = $metrics['exact_pct'] >= 98.0
                    || ($metrics['ngram_pct'] >= 74.0 && $metrics['jaccard_pct'] >= 70.0)
                    || $metrics['overall_similarity_pct'] >= 78.0;

                if (!$isMatch) {
                    continue;
                }

                $sig = $sA['norm'] . '|' . $sB['norm'];
                if (isset($reportedPairs[$sig])) {
                    continue;
                }
                $reportedPairs[$sig] = true;

                $isAbsPair = ($sA['section'] === 'abstract' && $sB['section'] !== 'abstract')
                    || ($sB['section'] === 'abstract' && $sA['section'] !== 'abstract');
                $isMethod = ($sA['section'] === 'methods' || $sB['section'] === 'methods') && !$isAbsPair;

                $code = $isAbsPair ? 'abstract_body_duplication' : ($isMethod ? 'repeated_methodology' : 'duplicate_sentence');
                $cat = $isAbsPair ? 'abstract_to_body_reuse' : ($isMethod ? 'methodology_repetition' : 'duplicate_sentences');
                $simPct = $metrics['overall_similarity_pct'];

                $findings[] = $this->makeFinding(
                    $code,
                    $cat,
                    $metrics['exact_pct'] >= 98.0 ? 'review_recommended' : 'advisory',
                    'high',
                    $metrics,
                    $isAbsPair
                        ? "Sentence in Abstract matches sentence in '{$sB['section']}' ({$simPct}% similarity)."
                        : "Duplicate or near-identical sentence detected across two manuscript locations ({$simPct}% similarity).",
                    $isAbsPair
                        ? "جملة في المستخلص مطابقة تقريباً لجملة في قسم ({$sB['section']}) بنسبة {$simPct}%."
                        : "رصد جملة مكررة أو شديدة التطابق في موضعين مختلفين ({$simPct}% تشابه).",
                    ['section' => $sA['section'], 'stream' => $sA['stream'], 'paragraph_index' => $sA['paragraph_index'], 'sentence_index' => $sA['sentence_index']],
                    ['section' => $sB['section'], 'stream' => $sB['stream'], 'paragraph_index' => $sB['paragraph_index'], 'sentence_index' => $sB['sentence_index']],
                    $sA['raw'],
                    $sB['raw'],
                    'Rephrase or remove the redundant sentence where repetition is not intentional.',
                    'يُنصح بإعادة صياغة الجملة المتكررة أو حذف التكرار غير المبرر.'
                );
                if (count($findings) >= 40) {
                    return $findings;
                }
            }
        }

        return $findings;
    }

    /**
     * Checks major manuscript sections (excluding Abstract) for substantial cross-section overlap.
     *
     * @param array<int, array<string, mixed>> $units
     * @return array<int, array<string, mixed>>
     */
    private function detectSectionOverlap(array $units): array
    {
        $bySec = [];
        foreach ($units as $u) {
            $sec = (string) $u['section'];
            if ($sec === 'abstract' || $sec === 'other') {
                continue;
            }
            $bySec[$sec][] = $u;
        }

        $secDocs = [];
        $secTokenMap = [];
        foreach ($bySec as $sec => $items) {
            $rawJoined = implode(' ', array_column($items, 'raw'));
            $norm = $this->similarity->normalizeText($rawJoined);
            $rawTokens = $this->similarity->tokenize($norm, false);
            $contentTokens = $this->similarity->tokenize($norm, true);
            if (count($rawTokens) < 25) {
                continue;
            }
            $secDocs[$sec] = [
                'section' => $sec,
                'first_paragraph' => (int) ($items[0]['paragraph_index'] ?? 0),
                'raw' => mb_substr($rawJoined, 0, 260, 'UTF-8'),
                'norm' => $norm,
                'raw_tokens' => $rawTokens,
                'content_tokens' => $contentTokens !== [] ? $contentTokens : $rawTokens,
            ];
            $secTokenMap[$sec] = $secDocs[$sec]['content_tokens'];
        }

        if (count($secDocs) < 2) {
            return [];
        }

        $secTfidf = $this->similarity->buildTfIdfVectors($secTokenMap);
        $keys = array_keys($secDocs);
        $findings = [];

        for ($i = 0; $i < count($keys); $i++) {
            for ($j = $i + 1; $j < count($keys); $j++) {
                $kA = $keys[$i];
                $kB = $keys[$j];
                $dA = $secDocs[$kA];
                $dB = $secDocs[$kB];

                $metrics = $this->similarity->comparePair(
                    $dA['norm'],
                    $dB['norm'],
                    $dA['raw_tokens'],
                    $dB['raw_tokens'],
                    $dA['content_tokens'],
                    $dB['content_tokens'],
                    $secTfidf[$kA] ?? [],
                    $secTfidf[$kB] ?? []
                );

                // Substantial textual overlap threshold for whole sections
                if ($metrics['ngram_pct'] >= 32.0 || $metrics['overall_similarity_pct'] >= 46.0) {
                    $simPct = $metrics['overall_similarity_pct'];
                    $findings[] = $this->makeFinding(
                        'overlapping_sections',
                        'section_overlap',
                        $simPct >= 62.0 ? 'review_recommended' : 'advisory',
                        'high',
                        $metrics,
                        "Substantial textual overlap ({$simPct}%) detected between section '{$kA}' and section '{$kB}' (N-gram {$metrics['ngram_pct']}%, Jaccard {$metrics['jaccard_pct']}%).",
                        "تداخل نصي جوهري ({$simPct}%) بين قسم ({$kA}) وقسم ({$kB}) في المخطوطة.",
                        ['section' => $kA, 'stream' => 'body', 'paragraph_index' => $dA['first_paragraph'], 'sentence_index' => null],
                        ['section' => $kB, 'stream' => 'body', 'paragraph_index' => $dB['first_paragraph'], 'sentence_index' => null],
                        $dA['raw'],
                        $dB['raw'],
                        "Review '{$kA}' and '{$kB}' to eliminate cross-section verbatim repetition while retaining required technical consistency.",
                        "يُنصح بمراجعة القسمين لتفادي إعادة السرد النصي المتطابق بينهما."
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Detects unusually frequent repeated multi-word phrases / templates across distinct paragraphs.
     *
     * @param array<int, array<string, mixed>> $units
     * @return array<int, array<string, mixed>>
     */
    private function detectUnusualRepetition(array $units): array
    {
        if (count($units) < 2) {
            return [];
        }

        $phraseLocations = [];
        foreach ($units as $u) {
            $tokens = $u['raw_tokens'];
            $n = count($tokens);
            $seenHere = [];
            // Look for 6-word repeated templates (falling back to 5-word if needed)
            $gramLen = $n >= 6 ? 6 : 5;
            if ($n < $gramLen) {
                continue;
            }
            for ($i = 0; $i <= $n - $gramLen; $i++) {
                $gram = implode(' ', array_slice($tokens, $i, $gramLen));
                if (isset($seenHere[$gram])) {
                    continue;
                }
                $seenHere[$gram] = true;
                $phraseLocations[$gram][] = [
                    'section' => $u['section'],
                    'stream' => $u['stream'],
                    'paragraph_index' => $u['paragraph_index'],
                    'excerpt' => mb_substr($u['raw'], 0, 140, 'UTF-8'),
                ];
            }
        }

        $findings = [];
        $coveredTokens = [];
        arsort($phraseLocations);
        foreach ($phraseLocations as $phrase => $locs) {
            if (count($locs) < 3) {
                continue;
            }
            // Deduplicate sliding window neighbors (if >= 75% of words overlap an already-reported phrase)
            $pWords = explode(' ', (string) $phrase);
            $alreadyCovered = false;
            foreach ($coveredTokens as $cw) {
                if (count(array_intersect($pWords, $cw)) >= count($pWords) - 1) {
                    $alreadyCovered = true;
                    break;
                }
            }
            if ($alreadyCovered) {
                continue;
            }
            $coveredTokens[] = $pWords;

            $first = $locs[0];
            $last = $locs[count($locs) - 1];
            $repCount = count($locs);
            $metrics = [
                'exact_pct' => 100.0,
                'ngram_pct' => 100.0,
                'tfidf_pct' => 100.0,
                'jaccard_pct' => 100.0,
                'semantic_pct' => null,
                'overall_similarity_pct' => 100.0,
                'shared_phrases' => [$phrase],
            ];

            $findings[] = $this->makeFinding(
                'unusual_textual_repetition',
                'unusual_repetition',
                'advisory',
                'high',
                $metrics,
                "Unusually frequent verbatim phrase repetition ({$repCount} paragraphs) detected: \"{$phrase}\".",
                "تكرار لفظي غير معتاد لنفس العبارة في {$repCount} فقرات مختلفة: \"{$phrase}\".",
                ['section' => $first['section'], 'stream' => $first['stream'], 'paragraph_index' => $first['paragraph_index'], 'sentence_index' => null],
                ['section' => $last['section'], 'stream' => $last['stream'], 'paragraph_index' => $last['paragraph_index'], 'sentence_index' => null],
                $first['excerpt'],
                $last['excerpt'],
                'Vary phrasing where repeated boilerplate weakens manuscript readability.',
                'يُنصح بتنويع الصياغة لتفادي التكرار اللفظي المتكرر.'
            );

            if (count($findings) >= 8) {
                break;
            }
        }

        return $findings;
    }

    /**
     * Compares the current manuscript against an optional second/previous manuscript version.
     *
     * @param array<int, array<string, mixed>> $currentUnits
     * @param array<int, array<string, mixed>> $versionUnits
     * @param array<string, array<string, float>> $tfidfVectors
     * @param array<string, float[]> $embeddings
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function compareManuscriptVersions(
        array $currentUnits,
        array $versionUnits,
        array $tfidfVectors,
        array $embeddings,
        array $options
    ): array {
        if ($currentUnits === [] || $versionUnits === []) {
            return [
                'compared' => false,
                'version_label' => '',
                'document_similarity_pct' => 0.0,
                'methods' => [],
                'retained_paragraphs_count' => 0,
                'matched_segments' => [],
            ];
        }

        $curFullRaw = implode(' ', array_column($currentUnits, 'raw'));
        $verFullRaw = implode(' ', array_column($versionUnits, 'raw'));
        $curNorm = $this->similarity->normalizeText($curFullRaw);
        $verNorm = $this->similarity->normalizeText($verFullRaw);
        $curRawTok = $this->similarity->tokenize($curNorm, false);
        $verRawTok = $this->similarity->tokenize($verNorm, false);
        $curContTok = $this->similarity->tokenize($curNorm, true);
        $verContTok = $this->similarity->tokenize($verNorm, true);
        $docTfidf = $this->similarity->buildTfIdfVectors(['cur' => $curContTok, 'ver' => $verContTok]);

        $docMetrics = $this->similarity->comparePair(
            $curNorm,
            $verNorm,
            $curRawTok,
            $verRawTok,
            $curContTok,
            $verContTok,
            $docTfidf['cur'] ?? [],
            $docTfidf['ver'] ?? []
        );

        $matchedSegments = [];
        $retained = 0;
        foreach ($currentUnits as $cu) {
            $bestScore = 0.0;
            $bestMatch = null;
            $bestMetrics = null;
            foreach ($versionUnits as $vu) {
                $metrics = $this->similarity->comparePair(
                    $cu['norm'],
                    $vu['norm'],
                    $cu['raw_tokens'],
                    $vu['raw_tokens'],
                    $cu['content_tokens'],
                    $vu['content_tokens'],
                    $tfidfVectors['p_' . $cu['unit_id']] ?? [],
                    $tfidfVectors['v_' . $vu['unit_id']] ?? [],
                    $embeddings['p_' . $cu['unit_id']] ?? null,
                    $embeddings['v_' . $vu['unit_id']] ?? null
                );
                if ($metrics['overall_similarity_pct'] > $bestScore) {
                    $bestScore = $metrics['overall_similarity_pct'];
                    $bestMatch = $vu;
                    $bestMetrics = $metrics;
                }
            }
            if ($bestMatch !== null && $bestMetrics !== null && $bestScore >= 55.0) {
                $retained++;
                if (count($matchedSegments) < 25) {
                    $matchedSegments[] = [
                        'metrics' => $bestMetrics,
                        'current_location' => ['section' => $cu['section'], 'stream' => 'current_version', 'paragraph_index' => $cu['paragraph_index'], 'sentence_index' => null],
                        'version_location' => ['section' => $bestMatch['section'], 'stream' => 'comparison_version', 'paragraph_index' => $bestMatch['paragraph_index'], 'sentence_index' => null],
                        'current_excerpt' => mb_substr($cu['raw'], 0, 220, 'UTF-8'),
                        'version_excerpt' => mb_substr($bestMatch['raw'], 0, 220, 'UTF-8'),
                    ];
                }
            }
        }

        return [
            'compared' => true,
            'version_label' => (string) ($options['comparison_version_label'] ?? 'Comparison Version'),
            'document_similarity_pct' => $docMetrics['overall_similarity_pct'],
            'methods' => $docMetrics,
            'current_paragraphs_count' => count($currentUnits),
            'comparison_paragraphs_count' => count($versionUnits),
            'retained_paragraphs_count' => $retained,
            'matched_segments' => $matchedSegments,
        ];
    }

    /**
     * Loads optional comparison manuscript version units strictly from local user-provided input.
     *
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    private function loadComparisonVersionUnits(array $options): array
    {
        $paras = [];
        if (isset($options['comparison_version_paragraphs']) && is_array($options['comparison_version_paragraphs'])) {
            foreach ($options['comparison_version_paragraphs'] as $p) {
                $txt = is_array($p) ? trim((string) ($p['text'] ?? '')) : trim((string) $p);
                if ($txt !== '') {
                    $paras[] = array_merge([
                        'style' => '',
                        'list_index' => null,
                        'num_id' => null,
                        'is_heading' => false,
                        'in_table' => false,
                    ], is_array($p) ? $p : [], ['text' => $txt]);
                }
            }
        } elseif (!empty($options['comparison_version_file']) && is_string($options['comparison_version_file']) && is_file($options['comparison_version_file'])) {
            $ext = (new DocumentExtractor())->extract($options['comparison_version_file']);
            $paras = is_array($ext['paragraphs'] ?? null) ? $ext['paragraphs'] : [];
        } elseif (!empty($options['comparison_version_text']) && is_string($options['comparison_version_text'])) {
            $lines = preg_split('/\r\n|\r|\n/', $options['comparison_version_text']) ?: [];
            foreach ($lines as $l) {
                if (trim($l) !== '') {
                    $paras[] = [
                        'text' => trim($l),
                        'style' => '',
                        'list_index' => null,
                        'num_id' => null,
                        'is_heading' => false,
                        'in_table' => false,
                    ];
                }
            }
        }

        if ($paras === []) {
            return [];
        }

        $parsed = (new ReferenceParser())->parse($paras);
        $body = $parsed['body_paragraph_items'] ?? [];
        if ($body === []) {
            $body = $paras;
        }
        return $this->prepareParagraphUnits($body, $parsed['post_reference_items'] ?? []);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveEmbeddingClient(array $options): ?LocalLlmClient
    {
        if (isset($options['local_llm_client']) && $options['local_llm_client'] instanceof LocalLlmClient) {
            return $options['local_llm_client']->isConfigured() ? $options['local_llm_client'] : null;
        }
        $url = trim((string) ($options['local_llm_url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $client = new LocalLlmClient(
            $url,
            trim((string) ($options['local_embedding_model'] ?? ($options['local_llm_model'] ?? ''))),
            6,
            isset($options['local_llm_transport']) && is_callable($options['local_llm_transport']) ? $options['local_llm_transport'] : null
        );
        return $client->isConfigured() ? $client : null;
    }

    /**
     * @param array<string, mixed> $similarityMetrics
     * @param array<string, mixed> $sourceLoc
     * @param array<string, mixed> $matchedLoc
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        array $similarityMetrics,
        string $messageEn,
        string $messageAr,
        array $sourceLoc,
        array $matchedLoc,
        string $sourceExcerpt,
        string $matchedExcerpt,
        string $actionEn,
        string $actionAr
    ): array {
        return [
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'similarity' => $similarityMetrics,
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'source_location' => $sourceLoc,
            'matched_location' => $matchedLoc,
            'source_excerpt' => mb_substr($sourceExcerpt, 0, 260, 'UTF-8'),
            'matched_excerpt' => mb_substr($matchedExcerpt, 0, 260, 'UTF-8'),
            'shared_phrases' => $similarityMetrics['shared_phrases'] ?? [],
            'suggested_action_en' => $actionEn,
            'suggested_action_ar' => $actionAr,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function disabledReport(): array
    {
        return [
            'enabled' => false,
            'status' => 'disabled',
            'methods_used' => [],
            'local_semantic_embeddings_used' => false,
            'editorial_disclaimer_en' => 'Internal similarity checks do not label self-overlap as plagiarism.',
            'editorial_disclaimer_ar' => 'فحوصات التشابه الداخلي لا تصنف التكرار الداخلي كانتحال.',
            'findings' => [],
            'version_comparison' => ['compared' => false, 'matched_segments' => []],
            'summary' => [
                'repeated_paragraphs_count' => 0,
                'duplicate_sentences_count' => 0,
                'overlapping_sections_count' => 0,
                'abstract_duplication_count' => 0,
                'repeated_methodology_count' => 0,
                'unusual_repetition_count' => 0,
                'version_overlap_count' => 0,
                'total_findings_count' => 0,
                'internal_originality_score' => 100,
            ],
        ];
    }
}
