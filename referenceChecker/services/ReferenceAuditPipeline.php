<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\Modules\AuditContext;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorInterface;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorRegistry;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorSdk;
use APP\plugins\generic\referenceChecker\services\Modules\BuiltInCoreModule;
use APP\plugins\generic\referenceChecker\services\Modules\ProviderAdapterInterface;
use APP\plugins\generic\referenceChecker\services\Modules\ProviderAdapterRegistry;
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;

/**
 * Orchestrates extraction, parsing, citation matching, and modular execution of
 * registered AuditorInterface modules via AuditorRegistry + ProviderAdapterRegistry.
 *
 * New audit modules can register cleanly via registerModule(), filesystem auto-discovery
 * (referenceChecker/custom_modules/), or OJS hooks without modifying this file.
 */
class ReferenceAuditPipeline
{
    private DocumentExtractor $extractor;
    private ReferenceParser $parser;
    private CitationMatcher $matcher;
    private AcademicVerifier $verifier;
    private EditorialPolicyEngine $policyEngine;
    private AuditorRegistry $auditorRegistry;
    private ProviderAdapterRegistry $providerRegistry;

    public function __construct(
        ?DocumentExtractor $extractor = null,
        ?ReferenceParser $parser = null,
        ?CitationMatcher $matcher = null,
        ?AcademicVerifier $verifier = null,
        ?ManuscriptElementAuditor $elementAuditor = null,
        ?EditorialForensicsAuditor $forensicsAuditor = null,
        ?CitationContextAnalyzer $contextAnalyzer = null,
        ?StatisticalReportingAuditor $statisticalAuditor = null,
        ?ResearchEthicsComplianceAuditor $ethicsAuditor = null,
        ?ResearchImageIntegrityAuditor $imageAuditor = null,
        ?AbstractConsistencyAuditor $abstractAuditor = null,
        ?ManuscriptStructureAuditor $structureAuditor = null,
        ?TextReuseAuditor $textReuseAuditor = null,
        ?EditorialAnomalyDetector $anomalyDetector = null,
        ?EditorialPolicyEngine $policyEngine = null,
        ?AuditorRegistry $auditorRegistry = null,
        ?ProviderAdapterRegistry $providerRegistry = null
    ) {
        $resolvedContextAnalyzer = $contextAnalyzer ?? new CitationContextAnalyzer();
        $this->extractor = $extractor ?? new DocumentExtractor();
        $this->parser = $parser ?? new ReferenceParser();
        $this->matcher = $matcher ?? new CitationMatcher($resolvedContextAnalyzer);
        $this->verifier = $verifier ?? new AcademicVerifier();
        $this->policyEngine = $policyEngine ?? new EditorialPolicyEngine();
        $this->providerRegistry = $providerRegistry ?? new ProviderAdapterRegistry();

        if ($auditorRegistry !== null) {
            $this->auditorRegistry = $auditorRegistry;
        } else {
            $this->auditorRegistry = new AuditorRegistry();
            $coreModules = BuiltInCoreModule::buildCoreModules(
                $elementAuditor ?? new ManuscriptElementAuditor(),
                $statisticalAuditor ?? new StatisticalReportingAuditor(),
                $ethicsAuditor ?? new ResearchEthicsComplianceAuditor(),
                $imageAuditor ?? new ResearchImageIntegrityAuditor(),
                $abstractAuditor ?? new AbstractConsistencyAuditor(),
                $structureAuditor ?? new ManuscriptStructureAuditor(),
                $textReuseAuditor ?? new TextReuseAuditor(),
                $this->verifier,
                $resolvedContextAnalyzer,
                $forensicsAuditor ?? new EditorialForensicsAuditor(),
                $anomalyDetector ?? new EditorialAnomalyDetector(),
                $this->policyEngine
            );
            foreach ($coreModules as $mod) {
                $this->auditorRegistry->register($mod);
            }
        }
    }

    public function getAuditorRegistry(): AuditorRegistry
    {
        return $this->auditorRegistry;
    }

    public function getProviderRegistry(): ProviderAdapterRegistry
    {
        return $this->providerRegistry;
    }

    public function registerModule(AuditorInterface $auditor): self
    {
        $this->auditorRegistry->register($auditor);
        return $this;
    }

