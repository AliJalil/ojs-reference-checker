<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\AbstractAudit\AbstractAndSectionSegmenter;

/**
 * Editorial Citation and Bibliographic Anomaly Detection Module.
 *
 * Identifies potentially unusual bibliographic and citation patterns with
 * transparent statistical indicators and configurable thresholds:
 *   1. Excessive concentration of citations on one author
 *   2. Excessive concentration on one journal / venue
 *   3. Unusual author self-citation & journal self-citation patterns
 *   4. Repeated citation clusters & omnibus citation blocks
 *   5. Potentially irrelevant references (from topical context signals)
 *   6. Unusual publication-year distributions (single-year bursts, stagnation, gaps)
 *   7. Repeated references across multiple sections without clear justification
 *   8. Potentially suspicious bibliographic metadata patterns
 *
 * Explicitly distinguishes:
 *   - Author self-citation
 *   - Journal self-citation
 *   - Institutional citation concentration
 *   - Overall citation concentration (HHI, Top-3 dominance, Shannon entropy)
 *
 * Guardrail: Statistical anomalies NEVER infer manipulation or misconduct alone.
 * Every finding includes concrete evidence, benign/contextual explanations, and
 * constructive editorial review recommendations.
 */
class EditorialAnomalyDetector
{
    private AbstractAndSectionSegmenter $segmenter;

    public function __construct(?AbstractAndSectionSegmenter $segmenter = null)
    {
        $this->segmenter = $segmenter ?? new AbstractAndSectionSegmenter();
    }

