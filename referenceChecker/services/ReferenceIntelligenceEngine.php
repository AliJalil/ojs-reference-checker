<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

/**
 * Advanced Reference Intelligence Engine.
 *
 * Provides source reliability weighting, multi-source consensus & conflict detection,
 * 8-field bibliographic comparison (title, authors, year, journal, volume, issue, pages, DOI),
 * DOI hijacking/duplication diagnostics, automated metadata recovery, before-and-after
 * suggested corrections (strictly requiring editorial approval), editorial notices
 * (retractions, corrections, errata, expressions of concern), and verification provenance.
 */
class ReferenceIntelligenceEngine
{
    /** @var array<string, float> */
    private const SOURCE_WEIGHTS = [
        'Crossref DOI' => 0.95,
        'Crossref' => 0.93,
        'DataCite DOI' => 0.92,
        'DataCite' => 0.90,
        'Europe PMC (PMID)' => 0.91,
        'Europe PMC' => 0.90,
        'DOAJ' => 0.88,
        'OpenAlex (PMID)' => 0.88,
        'OpenAlex (arXiv)' => 0.87,
        'OpenAlex' => 0.86,
        'DBLP' => 0.86,
        'arXiv' => 0.85,
        'Journal / OJS Metadata' => 0.82,
        'Semantic Scholar' => 0.80,
        'OpenAIRE' => 0.78,
        'Open Library' => 0.76,
        'Google Books' => 0.72,
        'DOI.org Handle' => 0.65,
    ];

    public function getSourceWeight(string $sourceLabel): float
    {
        return self::SOURCE_WEIGHTS[$sourceLabel] ?? 0.75;
    }