    public function registerProviderAdapter(ProviderAdapterInterface $adapter): self
    {
        $this->providerRegistry->register($adapter);
        return $this;
    }

    /**
     * Runs extraction -> bibliography parsing -> in-text citation matching ->
     * dependency-ordered modular auditor pipeline -> summary aggregation.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function run(string $filePath, ?string $originalFileName = null, array $options = []): array
    {
        $startedAt = microtime(true);
        $effectivePolicy = $this->policyEngine->resolvePolicy($options);
        $options = PolicyTemplateRegistry::applyPolicyToAuditorOptions($effectivePolicy, $options);
        $ext = $originalFileName !== null ? pathinfo($originalFileName, PATHINFO_EXTENSION) : pathinfo($filePath, PATHINFO_EXTENSION);

        // Allow directory-based auto-discovery & OJS third-party hooks without modifying pipeline code
        $this->discoverExtensions($options);

        // 1. Extract text, footnotes, numbering, hyperlinks, embedded citations, and structural counts
        $extracted = $this->extractor->extract($filePath, $ext, [
            'enable_ocr' => array_key_exists('enable_ocr', $options) ? (bool) $options['enable_ocr'] : true,
        ]);
        $warnings = $extracted['warnings'];

        $authorsSource = !empty($options['submission_authors']) ? 'provided' : 'none';
        if ($authorsSource === 'none' && !empty($extracted['header_authors']) && is_array($extracted['header_authors'])) {
            $options['submission_authors'] = $extracted['header_authors'];
            $authorsSource = 'document_header';
        }

        $metadataPool = is_array($extracted['embedded_citations'] ?? null) ? $extracted['embedded_citations'] : [];
        $grobidUrl = trim((string) ($options['grobid_url'] ?? ''));
        if ($grobidUrl !== '' && $extracted['format'] === 'pdf') {
            $grobidClient = new GrobidReferenceClient();
            $grobidItems = $grobidClient->extractReferencesFromPdf($filePath, $grobidUrl);
            if ($grobidItems !== []) {
                $metadataPool = array_merge($metadataPool, $grobidItems);
            }
        }

        // 2. Parse body vs references vs post-references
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

        if ($references !== [] && $metadataPool !== []) {
            $references = $this->parser->enrichReferencesWithMetadata($references, $metadataPool);
        }

        // 3. Cross-check in-text & footnote/endnote usage + orphan citations + initial Citation Context Intelligence
        $matcherOptions = array_merge($options, [
            'body_paragraph_items' => $parsed['body_paragraph_items'] ?? [],
        ]);
        $matched = $this->matcher->match(
            $references,
            $parsed['body_paragraphs'],
            $extracted['footnotes'],
            $parsed['is_numbered_style'],
            $matcherOptions
        );

        // 4. Execute all registered core and third-party AuditorInterface modules in dependency+priority order
        $auditContext = new AuditContext(
            filePath: $filePath,
            originalFileName: $originalFileName ?? basename($filePath),
            format: (string) ($extracted['format'] ?? $ext),
            options: $options,
            extracted: $extracted,
            parsed: $parsed,
            matched: $matched,
            metadataPool: $metadataPool,
            providerRegistry: $this->providerRegistry
        );
        $auditContext->effectivePolicy = $effectivePolicy;
        $auditContext->warnings = $warnings;

        $moduleExecution = $this->auditorRegistry->executeAll($auditContext);

        $verifiedRefs = $auditContext->verifiedReferences;
        $crossRefs = $auditContext->crossRefs;
        $citationContext = $auditContext->citationContext;
        $forensics = $auditContext->forensics;
        $statisticalAudit = $auditContext->getReportSection('statistical_audit');
        $ethicsCompliance = $auditContext->getReportSection('ethics_compliance');
        $imageIntegrity = $auditContext->getReportSection('image_integrity');
        $abstractConsistency = $auditContext->getReportSection('abstract_consistency');
        $structureAudit = $auditContext->getReportSection('manuscript_structure');
        $textReuseAudit = $auditContext->getReportSection('text_reuse');
        $bibliographicAnomalies = $auditContext->getReportSection('bibliographic_anomalies');
        $editorialPolicy = $auditContext->getReportSection('editorial_policy');
        $revisionComparison = $auditContext->getReportSection('revision_comparison');

        // 5. Compute unified summary metrics & backward-compatible report payload
        $summary = $this->computeSummary(
            $verifiedRefs,
            $matched['orphan_citations'],
            $parsed['section_found'],
            $crossRefs,
            $forensics,
            $citationContext,
            $statisticalAudit,
            $ethicsCompliance,
            $imageIntegrity,
            $abstractConsistency,
            $structureAudit,
            $textReuseAudit,
            $bibliographicAnomalies,
            $editorialPolicy,
            $moduleExecution,
            $revisionComparison
        );

        // Align revised version summary scores inside revision_comparison once final summary is computed
        if (!empty($revisionComparison['enabled']) && is_array($revisionComparison['versions']['revised'] ?? null)) {
            $baseScore = (int) ($revisionComparison['versions']['base']['integrity_score'] ?? 0);
            $revScore = (int) ($summary['integrity_score'] ?? 0);
            $revisionComparison['versions']['revised']['integrity_score'] = $revScore;
            $revisionComparison['versions']['revised']['recommendation_level'] = (string) ($summary['recommendation_level'] ?? 'review_needed');
            $revisionComparison['score_deltas']['integrity_score_delta'] = $revScore - $baseScore;
            $revisionComparison['summary']['integrity_score_delta'] = $revScore - $baseScore;
        }

        $enrichedCitationsRaw = $this->buildEnrichedCitationsRaw($verifiedRefs, $parsed['is_numbered_style']);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $fileChecksum = isset($options['file_checksum']) && is_string($options['file_checksum']) && $options['file_checksum'] !== ''
            ? $options['file_checksum']
            : (is_file($filePath) ? (@hash_file('sha256', $filePath) ?: null) : null);

        $report = [
            'meta' => [
                'file_name' => $originalFileName ?? basename($filePath),
                'format' => $extracted['format'],
                'file_checksum' => $fileChecksum,
                'submission_id' => $options['submission_id'] ?? null,
                'submission_file_id' => $options['submission_file_id'] ?? null,
                'version_label' => (string) ($options['version_label'] ?? ''),
                'context_id' => (int) ($effectivePolicy['context_id'] ?? 0),
                'section_found' => $parsed['section_found'],
                'section_heading' => $parsed['section_heading'],
                'synthesized_from' => $synthesizedFrom,
                'is_numbered_style' => $parsed['is_numbered_style'],
                'footnotes_count' => count($extracted['footnotes']),
                'body_paragraphs_count' => count($parsed['body_paragraphs']),
                'body_word_count' => $auditContext->bodyWordCount,
                'embedded_citations_count' => count($metadataPool),
                'submission_authors_detected' => is_array($options['submission_authors'] ?? null) ? array_values($options['submission_authors']) : [],
                'submission_authors_source' => $authorsSource,
                'sdk_version' => AuditorSdk::SDK_VERSION,
                'auto_modification_performed' => false,
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'duration_ms' => $durationMs,
            ],
            'warnings' => $auditContext->warnings,
            'summary' => $summary,
            'references' => $verifiedRefs,
            'orphan_citations' => $matched['orphan_citations'],
            'citation_context' => $citationContext,
            'cross_references' => $crossRefs,
            'statistical_audit' => $statisticalAudit,
            'ethics_compliance' => $ethicsCompliance,
            'image_integrity' => $imageIntegrity,
            'abstract_consistency' => $abstractConsistency,
            'manuscript_structure' => $structureAudit,
            'text_reuse' => $textReuseAudit,
            'bibliographic_anomalies' => $bibliographicAnomalies,
            'editorial_policy' => $editorialPolicy,
            'revision_comparison' => $revisionComparison !== [] ? $revisionComparison : ['enabled' => false],
            'forensics' => $forensics,
            'modules' => [
                'sdk_version' => AuditorSdk::SDK_VERSION,
                'execution_order' => $moduleExecution['execution_order'],
                'registry' => $moduleExecution['registry'],
                'results' => $moduleExecution['results'],
                'custom_modules' => $moduleExecution['custom_modules'],
                'standardized_findings' => $moduleExecution['standardized_findings'],
            ],
            'enriched_citations_raw' => $enrichedCitationsRaw,
        ];

        // Expose custom module output sections directly by report_key without touching core keys
        foreach ($moduleExecution['custom_modules'] as $customRes) {
            $rKey = (string) ($customRes['report_key'] ?? '');
            if ($rKey !== '' && !isset($report[$rKey])) {
                $report[$rKey] = $customRes['data'];
            }
        }

        $report['dashboard_overview'] = (new DashboardAnalyticsService())->computeManuscriptOverview($report);
        $report['editorial_feedback'] = (new EditorialFeedbackAssistant())->generate(
            $report,
            is_array($options['feedback_decisions'] ?? null) ? $options['feedback_decisions'] : [],
            $options
        );

        return $report;
    }

    /**
     * Discovers external/third-party modules and provider adapters via:
     * 1. Explicit directories (`$options['module_directories']` or default `referenceChecker/custom_modules/`)
     * 2. Explicit module/provider instances in `$options['custom_modules']` / `$options['provider_adapters']`
     * 3. OJS 3.5 Extension Hooks (`ReferenceChecker::registerModules`, `ReferenceChecker::registerProviders`)
     *
     * @param array<string, mixed> $options
     */
    private function discoverExtensions(array $options): void
    {
        if (!empty($options['custom_modules']) && is_array($options['custom_modules'])) {
            foreach ($options['custom_modules'] as $mod) {
                if ($mod instanceof AuditorInterface) {
                    $this->auditorRegistry->register($mod);
                }
            }
        }

        if (!empty($options['provider_adapters']) && is_array($options['provider_adapters'])) {
            foreach ($options['provider_adapters'] as $adapter) {
                if ($adapter instanceof ProviderAdapterInterface) {
                    $this->providerRegistry->register($adapter);
                }
            }
        }

        $dirs = [];
        $pluginRoot = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
        $defaultCustomDir = dirname(__DIR__) . '/custom_modules';
        if (is_dir($defaultCustomDir)) {
            $dirs[] = $defaultCustomDir;
        }
        if (!empty($options['module_directories']) && is_array($options['module_directories'])) {
            $allowExternalDirs = !empty($options['allow_external_module_directories']);
            foreach ($options['module_directories'] as $d) {
                if (!is_string($d) || trim($d) === '') {
                    continue;
                }
                $realDir = realpath(trim($d));
                if ($realDir === false || !is_dir($realDir)) {
                    continue;
                }
                if (!$allowExternalDirs && !str_starts_with($realDir, $pluginRoot)) {
                    continue;
                }
                $dirs[] = $realDir;
            }
        }
        foreach (array_unique($dirs) as $dir) {
            $this->auditorRegistry->discoverFromDirectory($dir);
        }

        if (class_exists(\PKP\plugins\Hook::class)) {
            \PKP\plugins\Hook::call('ReferenceChecker::registerProviders', [$this->providerRegistry, $options]);
            \PKP\plugins\Hook::call('ReferenceChecker::registerModules', [$this->auditorRegistry, $options]);
        }
    }

