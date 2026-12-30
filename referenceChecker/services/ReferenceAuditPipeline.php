<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class ReferenceAuditPipeline
{
    private DocumentExtractor $extractor;
    private ReferenceParser $parser;
    private CitationMatcher $matcher;
    private AcademicVerifier $verifier;
    private ManuscriptElementAuditor $elementAuditor;
    private EditorialForensicsAuditor $forensicsAuditor;

    public function __construct(
        ?DocumentExtractor $extractor = null,
        ?ReferenceParser $parser = null,
        ?CitationMatcher $matcher = null,
        ?AcademicVerifier $verifier = null,
        ?ManuscriptElementAuditor $elementAuditor = null,
        ?EditorialForensicsAuditor $forensicsAuditor = null
    ) {
        $this->extractor = $extractor ?? new DocumentExtractor();
        $this->parser = $parser ?? new ReferenceParser();
        $this->matcher = $matcher ?? new CitationMatcher();
        $this->verifier = $verifier ?? new AcademicVerifier();
        $this->elementAuditor = $elementAuditor ?? new ManuscriptElementAuditor();
        $this->forensicsAuditor = $forensicsAuditor ?? new EditorialForensicsAuditor();
    }

    /**
     * Runs the complete extraction -> bibliography parsing -> metadata enrichment ->
     * in-text citation cross-check -> scientific element cross-reference audit ->
     * API verification -> editorial forensics pipeline.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function run(string $filePath, ?string $originalFileName = null, array $options = []): array
    {
        $startedAt = microtime(true);
        $ext = $originalFileName !== null ? pathinfo($originalFileName, PATHINFO_EXTENSION) : pathinfo($filePath, PATHINFO_EXTENSION);

        // 1. Extract text, footnotes, numbering, hyperlinks, embedded citations, and structural counts
        $extracted = $this->extractor->extract($filePath, $ext, [
            'enable_ocr' => array_key_exists('enable_ocr', $options) ? (bool) $options['enable_ocr'] : true,
        ]);
        $warnings = $extracted['warnings'];

        // Optional GROBID enrichment for PDF manuscripts when server URL is configured
        $metadataPool = is_array($extracted['embedded_citations'] ?? null) ? $extracted['embedded_citations'] : [];
        $grobidUrl = trim((string) ($options['grobid_url'] ?? ''));
        if ($grobidUrl !== '' && $extracted['format'] === 'pdf') {
            $grobidClient = new GrobidReferenceClient();
            $grobidItems = $grobidClient->extractReferencesFromPdf($filePath, $grobidUrl);
            if ($grobidItems !== []) {
                $metadataPool = array_merge($metadataPool, $grobidItems);
            }
        }

        // 2. Parse body vs references vs post-references (appendices/tables/figures)
        $parsed = $this->parser->parse($extracted['paragraphs']);
        $references = $parsed['references'];
        $synthesizedFrom = null;

        if (!$parsed['section_found'] && $references === []) {
            $fallback = $this->parser->synthesizeReferencesFromFallback($extracted['footnotes'], $metadataPool);
            if ($fallback['references'] !== []) {
                $references = $fallback['references'];
                $synthesizedFrom = $fallback['source'];
                $parsed['section_found'] = true;
                $warnings[] = $synthesizedFrom === 'embedded_citations'
                    ? 'No bibliography heading was found; references were extracted from embedded Zotero/Mendeley/Word/GROBID metadata.'
                    : 'No bibliography heading was found; references were synthesized from scholarly footnotes.';
            } else {
                $warnings[] = 'Could not detect a References/Bibliography section heading (e.g., "References" or "المصادر والمراجع").';
            }
        } elseif (!$parsed['section_found']) {
            $warnings[] = 'Could not detect a References/Bibliography section heading (e.g., "References" or "المصادر والمراجع").';
        }

        // Enrich parsed references with embedded Zotero/Mendeley/Word Sources/BibTeX/GROBID metadata
        if ($references !== [] && $metadataPool !== []) {
            $references = $this->parser->enrichReferencesWithMetadata($references, $metadataPool);
        }

        // 3. Cross-check in-text & footnote usage + orphan citations
        $matched = $this->matcher->match(
            $references,
            $parsed['body_paragraphs'],
            $extracted['footnotes'],
            $parsed['is_numbered_style']
        );

        // 3b. Audit selectable in-text cross-references to tables, figures, images, equations, appendices, algorithms
        $crossRefTypes = isset($options['cross_ref_types']) && is_array($options['cross_ref_types'])
            ? $options['cross_ref_types']
            : null;
        $structuralCounts = is_array($extracted['structural_counts'] ?? null) ? $extracted['structural_counts'] : [];
        $structuralCounts['format'] = $extracted['format'];
        $crossRefs = $this->elementAuditor->audit(
            $parsed['body_paragraph_items'] ?? [],
            $parsed['post_reference_items'] ?? [],
            $extracted['footnotes'],
            $crossRefTypes,
            $structuralCounts
        );

        // 4. Verify authenticity against free open academic databases & URL/OJS metadata
        $verifiedRefs = $this->verifier->verifyAll($matched['references']);

        // 4b. Editorial integrity & forensics (recency, self-citation, stacking, style consistency, URL health)
        $forensics = $this->forensicsAuditor->audit($verifiedRefs, $options);

        // 5. Compute summary metrics, editorial recommendation & enriched citations list
        $summary = $this->computeSummary($verifiedRefs, $matched['orphan_citations'], $parsed['section_found'], $crossRefs, $forensics);
        $enrichedCitationsRaw = $this->buildEnrichedCitationsRaw($verifiedRefs, $parsed['is_numbered_style']);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'meta' => [
                'file_name' => $originalFileName ?? basename($filePath),
                'format' => $extracted['format'],
                'section_found' => $parsed['section_found'],
                'section_heading' => $parsed['section_heading'],
                'synthesized_from' => $synthesizedFrom,
                'is_numbered_style' => $parsed['is_numbered_style'],
                'footnotes_count' => count($extracted['footnotes']),
                'body_paragraphs_count' => count($parsed['body_paragraphs']),
                'embedded_citations_count' => count($metadataPool),
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'duration_ms' => $durationMs,
            ],
            'warnings' => $warnings,
            'summary' => $summary,
            'references' => $verifiedRefs,
            'orphan_citations' => $matched['orphan_citations'],
            'cross_references' => $crossRefs,
            'forensics' => $forensics,
            'enriched_citations_raw' => $enrichedCitationsRaw,
        ];
    }

    /**
     * Formats clean bibliography lines (duplicates omitted, verified missing DOIs appended)
     * ready to paste or sync into OJS 3.5's Publication Citations field.
     *
     * @param array<int, array<string, mixed>> $references
     */
    private function buildEnrichedCitationsRaw(array $references, bool $isNumberedStyle): string
    {
        $lines = [];
        foreach ($references as $ref) {
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $text = trim((string) ($ref['enriched_text'] ?? $ref['raw_text'] ?? ''));
            if ($text === '') {
                continue;
            }
            if ($isNumberedStyle) {
                $num = (int) ($ref['explicit_number'] ?? $ref['index'] ?? (count($lines) + 1));
                $lines[] = '[' . $num . '] ' . $text;
            } else {
                $lines[] = $text;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array{citation: string, type: string, snippet: string}> $orphanCitations
     * @param array<string, mixed> $crossRefs
     * @param array<string, mixed> $forensics
     * @return array<string, mixed>
     */
    private function computeSummary(array $references, array $orphanCitations, bool $sectionFound, array $crossRefs = [], array $forensics = []): array
    {
        $total = count($references);
        $verified = 0;
        $partial = 0;
        $suspicious = 0;
        $unverified = 0;
        $cited = 0;
        $uncited = 0;
        $duplicates = 0;
        $withDoi = 0;
        $missingDoiFound = 0;

        foreach ($references as $ref) {
            $status = (string) ($ref['verification']['verification_status'] ?? 'unverified');
            match ($status) {
                'verified' => $verified++,
                'partial_match' => $partial++,
                'suspicious' => $suspicious++,
                default => $unverified++,
            };

            if (!empty($ref['is_cited'])) {
                $cited++;
            } else {
                $uncited++;
            }

            if (!empty($ref['is_duplicate'])) {
                $duplicates++;
            }

            if (!empty($ref['doi'])) {
                $withDoi++;
            } elseif (!empty($ref['verification']['discovered_doi'])) {
                $missingDoiFound++;
            }
        }

        // Compute Reference Integrity Score (0..100)
        $score = 0;
        if ($total > 0) {
            $authenticityPoints = (($verified * 1.0) + ($partial * 0.65) + ($unverified * 0.25)) / $total;
            $citationPoints = $cited / $total;
            $rawScore = ($authenticityPoints * 65.0) + ($citationPoints * 35.0);
            $penalty = ($suspicious * 8.0) + ($duplicates * 3.0) + (min(10, count($orphanCitations)) * 2.5);
            $score = (int) round(max(0.0, min(100.0, $rawScore - $penalty)));
        }

        $crSummary = is_array($crossRefs['summary'] ?? null) ? $crossRefs['summary'] : [];
        $crEnabled = !empty($crossRefs['enabled']);
        $crIssuesCount = (int) ($crSummary['total_issues_count'] ?? 0);
        $forensicsWarningsCount = (int) ($forensics['warnings_count'] ?? 0);
        $forensicsAlertsCount = (int) ($forensics['alerts_count'] ?? 0);

        $recommendation = 'ready';
        if (!$sectionFound || $total === 0 || $suspicious > 0 || $score < 55) {
            $recommendation = 'high_risk';
        } elseif ($uncited > 0 || $unverified > 0 || $partial > 0 || count($orphanCitations) > 0 || $duplicates > 0 || $score < 82) {
            $recommendation = 'review_needed';
        } elseif (($crEnabled && $crIssuesCount > 0) || $forensicsWarningsCount > 0) {
            $recommendation = 'review_needed';
        }

        return [
            'total_references' => $total,
            'verified_count' => $verified,
            'partial_count' => $partial,
            'suspicious_count' => $suspicious,
            'unverified_count' => $unverified,
            'cited_count' => $cited,
            'uncited_count' => $uncited,
            'orphan_citations_count' => count($orphanCitations),
            'duplicate_count' => $duplicates,
            'with_doi_count' => $withDoi,
            'missing_doi_found_count' => $missingDoiFound,
            'integrity_score' => $score,
            'recommendation_level' => $recommendation,
            'cross_ref_enabled' => $crEnabled,
            'cross_ref_total_elements' => (int) ($crSummary['total_elements'] ?? 0),
            'cross_ref_cited_count' => (int) ($crSummary['cited_elements'] ?? 0),
            'cross_ref_uncited_count' => (int) ($crSummary['uncited_elements'] ?? 0),
            'cross_ref_missing_count' => (int) ($crSummary['missing_targets_count'] ?? 0),
            'cross_ref_positional_count' => (int) ($crSummary['positional_warnings_count'] ?? 0),
            'cross_ref_numbering_issues_count' => (int) ($crSummary['numbering_issues_count'] ?? 0),
            'cross_ref_issues_count' => $crIssuesCount,
            'recent_5y_pct' => (int) ($forensics['recency']['recent_5y_pct'] ?? 0),
            'self_citation_pct' => (int) ($forensics['self_citation']['self_citation_pct'] ?? 0),
            'broken_urls_count' => (int) ($forensics['links_and_venues']['broken_urls_count'] ?? 0),
            'forensics_alerts_count' => $forensicsAlertsCount,
            'forensics_warnings_count' => $forensicsWarningsCount,
        ];
    }
}