    /**
     * Synthesizes a multi-source consensus record, corroboration list, and inter-source conflicts
     * from all provider candidates retrieved for a reference.
     *
     * @param array<string, mixed> $ref
     * @param array<int, array{source: string, candidate: array<string, mixed>, eval: array<string, mixed>}> $evaluatedCandidates
     * @return array{
     *     primary_source: ?string,
     *     primary_candidate: ?array<string, mixed>,
     *     primary_eval: ?array<string, mixed>,
     *     corroborating_sources: string[],
     *     conflicting_sources: array<int, array{source: string, field: string, primary_value: string, other_value: string}>,
     *     reliability_weight: float,
     *     corroboration_bonus: float,
     *     editorial_notices: array<string, mixed>
     * }
     */
    public function synthesizeConsensus(array $ref, array $evaluatedCandidates): array
    {
        if ($evaluatedCandidates === []) {
            return [
                'primary_source' => null,
                'primary_candidate' => null,
                'primary_eval' => null,
                'corroborating_sources' => [],
                'conflicting_sources' => [],
                'reliability_weight' => 0.0,
                'corroboration_bonus' => 0.0,
                'editorial_notices' => $this->emptyEditorialNotices(),
            ];
        }

        // Rank by match score blended with source reliability weight
        usort($evaluatedCandidates, function (array $a, array $b): int {
            $wA = $this->getSourceWeight($a['source']);
            $wB = $this->getSourceWeight($b['source']);
            $rankA = ((float) ($a['eval']['score'] ?? 0.0) * 0.88) + ($wA * 0.12);
            $rankB = ((float) ($b['eval']['score'] ?? 0.0) * 0.88) + ($wB * 0.12);
            return $rankB <=> $rankA;
        });

        $primary = $evaluatedCandidates[0];
        $primarySource = $primary['source'];
        $primaryCand = $primary['candidate'];
        $primaryEval = $primary['eval'];
        $primaryWeight = $this->getSourceWeight($primarySource);
        $primaryTitle = (string) ($primaryCand['title'] ?? '');
        $primaryDoi = strtolower((string) ($primaryCand['doi'] ?? ''));

        $corroborating = [$primarySource];
        $conflicts = [];
        $allNotices = [];
        $isRetracted = !empty($primaryCand['is_retracted']);
        $hasCorrection = !empty($primaryCand['has_correction']);
        $hasErratum = !empty($primaryCand['has_erratum']);
        $hasEoc = !empty($primaryCand['has_expression_of_concern']);
        if (!empty($primaryCand['notices']) && is_array($primaryCand['notices'])) {
            $allNotices = array_merge($allNotices, $primaryCand['notices']);
        }

        // Inspect all other candidates to corroborate or detect inter-source conflicts & fill missing fields
        foreach (array_slice($evaluatedCandidates, 1) as $other) {
            $oSource = $other['source'];
            $oCand = $other['candidate'];
            $oTitle = (string) ($oCand['title'] ?? '');
            $oDoi = strtolower((string) ($oCand['doi'] ?? ''));

            $sameDoi = $primaryDoi !== '' && $oDoi !== '' && $primaryDoi === $oDoi;
            $titleSim = ($primaryTitle !== '' && $oTitle !== '')
                ? TextNormalizer::similarityScore($primaryTitle, $oTitle)
                : 0.0;

            if (!$sameDoi && $titleSim < 0.72) {
                continue;
            }

            if (!in_array($oSource, $corroborating, true)) {
                $corroborating[] = $oSource;
            }

            // Aggregate editorial notices across all corroborating providers
            if (!empty($oCand['is_retracted'])) {
                $isRetracted = true;
            }
            if (!empty($oCand['has_correction'])) {
                $hasCorrection = true;
            }
            if (!empty($oCand['has_erratum'])) {
                $hasErratum = true;
            }
            if (!empty($oCand['has_expression_of_concern'])) {
                $hasEoc = true;
            }
            if (!empty($oCand['notices']) && is_array($oCand['notices'])) {
                $allNotices = array_merge($allNotices, $oCand['notices']);
            }

            // Detect inter-source metadata conflicts on the same matched work
            if (
                isset($primaryCand['year'], $oCand['year'])
                && is_numeric($primaryCand['year']) && is_numeric($oCand['year'])
                && abs((int) $primaryCand['year'] - (int) $oCand['year']) > 1
            ) {
                $conflicts[] = [
                    'source' => $oSource,
                    'field' => 'year',
                    'primary_value' => (string) $primaryCand['year'],
                    'other_value' => (string) $oCand['year'],
                ];
            }
            if ($primaryDoi !== '' && $oDoi !== '' && $primaryDoi !== $oDoi) {
                $conflicts[] = [
                    'source' => $oSource,
                    'field' => 'doi',
                    'primary_value' => $primaryDoi,
                    'other_value' => $oDoi,
                ];
            }

            // Fill any blank bibliographic fields on primary candidate from corroborating provider
            foreach (['doi', 'venue', 'volume', 'issue', 'pages', 'year', 'url'] as $field) {
                if (empty($primaryCand[$field]) && !empty($oCand[$field])) {
                    $primaryCand[$field] = $oCand[$field];
                }
            }
            if (empty($primaryCand['authors']) && !empty($oCand['authors'])) {
                $primaryCand['authors'] = $oCand['authors'];
            }
        }

        $primaryCand['is_retracted'] = $isRetracted;
        $primaryCand['has_correction'] = $hasCorrection;
        $primaryCand['has_erratum'] = $hasErratum;
        $primaryCand['has_expression_of_concern'] = $hasEoc;

        // Deduplicate notices
        $uniqueNotices = [];
        $seenNotices = [];
        foreach ($allNotices as $n) {
            if (!is_array($n)) {
                continue;
            }
            $nk = ($n['type'] ?? '') . ':' . ($n['source'] ?? '') . ':' . ($n['detail'] ?? '');
            if (!isset($seenNotices[$nk])) {
                $seenNotices[$nk] = true;
                $uniqueNotices[] = $n;
            }
        }

        $corroborationBonus = count($corroborating) >= 2
            ? min(0.08, 0.04 * (count($corroborating) - 1))
            : 0.0;

        return [
            'primary_source' => $primarySource,
            'primary_candidate' => $primaryCand,
            'primary_eval' => $primaryEval,
            'corroborating_sources' => $corroborating,
            'conflicting_sources' => $conflicts,
            'reliability_weight' => $primaryWeight,
            'corroboration_bonus' => $corroborationBonus,
            'editorial_notices' => [
                'is_retracted' => $isRetracted,
                'has_correction' => $hasCorrection,
                'has_erratum' => $hasErratum,
                'has_expression_of_concern' => $hasEoc,
                'notices' => $uniqueNotices,
            ],
        ];
    }

