<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\TextReuse;

use APP\plugins\generic\referenceChecker\services\LocalLlmClient;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Bilingual (Arabic & English) multi-method text similarity engine for internal
 * manuscript overlap and version comparison. Strictly in-memory; never indexes
 * or downloads external copyrighted publications.
 */
class TextSimilarityEngine
{
    /** @var array<string, true> */
    private const EN_STOPWORDS = [
        'the' => true, 'and' => true, 'for' => true, 'that' => true, 'with' => true,
        'this' => true, 'from' => true, 'are' => true, 'was' => true, 'were' => true,
        'been' => true, 'have' => true, 'has' => true, 'had' => true, 'into' => true,
        'using' => true, 'used' => true, 'between' => true, 'among' => true, 'their' => true,
        'than' => true, 'then' => true, 'such' => true, 'also' => true, 'both' => true,
        'each' => true, 'which' => true, 'while' => true, 'where' => true, 'when' => true,
        'all' => true, 'not' => true, 'but' => true, 'can' => true, 'may' => true,
        'our' => true, 'these' => true, 'those' => true, 'other' => true, 'more' => true,
        'most' => true, 'very' => true, 'well' => true, 'only' => true, 'over' => true,
    ];

    /** @var array<string, true> */
    private const AR_STOPWORDS = [
        'في' => true, 'من' => true, 'على' => true, 'الي' => true, 'عن' => true,
        'مع' => true, 'ان' => true, 'انه' => true, 'انها' => true, 'التي' => true,
        'الذي' => true, 'الذين' => true, 'هذا' => true, 'هذه' => true, 'ذلك' => true,
        'تلك' => true, 'هؤلاء' => true, 'كان' => true, 'كانت' => true, 'يكون' => true,
        'تم' => true, 'قد' => true, 'لقد' => true, 'كما' => true, 'حيث' => true,
        'بين' => true, 'خلال' => true, 'بعد' => true, 'قبل' => true, 'عند' => true,
        'او' => true, 'ثم' => true, 'فان' => true, 'لكن' => true, 'غير' => true,
        'كل' => true, 'بعض' => true, 'عبر' => true, 'نحو' => true, 'ضمن' => true,
        'حول' => true, 'وفقا' => true, 'لدي' => true, 'بشكل' => true, 'ايضا' => true,
    ];

    public function normalizeText(string $text): string
    {
        return TextNormalizer::normalizeForComparison($text);
    }

    /**
     * Tokenizes normalized Arabic & English text.
     *
     * @return string[]
     */
    public function tokenize(string $normalizedText, bool $stripStopwords = false): array
    {
        if ($normalizedText === '') {
            return [];
        }
        $raw = preg_split('/\s+/u', $normalizedText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($raw as $tok) {
            if (mb_strlen($tok, 'UTF-8') < 2 && !ctype_digit($tok)) {
                continue;
            }
            if ($stripStopwords) {
                if (isset(self::EN_STOPWORDS[$tok]) || isset(self::AR_STOPWORDS[$tok])) {
                    continue;
                }
            }
            $out[] = $tok;
        }
        return $out;
    }

    /**
     * Generates normalized word n-grams.
     *
     * @param string[] $tokens
     * @return string[]
     */
    public function buildNgrams(array $tokens, int $n = 3): array
    {
        $cnt = count($tokens);
        if ($cnt === 0) {
            return [];
        }
        if ($cnt < $n) {
            return $cnt >= 2 ? [implode(' ', $tokens)] : [];
        }
        $grams = [];
        for ($i = 0; $i <= $cnt - $n; $i++) {
            $grams[] = implode(' ', array_slice($tokens, $i, $n));
        }
        return $grams;
    }

    /**
     * Builds local TF-IDF sparse vectors strictly across the provided in-memory document units.
     *
     * @param array<int|string, string[]> $tokenSetsByUnit
     * @return array<int|string, array<string, float>>
     */
    public function buildTfIdfVectors(array $tokenSetsByUnit): array
    {
        $nDocs = count($tokenSetsByUnit);
        if ($nDocs === 0) {
            return [];
        }

        $df = [];
        $tfs = [];
        foreach ($tokenSetsByUnit as $key => $tokens) {
            if ($tokens === []) {
                $tfs[$key] = [];
                continue;
            }
            $counts = array_count_values($tokens);
            $len = (float) count($tokens);
            $tfMap = [];
            foreach ($counts as $term => $c) {
                $tfMap[(string) $term] = $c / $len;
                $df[(string) $term] = ($df[(string) $term] ?? 0) + 1;
            }
            $tfs[$key] = $tfMap;
        }

        $vectors = [];
        foreach ($tfs as $key => $tfMap) {
            $vec = [];
            foreach ($tfMap as $term => $tf) {
                $idf = log(($nDocs + 1.0) / (($df[$term] ?? 1) + 1.0)) + 1.0;
                $vec[$term] = $tf * $idf;
            }
            $vectors[$key] = $vec;
        }

        return $vectors;
    }

    /**
     * @param array<string, float> $vecA
     * @param array<string, float> $vecB
     */
    public function sparseCosineSimilarity(array $vecA, array $vecB): float
    {
        if ($vecA === [] || $vecB === []) {
            return 0.0;
        }
        if (count($vecA) > count($vecB)) {
            $tmp = $vecA;
            $vecA = $vecB;
            $vecB = $tmp;
        }
        $dot = 0.0;
        foreach ($vecA as $term => $valA) {
            if (isset($vecB[$term])) {
                $dot += $valA * $vecB[$term];
            }
        }
        if ($dot <= 0.0) {
            return 0.0;
        }
        $normA = 0.0;
        foreach ($vecA as $v) {
            $normA += $v * $v;
        }
        $normB = 0.0;
        foreach ($vecB as $v) {
            $normB += $v * $v;
        }
        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }
        return max(0.0, min(1.0, $dot / (sqrt($normA) * sqrt($normB))));
    }

