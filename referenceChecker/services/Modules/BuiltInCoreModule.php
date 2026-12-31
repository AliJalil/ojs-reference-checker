<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

use APP\plugins\generic\referenceChecker\services\AbstractConsistencyAuditor;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\CitationContextAnalyzer;
use APP\plugins\generic\referenceChecker\services\EditorialAnomalyDetector;
use APP\plugins\generic\referenceChecker\services\EditorialForensicsAuditor;
use APP\plugins\generic\referenceChecker\services\EditorialPolicyEngine;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\ManuscriptStructureAuditor;
use APP\plugins\generic\referenceChecker\services\ResearchEthicsComplianceAuditor;
use APP\plugins\generic\referenceChecker\services\ResearchImageIntegrityAuditor;
use APP\plugins\generic\referenceChecker\services\StatisticalReportingAuditor;
use APP\plugins\generic\referenceChecker\services\TextReuseAuditor;

/**
 * Lightweight adapter holding all built-in OJS Reference Checker audit phases
 * under the common AuditorInterface without duplicating auditor logic.
 */
final class BuiltInCoreModule implements AuditorInterface
{
    private AuditorMetadata $meta;

    /** @var callable(AuditContext): bool */
    private $enabledFn;

    /** @var callable(AuditContext, AuditorMetadata): AuditorResult */
    private $runFn;

    /**
     * @param callable(AuditContext): bool $enabledFn
     * @param callable(AuditContext, AuditorMetadata): AuditorResult $runFn
     */
    public function __construct(AuditorMetadata $meta, callable $enabledFn, callable $runFn)
    {
        $this->meta = $meta;
        $this->enabledFn = $enabledFn;
        $this->runFn = $runFn;
    }

    public function getMetadata(): AuditorMetadata
    {
        return $this->meta;
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig($this->meta->id, ['enabled' => $this->meta->defaultEnabled]);
        if (array_key_exists('enabled', $context->options['modules'][$this->meta->id] ?? [])) {
            return (bool) $cfg['enabled'];
        }
        return ($this->enabledFn)($context);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        return ($this->runFn)($context, $this->meta);
    }