    /**
     * Performs field-level comparison across title, authors, year, journal, volume, issue, pages, and DOI.
     *
     * @param array<string, mixed> $ref
     * @param array<string, mixed>|null $official
     * @param array<string, mixed>|null $eval
     * @return array<string, array{parsed: mixed, official: mixed, status: string, confidence: float, detail: string}>
     */
    public function compareFields(
        array $ref,
        ?array $official,
        ?array $eval,
        float $sourceWeight,
        int $corroborationCount
    ): array {
        $trustFactor = $sourceWeight > 0 ? min(1.0, $sourceWeight + min(0.05, max(0, $corroborationCount - 1) * 0.03)) : 0.0;

        $fields = [];

        // 1. Title
        $pTitle = trim((string) ($ref['title'] ?? ''));
        $oTitle = trim((string) ($official['title'] ?? ''));
        if ($oTitle === '') {
            $fields['title'] = $this->fieldResult($pTitle !== '' ? $pTitle : null, null, $pTitle !== '' ? 'missing_in_source' : 'not_compared', 0.0, 'Official title unavailable.');
        } elseif ($pTitle === '') {
            $fields['title'] = $this->fieldResult(null, $oTitle, 'missing_in_reference', round($trustFactor * 0.9, 3), 'Title missing in parsed reference.');
        } else {
            $tScore = isset($eval['title_score']) ? (float) $eval['title_score'] : TextNormalizer::similarityScore($pTitle, $oTitle);
            $st = $tScore >= 0.80 ? 'match' : ($tScore >= 0.45 ? 'partial' : 'mismatch');
            $fields['title'] = $this->fieldResult($pTitle, $oTitle, $st, round($tScore * $trustFactor, 3), 'Title similarity ' . (int) round($tScore * 100) . '%.');
        }

        // 2. Authors
        $pAuthors = is_array($ref['authors'] ?? null) ? $ref['authors'] : [];
        $pSurnames = is_array($ref['author_surnames'] ?? null) ? $ref['author_surnames'] : [];
        $oAuthors = is_array($official['authors'] ?? null) ? $official['authors'] : [];
        $pAuthorStr = $pAuthors !== [] ? implode('; ', array_slice($pAuthors, 0, 5)) : ($pSurnames !== [] ? implode(', ', $pSurnames) : null);
        $oAuthorStr = $oAuthors !== [] ? implode('; ', array_slice($oAuthors, 0, 5)) : null;
        if ($oAuthorStr === null) {
            $fields['authors'] = $this->fieldResult($pAuthorStr, null, $pAuthorStr !== null ? 'missing_in_source' : 'not_compared', 0.0, 'Official authors unavailable.');
        } elseif ($pAuthorStr === null) {
            $fields['authors'] = $this->fieldResult(null, $oAuthorStr, 'missing_in_reference', round($trustFactor * 0.85, 3), 'Authors missing in parsed reference.');
        } else {
            $aScore = isset($eval['author_score']) ? (float) $eval['author_score'] : 0.0;
            $st = $aScore >= 0.70 ? 'match' : ($aScore >= 0.35 ? 'partial' : 'mismatch');
            $fields['authors'] = $this->fieldResult($pAuthorStr, $oAuthorStr, $st, round($aScore * $trustFactor, 3), 'Author surname overlap ' . (int) round($aScore * 100) . '%.');
        }

        // 3. Publication Year
        $pYear = isset($ref['year']) && is_numeric($ref['year']) ? (int) $ref['year'] : null;
        $oYear = isset($official['year']) && is_numeric($official['year']) ? (int) $official['year'] : null;
        if ($oYear === null) {
            $fields['year'] = $this->fieldResult($pYear, null, $pYear !== null ? 'missing_in_source' : 'not_compared', 0.0, 'Official year unavailable.');
        } elseif ($pYear === null) {
            $fields['year'] = $this->fieldResult(null, $oYear, 'missing_in_reference', round($trustFactor * 0.9, 3), 'Publication year missing in reference.');
        } else {
            $diff = abs($pYear - $oYear);
            $st = $diff === 0 ? 'match' : ($diff === 1 ? 'partial' : 'mismatch');
            $yConf = $diff === 0 ? $trustFactor : ($diff === 1 ? $trustFactor * 0.75 : 0.10);
            $fields['year'] = $this->fieldResult($pYear, $oYear, $st, round($yConf, 3), $diff === 0 ? 'Exact year match.' : "Reference year {$pYear} vs official {$oYear}.");
        }

        // 4. Journal / Venue
        $pJournal = trim((string) ($ref['journal'] ?? $ref['venue'] ?? ''));
        $oJournal = trim((string) ($official['venue'] ?? ''));
        if ($oJournal === '') {
            $fields['journal'] = $this->fieldResult($pJournal !== '' ? $pJournal : null, null, $pJournal !== '' ? 'missing_in_source' : 'not_compared', 0.0, 'Official journal/venue unavailable.');
        } elseif ($pJournal === '') {
            $fields['journal'] = $this->fieldResult(null, $oJournal, 'missing_in_reference', round($trustFactor * 0.85, 3), 'Journal/venue missing in reference.');
        } else {
            $jScore = TextNormalizer::similarityScore($pJournal, $oJournal);
            $jNormP = TextNormalizer::normalizeForComparison($pJournal);
            $jNormO = TextNormalizer::normalizeForComparison($oJournal);
            $contained = ($jNormP !== '' && $jNormO !== '' && (str_contains($jNormP, $jNormO) || str_contains($jNormO, $jNormP)));
            if ($contained && $jScore < 0.75) {
                $jScore = 0.80;
            }
            $st = $jScore >= 0.65 ? 'match' : ($jScore >= 0.35 ? 'partial' : 'mismatch');
            $fields['journal'] = $this->fieldResult($pJournal, $oJournal, $st, round($jScore * $trustFactor, 3), 'Journal similarity ' . (int) round($jScore * 100) . '%.');
        }

        // 5. Volume
        $fields['volume'] = $this->compareScalarField(
            isset($ref['volume']) ? (string) $ref['volume'] : null,
            isset($official['volume']) ? (string) $official['volume'] : null,
            'Volume',
            $trustFactor
        );

        // 6. Issue
        $fields['issue'] = $this->compareScalarField(
            isset($ref['issue']) ? (string) $ref['issue'] : null,
            isset($official['issue']) ? (string) $official['issue'] : null,
            'Issue',
            $trustFactor
        );

        // 7. Pages
        $pPages = isset($ref['pages']) ? $this->normalizePages((string) $ref['pages']) : null;
        $oPages = isset($official['pages']) ? $this->normalizePages((string) $official['pages']) : null;
        $fields['pages'] = $this->comparePagesField($pPages, $oPages, $trustFactor);

        // 8. DOI
        $pDoi = isset($ref['doi']) && is_string($ref['doi']) && $ref['doi'] !== '' ? strtolower(trim($ref['doi'])) : null;
        $oDoi = isset($official['doi']) && is_string($official['doi']) && $official['doi'] !== '' ? strtolower(trim($official['doi'])) : null;
        if ($oDoi === null) {
            $fields['doi'] = $this->fieldResult($pDoi, null, $pDoi !== null ? 'missing_in_source' : 'not_compared', 0.0, 'Official DOI unavailable.');
        } elseif ($pDoi === null) {
            $fields['doi'] = $this->fieldResult(null, $oDoi, 'missing_in_reference', round($trustFactor * 0.95, 3), 'DOI omitted in manuscript; official DOI available.');
        } else {
            $match = $pDoi === $oDoi;
            $fields['doi'] = $this->fieldResult($pDoi, $oDoi, $match ? 'match' : 'mismatch', $match ? round($trustFactor, 3) : 0.0, $match ? 'Exact DOI match.' : "Reference DOI {$pDoi} differs from {$oDoi}.");
        }

        return $fields;
    }