    /**
     * Formats clean bibliography lines ready to paste or sync into OJS 3.5's Publication Citations field.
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
     * @param array<string, mixed> $moduleExecution
     * @return array<string, mixed>
     */
    private function computeSummary(
        array $references,
        array $orphanCitations,
        bool $sectionFound,
        array $crossRefs = [],
        array $forensics = [],
        array $citationContext = [],
        array $statisticalAudit = [],
        array $ethicsCompliance = [],
        array $imageIntegrity = [],
        array $abstractConsistency = [],
        array $structureAudit = [],
        array $textReuseAudit = [],
        array $bibliographicAnomalies = [],
        array $editorialPolicy = [],
        array $moduleExecution = [],
        array $revisionComparison = []
    ): array {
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
        $intelVerified = 0;
        $intelPartial = 0;
        $intelConflicting = 0;
        $intelUnverifiable = 0;
        $suggestedCorrections = 0;
        $retractedCount = 0;
        $noticeCount = 0;
        $duplicatedDoiCount = 0;
        $apisUnavailableCount = 0;

        foreach ($references as $ref) {
            $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
            $status = (string) ($ver['verification_status'] ?? 'unverified');
            match ($status) {
                'verified' => $verified++,
                'partial_match' => $partial++,
                'suspicious' => $suspicious++,
                default => $unverified++,
            };

            $intelStatus = (string) ($ver['intelligence_status'] ?? match ($status) {
                'verified' => 'verified',
                'partial_match' => 'partially_verified',
                'suspicious' => 'conflicting',
                default => 'unverifiable',
            });
            match ($intelStatus) {
                'verified' => $intelVerified++,
                'partially_verified' => $intelPartial++,
                'conflicting' => $intelConflicting++,
                default => $intelUnverifiable++,
            };

            if (!empty($ver['suggested_correction']['has_suggestion'])) {
                $suggestedCorrections++;
            }
            if (!empty($ver['editorial_notices']['is_retracted'])) {
                $retractedCount++;
            }
            if (!empty($ver['editorial_notices']['has_correction']) || !empty($ver['editorial_notices']['has_erratum']) || !empty($ver['editorial_notices']['has_expression_of_concern'])) {
                $noticeCount++;
            }
            if (!empty($ver['doi_diagnostics']['is_duplicated_doi'])) {
                $duplicatedDoiCount++;
            }
            if (($ver['reason_code'] ?? '') === 'apis_unavailable') {
                $apisUnavailableCount++;
            }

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
            } elseif (!empty($ver['discovered_doi'])) {
                $missingDoiFound++;
            }
        }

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