    /**
     * @param array<int, array<string, mixed>> $references
     * @param array<string, mixed> $citationContext
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function detect(
        array $references,
        array $citationContext = [],
        array $bodyParagraphItems = [],
        array $postReferenceItems = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_anomaly_detector', $options) || !empty($options['enable_anomaly_detector']);
        $thresholds = $this->resolveThresholds($options);

        if (!$enabled) {
            return $this->disabledReport($thresholds);
        }

        $currentYear = (int) ($options['current_year'] ?? date('Y'));
        $submissionAuthors = is_array($options['submission_authors'] ?? null) ? $options['submission_authors'] : [];
        $targetJournal = trim((string) ($options['target_journal_name'] ?? ($options['journal_name'] ?? ($options['submission_journal'] ?? ''))));
        $submissionInstitutions = is_array($options['submission_institutions'] ?? null) ? $options['submission_institutions'] : [];

        // Deduplicate bibliography entries
        $uniqueRefs = [];
        $refsByIndex = [];
        foreach ($references as $ref) {
            $idx = (int) ($ref['explicit_number'] ?? $ref['index'] ?? 0);
            if ($idx > 0) {
                $refsByIndex[(int) ($ref['index'] ?? $idx)] = $ref;
            }
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $uniqueRefs[] = $ref;
        }
        $totalUnique = count($uniqueRefs);

        // Normalize author surnames & journal/institution targets
        $subAuthorSurnames = $this->extractAuthorSurnames($submissionAuthors);
        $normTargetJournal = $targetJournal !== '' ? TextNormalizer::normalizeForComparison($targetJournal) : '';
        $normTargetInsts = array_values(array_filter(array_map(
            static fn($s): string => TextNormalizer::normalizeForComparison((string) $s),
            $submissionInstitutions
        ), static fn(string $s): bool => mb_strlen($s, 'UTF-8') >= 4));

        // ------------------------------------------------------------------
        // Pass 1: Aggregate bibliographic & distribution counters
        // ------------------------------------------------------------------
        $authorCounts = [];
        $venueCounts = [];
        $institutionCounts = [];
        $yearCounts = [];
        $years = [];
        $missingYearIndices = [];

        $authorSelfRefs = [];
        $journalSelfRefs = [];
        $submissionInstRefs = [];
        $metadataAnomalies = [];
        $pageSpanSeen = [];

        foreach ($uniqueRefs as $ref) {
            $refIdx = (int) ($ref['index'] ?? 0);
            $dispNum = (int) ($ref['explicit_number'] ?? $refIdx);
            $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
            $matched = is_array($ver['matched_record'] ?? null) ? $ver['matched_record'] : [];

            // Authors & Author Self-Citation
            $refSurnames = is_array($ref['author_surnames'] ?? null) ? $ref['author_surnames'] : [];
            if ($refSurnames === [] && !empty($matched['authors']) && is_array($matched['authors'])) {
                $refSurnames = $this->extractAuthorSurnames($matched['authors']);
            }
            $seenAuthorHere = [];
            $matchedAuthorSelf = false;
            foreach ($refSurnames as $rs) {
                $lbl = trim((string) $rs);
                $norm = TextNormalizer::normalizeArabicSurname($lbl);
                if (mb_strlen($norm, 'UTF-8') < 3 || isset($seenAuthorHere[$norm])) {
                    continue;
                }
                $seenAuthorHere[$norm] = true;
                if (!isset($authorCounts[$norm])) {
                    $authorCounts[$norm] = ['label' => $lbl, 'count' => 0, 'refs' => []];
                }
                $authorCounts[$norm]['count']++;
                $authorCounts[$norm]['refs'][] = $dispNum;

                if ($subAuthorSurnames !== [] && in_array($norm, $subAuthorSurnames, true)) {
                    $matchedAuthorSelf = true;
                }
            }
            if ($matchedAuthorSelf) {
                $authorSelfRefs[] = $dispNum;
            }

            // Journal / Venue Concentration & Journal Self-Citation
            $venue = trim((string) ($matched['venue'] ?? ($ref['venue'] ?? ($ref['journal'] ?? ''))));
            if ($venue !== '' && mb_strlen($venue, 'UTF-8') >= 3 && mb_strlen($venue, 'UTF-8') <= 160) {
                $normV = TextNormalizer::normalizeForComparison($venue);
                if (mb_strlen($normV, 'UTF-8') >= 3) {
                    if (!isset($venueCounts[$normV])) {
                        $venueCounts[$normV] = ['label' => $venue, 'count' => 0, 'refs' => []];
                    }
                    $venueCounts[$normV]['count']++;
                    $venueCounts[$normV]['refs'][] = $dispNum;

                    if ($normTargetJournal !== '' && $this->journalsMatch($normV, $normTargetJournal)) {
                        $journalSelfRefs[] = $dispNum;
                    }
                }
            }

            // Institutional Citation Concentration
            $instLabels = $this->extractRefInstitutions($ref, $matched);
            $seenInstHere = [];
            $matchedSubInst = false;
            foreach ($instLabels as $instRaw) {
                $normInst = TextNormalizer::normalizeForComparison($instRaw);
                if (mb_strlen($normInst, 'UTF-8') < 4 || isset($seenInstHere[$normInst])) {
                    continue;
                }
                $seenInstHere[$normInst] = true;
                if (!isset($institutionCounts[$normInst])) {
                    $institutionCounts[$normInst] = ['label' => $instRaw, 'count' => 0, 'refs' => []];
                }
                $institutionCounts[$normInst]['count']++;
                $institutionCounts[$normInst]['refs'][] = $dispNum;

                foreach ($normTargetInsts as $ti) {
                    if (str_contains($normInst, $ti) || str_contains($ti, $normInst)) {
                        $matchedSubInst = true;
                    }
                }
            }
            if ($matchedSubInst) {
                $submissionInstRefs[] = $dispNum;
            }

            // Years
            $year = isset($ref['year']) && is_numeric($ref['year']) ? (int) $ref['year'] : null;
            if ($year !== null && $year >= 1800 && $year <= $currentYear + 1) {
                $years[] = $year;
                $yearCounts[$year] = ($yearCounts[$year] ?? 0) + 1;
            } else {
                $missingYearIndices[] = $dispNum;
            }

            // Bibliographic Metadata Diagnostics
            $this->collectMetadataAnomalies($ref, $dispNum, $ver, $matched, $pageSpanSeen, $metadataAnomalies);
        }

        // Sort frequency maps descending
        usort($authorCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        usort($venueCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        usort($institutionCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        // Compute statistical concentration metrics (shares, HHI, normalized entropy)
        $authorShares = array_map(static fn(array $x): int => (int) $x['count'], $authorCounts);
        $venueShares = array_map(static fn(array $x): int => (int) $x['count'], $venueCounts);
        $authorHhi = $this->computeHhi($authorShares, $totalUnique);
        $venueHhi = $this->computeHhi($venueShares, $totalUnique);
        $authorEntropy = $this->computeNormalizedEntropy($authorShares);
        $venueEntropy = $this->computeNormalizedEntropy($venueShares);
        $top3AuthorPct = $this->topNSharePct($authorShares, $totalUnique, 3);
        $top3VenuePct = $this->topNSharePct($venueShares, $totalUnique, 3);

        // Year distribution stats
        $yearStats = $this->computeYearDistribution($years, $yearCounts, $currentYear, count($missingYearIndices), $totalUnique);

        // Distinction breakdown values
        $topAuthor = $authorCounts[0] ?? null;
        $topAuthorPct = ($topAuthor && $totalUnique > 0) ? round(($topAuthor['count'] / $totalUnique) * 100, 1) : 0.0;

        $topVenue = $venueCounts[0] ?? null;
        $topVenuePct = ($topVenue && $totalUnique > 0) ? round(($topVenue['count'] / $totalUnique) * 100, 1) : 0.0;

        $topInst = $institutionCounts[0] ?? null;
        $topInstPct = ($topInst && $totalUnique > 0) ? round(($topInst['count'] / $totalUnique) * 100, 1) : 0.0;

        $authorSelfPct = ($totalUnique > 0 && $subAuthorSurnames !== []) ? round((count($authorSelfRefs) / $totalUnique) * 100, 1) : 0.0;
        $journalSelfPct = ($totalUnique > 0 && $normTargetJournal !== '') ? round((count($journalSelfRefs) / $totalUnique) * 100, 1) : 0.0;

        $findings = [];
        $minRefs = (int) $thresholds['min_refs_for_rates'];

        // ------------------------------------------------------------------
        // Anomaly 1: Excessive concentration on one author
        // ------------------------------------------------------------------
        if ($totalUnique >= $minRefs && $topAuthor !== null && $topAuthor['count'] >= $thresholds['min_author_count'] && $thresholds['max_author_pct'] < 100 && $topAuthorPct >= $thresholds['max_author_pct']) {
            $findings[] = $this->makeFinding(
                'excessive_author_concentration',
                'author_concentration',
                'review_needed',
                'high',
                $topAuthorPct,
                (float) $thresholds['max_author_pct'],
                '%',
                $topAuthor['refs'],
                "Citations are heavily concentrated on author \"{$topAuthor['label']}\" ({$topAuthor['count']}/{$totalUnique} references, {$topAuthorPct}%).",
                "تركيز مرتفع للاستشهادات على المؤلف \"{$topAuthor['label']}\" ({$topAuthor['count']} من أصل {$totalUnique} مرجع، بنسبة {$topAuthorPct}%).",
                'Single-author concentration can occur legitimately in specialized foundational research or historical syntheses; verify whether competing perspectives and independent groups are represented.',
                'قد ينتج هذا التركيز بشكل مشروع في الدراسات المتخصصة جداً؛ يُوصى بالتحقق من تمثيل مدارس وباحثين مستقلين آخرين.',
                'Verify literature breadth and consider inviting balanced coverage of independent research groups where appropriate.',
                'يرجى التحقق من شمولية مراجعة الأدبيات وإضافة مصادر من فرق بحثية مستقلة عند الاقتضاء.',
                ['author' => $topAuthor['label'], 'count' => $topAuthor['count'], 'total' => $totalUnique, 'ref_indices' => $topAuthor['refs']]
            );
        }

        // ------------------------------------------------------------------
        // Anomaly 2: Excessive concentration on one journal
        // ------------------------------------------------------------------
        if ($totalUnique >= $minRefs && $topVenue !== null && $topVenue['count'] >= $thresholds['min_journal_count'] && $thresholds['max_journal_pct'] < 100 && $topVenuePct >= $thresholds['max_journal_pct']) {
            $findings[] = $this->makeFinding(
                'excessive_journal_concentration',
                'journal_concentration',
                'review_needed',
                'high',
                $topVenuePct,
                (float) $thresholds['max_journal_pct'],
                '%',
                $topVenue['refs'],
                "Bibliography shows elevated concentration on publication venue \"{$topVenue['label']}\" ({$topVenue['count']}/{$totalUnique} references, {$topVenuePct}%).",
                "تركيز مرتفع للاستشهادات على وعاء النشر/المجلة \"{$topVenue['label']}\" ({$topVenue['count']} من {$totalUnique} مرجع، بنسبة {$topVenuePct}%).",
                'Concentration in a single flagship journal may reflect a tightly scoped subfield, or overly narrow literature searching.',
                'قد يعكس التركيز في مجلة واحدة تخصصاً ضيقاً أو اعتماداً على قاعدة بيانات محدودة أثناء البحث عن المصادر.',
                'Confirm whether relevant findings from peer journals in the same domain have been consulted.',
                'يُنصح بالتحقق من تنويع المجلات المحكمة المستشهد بها ضمن التخصص.',
                ['venue' => $topVenue['label'], 'count' => $topVenue['count'], 'total' => $totalUnique, 'ref_indices' => $topVenue['refs']]
            );
        }

        // ------------------------------------------------------------------
        // Anomaly 3: Unusual self-citation patterns (Author vs Journal)
        // ------------------------------------------------------------------
        if ($subAuthorSurnames !== [] && $totalUnique >= $minRefs && $authorSelfPct > $thresholds['max_author_self_pct']) {
            $findings[] = $this->makeFinding(
                'unusual_author_self_citation',
                'author_self_citation',
                'review_needed',
                'high',
                $authorSelfPct,
                (float) $thresholds['max_author_self_pct'],
                '%',
                $authorSelfRefs,
                "Submission author self-citation rate is {$authorSelfPct}% (" . count($authorSelfRefs) . "/{$totalUnique} references; threshold {$thresholds['max_author_self_pct']}%).",
                "نسبة الاستشهاد الذاتي لمؤلفي البحث بلغت {$authorSelfPct}% (" . count($authorSelfRefs) . " من {$totalUnique}؛ الحد المرجعي {$thresholds['max_author_self_pct']}%).",
                'Authors extending their own multi-year research program often cite prior validated protocols; statistical rate alone does not indicate improper citation behavior.',
                'قد تفرض استمرارية المشروع البحثي الاستشهاد بأعمال سابقة للفريق نفسه، ولا يعني ارتفاع النسبة وحدها أي مخالفة.',
                'Review whether each self-citation directly supports empirical/methodological continuity or could be balanced with independent studies.',
                'يرجى مراجعة مبرر كل استشهاد ذاتي والتأكد من ضرورة وجوده علمياً.',
                ['count' => count($authorSelfRefs), 'total' => $totalUnique, 'ref_indices' => $authorSelfRefs]
            );
        }

        if ($normTargetJournal !== '' && $totalUnique >= $minRefs && $journalSelfPct > $thresholds['max_journal_self_pct']) {
            $findings[] = $this->makeFinding(
                'excessive_journal_self_citation',
                'journal_self_citation',
                'review_needed',
                'high',
                $journalSelfPct,
                (float) $thresholds['max_journal_self_pct'],
                '%',
                $journalSelfRefs,
                "Journal self-citation rate to target venue \"{$targetJournal}\" is {$journalSelfPct}% (" . count($journalSelfRefs) . "/{$totalUnique} references; threshold {$thresholds['max_journal_self_pct']}%).",
                "نسبة الاستشهاد الذاتي من المجلة المستهدفة \"{$targetJournal}\" بلغت {$journalSelfPct}% (" . count($journalSelfRefs) . " من {$totalUnique}؛ الحد المرجعي {$thresholds['max_journal_self_pct']}%).",
                'Journal self-citation can stem from niche thematic continuity; however, excessive concentration should be checked editorially for relevance.',
                'قد ينتج الاستشهاد بأبحاث المجلة نفسها عن طبيعة تخصص المجلة، غير أن تجاوز الحد المرجعي يستدعي مراجعة الصلة العلمية لكل مرجع.',
                'Verify that citations to this journal are organically motivated by manuscript claims rather than routine venue mirroring.',
                'يُوصى بالتحقق من الملاءمة العلمية للمراجع المنشورة في المجلة نفسها.',
                ['target_journal' => $targetJournal, 'count' => count($journalSelfRefs), 'total' => $totalUnique, 'ref_indices' => $journalSelfRefs]
            );
        }

        // ------------------------------------------------------------------
        // Institutional & Overall Concentration Distinction Findings
        // ------------------------------------------------------------------
        if ($totalUnique >= $minRefs && $topInst !== null && $topInst['count'] >= $thresholds['min_institution_count'] && $thresholds['max_institution_pct'] < 100 && $topInstPct >= $thresholds['max_institution_pct']) {
            $findings[] = $this->makeFinding(
                'institutional_citation_concentration',
                'institutional_concentration',
                'advisory',
                'medium',
                $topInstPct,
                (float) $thresholds['max_institution_pct'],
                '%',
                $topInst['refs'],
                "Institutional concentration: {$topInst['count']}/{$totalUnique} references ({$topInstPct}%) reference institution/entity \"{$topInst['label']}\".",
                "تركيز مؤسسي في المراجع: {$topInst['count']} من {$totalUnique} ({$topInstPct}%) ترتبط بالمؤسسة \"{$topInst['label']}\".",
                'Institutional concentration often reflects regional datasets, government statistics, or multi-center consortium outputs rather than bias.',
                'غالباً ما يعكس التركيز المؤسسي الاعتماد على تقارير وطنية أو قواعد بيانات إحصائية أو مجموعات بحثية متخصصة.',
                'Confirm whether institutional reports or consortium papers adequately complement peer-reviewed international literature.',
                'يرجى التحقق من موازنة التقارير المؤسسية بمصادر دولية محكمة عند اللزوم.',
                ['institution' => $topInst['label'], 'count' => $topInst['count'], 'ref_indices' => $topInst['refs']]
            );
        }

        if ($totalUnique >= 6 && ($venueHhi >= $thresholds['max_hhi'] || $authorHhi >= ($thresholds['max_hhi'] + 0.04) || $top3VenuePct >= $thresholds['max_top3_pct'])) {
            $maxHhi = round(max($authorHhi, $venueHhi), 4);
            $findings[] = $this->makeFinding(
                'overall_citation_concentration',
                'overall_concentration',
                'advisory',
                'high',
                $maxHhi,
                (float) $thresholds['max_hhi'],
                'HHI',
                [],
                "Elevated overall bibliographic concentration (Venue HHI = {$venueHhi}, Top-3 venues = {$top3VenuePct}%; Author HHI = {$authorHhi}, Top-3 authors = {$top3AuthorPct}%).",
                "ارتفاع مؤشر التركيز الإجمالي لقائمة المصادر (معامل هيرفندال للمجلات = {$venueHhi}، حصة أعلى 3 مجلات = {$top3VenuePct}%؛ معامل المؤلفين = {$authorHhi}).",
                'Concentration indices (HHI and Top-3 dominance) summarize dispersion across the whole bibliography even when no single entry exceeds an individual threshold.',
                'تقيس مؤشرات التركيز الإجمالية (HHI وحصة أعلى 3 مصادر) درجة تركز قائمة المراجع ككل حتى لو لم يتجاوز أي مؤلف أو مجلة بمفرده الحد الفردي.',
                'Encourage broadening literature engagement across multiple independent venues and teams if the topic has a wider scholarly footprint.',
                'يُنصح بتوسيع قاعدة المصادر والأوعية العلمية المتنوعة إذا كان المجال البحثي واسع الانتشار.',
                ['author_hhi' => $authorHhi, 'venue_hhi' => $venueHhi, 'top3_author_pct' => $top3AuthorPct, 'top3_venue_pct' => $top3VenuePct]
            );
        }

        // ------------------------------------------------------------------
        // Anomaly 4: Repeated citation clusters
        // ------------------------------------------------------------------
        $findings = array_merge(
            $findings,
            $this->detectRepeatedClusters($citationContext, $thresholds)
        );

        // ------------------------------------------------------------------
        // Anomaly 5: Potentially irrelevant references
        // ------------------------------------------------------------------
        $findings = array_merge(
            $findings,
            $this->detectPotentiallyIrrelevantReferences($citationContext, $refsByIndex)
        );

        // ------------------------------------------------------------------
        // Anomaly 6: Unusual publication-year distributions
        // ------------------------------------------------------------------
        $findings = array_merge(
            $findings,
            $this->detectYearDistributionAnomalies($yearStats, $missingYearIndices, $totalUnique, $thresholds)
        );

        // ------------------------------------------------------------------
        // Anomaly 7: Repeated references across multiple sections without clear justification
        // ------------------------------------------------------------------
        $findings = array_merge(
            $findings,
            $this->detectCrossSectionRepeatedReferences($citationContext, $bodyParagraphItems, $postReferenceItems, $refsByIndex, $thresholds)
        );

        // ------------------------------------------------------------------
        // Anomaly 8: Potentially suspicious bibliographic metadata patterns
        // ------------------------------------------------------------------
        if ($metadataAnomalies !== []) {
            $findings = array_merge($findings, $metadataAnomalies);
        }

        $reviewCount = count(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'review_needed'));
        $advisoryCount = count(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'advisory'));

        $status = $reviewCount > 0
            ? 'anomalies_for_review'
            : ($advisoryCount > 0 ? 'advisory_notes' : 'no_anomalies_detected');

        $penalty = ($reviewCount * 14) + ($advisoryCount * 5);
        $healthScore = max(0, min(100, 100 - $penalty));

        return [
            'enabled' => true,
            'status' => $status,
            'thresholds_applied' => $thresholds,
            'distinction_breakdown' => [
                'author_self_citation' => [
                    'applicable' => $subAuthorSurnames !== [],
                    'count' => count($authorSelfRefs),
                    'percentage' => $authorSelfPct,
                    'threshold_pct' => $thresholds['max_author_self_pct'],
                    'exceeded' => $subAuthorSurnames !== [] && $totalUnique >= $minRefs && $authorSelfPct > $thresholds['max_author_self_pct'],
                    'ref_indices' => $authorSelfRefs,
                ],
                'journal_self_citation' => [
                    'applicable' => $normTargetJournal !== '',
                    'target_journal' => $targetJournal,
                    'count' => count($journalSelfRefs),
                    'percentage' => $journalSelfPct,
                    'threshold_pct' => $thresholds['max_journal_self_pct'],
                    'exceeded' => $normTargetJournal !== '' && $totalUnique >= $minRefs && $journalSelfPct > $thresholds['max_journal_self_pct'],
                    'ref_indices' => $journalSelfRefs,
                ],
                'institutional_concentration' => [
                    'top_institution' => $topInst['label'] ?? null,
                    'count' => (int) ($topInst['count'] ?? 0),
                    'percentage' => $topInstPct,
                    'threshold_pct' => $thresholds['max_institution_pct'],
                    'exceeded' => $totalUnique >= $minRefs && $topInst !== null && $topInst['count'] >= $thresholds['min_institution_count'] && $topInstPct >= $thresholds['max_institution_pct'],
                    'ref_indices' => $topInst['refs'] ?? [],
                    'submission_institution_matches' => $submissionInstRefs,
                ],
                'overall_concentration' => [
                    'author_hhi' => $authorHhi,
                    'venue_hhi' => $venueHhi,
                    'author_entropy_normalized' => $authorEntropy,
                    'venue_entropy_normalized' => $venueEntropy,
                    'top3_author_share_pct' => $top3AuthorPct,
                    'top3_venue_share_pct' => $top3VenuePct,
                    'threshold_hhi' => $thresholds['max_hhi'],
                    'exceeded' => $totalUnique >= 6 && ($venueHhi >= $thresholds['max_hhi'] || $authorHhi >= ($thresholds['max_hhi'] + 0.04) || $top3VenuePct >= $thresholds['max_top3_pct']),
                ],
            ],
            'statistical_indicators' => array_merge([
                'total_unique_references' => $totalUnique,
                'unique_authors_count' => count($authorCounts),
                'unique_venues_count' => count($venueCounts),
                'unique_institutions_count' => count($institutionCounts),
                'top_author' => $topAuthor,
                'top_author_pct' => $topAuthorPct,
                'top_venue' => $topVenue,
                'top_venue_pct' => $topVenuePct,
                'top_institution' => $topInst,
                'top_institution_pct' => $topInstPct,
                'author_hhi' => $authorHhi,
                'venue_hhi' => $venueHhi,
                'author_entropy_normalized' => $authorEntropy,
                'venue_entropy_normalized' => $venueEntropy,
                'top3_author_share_pct' => $top3AuthorPct,
                'top3_venue_share_pct' => $top3VenuePct,
            ], $yearStats),
            'findings' => $findings,
            'editorial_disclaimer_en' => 'Statistical indicators and bibliographic anomalies reflect distributional patterns only and NEVER establish citation manipulation or misconduct on their own. Editorial judgment in domain context is required.',
            'editorial_disclaimer_ar' => 'المؤشرات الإحصائية والأنماط الببليوغرافية غير المعتادة تعبر عن خصائص توزيعية فقط ولا تُعد بأي حال دليلاً منفرداً على التلاعب أو سوء السلوك العلمي؛ وتبقى المراجعة التحريرية هي المرجع.',
            'summary' => [
                'total_anomalies_count' => count($findings),
                'review_needed_count' => $reviewCount,
                'advisory_count' => $advisoryCount,
                'anomaly_health_score' => $healthScore,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, int|float>
     */
    private function resolveThresholds(array $options): array
    {
        return [
            'min_refs_for_rates' => max(3, (int) ($options['anomaly_min_refs'] ?? 5)),
            'max_author_pct' => max(10, min(100, (int) ($options['anomaly_max_author_pct'] ?? 30))),
            'min_author_count' => max(2, (int) ($options['anomaly_min_author_count'] ?? 3)),
            'max_journal_pct' => max(10, min(100, (int) ($options['anomaly_max_journal_pct'] ?? 35))),
            'min_journal_count' => max(2, (int) ($options['anomaly_min_journal_count'] ?? 3)),
            'max_author_self_pct' => max(0, min(100, (int) ($options['anomaly_max_author_self_pct'] ?? ($options['max_self_citation_pct'] ?? 25)))),
            'max_journal_self_pct' => max(0, min(100, (int) ($options['anomaly_max_journal_self_pct'] ?? 20))),
            'max_institution_pct' => max(10, min(100, (int) ($options['anomaly_max_institution_pct'] ?? 30))),
            'min_institution_count' => max(2, (int) ($options['anomaly_min_institution_count'] ?? 3)),
            'max_hhi' => max(0.05, min(1.0, (float) ($options['anomaly_max_hhi'] ?? 0.18))),
            'max_top3_pct' => max(30, min(100, (int) ($options['anomaly_max_top3_pct'] ?? 65))),
            'min_cluster_repeats' => max(2, (int) ($options['anomaly_min_cluster_repeats'] ?? 3)),
            'max_cluster_size' => max(4, (int) ($options['anomaly_max_cluster_size'] ?? 6)),
            'min_recent_5y_pct' => max(0, min(100, (int) ($options['min_recent_5y_pct'] ?? 25))),
            'max_single_year_pct' => max(20, min(100, (int) ($options['anomaly_max_single_year_pct'] ?? 50))),
            'multi_section_min_sections' => max(2, (int) ($options['anomaly_multi_section_min'] ?? 3)),
            'multi_section_min_mentions' => max(3, (int) ($options['anomaly_multi_section_mentions'] ?? 4)),
        ];
    }