    /**
     * Builds DOI diagnostics covering hijacking indicators, invalid resolution, and duplicated DOI assignments.
     *
     * @param array<string, mixed> $ref
     * @param array<string, array<string, mixed>> $fieldComparison
     * @param array<string, mixed> $eval
     * @return array<string, mixed>
     */
    public function buildDoiDiagnostics(
        array $ref,
        string $resolutionStatus,
        string $reasonCode,
        array $fieldComparison,
        ?array $eval,
        array $duplicatedWith = []
    ): array {
        $doi = isset($ref['doi']) && is_string($ref['doi']) && $ref['doi'] !== '' ? $ref['doi'] : null;
        $indicators = [];

        if ($reasonCode === 'doi_metadata_mismatch') {
            $indicators[] = 'doi_resolves_to_different_title_and_authors';
        }
        if ($doi !== null && ($fieldComparison['journal']['status'] ?? '') === 'mismatch' && ($eval['title_score'] ?? 1.0) < 0.75) {
            $indicators[] = 'doi_registered_to_different_journal';
        }
        if ($doi !== null && ($fieldComparison['year']['status'] ?? '') === 'mismatch' && isset($eval['year_diff']) && abs((int) $eval['year_diff']) > 3) {
            $indicators[] = 'doi_extreme_year_discrepancy';
        }
        if ($duplicatedWith !== []) {
            $indicators[] = 'duplicated_doi_assigned_to_distinct_references';
        }

        return [
            'has_doi' => $doi !== null,
            'doi' => $doi,
            'resolution_status' => $resolutionStatus,
            'is_hijacked_indicator' => $indicators !== [],
            'hijacking_indicators' => array_values(array_unique($indicators)),
            'is_duplicated_doi' => $duplicatedWith !== [],
            'duplicated_with_indices' => array_values(array_unique($duplicatedWith)),
        ];
    }