    /**
     * Builds the default ordered set of built-in audit modules reusing injected services.
     *
     * @return AuditorInterface[]
     */
    public static function buildCoreModules(
        ManuscriptElementAuditor $elementAuditor,
        StatisticalReportingAuditor $statisticalAuditor,
        ResearchEthicsComplianceAuditor $ethicsAuditor,
        ResearchImageIntegrityAuditor $imageAuditor,
        AbstractConsistencyAuditor $abstractAuditor,
        ManuscriptStructureAuditor $structureAuditor,
        TextReuseAuditor $textReuseAuditor,
        AcademicVerifier $verifier,
        CitationContextAnalyzer $contextAnalyzer,
        EditorialForensicsAuditor $forensicsAuditor,
        EditorialAnomalyDetector $anomalyDetector,
        EditorialPolicyEngine $policyEngine
    ): array {
        $alwaysOn = static fn(AuditContext $ctx): bool => true;

        return [
            new self(
                new AuditorMetadata(
                    id: 'core_elements',
                    name: 'Scientific Elements Cross-Reference Auditor',
                    version: '2.0.0',
                    description: 'Validates tables, figures, images, equations, appendices, and cross-text numerical consistency.',
                    author: 'OJS Reference Checker Core',
                    priority: 10,
                    reportKey: 'cross_references',
                    tags: ['elements', 'tables', 'figures'],
                    isCore: true
                ),
                $alwaysOn,
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($elementAuditor): AuditorResult {
                    $options = $ctx->options;
                    $crossRefTypes = isset($options['cross_ref_types']) && is_array($options['cross_ref_types'])
                        ? $options['cross_ref_types']
                        : null;
                    $structuralCounts = is_array($ctx->extracted['structural_counts'] ?? null) ? $ctx->extracted['structural_counts'] : [];
                    $structuralCounts['format'] = $ctx->format;
                    $structuralCounts['tables'] = is_array($ctx->extracted['tables'] ?? null) ? $ctx->extracted['tables'] : [];
                    $structuralCounts['charts'] = is_array($ctx->extracted['charts'] ?? null) ? $ctx->extracted['charts'] : [];
                    $structuralCounts['media_signatures'] = is_array($ctx->extracted['media_signatures'] ?? null) ? $ctx->extracted['media_signatures'] : [];
                    $structuralCounts['require_element_source_declaration'] = !empty($options['require_element_source_declaration']);

                    $data = $elementAuditor->audit(
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->extracted['footnotes'] ?? [],
                        $crossRefTypes,
                        $structuralCounts
                    );
                    $ctx->crossRefs = $data;
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'element_issue'),
                            (string) ($f['severity'] ?? 'warning'),
                            0.85,
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            (string) ($f['type'] ?? 'Scientific Element'),
                            '',
                            is_array($f['evidence'] ?? null) ? $f['evidence'] : [],
                            is_array($f['location'] ?? null) ? $f['location'] : [],
                            (string) ($f['suggested_action_en'] ?? ''),
                            (string) ($f['suggested_action_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, AuditorResult::STATUS_COMPLETED, 100, $findings, $data['summary'] ?? [], $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_statistics',
                    name: 'Statistical Reporting Auditor',
                    version: '2.0.0',
                    description: 'Audits statistical reporting completeness, test formatting, and numerical consistency.',
                    author: 'OJS Reference Checker Core',
                    priority: 15,
                    reportKey: 'statistical_audit',
                    tags: ['statistics', 'methods'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_statistical_audit', $ctx->options) || !empty($ctx->options['enable_statistical_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($statisticalAuditor): AuditorResult {
                    $data = $statisticalAuditor->audit(
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        is_array($ctx->extracted['tables'] ?? null) ? $ctx->extracted['tables'] : [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['statistical_integrity_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'stat_issue'),
                            (string) ($f['severity'] ?? 'warning'),
                            (float) ($f['confidence'] ?? 0.80),
                            (string) ($f['message_en'] ?? $f['message'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            (string) ($f['category'] ?? 'Statistical Reporting'),
                            '',
                            is_array($f['evidence'] ?? null) ? $f['evidence'] : [],
                            is_array($f['location'] ?? null) ? $f['location'] : [],
                            (string) ($f['recommendation_en'] ?? ''),
                            (string) ($f['recommendation_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_ethics',
                    name: 'Research Ethics & Compliance Auditor',
                    version: '2.0.0',
                    description: 'Checks IRB approvals, informed consent, COI, funding, data availability, and reporting guidelines.',
                    author: 'OJS Reference Checker Core',
                    priority: 20,
                    reportKey: 'ethics_compliance',
                    tags: ['ethics', 'compliance'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_ethics_audit', $ctx->options) || !empty($ctx->options['enable_ethics_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($ethicsAuditor): AuditorResult {
                    $data = $ethicsAuditor->audit(
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->extracted['footnotes'] ?? [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['compliance_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'ethics_issue'),
                            (string) ($f['severity'] ?? 'warning'),
                            (float) ($f['confidence'] ?? 0.85),
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            (string) ($f['declaration_label_en'] ?? 'Ethics & Compliance'),
                            (string) ($f['declaration_label_ar'] ?? ''),
                            ['evidence_quote' => $f['evidence'] ?? null],
                            is_array($f['location'] ?? null) ? $f['location'] : [],
                            (string) ($f['author_query_en'] ?? ''),
                            (string) ($f['author_query_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_images',
                    name: 'Research Image Integrity Auditor',
                    version: '2.0.0',
                    description: 'Performs perceptual hashing, near-duplicate detection, region comparison, and EXIF inspection.',
                    author: 'OJS Reference Checker Core',
                    priority: 25,
                    reportKey: 'image_integrity',
                    tags: ['images', 'forensics'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_image_audit', $ctx->options) || !empty($ctx->options['enable_image_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($imageAuditor): AuditorResult {
                    $data = $imageAuditor->audit(
                        $ctx->filePath,
                        $ctx->format,
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['image_integrity_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['classification'] ?? $f['code'] ?? 'image_issue'),
                            (string) ($f['classification'] ?? 'advisory'),
                            (float) ($f['similarity_score'] ?? 0.80),
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            'Image Integrity',
                            'سلامة الصور',
                            is_array($f['metrics'] ?? null) ? $f['metrics'] : [],
                            ['images' => $f['image_indices'] ?? []],
                            (string) ($f['suggested_action_en'] ?? ''),
                            (string) ($f['suggested_action_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_abstract',
                    name: 'Abstract & Manuscript Consistency Auditor',
                    version: '2.0.0',
                    description: 'Verifies abstract vs body consistency in objectives, methods, numbers, and conclusions.',
                    author: 'OJS Reference Checker Core',
                    priority: 30,
                    reportKey: 'abstract_consistency',
                    tags: ['abstract', 'consistency'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_abstract_audit', $ctx->options) || !empty($ctx->options['enable_abstract_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($abstractAuditor): AuditorResult {
                    $data = $abstractAuditor->audit(
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['consistency_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['inconsistency_type'] ?? 'abstract_issue'),
                            (string) ($f['severity'] ?? 'warning'),
                            $f['confidence'] ?? 0.75,
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            'Abstract Consistency',
                            'اتساق المستخلص',
                            ['abstract_excerpt' => $f['abstract_excerpt'] ?? '', 'body_excerpt' => $f['manuscript_excerpt'] ?? ''],
                            ['abstract_location' => $f['abstract_location'] ?? '', 'manuscript_location' => $f['manuscript_location'] ?? ''],
                            (string) ($f['suggested_action_en'] ?? ''),
                            (string) ($f['suggested_action_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_structure',
                    name: 'Manuscript Structure & Completeness Auditor',
                    version: '2.0.0',
                    description: 'Validates discipline-sensitive sections, heading hierarchy, ordering, abstract structure, and keywords.',
                    author: 'OJS Reference Checker Core',
                    priority: 35,
                    reportKey: 'manuscript_structure',
                    tags: ['structure', 'sections'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_structure_audit', $ctx->options) || !empty($ctx->options['enable_structure_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($structureAuditor): AuditorResult {
                    $data = $structureAuditor->audit($ctx->extracted['paragraphs'] ?? [], $ctx->options);
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['completeness_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'structure_issue'),
                            (string) ($f['severity'] ?? 'warning'),
                            0.90,
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            'Manuscript Structure',
                            'بنية المخطوطة',
                            ['heading' => $f['heading'] ?? ''],
                            ['section' => $f['section_type'] ?? ''],
                            (string) ($f['suggested_action_en'] ?? ''),
                            (string) ($f['suggested_action_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_text_reuse',
                    name: 'Internal Text Reuse & Similarity Auditor',
                    version: '2.0.0',
                    description: 'Detects duplicated paragraphs, internal overlap, and version-to-version text similarity.',
                    author: 'OJS Reference Checker Core',
                    priority: 40,
                    reportKey: 'text_reuse',
                    tags: ['similarity', 'reuse'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_text_reuse_audit', $ctx->options) || !empty($ctx->options['enable_text_reuse_audit']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($textReuseAuditor): AuditorResult {
                    $data = $textReuseAuditor->audit(
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['internal_originality_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'text_reuse'),
                            (string) ($f['severity'] ?? 'advisory'),
                            (float) (($f['similarity']['overall_similarity_pct'] ?? 70) / 100.0),
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            'Internal Similarity',
                            'التشابه الداخلي',
                            is_array($f['similarity'] ?? null) ? $f['similarity'] : [],
                            ['source' => $f['source_location'] ?? [], 'matched' => $f['matched_location'] ?? []],
                            (string) ($f['suggested_action_en'] ?? ''),
                            (string) ($f['suggested_action_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_reference_verification',
                    name: 'Academic Reference Intelligence & Multi-Provider Verifier',
                    version: '2.0.0',
                    description: 'Verifies references via Crossref, OpenAlex, Semantic Scholar, DataCite, Europe PMC & custom ProviderAdapter extensions.',
                    author: 'OJS Reference Checker Core',
                    priority: 45,
                    reportKey: 'references_verification',
                    tags: ['references', 'providers', 'doi'],
                    isCore: true
                ),
                $alwaysOn,
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($verifier): AuditorResult {
                    if ($ctx->providerRegistry !== null && $ctx->providerRegistry->count() > 0) {
                        $verifier->setProviderRegistry($ctx->providerRegistry);
                    }
                    $verified = $verifier->verifyAll($ctx->matched['references'] ?? []);
                    $ctx->verifiedReferences = $verified;
                    return new AuditorResult($meta, AuditorResult::STATUS_COMPLETED, 100, [], ['verified_references_count' => count($verified)], ['references' => $verified]);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_citation_context',
                    name: 'Citation Context Intelligence Refiner',
                    version: '2.0.0',
                    description: 'Links in-text scientific claims to verified metadata for topical relevance & evidence analysis.',
                    author: 'OJS Reference Checker Core',
                    priority: 50,
                    dependencies: ['core_reference_verification'],
                    reportKey: 'citation_context',
                    tags: ['citations', 'context'],
                    isCore: true
                ),
                $alwaysOn,
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($contextAnalyzer): AuditorResult {
                    $cc = $contextAnalyzer->refineWithVerifiedReferences(
                        $ctx->verifiedReferences,
                        $ctx->matched['context_intelligence'] ?? [],
                        $ctx->options
                    );
                    $refTopicSummaries = $contextAnalyzer->summarizeByReference(
                        $ctx->verifiedReferences,
                        $cc['occurrences'] ?? []
                    );
                    foreach ($ctx->verifiedReferences as &$vRef) {
                        $rIdx = (int) ($vRef['index'] ?? 0);
                        if (isset($refTopicSummaries[$rIdx])) {
                            $vRef['topical_relevance_summary'] = $refTopicSummaries[$rIdx];
                        }
                    }
                    unset($vRef);
                    $ctx->citationContext = $cc;
                    $summary = is_array($cc['summary'] ?? null) ? $cc['summary'] : [];
                    return new AuditorResult($meta, AuditorResult::STATUS_COMPLETED, (int) ($summary['context_quality_score'] ?? 100), [], $summary, $cc);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_forensics',
                    name: 'Editorial Integrity & Forensics Auditor',
                    version: '2.0.0',
                    description: 'Analyzes reference recency, author self-citation, citation style consistency, and URL health.',
                    author: 'OJS Reference Checker Core',
                    priority: 55,
                    dependencies: ['core_reference_verification'],
                    reportKey: 'forensics',
                    tags: ['forensics', 'recency'],
                    isCore: true
                ),
                $alwaysOn,
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($forensicsAuditor): AuditorResult {
                    $data = $forensicsAuditor->audit($ctx->verifiedReferences, $ctx->options);
                    $ctx->forensics = $data;
                    return new AuditorResult($meta, AuditorResult::STATUS_COMPLETED, 100, [], [
                        'alerts_count' => (int) ($data['alerts_count'] ?? 0),
                        'warnings_count' => (int) ($data['warnings_count'] ?? 0),
                    ], $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_anomalies',
                    name: 'Bibliographic & Citation Anomaly Detector',
                    version: '2.0.0',
                    description: 'Detects author/journal/institutional concentration, self-citation patterns, and year/metadata anomalies.',
                    author: 'OJS Reference Checker Core',
                    priority: 60,
                    dependencies: ['core_reference_verification', 'core_citation_context'],
                    reportKey: 'bibliographic_anomalies',
                    tags: ['anomalies', 'bibliometrics'],
                    isCore: true
                ),
                static fn(AuditContext $ctx): bool => !array_key_exists('enable_anomaly_detector', $ctx->options) || !empty($ctx->options['enable_anomaly_detector']),
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($anomalyDetector): AuditorResult {
                    $data = $anomalyDetector->detect(
                        $ctx->verifiedReferences,
                        $ctx->citationContext,
                        $ctx->parsed['body_paragraph_items'] ?? [],
                        $ctx->parsed['post_reference_items'] ?? [],
                        $ctx->options
                    );
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($summary['anomaly_health_score'] ?? 100);
                    $findings = array_map(
                        static fn(array $f): AuditorFinding => new AuditorFinding(
                            $meta->id,
                            (string) ($f['code'] ?? 'anomaly'),
                            (string) ($f['severity'] ?? 'advisory'),
                            0.78,
                            (string) ($f['message_en'] ?? ''),
                            (string) ($f['message_ar'] ?? ''),
                            (string) ($f['category'] ?? 'Bibliographic Pattern'),
                            '',
                            ['indicator' => $f['indicator_value'] ?? null, 'threshold' => $f['threshold'] ?? null],
                            ['references' => $f['affected_reference_indices'] ?? []],
                            (string) ($f['recommendation_en'] ?? ''),
                            (string) ($f['recommendation_ar'] ?? '')
                        ),
                        is_array($data['findings'] ?? null) ? $data['findings'] : []
                    );
                    return new AuditorResult($meta, !empty($data['enabled']) ? AuditorResult::STATUS_COMPLETED : AuditorResult::STATUS_DISABLED, $score, $findings, $summary, $data);
                }
            ),

            new self(
                new AuditorMetadata(
                    id: 'core_policy',
                    name: 'Journal-Specific Editorial Policy Engine',
                    version: '2.0.0',
                    description: 'Evaluates all configurable journal rules, severities, and multi-journal policy templates.',
                    author: 'OJS Reference Checker Core',
                    priority: 90,
                    dependencies: ['core_reference_verification', 'core_forensics'],
                    reportKey: 'editorial_policy',
                    tags: ['policy', 'governance'],
                    isCore: true
                ),
                $alwaysOn,
                static function (AuditContext $ctx, AuditorMetadata $meta) use ($policyEngine): AuditorResult {
                    $preliminary = [
                        'meta' => [
                            'section_found' => !empty($ctx->parsed['section_found']),
                            'body_word_count' => $ctx->bodyWordCount,
                            'context_id' => (int) ($ctx->effectivePolicy['context_id'] ?? 0),
                        ],
                        'references' => $ctx->verifiedReferences,
                        'cross_references' => $ctx->crossRefs,
                        'statistical_audit' => $ctx->getReportSection('statistical_audit'),
                        'ethics_compliance' => $ctx->getReportSection('ethics_compliance'),
                        'manuscript_structure' => $ctx->getReportSection('manuscript_structure'),
                        'abstract_consistency' => $ctx->getReportSection('abstract_consistency'),
                        'forensics' => $ctx->forensics,
                    ];
                    $data = $policyEngine->evaluate($preliminary, $ctx->effectivePolicy, [
                        'body_word_count' => $ctx->bodyWordCount,
                    ]);
                    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
                    $score = (int) ($data['compliance_score'] ?? 100);
                    $findings = [];
                    foreach (($data['rules_evaluated'] ?? []) as $pr) {
                        if (($pr['status'] ?? '') !== 'failed') {
                            continue;
                        }
                        $findings[] = new AuditorFinding(
                            $meta->id,
                            'policy_' . (string) ($pr['rule_key'] ?? 'rule'),
                            (string) ($pr['severity'] ?? 'warning'),
                            0.95,
                            (string) ($pr['message_en'] ?? ''),
                            (string) ($pr['message_ar'] ?? ''),
                            (string) ($pr['title_en'] ?? ''),
                            (string) ($pr['title_ar'] ?? ''),
                            ['actual' => $pr['actual_value'] ?? null, 'expected' => $pr['expected_rule'] ?? null],
                            ['context_id' => $ctx->effectivePolicy['context_id'] ?? 0],
                            (string) ($pr['suggested_action_en'] ?? ''),
                            (string) ($pr['suggested_action_ar'] ?? '')
                        );
                    }
                    return new AuditorResult($meta, AuditorResult::STATUS_COMPLETED, $score, $findings, $summary, $data);
                }
            ),

            new RevisionTrackingModule(),
        ];
    }
}