        $ccSummary = is_array($citationContext['summary'] ?? null) ? $citationContext['summary'] : [];
        $ccUnrelated = (int) ($ccSummary['potentially_unrelated_count'] ?? 0);
        $ccUnsupported = (int) ($ccSummary['unsupported_claims_count'] ?? 0);
        $ccConcentrationAlerts = (int) ($ccSummary['concentration_alerts_count'] ?? 0);

        $statSummary = is_array($statisticalAudit['summary'] ?? null) ? $statisticalAudit['summary'] : [];
        $statDeficiencies = (int) ($statSummary['deficiencies_count'] ?? 0);
        $statRecommendations = (int) ($statSummary['recommendations_count'] ?? 0);

        $ethicsSummary = is_array($ethicsCompliance['summary'] ?? null) ? $ethicsCompliance['summary'] : [];
        $ethicsVerificationCount = (int) ($ethicsSummary['verification_required_count'] ?? 0);
        $ethicsAdvisoryCount = (int) ($ethicsSummary['advisory_count'] ?? 0);
        $ethicsConflictsCount = (int) ($ethicsSummary['conflicts_count'] ?? 0);

        $imageSummary = is_array($imageIntegrity['summary'] ?? null) ? $imageIntegrity['summary'] : [];
        $imageExactCount = (int) ($imageSummary['exact_duplicates_count'] ?? 0);
        $imagePotentialCount = (int) ($imageSummary['potential_duplicates_count'] ?? 0);
        $imageInconclusiveCount = (int) ($imageSummary['inconclusive_count'] ?? 0);