    /**
     * Recovers missing bibliographic metadata where reliable matches exist and generates
     * before-and-after suggested corrections requiring editorial approval.
     *
     * @param array<string, mixed> $ref
     * @param array<string, mixed>|null $official
     * @param array<string, array<string, mixed>> $fieldComparison
     * @param array<string, mixed> $doiDiagnostics
     * @return array{
     *     recovered_metadata: array<string, mixed>,
     *     suggested_correction: array<string, mixed>
     * }
     */
    public function buildRecoveryAndSuggestion(
        array $ref,
        ?array $official,
        array $fieldComparison,
        string $verificationStatus,
        ?string $matchedSource,
        array $doiDiagnostics,
        array $editorialNotices
    ): array {
        $rawText = trim((string) ($ref['raw_text'] ?? ''));
        $isReliableMatch = $official !== null
            && in_array($verificationStatus, ['verified', 'partial_match'], true)
            && empty($editorialNotices['is_retracted'])
            && empty($doiDiagnostics['is_hijacked_indicator']);

        $titleStatus = (string) ($fieldComparison['title']['status'] ?? 'not_compared');
        $titleConfidence = (float) ($fieldComparison['title']['confidence'] ?? 0.0);
        if ($titleStatus === 'mismatch' || ($verificationStatus === 'partial_match' && $titleConfidence < 0.55)) {
            $isReliableMatch = false;
        }

        $recovered = [];
        $changes = [];

        if ($isReliableMatch) {
            $srcName = (string) ($matchedSource ?? 'academic_database');

            // Recover missing fields cleanly
            $recoveryMap = [
                'doi' => $fieldComparison['doi'] ?? null,
                'year' => $fieldComparison['year'] ?? null,
                'journal' => $fieldComparison['journal'] ?? null,
                'volume' => $fieldComparison['volume'] ?? null,
                'issue' => $fieldComparison['issue'] ?? null,
                'pages' => $fieldComparison['pages'] ?? null,
            ];

            foreach ($recoveryMap as $fKey => $cmp) {
                if (!is_array($cmp)) {
                    continue;
                }
                if ($cmp['status'] === 'missing_in_reference' && $cmp['official'] !== null && $cmp['official'] !== '') {
                    $recovered[$fKey] = $cmp['official'];
                    $changes[] = [
                        'field' => $fKey,
                        'action' => 'added',
                        'before' => null,
                        'after' => $cmp['official'],
                        'confidence' => $cmp['confidence'],
                        'source' => $srcName,
                    ];
                } elseif (
                    $cmp['status'] === 'mismatch'
                    && in_array($fKey, ['year', 'volume', 'issue', 'pages'], true)
                    && $cmp['official'] !== null
                    && $cmp['official'] !== ''
                    && $titleConfidence >= 0.72
                ) {
                    $changes[] = [
                        'field' => $fKey,
                        'action' => 'corrected',
                        'before' => $cmp['parsed'],
                        'after' => $cmp['official'],
                        'confidence' => $cmp['confidence'],
                        'source' => $srcName,
                    ];
                }
            }

            if (empty($ref['authors']) && !empty($official['authors']) && is_array($official['authors'])) {
                $recovered['authors'] = array_slice($official['authors'], 0, 8);
                $changes[] = [
                    'field' => 'authors',
                    'action' => 'added',
                    'before' => null,
                    'after' => implode('; ', $recovered['authors']),
                    'confidence' => (float) ($fieldComparison['authors']['confidence'] ?? 0.8),
                    'source' => $srcName,
                ];
            }

            if (empty($ref['url']) && !empty($official['url'])) {
                $recovered['url'] = (string) $official['url'];
            }
        }

        $suggestedAfter = $rawText;
        if ($changes !== []) {
            $suggestedAfter = $this->formatSuggestedReference($ref, $official ?? [], $changes);
        }

        return [
            'recovered_metadata' => $recovered,
            'suggested_correction' => [
                'has_suggestion' => $changes !== [],
                'before' => $rawText,
                'after' => $suggestedAfter,
                'changes' => $changes,
                'requires_editorial_approval' => true,
                'approval_status' => $changes !== [] ? 'pending_editorial_review' : 'no_changes_needed',
            ],
        ];
    }

