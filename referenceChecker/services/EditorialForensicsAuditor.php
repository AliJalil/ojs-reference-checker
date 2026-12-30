<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class EditorialForensicsAuditor
{
    /**
     * Computes editorial integrity forensics: reference recency (5y/10y/median),
     * submission author self-citation rate, single-author/venue citation stacking,
     * citation style consistency, and external URL/DOAJ/correction indicators.
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(array $references, array $options = []): array
    {
        $currentYear = (int) ($options['current_year'] ?? date('Y'));
        $minRecent5yPct = isset($options['min_recent_5y_pct']) ? (int) $options['min_recent_5y_pct'] : 30;
        $maxSelfCitationPct = isset($options['max_self_citation_pct']) ? (int) $options['max_self_citation_pct'] : 25;
        $submissionAuthors = is_array($options['submission_authors'] ?? null) ? $options['submission_authors'] : [];

        // Extract normalized submission author surnames for self-citation detection
        $subAuthorSurnames = [];
        foreach ($submissionAuthors as $authorName) {
            if (!is_string($authorName)) {
                continue;
            }
            $clean = trim($authorName);
            if ($clean === '') {
                continue;
            }
            $parts = preg_split('/[\s,،]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts === []) {
                continue;
            }
            // Check both last token (Given Family) and first token (Family, Given)
            $candidates = [end($parts)];
            if (str_contains($clean, ',') || str_contains($clean, '،')) {
                $candidates[] = $parts[0];
            }
            foreach ($candidates as $cand) {
                $norm = TextNormalizer::normalizeArabicSurname((string) $cand);
                if (mb_strlen($norm, 'UTF-8') >= 3) {
                    $subAuthorSurnames[$norm] = true;
                }
            }
        }
        $subAuthorKeys = array_keys($subAuthorSurnames);

        // Deduplicate bibliography entries for accurate statistical denominators
        $uniqueRefs = [];
        foreach ($references as $ref) {
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $uniqueRefs[] = $ref;
        }
        $totalUnique = count($uniqueRefs);

        // Recency counters
        $years = [];
        $recent5y = 0;
        $recent10y = 0;
        $older = 0;
        $missingYear = 0;
        $withoutDoi = 0;

        // Self-citation & stacking counters
        $selfCitedCount = 0;
        $selfCitedNumbers = [];
        $authorCounts = []; // norm => ['label' => string, 'count' => int]
        $venueCounts = [];  // norm => ['label' => string, 'count' => int]

        // Citation style counters
        $numericOnlyCount = 0;
        $authorYearOnlyCount = 0;
        $footnoteOnlyCount = 0;
        $totalCitedForStyle = 0;

        // Link & venue integrity counters
        $urlsChecked = 0;
        $aliveUrls = 0;
        $brokenUrls = 0;
        $suspiciousUrls = 0;
        $doajCount = 0;
        $correctionsCount = 0;
        $retractedCount = 0;

        foreach ($uniqueRefs as $ref) {
            $num = (int) ($ref['explicit_number'] ?? $ref['index'] ?? 0);
            $year = isset($ref['year']) && is_numeric($ref['year']) ? (int) $ref['year'] : null;
            if ($year !== null && $year >= 1900 && $year <= $currentYear + 1) {
                $years[] = $year;
                if ($year >= $currentYear - 5) {
                    $recent5y++;
                }
                if ($year >= $currentYear - 10) {
                    $recent10y++;
                } else {
                    $older++;
                }
            } else {
                $missingYear++;
            }

            $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
            if (empty($ref['doi']) && empty($ver['discovered_doi'])) {
                $withoutDoi++;
            }

            // Self-citation check
            $refSurnames = is_array($ref['author_surnames'] ?? null) ? $ref['author_surnames'] : [];
            if ($subAuthorKeys !== [] && $refSurnames !== []) {
                $matchedSelf = false;
                foreach ($refSurnames as $rs) {
                    $normRs = TextNormalizer::normalizeArabicSurname((string) $rs);
                    if (mb_strlen($normRs, 'UTF-8') < 3) {
                        continue;
                    }
                    if (in_array($normRs, $subAuthorKeys, true)) {
                        $matchedSelf = true;
                        break;
                    }
                }
                if ($matchedSelf) {
                    $selfCitedCount++;
                    $selfCitedNumbers[] = $num;
                }
            }

            // Author stacking (count each surname at most once per reference)
            $seenAuthorInRef = [];
            foreach ($refSurnames as $rs) {
                $label = trim((string) $rs);
                $normRs = TextNormalizer::normalizeArabicSurname($label);
                if (mb_strlen($normRs, 'UTF-8') < 3 || isset($seenAuthorInRef[$normRs])) {
                    continue;
                }
                $seenAuthorInRef[$normRs] = true;
                if (!isset($authorCounts[$normRs])) {
                    $authorCounts[$normRs] = ['label' => $label, 'count' => 0];
                }
                $authorCounts[$normRs]['count']++;
            }

            // Venue stacking
            $matchedRecord = is_array($ver['matched_record'] ?? null) ? $ver['matched_record'] : [];
            $venue = trim((string) ($matchedRecord['venue'] ?? ($ref['venue'] ?? '')));
            if ($venue !== '' && mb_strlen($venue, 'UTF-8') >= 4 && mb_strlen($venue, 'UTF-8') <= 140) {
                $normVenue = TextNormalizer::normalizeForComparison($venue);
                if (mb_strlen($normVenue, 'UTF-8') >= 4) {
                    if (!isset($venueCounts[$normVenue])) {
                        $venueCounts[$normVenue] = ['label' => $venue, 'count' => 0];
                    }
                    $venueCounts[$normVenue]['count']++;
                }
            }

            // Citation style consistency
            $methods = is_array($ref['citation_methods'] ?? null) ? $ref['citation_methods'] : [];
            if (!empty($ref['is_cited']) && $methods !== []) {
                $totalCitedForStyle++;
                $hasNum = in_array('numeric', $methods, true) || in_array('numeric_footnote', $methods, true);
                $hasAy = in_array('author_year', $methods, true);
                $hasFn = in_array('author_year_footnote', $methods, true) || in_array('footnote_title', $methods, true) || in_array('footnote_ibid', $methods, true);
                if ($hasNum && !$hasAy) {
                    $numericOnlyCount++;
                } elseif ($hasAy && !$hasNum) {
                    $authorYearOnlyCount++;
                } elseif (!$hasNum && !$hasAy && $hasFn) {
                    $footnoteOnlyCount++;
                }
            }

            // Links, DOAJ & update notices
            $urlStatus = (string) ($ver['url_status'] ?? '');
            if ($urlStatus !== '') {
                $urlsChecked++;
                if ($urlStatus === 'alive') {
                    $aliveUrls++;
                } elseif ($urlStatus === 'broken') {
                    $brokenUrls++;
                }
            }
            $discrepancies = is_array($ver['discrepancies'] ?? null) ? $ver['discrepancies'] : [];
            if (in_array('suspicious_venue_url', $discrepancies, true)) {
                $suspiciousUrls++;
            }
            if (!empty($matchedRecord['is_doaj'])) {
                $doajCount++;
            }
            if (!empty($matchedRecord['has_correction'])) {
                $correctionsCount++;
            }
            if (($ver['reason_code'] ?? '') === 'retracted_work' || !empty($matchedRecord['is_retracted'])) {
                $retractedCount++;
            }
        }

        // Compute recency stats
        sort($years);
        $datedCount = count($years);
        $oldestYear = $datedCount > 0 ? $years[0] : null;
        $newestYear = $datedCount > 0 ? $years[$datedCount - 1] : null;
        $medianYear = null;
        if ($datedCount > 0) {
            $mid = intdiv($datedCount, 2);
            $medianYear = ($datedCount % 2 === 1)
                ? $years[$mid]
                : (int) round(($years[$mid - 1] + $years[$mid]) / 2);
        }
        $recent5yPct = $datedCount > 0 ? (int) round(($recent5y / $datedCount) * 100) : 0;
        $recent10yPct = $datedCount > 0 ? (int) round(($recent10y / $datedCount) * 100) : 0;

        // Compute self-citation & stacking stats
        $selfCitationPct = ($totalUnique > 0 && $subAuthorKeys !== [])
            ? (int) round(($selfCitedCount / $totalUnique) * 100)
            : 0;

        usort($authorCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        $topAuthor = $authorCounts[0] ?? null;
        $topAuthorPct = ($topAuthor !== null && $totalUnique > 0)
            ? (int) round(($topAuthor['count'] / $totalUnique) * 100)
            : 0;

        usort($venueCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        $topVenue = $venueCounts[0] ?? null;
        $topVenuePct = ($topVenue !== null && $totalUnique > 0)
            ? (int) round(($topVenue['count'] / $totalUnique) * 100)
            : 0;

        // Dominant citation style
        $isMixedStyle = ($numericOnlyCount >= 1 && $authorYearOnlyCount >= 1);
        $dominantStyle = 'none';
        if ($isMixedStyle) {
            $dominantStyle = 'mixed';
        } elseif ($numericOnlyCount > 0 && $numericOnlyCount >= $footnoteOnlyCount) {
            $dominantStyle = 'numbered';
        } elseif ($authorYearOnlyCount > 0 && $authorYearOnlyCount >= $footnoteOnlyCount) {
            $dominantStyle = 'author_year';
        } elseif ($footnoteOnlyCount > 0) {
            $dominantStyle = 'footnotes';
        }

        // Build structured alerts
        $alerts = [];
        if ($datedCount >= 5 && $minRecent5yPct > 0 && $recent5yPct < $minRecent5yPct) {
            $alerts[] = [
                'code' => 'low_reference_recency',
                'severity' => 'info',
                'value' => $recent5yPct,
                'threshold' => $minRecent5yPct,
                'detail' => $recent5yPct . '%',
            ];
        }
        if ($subAuthorKeys !== [] && $totalUnique >= 5 && $maxSelfCitationPct >= 0 && $selfCitationPct > $maxSelfCitationPct) {
            $alerts[] = [
                'code' => 'excessive_self_citation',
                'severity' => 'warning',
                'value' => $selfCitationPct,
                'threshold' => $maxSelfCitationPct,
                'detail' => $selfCitedCount . '/' . $totalUnique . ' (' . $selfCitationPct . '%)',
            ];
        }
        if ($totalUnique >= 5 && $topAuthor !== null && $topAuthor['count'] >= 4 && $topAuthorPct >= 35) {
            $alerts[] = [
                'code' => 'author_citation_stacking',
                'severity' => 'warning',
                'value' => $topAuthorPct,
                'threshold' => 35,
                'detail' => $topAuthor['label'] . ' (' . $topAuthor['count'] . '/' . $totalUnique . ')',
            ];
        }
        if ($totalUnique >= 5 && $topVenue !== null && $topVenue['count'] >= 4 && $topVenuePct >= 40) {
            $alerts[] = [
                'code' => 'venue_citation_stacking',
                'severity' => 'warning',
                'value' => $topVenuePct,
                'threshold' => 40,
                'detail' => $topVenue['label'] . ' (' . $topVenue['count'] . '/' . $totalUnique . ')',
            ];
        }
        if ($isMixedStyle) {
            $alerts[] = [
                'code' => 'mixed_citation_styles',
                'severity' => 'warning',
                'value' => $numericOnlyCount + $authorYearOnlyCount,
                'threshold' => 0,
                'detail' => $numericOnlyCount . ' / ' . $authorYearOnlyCount,
            ];
        }
        if ($brokenUrls > 0) {
            $alerts[] = [
                'code' => 'broken_external_urls',
                'severity' => 'warning',
                'value' => $brokenUrls,
                'threshold' => 0,
                'detail' => (string) $brokenUrls,
            ];
        }
        if ($suspiciousUrls > 0) {
            $alerts[] = [
                'code' => 'suspicious_venue_urls',
                'severity' => 'warning',
                'value' => $suspiciousUrls,
                'threshold' => 0,
                'detail' => (string) $suspiciousUrls,
            ];
        }
        if ($correctionsCount > 0) {
            $alerts[] = [
                'code' => 'correction_notices_present',
                'severity' => 'info',
                'value' => $correctionsCount,
                'threshold' => 0,
                'detail' => (string) $correctionsCount,
            ];
        }

        $warningsCount = count(array_filter($alerts, static fn(array $a): bool => $a['severity'] === 'warning'));

        return [
            'total_unique_references' => $totalUnique,
            'recency' => [
                'dated_count' => $datedCount,
                'missing_year_count' => $missingYear,
                'recent_5y_count' => $recent5y,
                'recent_5y_pct' => $recent5yPct,
                'recent_10y_count' => $recent10y,
                'recent_10y_pct' => $recent10yPct,
                'older_count' => $older,
                'oldest_year' => $oldestYear,
                'newest_year' => $newestYear,
                'median_year' => $medianYear,
                'without_doi_count' => $withoutDoi,
            ],
            'self_citation' => [
                'submission_authors_provided' => $subAuthorKeys !== [],
                'self_citation_count' => $selfCitedCount,
                'self_citation_pct' => $selfCitationPct,
                'self_cited_numbers' => $selfCitedNumbers,
                'top_author_name' => $topAuthor !== null ? $topAuthor['label'] : null,
                'top_author_count' => $topAuthor !== null ? $topAuthor['count'] : 0,
                'top_author_pct' => $topAuthorPct,
                'top_venue_name' => $topVenue !== null ? $topVenue['label'] : null,
                'top_venue_count' => $topVenue !== null ? $topVenue['count'] : 0,
                'top_venue_pct' => $topVenuePct,
            ],
            'style_consistency' => [
                'dominant_style' => $dominantStyle,
                'is_mixed_style' => $isMixedStyle,
                'numeric_only_count' => $numericOnlyCount,
                'author_year_only_count' => $authorYearOnlyCount,
                'footnote_only_count' => $footnoteOnlyCount,
                'total_cited_analyzed' => $totalCitedForStyle,
            ],
            'links_and_venues' => [
                'urls_checked_count' => $urlsChecked,
                'alive_urls_count' => $aliveUrls,
                'broken_urls_count' => $brokenUrls,
                'suspicious_urls_count' => $suspiciousUrls,
                'doaj_indexed_count' => $doajCount,
                'correction_notices_count' => $correctionsCount,
                'retracted_count' => $retractedCount,
            ],
            'alerts' => $alerts,
            'alerts_count' => count($alerts),
            'warnings_count' => $warningsCount,
        ];
    }
}