    /**
     * @param array<string, mixed> $citationContext
     * @param array<string, int|float> $thresholds
     * @return array<int, array<string, mixed>>
     */
    private function detectRepeatedClusters(array $citationContext, array $thresholds): array
    {
        $occs = is_array($citationContext['occurrences'] ?? null) ? $citationContext['occurrences'] : [];
        if ($occs === []) {
            return [];
        }

        // Group exact multi-ref clusters appearing in the same sentence/marker
        $clusters = [];
        $stuffingHits = [];
        foreach ($occs as $occ) {
            $targets = is_array($occ['target_reference_indices'] ?? null) ? $occ['target_reference_indices'] : [];
            $targets = array_values(array_unique(array_map('intval', $targets)));
            if (count($targets) < 2) {
                continue;
            }
            sort($targets);
            $sig = implode(',', $targets);
            $pIdx = (int) ($occ['paragraph_index'] ?? 0);
            $clusters[$sig]['refs'] = $targets;
            $clusters[$sig]['markers'][] = (string) ($occ['citation_marker'] ?? '');
            $clusters[$sig]['paragraphs'][$pIdx] = true;
            $clusters[$sig]['excerpts'][] = mb_substr((string) ($occ['sentence_text'] ?? ''), 0, 120, 'UTF-8');

            if (count($targets) >= $thresholds['max_cluster_size']) {
                $stuffingHits[$sig . '@' . $pIdx] = [
                    'refs' => $targets,
                    'marker' => (string) ($occ['citation_marker'] ?? ''),
                    'paragraph_index' => $pIdx,
                    'excerpt' => mb_substr((string) ($occ['sentence_text'] ?? ''), 0, 140, 'UTF-8'),
                ];
            }
        }

        $findings = [];
        foreach ($clusters as $sig => $info) {
            $distinctParas = count($info['paragraphs'] ?? []);
            if ($distinctParas >= $thresholds['min_cluster_repeats']) {
                $refList = implode(', ', array_map(static fn(int $i): string => '#' . $i, $info['refs']));
                $findings[] = $this->makeFinding(
                    'repeated_citation_cluster',
                    'citation_clusters',
                    'review_needed',
                    'high',
                    (float) $distinctParas,
                    (float) $thresholds['min_cluster_repeats'],
                    'paragraphs',
                    $info['refs'],
                    "Repeated identical citation cluster ({$refList}) appears together in {$distinctParas} distinct paragraphs.",
                    "تكرار حزمة استشهادات متطابقة ({$refList}) معاً في {$distinctParas} فقرات مختلفة.",
                    'Co-occurring citation chains repeated verbatim across multiple paragraphs can indicate grouped background attributions or copied reference lists.',
                    'قد ينتج تكرار نفس مجموعة المراجع معاً عن نسخ حزمة مراجع عبر عدة ادعاءات دون تخصيص كل مرجع لما يخصه.',
                    'Ensure each reference in the repeated cluster is individually justified and attached to the specific claim it supports.',
                    'يرجى تدقيق ربط كل مرجع ضمن الحزمة بالادعاء الخاص به دون إسناد جماعي متكرر.',
                    ['cluster' => $info['refs'], 'paragraph_count' => $distinctParas, 'sample_excerpts' => array_slice($info['excerpts'] ?? [], 0, 3)]
                );
            }
        }

        foreach (array_slice($stuffingHits, 0, 4) as $sh) {
            $cnt = count($sh['refs']);
            $findings[] = $this->makeFinding(
                'oversized_citation_cluster',
                'citation_clusters',
                'advisory',
                'medium',
                (float) $cnt,
                (float) $thresholds['max_cluster_size'],
                'refs',
                $sh['refs'],
                "Dense single-claim citation cluster ({$cnt} references in one marker/sentence: {$sh['marker']}) at paragraph #" . ($sh['paragraph_index'] + 1) . '.',
                "تكديس استشهادات في جملة واحدة ({$cnt} مراجع في إشارة واحدة: {$sh['marker']}) بالفقرة رقم " . ($sh['paragraph_index'] + 1) . '.',
                'Survey introductions sometimes bundle 6+ works onto broad historical claims; however, dense strings often obscure which source backs each nuance.',
                'قد تُجمع عدة دراسات خلف جملة تمهيدية عامة، إلا أن التكديس المفرط يضعف وضوح الإسناد.',
                'Consider disaggregating omnibus clusters or prioritizing primary/review sources.',
                'يُنصح بتوزيع المراجع على الجمل المحددة أو الاكتفاء بالمراجع الأساسية.',
                $sh
            );
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $citationContext
     * @param array<int, array<string, mixed>> $refsByIndex
     * @return array<int, array<string, mixed>>
     */
    private function detectPotentiallyIrrelevantReferences(array $citationContext, array $refsByIndex): array
    {
        $unrelatedOccs = is_array($citationContext['unrelated_citations'] ?? null) ? $citationContext['unrelated_citations'] : [];
        if ($unrelatedOccs === []) {
            return [];
        }

        $grouped = [];
        foreach ($unrelatedOccs as $uo) {
            $rIdx = (int) ($uo['reference_index'] ?? 0);
            if ($rIdx <= 0) {
                continue;
            }
            $grouped[$rIdx]['count'] = ($grouped[$rIdx]['count'] ?? 0) + 1;
            $grouped[$rIdx]['title'] = (string) ($uo['reference_title'] ?? ($refsByIndex[$rIdx]['raw_text'] ?? ''));
            $grouped[$rIdx]['score'] = (float) ($uo['topical_score'] ?? 0.0);
            $grouped[$rIdx]['sentences'][] = mb_substr((string) ($uo['sentence_text'] ?? ''), 0, 140, 'UTF-8');
        }

        if ($grouped === []) {
            return [];
        }

        $findings = [];
        $refIndices = array_keys($grouped);
        foreach (array_slice($grouped, 0, 8, true) as $rIdx => $info) {
            $findings[] = $this->makeFinding(
                'potentially_irrelevant_reference',
                'irrelevant_references',
                'review_needed',
                'medium',
                round((float) $info['score'] * 100, 1),
                0.0,
                'topical_%',
                [$rIdx],
                "Reference #{$rIdx} exhibits low topical alignment with its citing scientific sentence(s) (score " . round((float) $info['score'] * 100, 1) . "%).",
                "المرجع رقم #{$rIdx} يظهر توافقاً موضوعياً منخفضاً مع السياق العلمي الذي استُشهد به فيه (" . round((float) $info['score'] * 100, 1) . '%).',
                'Low metadata keyword overlap can occur with methodological tools, cross-disciplinary analogies, or abbreviated metadata; topical divergence does not prove irrelevance.',
                'قد ينتج انخفاض التوافق الموضوعي أحياناً عن استشهاد بأداة منهجية عامة أو نقص بيانات الوصف في القواعد المفتوحة ولا يثبت عدم الصلة منفرداً.',
                'Editor or reviewer should verify the relevance of Reference #' . $rIdx . ' against its citing context.',
                'يُوصى بالتحقق البشري من صلة المرجع رقم #' . $rIdx . ' بالسياق العلمي المذكور.',
                ['reference_index' => $rIdx, 'reference_title' => $info['title'], 'sentences' => array_slice($info['sentences'] ?? [], 0, 2)]
            );
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $yearStats
     * @param int[] $missingYearIndices
     * @param array<string, int|float> $thresholds
     * @return array<int, array<string, mixed>>
     */
    private function detectYearDistributionAnomalies(
        array $yearStats,
        array $missingYearIndices,
        int $totalUnique,
        array $thresholds
    ): array {
        $findings = [];
        $datedCount = (int) ($yearStats['dated_references_count'] ?? 0);

        if ($datedCount >= 6 && $thresholds['max_single_year_pct'] < 100 && ($yearStats['single_year_peak_pct'] ?? 0.0) >= $thresholds['max_single_year_pct']) {
            $peakYear = $yearStats['peak_year'];
            $peakCnt = (int) ($yearStats['peak_year_count'] ?? 0);
            $peakPct = (float) ($yearStats['single_year_peak_pct'] ?? 0.0);
            $findings[] = $this->makeFinding(
                'single_year_publication_spike',
                'year_distribution',
                'advisory',
                'high',
                $peakPct,
                (float) $thresholds['max_single_year_pct'],
                '%',
                [],
                "Unusual publication-year spike: {$peakCnt}/{$datedCount} dated references ({$peakPct}%) were published in a single year ({$peakYear}).",
                "تركز زمني حاد في سنة نشر واحدة: {$peakCnt} من {$datedCount} مرجعاً مؤرخاً ({$peakPct}%) نُشرت في عام {$peakYear} وحده.",
                'A sharp single-year spike may reflect a special issue, rapid pandemic/breaking topic, or batch importing of one proceedings volume.',
                'قد يعود التركز الزمني الحاد إلى الاعتماد على وقائع مؤتمر واحدة أو عدد خاص، أو حداثة ظاهرة بحثية بعينها.',
                'Check whether literature coverage spans prior foundational studies and subsequent follow-up developments.',
                'يُوصى بمراجعة التغطية التاريخية والتتابع الزمني للدراسات السابقة.',
                ['peak_year' => $peakYear, 'peak_count' => $peakCnt, 'dated_count' => $datedCount]
            );
        }

        if ($datedCount >= (int) $thresholds['min_refs_for_rates'] && $thresholds['min_recent_5y_pct'] > 0 && ($yearStats['recent_5y_pct'] ?? 0.0) < $thresholds['min_recent_5y_pct']) {
            $r5 = (float) ($yearStats['recent_5y_pct'] ?? 0.0);
            $findings[] = $this->makeFinding(
                'low_recent_year_representation',
                'year_distribution',
                'advisory',
                'medium',
                $r5,
                (float) $thresholds['min_recent_5y_pct'],
                '%',
                [],
                "Only {$r5}% of dated references are from the past 5 years (median publication year: " . ($yearStats['median_year'] ?? 'N/A') . "; threshold {$thresholds['min_recent_5y_pct']}%).",
                "نسبة المراجع الصادرة خلال آخر 5 سنوات منخفضة ({$r5}%؛ الوسيط الزمني: " . ($yearStats['median_year'] ?? '—') . "؛ الحد المرجعي: {$thresholds['min_recent_5y_pct']}%).",
                'Historical, philosophical, mathematical, or classic humanities manuscripts naturally cite older foundational literature.',
                'تعتمد الدراسات التاريخية والفلسفية والأدبية بطبيعتها على مصادر كلاسيكية وأصلية قديمة.',
                'Assess whether recent empirical updates should be reflected given the manuscript discipline.',
                'يُنصح بتقييم مدى الحاجة لتحديث المصادر الحديثة وفق طبيعة التخصص.',
                $yearStats
            );
        }

        if ($totalUnique >= 5 && count($missingYearIndices) > 0 && (count($missingYearIndices) / $totalUnique) >= 0.35) {
            $missPct = round((count($missingYearIndices) / $totalUnique) * 100, 1);
            $findings[] = $this->makeFinding(
                'high_missing_publication_years',
                'year_distribution',
                'review_needed',
                'high',
                $missPct,
                35.0,
                '%',
                $missingYearIndices,
                count($missingYearIndices) . "/{$totalUnique} references ({$missPct}%) lack an identifiable publication year.",
                count($missingYearIndices) . " من أصل {$totalUnique} مرجعاً ({$missPct}%) تفتقر إلى سنة نشر واضحة.",
                'Missing years commonly occur with undated websites, incomplete web captures, or malformed bibliography entries.',
                'غالباً ما ينتج غياب سنة النشر عن روابط إلكترونية غير مؤرخة أو إدخالات ببليوغرافية ناقصة.',
                'Request complete publication dates (or access dates for web documents) before production.',
                'يرجى استكمال سنوات النشر في قائمة المراجع.',
                ['missing_year_refs' => $missingYearIndices]
            );
        }

        return $findings;
    }

    /**
     * Detects single references cited repeatedly across 3+ distinct manuscript sections
     * without topical/claim differentiation.
     *
     * @param array<string, mixed> $citationContext
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, array<string, mixed>> $refsByIndex
     * @param array<string, int|float> $thresholds
     * @return array<int, array<string, mixed>>
     */
    private function detectCrossSectionRepeatedReferences(
        array $citationContext,
        array $bodyParagraphItems,
        array $postReferenceItems,
        array $refsByIndex,
        array $thresholds
    ): array {
        $occs = is_array($citationContext['occurrences'] ?? null) ? $citationContext['occurrences'] : [];
        if ($occs === [] || $bodyParagraphItems === []) {
            return [];
        }

        $segmented = $this->segmenter->segment($bodyParagraphItems, $postReferenceItems);
        $paraSection = [];
        foreach ($segmented['abstract_sentences'] ?? [] as $as) {
            $pIdx = $as['paragraph_index'] ?? null;
            if ($pIdx !== null) {
                $paraSection[(int) $pIdx] = 'abstract';
            }
        }
        foreach (['introduction', 'methods', 'results', 'discussion', 'other'] as $sec) {
            foreach ($segmented['sections'][$sec] ?? [] as $it) {
                if (isset($it['paragraph_index']) && !isset($paraSection[(int) $it['paragraph_index']])) {
                    $paraSection[(int) $it['paragraph_index']] = $sec;
                }
            }
        }

        $refDist = [];
        foreach ($occs as $occ) {
            $targets = is_array($occ['target_reference_indices'] ?? null) ? $occ['target_reference_indices'] : [];
            $pIdx = (int) ($occ['paragraph_index'] ?? 0);
            $sec = ($occ['source'] ?? 'body') === 'footnotes' ? 'footnotes' : ($paraSection[$pIdx] ?? 'other');
            $claimKey = TextNormalizer::normalizeForComparison(mb_substr((string) ($occ['sentence_text'] ?? ''), 0, 80, 'UTF-8'));

            // Check per-target relevance if available
            $relMap = [];
            foreach ($occ['reference_assessments'] ?? [] as $ra) {
                $relMap[(int) ($ra['reference_index'] ?? 0)] = (string) ($ra['topical_relevance']['status'] ?? 'insufficient_metadata');
            }

            foreach ($targets as $rIdx) {
                $rIdx = (int) $rIdx;
                if ($rIdx <= 0) {
                    continue;
                }
                $refDist[$rIdx]['mentions'] = ($refDist[$rIdx]['mentions'] ?? 0) + 1;
                $refDist[$rIdx]['sections'][$sec] = ($refDist[$rIdx]['sections'][$sec] ?? 0) + 1;
                if ($claimKey !== '') {
                    $refDist[$rIdx]['claims'][] = $claimKey;
                }
                if (in_array($relMap[$rIdx] ?? '', ['potentially_unrelated', 'weakly_related'], true)) {
                    $refDist[$rIdx]['weak_or_unrelated'] = ($refDist[$rIdx]['weak_or_unrelated'] ?? 0) + 1;
                }
            }
        }

        $findings = [];
        foreach ($refDist as $rIdx => $d) {
            $sections = array_keys($d['sections'] ?? []);
            $mentions = (int) ($d['mentions'] ?? 0);
            $claims = $d['claims'] ?? [];
            $uniqueClaimsRatio = count($claims) > 0 ? (count(array_unique($claims)) / count($claims)) : 1.0;
            $weakCount = (int) ($d['weak_or_unrelated'] ?? 0);

            if (count($sections) >= $thresholds['multi_section_min_sections'] && $mentions >= $thresholds['multi_section_min_mentions'] && ($weakCount >= 1 || $uniqueClaimsRatio < 0.8)) {
                $secStr = implode(', ', $sections);
                $findings[] = $this->makeFinding(
                    'cross_section_repeated_reference',
                    'cross_section_repetition',
                    'advisory',
                    'medium',
                    (float) $mentions,
                    (float) $thresholds['multi_section_min_mentions'],
                    'mentions across ' . count($sections) . ' sections',
                    [$rIdx],
                    "Reference #{$rIdx} is cited repeatedly across " . count($sections) . " sections ({$secStr}; {$mentions} times) with weak topical variation or overlapping claims.",
                    "يتكرر الاستشهاد بالمرجع رقم #{$rIdx} عبر " . count($sections) . " أقسام مختلفة ({$secStr}؛ {$mentions} مرات) دون تباين كافٍ في المبرر أو مع ضعف التوافق.",
                    'Foundational benchmarks or core datasets sometimes appear in Introduction, Methods, and Discussion; flag only warrants verifying each usage adds distinct substantive context.',
                    'قد تستدعي بعض المناهج أو المقاييس الأساسية الاستشهاد بها في أكثر من قسم، غير أن التكرار مع تشابه الادعاء يستحق المراجعة.',
                    'Verify that repeated multi-section citations to Reference #' . $rIdx . ' each serve a distinct analytical purpose.',
                    'يُنصح بالتأكد من أن كل تكرار للمرجع رقم #' . $rIdx . ' يخدم سياقاً علمياً مميزاً.',
                    ['reference_index' => $rIdx, 'sections' => $d['sections'], 'mentions' => $mentions]
                );
            }
        }

        return $findings;
    }

    /**
     * Collects potentially suspicious bibliographic metadata patterns per reference.
     *
     * @param array<string, mixed> $ref
     * @param array<string, mixed> $ver
     * @param array<string, mixed> $matched
     * @param array<string, int> $pageSpanSeen
     * @param array<int, array<string, mixed>> $outFindings
     */
    private function collectMetadataAnomalies(
        array $ref,
        int $dispNum,
        array $ver,
        array $matched,
        array &$pageSpanSeen,
        array &$outFindings
    ): void {
        $reason = (string) ($ver['reason_code'] ?? '');
        $title = trim((string) ($ref['title'] ?? ($ref['raw_text'] ?? '')));

        if (!empty($ver['doi_diagnostics']['is_duplicated_doi'])) {
            $outFindings[] = $this->makeFinding(
                'suspicious_duplicated_doi_metadata',
                'bibliographic_metadata',
                'review_needed',
                'high',
                1.0,
                0.0,
                'issue',
                [$dispNum],
                "Reference #{$dispNum} shares an identical DOI (" . ($ref['doi'] ?? '') . ") with another distinct bibliography entry.",
                "المرجع رقم #{$dispNum} يشترك في نفس معرف DOI مع مرجع آخر مختلف في القائمة.",
                'Duplicate DOIs attached to different titles indicate copy-paste formatting error or corrupted bibliographic imports.',
                'يدل تكرار نفس معرف DOI لعنوانين مختلفين على خطأ في الاستيراد أو النسخ الببليوغرافي.',
                'Verify official DOI assignments in Crossref/DataCite for each reference.',
                'يرجى تدقيق معرف DOI الرسمي لكل مرجع على حدة.',
                ['doi' => $ref['doi'] ?? '']
            );
        }

        if ($reason === 'doi_metadata_mismatch' || $reason === 'retracted_work' || $reason === 'doi_not_found' || $reason === 'future_year') {
            $outFindings[] = $this->makeFinding(
                'suspicious_bibliographic_metadata',
                'bibliographic_metadata',
                'review_needed',
                'high',
                1.0,
                0.0,
                'issue',
                [$dispNum],
                "Bibliographic metadata anomaly on Reference #{$dispNum} ({$reason}): " . mb_substr($title, 0, 110, 'UTF-8'),
                "مؤشر شذوذ في البيانات الببليوغرافية للمرجع رقم #{$dispNum} ({$reason}).",
                'Metadata mismatches, unresolved DOIs, retracted notices, or future dates require verification before accepting the bibliography.',
                'تتطلب تعارضات البيانات الببليوغرافية أو معرفات DOI غير الموجودة أو السنوات المستقبلية التحقق التحريري.',
                'Ask the author to provide the exact published record or corrected DOI for Reference #' . $dispNum . '.',
                'اطلب من المؤلف تصحيح بيانات المرجع رقم #' . $r = $dispNum . ' أو تقديم السجل المنشور الصحيح.',
                ['reason_code' => $reason]
            );
        }

        // Impossible inverted page range (e.g., pp. 512-410) or duplicated identical page range within same venue+year
        $pages = trim((string) ($ref['pages'] ?? ''));
        if ($pages !== '' && preg_match('/^(\d+)\s*[\-\x{2013}\x{2014}]\s*(\d+)$/u', TextNormalizer::normalizeDigits($pages), $pm)) {
            $pStart = (int) $pm[1];
            $pEnd = (int) $pm[2];
            if ($pEnd < $pStart && strlen((string) $pEnd) >= strlen((string) $pStart)) {
                $outFindings[] = $this->makeFinding(
                    'inverted_page_range_metadata',
                    'bibliographic_metadata',
                    'advisory',
                    'high',
                    1.0,
                    0.0,
                    'pages',
                    [$dispNum],
                    "Reference #{$dispNum} contains an inverted or irregular page span ({$pages}).",
                    "المرجع رقم #{$dispNum} يحتوي على مدى صفحات معكوس أو غير متسق ({$pages}).",
                    'Typographical reversal during manual typing or OCR can produce descending page numbers.',
                    'قد ينتج هذا الخطأ عن خطأ طباعي أو عند الاستخراج الآلي من PDF.',
                    'Confirm accurate start and end page numbers for Reference #' . $dispNum . '.',
                    'يرجى مراجعة رقمي صفحة البداية والنهاية للمرجع رقم #' . $dispNum . '.',
                    ['pages' => $pages]
                );
            } else {
                $venue = TextNormalizer::normalizeForComparison((string) ($matched['venue'] ?? ($ref['venue'] ?? '')));
                $year = (string) ($ref['year'] ?? '');
                if ($venue !== '' && $year !== '') {
                    $spanKey = $venue . '|' . $year . '|' . $pStart . '-' . $pEnd;
                    if (isset($pageSpanSeen[$spanKey])) {
                        $outFindings[] = $this->makeFinding(
                            'duplicate_page_span_same_venue',
                            'bibliographic_metadata',
                            'advisory',
                            'medium',
                            2.0,
                            1.0,
                            'refs',
                            [$pageSpanSeen[$spanKey], $dispNum],
                            "References #" . $pageSpanSeen[$spanKey] . " and #{$dispNum} claim identical venue, year ({$year}), and page range ({$pages}).",
                            "المرجعان #" . $pageSpanSeen[$spanKey] . " و#{$dispNum} يشتركان في نفس المجلة والسنة ({$year}) ومدى الصفحات ({$pages}).",
                            'Duplicate venue+year+pages across differently formatted citations may signal duplicated entries or typographical page reuse.',
                            'قد يشير تطابق المجلة والسنة ونطاق الصفحات بين إدخالين إلى تكرار مقنع أو خطأ نسخ رقمي.',
                            'Verify both citations resolve to separate articles.',
                            'يُرجى التحقق من أن المرجعين يعودان لمقالتين مستقلتين فعلاً.',
                            ['pages' => $pages, 'year' => $year]
                        );
                    } else {
                        $pageSpanSeen[$spanKey] = $dispNum;
                    }
                }
            }
        }
    }

    /**
     * @param array<int|string, string> $authors
     * @return string[]
     */
    private function extractAuthorSurnames(array $authors): array
    {
        $surnames = [];
        foreach ($authors as $authorName) {
            if (!is_string($authorName) || trim($authorName) === '') {
                continue;
            }
            $clean = trim($authorName);
            $parts = preg_split('/[\s,،]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts === []) {
                continue;
            }
            $cands = [end($parts)];
            if (str_contains($clean, ',') || str_contains($clean, '،')) {
                $cands[] = $parts[0];
            }
            foreach ($cands as $c) {
                $norm = TextNormalizer::normalizeArabicSurname((string) $c);
                if (mb_strlen($norm, 'UTF-8') >= 3) {
                    $surnames[$norm] = true;
                }
            }
        }
        return array_keys($surnames);
    }

    private function journalsMatch(string $normA, string $normB): bool
    {
        if ($normA === $normB) {
            return true;
        }
        if (mb_strlen($normA, 'UTF-8') >= 8 && mb_strlen($normB, 'UTF-8') >= 8) {
            if (str_contains($normA, $normB) || str_contains($normB, $normA)) {
                return true;
            }
        }
        return TextNormalizer::similarityScore($normA, $normB) >= 0.88;
    }

    /**
     * @param array<string, mixed> $ref
     * @param array<string, mixed> $matched
     * @return string[]
     */
    private function extractRefInstitutions(array $ref, array $matched): array
    {
        $insts = [];
        foreach (['institutions', 'affiliations'] as $k) {
            if (!empty($matched[$k]) && is_array($matched[$k])) {
                foreach ($matched[$k] as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $insts[] = trim($item);
                    } elseif (is_array($item) && !empty($item['display_name'])) {
                        $insts[] = trim((string) $item['display_name']);
                    }
                }
            }
            if (!empty($ref[$k]) && is_array($ref[$k])) {
                foreach ($ref[$k] as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $insts[] = trim($item);
                    }
                }
            }
        }

        // Also scan raw reference text & publisher for explicit University / Institute / Agency mentions
        $raw = (string) ($ref['raw_text'] ?? '') . ' ' . (string) ($matched['publisher'] ?? '');
        if (preg_match_all('/\b(?:[A-Z][A-Za-z\-]+\s+){1,4}(?:University|Institute|Hospital|College|Academy|Laboratory|Ministry|Organization|Organisation)\b|(?:University\s+of\s+[A-Z][A-Za-z\-]+(?:\s+[A-Z][A-Za-z\-]+)?)|(?:جامعة|معهد|كلية|وزارة|مركز|هيئة|منظمة)\s+[\p{Arabic}\p{L}]+(?:\s+[\p{Arabic}\p{L}]+){0,3}/u', $raw, $im)) {
            foreach ($im[0] as $match) {
                $clean = trim($match);
                if (mb_strlen($clean, 'UTF-8') >= 6) {
                    $insts[] = $clean;
                }
            }
        }

        return array_values(array_unique($insts));
    }

    /**
     * Computes Herfindahl-Hirschman Index (0..1) across entity citation shares.
     *
     * @param int[] $counts
     */
    private function computeHhi(array $counts, int $totalUnique): float
    {
        if ($counts === [] || $totalUnique <= 0) {
            return 0.0;
        }
        $sum = array_sum($counts);
        $denom = max($totalUnique, $sum);
        $hhi = 0.0;
        foreach ($counts as $c) {
            $s = $c / $denom;
            $hhi += $s * $s;
        }
        return round(min(1.0, $hhi), 4);
    }

    /**
     * Computes normalized Shannon entropy (0 = completely concentrated, 1 = uniform spread).
     *
     * @param int[] $counts
     */
    private function computeNormalizedEntropy(array $counts): float
    {
        $k = count($counts);
        if ($k <= 1) {
            return $k === 1 ? 0.0 : 1.0;
        }
        $total = array_sum($counts);
        if ($total <= 0) {
            return 1.0;
        }
        $entropy = 0.0;
        foreach ($counts as $c) {
            if ($c <= 0) {
                continue;
            }
            $p = $c / $total;
            $entropy -= $p * log($p);
        }
        $maxEntropy = log($k);
        return $maxEntropy > 0 ? round(max(0.0, min(1.0, $entropy / $maxEntropy)), 4) : 0.0;
    }

    /**
     * @param int[] $sortedDescCounts
     */
    private function topNSharePct(array $sortedDescCounts, int $totalUnique, int $n): float
    {
        if ($sortedDescCounts === [] || $totalUnique <= 0) {
            return 0.0;
        }
        $top = array_sum(array_slice($sortedDescCounts, 0, $n));
        return round(min(100.0, ($top / max($totalUnique, $top)) * 100.0), 1);
    }

    /**
     * @param int[] $years
     * @param array<int, int> $yearCounts
     * @return array<string, mixed>
     */
    private function computeYearDistribution(array $years, array $yearCounts, int $currentYear, int $missingCount, int $totalUnique): array
    {
        sort($years);
        $cnt = count($years);
        if ($cnt === 0) {
            return [
                'dated_references_count' => 0,
                'missing_year_count' => $missingCount,
                'min_year' => null,
                'max_year' => null,
                'median_year' => null,
                'year_iqr' => 0,
                'recent_5y_pct' => 0.0,
                'recent_10y_pct' => 0.0,
                'peak_year' => null,
                'peak_year_count' => 0,
                'single_year_peak_pct' => 0.0,
            ];
        }

        $q1 = $years[(int) floor(($cnt - 1) * 0.25)];
        $median = $years[(int) floor(($cnt - 1) * 0.50)];
        $q3 = $years[(int) floor(($cnt - 1) * 0.75)];
        $recent5y = count(array_filter($years, static fn(int $y): bool => $y >= $currentYear - 5));
        $recent10y = count(array_filter($years, static fn(int $y): bool => $y >= $currentYear - 10));

        arsort($yearCounts);
        $peakYear = (int) array_key_first($yearCounts);
        $peakCount = (int) ($yearCounts[$peakYear] ?? 0);

        return [
            'dated_references_count' => $cnt,
            'missing_year_count' => $missingCount,
            'min_year' => $years[0],
            'max_year' => $years[$cnt - 1],
            'median_year' => $median,
            'year_iqr' => max(0, $q3 - $q1),
            'recent_5y_pct' => round(($recent5y / $cnt) * 100, 1),
            'recent_10y_pct' => round(($recent10y / $cnt) * 100, 1),
            'peak_year' => $peakYear,
            'peak_year_count' => $peakCount,
            'single_year_peak_pct' => round(($peakCount / $cnt) * 100, 1),
        ];
    }

    /**
     * @param int[] $refIndices
     * @param array<string, mixed> $evidence
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        float $indicatorValue,
        float $threshold,
        string $unit,
        array $refIndices,
        string $msgEn,
        string $msgAr,
        string $contextEn,
        string $contextAr,
        string $recEn,
        string $recAr,
        array $evidence
    ): array {
        return [
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'indicator_value' => $indicatorValue,
            'threshold' => $threshold,
            'unit' => $unit,
            'affected_reference_indices' => array_values(array_unique(array_map('intval', $refIndices))),
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'contextual_explanation_en' => $contextEn,
            'contextual_explanation_ar' => $contextAr,
            'recommendation_en' => $recEn,
            'recommendation_ar' => $recAr,
            'evidence' => $evidence,
        ];
    }

    /**
     * @param array<string, int|float> $thresholds
     * @return array<string, mixed>
     */
    private function disabledReport(array $thresholds): array
    {
        return [
            'enabled' => false,
            'status' => 'disabled',
            'thresholds_applied' => $thresholds,
            'distinction_breakdown' => [],
            'statistical_indicators' => [],
            'findings' => [],
            'editorial_disclaimer_en' => 'Statistical anomalies reflect bibliographic patterns only and do not infer manipulation or misconduct.',
            'editorial_disclaimer_ar' => 'المؤشرات الإحصائية تعبر عن أنماط ببليوغرافية فقط ولا تفترض أي تلاعب أو مخالفة.',
            'summary' => [
                'total_anomalies_count' => 0,
                'review_needed_count' => 0,
                'advisory_count' => 0,
                'anomaly_health_score' => 100,
            ],
        ];
    }
}