        $absSummary = is_array($abstractConsistency['summary'] ?? null) ? $abstractConsistency['summary'] : [];
        $absMajorCount = (int) ($absSummary['major_discrepancies_count'] ?? 0);
        $absVerifCount = (int) ($absSummary['verification_needed_count'] ?? 0);

        $strSummary = is_array($structureAudit['summary'] ?? null) ? $structureAudit['summary'] : [];
        $strDeficienciesCount = (int) ($strSummary['deficiencies_count'] ?? 0);

        $reuseSummary = is_array($textReuseAudit['summary'] ?? null) ? $textReuseAudit['summary'] : [];
        $reuseReviewCount = (int) ($reuseSummary['review_recommended_count'] ?? 0);

        $anomalySummary = is_array($bibliographicAnomalies['summary'] ?? null) ? $bibliographicAnomalies['summary'] : [];
        $anomalyIndicators = is_array($bibliographicAnomalies['statistical_indicators'] ?? null) ? $bibliographicAnomalies['statistical_indicators'] : [];
        $anomalyReviewCount = (int) ($anomalySummary['review_needed_count'] ?? 0);

        $policySummary = is_array($editorialPolicy['summary'] ?? null) ? $editorialPolicy['summary'] : [];
        $policyMeta = is_array($editorialPolicy['policy_meta'] ?? null) ? $editorialPolicy['policy_meta'] : [];
        $policyBlockingCount = (int) ($policySummary['blocking_count'] ?? 0);
        $policyWarningCount = (int) ($policySummary['warnings_count'] ?? 0);
        $policyRecommendationCount = (int) ($policySummary['recommendations_count'] ?? 0);