    /**
     * @param string[] $a
     * @param string[] $b
     */
    public function jaccardSimilarity(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $setA = array_values(array_unique($a));
        $setB = array_values(array_unique($b));
        $inter = count(array_intersect($setA, $setB));
        $union = count(array_unique(array_merge($setA, $setB)));
        return $union > 0 ? ($inter / $union) : 0.0;
    }

    /**
     * @param string[] $tokensA
     * @param string[] $tokensB
     * @param ?array<string, true> $preGramsA
     * @param ?array<string, true> $preGramsB
     */
    public function ngramSimilarity(array $tokensA, array $tokensB, int $n = 3, ?array $preGramsA = null, ?array $preGramsB = null): float
    {
        $minLen = min(count($tokensA), count($tokensB));
        if ($minLen < 2) {
            return 0.0;
        }
        $useN = $minLen < $n ? 2 : $n;
        $gramsA = ($useN === $n && $preGramsA !== null)
            ? array_keys($preGramsA)
            : array_values(array_unique($this->buildNgrams($tokensA, $useN)));
        $gramsB = ($useN === $n && $preGramsB !== null)
            ? array_keys($preGramsB)
            : array_values(array_unique($this->buildNgrams($tokensB, $useN)));
        if ($gramsA === [] || $gramsB === []) {
            return 0.0;
        }
        $inter = count(array_intersect($gramsA, $gramsB));
        if ($inter === 0) {
            return 0.0;
        }
        $minSet = min(count($gramsA), count($gramsB));
        $union = count($gramsA) + count($gramsB) - $inter;
        $jaccard = $union > 0 ? ($inter / $union) : 0.0;
        $containment = $minSet > 0 ? ($inter / $minSet) : 0.0;

        // Blend Jaccard (0.55) + Containment (0.45) so embedded verbatim chunks in longer blocks register clearly
        return max(0.0, min(1.0, (0.55 * $jaccard) + (0.45 * $containment)));
    }

    public function exactMatchScore(string $normA, string $normB): float
    {
        if ($normA === '' || $normB === '') {
            return 0.0;
        }
        if ($normA === $normB) {
            return 1.0;
        }
        $lenA = mb_strlen($normA, 'UTF-8');
        $lenB = mb_strlen($normB, 'UTF-8');
        $shorter = $lenA <= $lenB ? $normA : $normB;
        $longer = $lenA <= $lenB ? $normB : $normA;
        $sLen = mb_strlen($shorter, 'UTF-8');
        if ($sLen >= 45 && str_contains($longer, $shorter)) {
            return round($sLen / max(1, mb_strlen($longer, 'UTF-8')), 4);
        }
        return 0.0;
    }

    /**
     * Computes full multi-method similarity breakdown for a text pair.
     *
     * @param string[] $rawTokensA
     * @param string[] $rawTokensB
     * @param string[] $contentTokensA
     * @param string[] $contentTokensB
     * @param array<string, float> $tfidfA
     * @param array<string, float> $tfidfB
     * @param float[]|null $embA
     * @param float[]|null $embB
     * @return array{
     *     exact_pct: float,
     *     ngram_pct: float,
     *     tfidf_pct: float,
     *     jaccard_pct: float,
     *     semantic_pct: ?float,
     *     overall_similarity_pct: float,
     *     shared_phrases: string[]
     * }
     */
    public function comparePair(
        string $normA,
        string $normB,
        array $rawTokensA,
        array $rawTokensB,
        array $contentTokensA,
        array $contentTokensB,
        array $tfidfA,
        array $tfidfB,
        ?array $embA = null,
        ?array $embB = null,
        ?array $preGramsA = null,
        ?array $preGramsB = null
    ): array {
        $exact = $this->exactMatchScore($normA, $normB);
        $ngram = $this->ngramSimilarity($rawTokensA, $rawTokensB, 3, $preGramsA, $preGramsB);
        $tfidf = $this->sparseCosineSimilarity($tfidfA, $tfidfB);
        $jaccard = $this->jaccardSimilarity($contentTokensA, $contentTokensB);

        $semantic = null;
        if (is_array($embA) && is_array($embB) && $embA !== [] && $embB !== []) {
            $semantic = LocalLlmClient::cosineSimilarity($embA, $embB);
        }

        if ($exact >= 0.999) {
            $overall = 1.0;
        } elseif ($semantic !== null) {
            $overall = (0.30 * $ngram) + (0.25 * $tfidf) + (0.20 * $jaccard) + (0.25 * $semantic);
        } else {
            $overall = (0.40 * $ngram) + (0.35 * $tfidf) + (0.25 * $jaccard);
        }
        $overall = max($exact, min(1.0, $overall));

        $gramsListA = $preGramsA !== null ? array_keys($preGramsA) : array_values(array_unique($this->buildNgrams($rawTokensA, 3)));
        $gramsListB = $preGramsB !== null ? array_keys($preGramsB) : array_values(array_unique($this->buildNgrams($rawTokensB, 3)));
        $shared = array_slice(array_values(array_intersect($gramsListA, $gramsListB)), 0, 5);

        return [
            'exact_pct' => round($exact * 100.0, 1),
            'ngram_pct' => round($ngram * 100.0, 1),
            'tfidf_pct' => round($tfidf * 100.0, 1),
            'jaccard_pct' => round($jaccard * 100.0, 1),
            'semantic_pct' => $semantic !== null ? round($semantic * 100.0, 1) : null,
            'overall_similarity_pct' => round($overall * 100.0, 1),
            'shared_phrases' => $shared,
        ];
    }
}