    /**
     * Maps verification outcomes into the 4 intelligence states:
     * verified | partially_verified | conflicting | unverifiable
     *
     * Never treats an unavailable API as invalid/conflicting.
     *
     * @param array<string, mixed> $doiDiagnostics
     * @param array<string, mixed> $editorialNotices
     * @param array<int, array<string, mixed>> $interSourceConflicts
     */
    public function determineIntelligenceStatus(
        string $verificationStatus,
        string $reasonCode,
        array $doiDiagnostics,
        array $editorialNotices,
        array $interSourceConflicts,
        array $discrepancies,
        bool $allApisUnavailable
    ): string {
        if ($allApisUnavailable) {
            return 'unverifiable';
        }

        if (
            !empty($editorialNotices['is_retracted'])
            || !empty($editorialNotices['has_expression_of_concern'])
            || !empty($doiDiagnostics['is_hijacked_indicator'])
            || !empty($doiDiagnostics['is_duplicated_doi'])
            || $reasonCode === 'doi_not_found'
            || $reasonCode === 'future_year'
            || $reasonCode === 'malformed_doi'
            || $interSourceConflicts !== []
        ) {
            return 'conflicting';
        }

        if ($verificationStatus === 'verified') {
            $hasSeriousDiscrepancy = false;
            foreach ($discrepancies as $d) {
                if (str_starts_with((string) $d, 'year_mismatch') || $d === 'title_mismatch' || $d === 'author_mismatch') {
                    $hasSeriousDiscrepancy = true;
                    break;
                }
            }
            if ($hasSeriousDiscrepancy || !empty($editorialNotices['has_correction']) || !empty($editorialNotices['has_erratum'])) {
                return 'partially_verified';
            }
            return 'verified';
        }

        if ($verificationStatus === 'partial_match') {
            return 'partially_verified';
        }

        if ($verificationStatus === 'suspicious') {
            return 'conflicting';
        }

        return 'unverifiable';
    }