        // Aggregate modular custom auditor impacts generically without hardcoding custom modules
        $customModules = is_array($moduleExecution['custom_modules'] ?? null) ? $moduleExecution['custom_modules'] : [];
        $customBlocking = 0;
        $customWarnings = 0;
        foreach ($customModules as $cm) {
            if (!empty($cm['enabled'])) {
                $counts = is_array($cm['counts_by_severity'] ?? null) ? $cm['counts_by_severity'] : [];
                $customBlocking += (int) ($counts[AuditorFinding::SEVERITY_BLOCKING] ?? 0);
                $customWarnings += (int) ($counts[AuditorFinding::SEVERITY_WARNING] ?? 0);
            }
        }

        $recommendation = 'ready';
        if (!$sectionFound || $total === 0 || $suspicious > 0 || $retractedCount > 0 || $duplicatedDoiCount > 0 || $score < 55 || $policyBlockingCount > 0 || $customBlocking > 0) {
            $recommendation = 'high_risk';
        } elseif ($uncited > 0 || $unverified > 0 || $partial > 0 || $intelConflicting > 0 || $noticeCount > 0 || count($orphanCitations) > 0 || $duplicates > 0 || $score < 82) {
            $recommendation = 'review_needed';
        } elseif (($crEnabled && $crIssuesCount > 0) || $forensicsWarningsCount > 0 || $ccUnrelated > 0 || $ccUnsupported >= 3 || $ccConcentrationAlerts > 0 || $statDeficiencies > 0 || $ethicsVerificationCount > 0 || $imageExactCount > 0 || $imagePotentialCount > 0 || $absMajorCount > 0 || $absVerifCount > 0 || $strDeficienciesCount > 0 || $reuseReviewCount > 0 || $anomalyReviewCount > 0 || $policyWarningCount > 0 || $customWarnings > 0) {
            $recommendation = 'review_needed';
        }