    /**
     * Formats a clean suggested reference preserving original text structure and applying
     * recovered/corrected fields without mutating the original parsed reference.
     *
     * @param array<string, mixed> $ref
     * @param array<string, mixed> $official
     * @param array<int, array<string, mixed>> $changes
     */
    private function formatSuggestedReference(array $ref, array $official, array $changes): string
    {
        $text = trim((string) ($ref['raw_text'] ?? ''));
        $isAr = (($ref['language'] ?? 'en') === 'ar');

        foreach ($changes as $ch) {
            $field = (string) $ch['field'];
            $action = (string) $ch['action'];
            $before = $ch['before'];
            $after = $ch['after'];

            if ($action === 'corrected' && $before !== null && $before !== '' && $after !== null && $after !== '') {
                $beforeStr = (string) $before;
                $afterStr = (string) $after;
                if ($field === 'year' && preg_match('/\(\s*' . preg_quote($beforeStr, '/') . '\s*\)/u', $text)) {
                    $text = (string) preg_replace('/\(\s*' . preg_quote($beforeStr, '/') . '\s*\)/u', '(' . $afterStr . ')', $text, 1);
                } elseif (str_contains($text, $beforeStr)) {
                    $text = str_replace($beforeStr, $afterStr, $text);
                }
            }
        }

        $appendSegments = [];
        foreach ($changes as $ch) {
            if ($ch['action'] !== 'added') {
                continue;
            }
            $field = (string) $ch['field'];
            $val = (string) $ch['after'];
            if ($field === 'journal' && $val !== '' && stripos($text, $val) === false) {
                $appendSegments[] = $val;
            } elseif ($field === 'volume' && $val !== '') {
                $appendSegments[] = ($isAr ? 'المجلد ' : 'Vol. ') . $val;
            } elseif ($field === 'issue' && $val !== '') {
                $appendSegments[] = ($isAr ? 'العدد ' : 'No. ') . $val;
            } elseif ($field === 'pages' && $val !== '') {
                $appendSegments[] = ($isAr ? 'ص ' : 'pp. ') . $val;
            } elseif ($field === 'year' && $val !== '' && !str_contains($text, $val)) {
                $appendSegments[] = '(' . $val . ')';
            }
        }

        if ($appendSegments !== []) {
            $text = rtrim($text, " .\t\n\r") . '. ' . implode(', ', $appendSegments) . '.';
        }

        foreach ($changes as $ch) {
            if ($ch['field'] === 'doi' && $ch['action'] === 'added' && !empty($ch['after'])) {
                $doiUrl = 'https://doi.org/' . ltrim((string) $ch['after'], '/');
                if (stripos($text, (string) $ch['after']) === false) {
                    if ($text !== '' && !preg_match('/[\.\)\؟\?]$/u', $text)) {
                        $text .= '.';
                    }
                    $text .= ' ' . $doiUrl;
                }
            }
        }

        return trim($text);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyEditorialNotices(): array
    {
        return [
            'is_retracted' => false,
            'has_correction' => false,
            'has_erratum' => false,
            'has_expression_of_concern' => false,
            'notices' => [],
        ];
    }

    /**
     * @return array{parsed: mixed, official: mixed, status: string, confidence: float, detail: string}
     */
    private function fieldResult(mixed $parsed, mixed $official, string $status, float $confidence, string $detail): array
    {
        return [
            'parsed' => $parsed,
            'official' => $official,
            'status' => $status,
            'confidence' => $confidence,
            'detail' => $detail,
        ];
    }

    /**
     * @return array{parsed: mixed, official: mixed, status: string, confidence: float, detail: string}
     */
    private function compareScalarField(?string $parsed, ?string $official, string $label, float $trustFactor): array
    {
        $p = $parsed !== null ? trim($parsed) : null;
        $o = $official !== null ? trim($official) : null;
        if ($o === null || $o === '') {
            return $this->fieldResult($p, null, ($p !== null && $p !== '') ? 'missing_in_source' : 'not_compared', 0.0, "{$label} unavailable in matched record.");
        }
        if ($p === null || $p === '') {
            return $this->fieldResult(null, $o, 'missing_in_reference', round($trustFactor * 0.88, 3), "{$label} missing in reference; recoverable from source.");
        }
        $normP = strtolower((string) preg_replace('/\s+/', '', TextNormalizer::normalizeDigits($p)));
        $normO = strtolower((string) preg_replace('/\s+/', '', TextNormalizer::normalizeDigits($o)));
        $match = $normP === $normO;
        return $this->fieldResult($p, $o, $match ? 'match' : 'mismatch', $match ? round($trustFactor, 3) : 0.10, $match ? "{$label} matches ({$o})." : "{$label} mismatch: ref={$p} vs source={$o}.");
    }

    /**
     * @return array{parsed: mixed, official: mixed, status: string, confidence: float, detail: string}
     */
    private function comparePagesField(?string $parsed, ?string $official, float $trustFactor): array
    {
        if ($official === null || $official === '') {
            return $this->fieldResult($parsed, null, ($parsed !== null && $parsed !== '') ? 'missing_in_source' : 'not_compared', 0.0, 'Pages unavailable in matched record.');
        }
        if ($parsed === null || $parsed === '') {
            return $this->fieldResult(null, $official, 'missing_in_reference', round($trustFactor * 0.88, 3), 'Pages missing in reference; recoverable from source.');
        }
        if ($parsed === $official) {
            return $this->fieldResult($parsed, $official, 'match', round($trustFactor, 3), "Pages match ({$official}).");
        }
        // Check if start page matches (e.g., "120" vs "120-135" or "120-35" vs "120-135")
        $pStart = explode('-', $parsed)[0] ?? '';
        $oStart = explode('-', $official)[0] ?? '';
        if ($pStart !== '' && $pStart === $oStart) {
            return $this->fieldResult($parsed, $official, 'partial', round($trustFactor * 0.78, 3), "Start page matches ({$parsed} vs {$official}).");
        }
        return $this->fieldResult($parsed, $official, 'mismatch', 0.10, "Pages mismatch: ref={$parsed} vs source={$official}.");
    }

    private function normalizePages(string $raw): string
    {
        $clean = TextNormalizer::normalizeDigits(trim($raw));
        $clean = (string) preg_replace('/\s*[\-\x{2013}\x{2014}]\s*/u', '-', $clean);
        return trim($clean);
    }
}