        return [
            'total_references' => $total,
            'verified_count' => $verified,
            'partial_count' => $partial,
            'suspicious_count' => $suspicious,
            'unverified_count' => $unverified,
            'intelligence_verified_count' => $intelVerified,
            'intelligence_partially_verified_count' => $intelPartial,
            'intelligence_conflicting_count' => $intelConflicting,
            'intelligence_unverifiable_count' => $intelUnverifiable,
            'suggested_corrections_count' => $suggestedCorrections,
            'retracted_count' => $retractedCount,
            'editorial_notices_count' => $noticeCount,
            'duplicated_doi_count' => $duplicatedDoiCount,
            'apis_unavailable_count' => $apisUnavailableCount,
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
            'cross_ref_findings_count' => (int) ($crSummary['findings_count'] ?? 0),
            'cross_ref_deficiencies_count' => (int) ($crSummary['deficiencies_count'] ?? 0),
            'cross_ref_issues_count' => $crIssuesCount,
            'recent_5y_pct' => (int) ($forensics['recency']['recent_5y_pct'] ?? 0),
            'self_citation_pct' => (int) ($forensics['self_citation']['self_citation_pct'] ?? 0),
            'broken_urls_count' => (int) ($forensics['links_and_venues']['broken_urls_count'] ?? 0),
            'forensics_alerts_count' => $forensicsAlertsCount,
            'forensics_warnings_count' => $forensicsWarningsCount,
            'citation_occurrences_count' => (int) ($ccSummary['total_occurrences'] ?? 0),
            'potentially_unrelated_citations_count' => $ccUnrelated,
            'unsupported_claims_count' => $ccUnsupported,
            'citation_concentration_alerts_count' => $ccConcentrationAlerts,
            'context_quality_score' => (int) ($ccSummary['context_quality_score'] ?? 100),
            'stat_deficiencies_count' => $statDeficiencies,
            'stat_recommendations_count' => $statRecommendations,
            'stat_integrity_score' => (int) ($statSummary['statistical_integrity_score'] ?? 100),
            'ethics_status' => (string) ($ethicsCompliance['status'] ?? 'disabled'),
            'ethics_compliance_score' => (int) ($ethicsSummary['compliance_score'] ?? 100),
            'ethics_verification_required_count' => $ethicsVerificationCount,
            'ethics_advisory_count' => $ethicsAdvisoryCount,
            'ethics_conflicts_count' => $ethicsConflictsCount,
            'ethics_guidelines_count' => (int) ($ethicsSummary['guidelines_detected_count'] ?? 0),
            'image_analyzed_count' => (int) ($imageSummary['images_analyzed'] ?? 0),
            'image_exact_duplicates_count' => $imageExactCount,
            'image_potential_duplicates_count' => $imagePotentialCount,
            'image_inconclusive_count' => $imageInconclusiveCount,
            'image_integrity_score' => (int) ($imageSummary['image_integrity_score'] ?? 100),
            'abstract_type' => (string) ($abstractConsistency['abstract_type'] ?? 'not_found'),
            'abstract_major_discrepancies_count' => $absMajorCount,
            'abstract_verification_needed_count' => $absVerifCount,
            'abstract_consistency_score' => (int) ($absSummary['consistency_score'] ?? 100),
            'structure_discipline' => (string) ($structureAudit['discipline'] ?? 'disabled'),
            'structure_sections_count' => (int) ($strSummary['sections_count'] ?? 0),
            'structure_deficiencies_count' => $strDeficienciesCount,
            'structure_issues_count' => (int) ($strSummary['issues_count'] ?? 0),
            'structure_completeness_score' => (int) ($strSummary['completeness_score'] ?? 100),
            'text_reuse_findings_count' => (int) ($reuseSummary['total_findings_count'] ?? 0),
            'text_reuse_review_count' => $reuseReviewCount,
            'text_reuse_max_similarity_pct' => (float) ($reuseSummary['max_internal_similarity_pct'] ?? 0.0),
            'text_reuse_originality_score' => (int) ($reuseSummary['internal_originality_score'] ?? 100),
            'anomaly_total_count' => (int) ($anomalySummary['total_anomalies_count'] ?? 0),
            'anomaly_review_count' => $anomalyReviewCount,
            'anomaly_health_score' => (int) ($anomalySummary['anomaly_health_score'] ?? 100),
            'anomaly_author_hhi' => (float) ($anomalyIndicators['author_hhi'] ?? 0.0),
            'anomaly_venue_hhi' => (float) ($anomalyIndicators['venue_hhi'] ?? 0.0),
            'policy_id' => $policyMeta['policy_id'] ?? null,
            'policy_template' => (string) ($policyMeta['template_id'] ?? 'standard_peer_review'),
            'policy_version' => (int) ($policyMeta['version_number'] ?? 1),
            'policy_hash' => (string) ($policyMeta['policy_hash'] ?? ''),
            'policy_status' => (string) ($editorialPolicy['compliance_status'] ?? 'compliant'),
            'policy_compliance_score' => (int) ($editorialPolicy['compliance_score'] ?? 100),
            'policy_blocking_count' => $policyBlockingCount,
            'policy_warning_count' => $policyWarningCount,
            'policy_recommendation_count' => $policyRecommendationCount,
            'custom_modules_count' => count($customModules),
            'custom_blocking_count' => $customBlocking,
            'custom_warning_count' => $customWarnings,
            'standardized_findings_count' => count($moduleExecution['standardized_findings'] ?? []),
            'revision_enabled' => !empty($revisionComparison['enabled']),
            'revision_resolved_count' => (int) ($revisionComparison['summary']['resolved_issues_count'] ?? 0),
            'revision_new_issues_count' => (int) ($revisionComparison['summary']['new_issues_count'] ?? 0),
            'revision_refs_added_count' => (int) ($revisionComparison['summary']['references_added_count'] ?? 0),
            'revision_refs_removed_count' => (int) ($revisionComparison['summary']['references_removed_count'] ?? 0),
        ];
    }
}
