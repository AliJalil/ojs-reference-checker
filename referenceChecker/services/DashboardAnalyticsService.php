<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;

/**
 * Computes strictly data-driven Manuscript Integrity Overviews and
 * Journal-Level Analytics without fabricating or extrapolating metrics.
 */
class DashboardAnalyticsService
{
    /**
     * Derives independent category scores, overall integrity score, severity tallies,
     * and prioritized editorial recommendations solely from actual executed audit results.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public function computeManuscriptOverview(array $report): array
    {
        $s = is_array($report['summary'] ?? null) ? $report['summary'] : [];
        $categories = [];

        $categories[] = [
            'key' => 'references',
            'tab' => 'references',
            'title_en' => 'References & Citations',
            'title_ar' => 'المصادر والاستشهادات',
            'enabled' => true,
            'score' => max(0, min(100, (int) ($s['integrity_score'] ?? 0))),
            'issues_count' => (int) ($s['suspicious_count'] ?? 0)
                + (int) ($s['unverified_count'] ?? 0)
                + (int) ($s['uncited_count'] ?? 0)
                + (int) ($s['orphan_citations_count'] ?? 0),
        ];

        $cc = is_array($report['citation_context'] ?? null) ? $report['citation_context'] : [];
        if (isset($cc['summary'])) {
            $ccSum = $cc['summary'];
            $categories[] = [
                'key' => 'citation_context',
                'tab' => 'citations',
                'title_en' => 'Citation Context',
                'title_ar' => 'سياق الاستشهادات',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($ccSum['context_quality_score'] ?? 100))),
                'issues_count' => (int) ($ccSum['potentially_unrelated_count'] ?? 0)
                    + (int) ($ccSum['unsupported_claims_count'] ?? 0)
                    + (int) ($ccSum['concentration_alerts_count'] ?? 0),
            ];
        }

        $cr = is_array($report['cross_references'] ?? null) ? $report['cross_references'] : [];
        if (!empty($cr['enabled'])) {
            $crSum = is_array($cr['summary'] ?? null) ? $cr['summary'] : [];
            $crIssues = (int) ($crSum['total_issues_count'] ?? 0);
            $crTotal = max(1, (int) ($crSum['total_elements'] ?? 0));
            $crScore = $crIssues === 0 ? 100 : max(0, min(100, (int) round(100 - min(75, ($crIssues / $crTotal) * 40))));
            $categories[] = [
                'key' => 'scientific_elements',
                'tab' => 'structure',
                'title_en' => 'Tables, Figures & Elements',
                'title_ar' => 'الجداول والأشكال والعناصر',
                'enabled' => true,
                'score' => $crScore,
                'issues_count' => $crIssues,
            ];
        }

        $ms = is_array($report['manuscript_structure'] ?? null) ? $report['manuscript_structure'] : [];
        if (!empty($ms['enabled'])) {
            $categories[] = [
                'key' => 'manuscript_structure',
                'tab' => 'structure',
                'title_en' => 'Manuscript Structure',
                'title_ar' => 'بنية المخطوطة',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['structure_completeness_score'] ?? 100))),
                'issues_count' => (int) ($s['structure_issues_count'] ?? 0),
            ];
        }

        $ac = is_array($report['abstract_consistency'] ?? null) ? $report['abstract_consistency'] : [];
        if (!empty($ac['enabled'])) {
            $categories[] = [
                'key' => 'abstract_consistency',
                'tab' => 'structure',
                'title_en' => 'Abstract Consistency',
                'title_ar' => 'اتساق المستخلص',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['abstract_consistency_score'] ?? 100))),
                'issues_count' => (int) ($ac['summary']['total_findings_count'] ?? 0),
            ];
        }

        $st = is_array($report['statistical_audit'] ?? null) ? $report['statistical_audit'] : [];
        if (!empty($st['enabled'])) {
            $categories[] = [
                'key' => 'statistical_audit',
                'tab' => 'integrity',
                'title_en' => 'Statistical Reporting',
                'title_ar' => 'التقارير الإحصائية',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['stat_integrity_score'] ?? 100))),
                'issues_count' => (int) ($s['stat_deficiencies_count'] ?? 0) + (int) ($s['stat_recommendations_count'] ?? 0),
            ];
        }

        $eth = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
        if (!empty($eth['enabled'])) {
            $categories[] = [
                'key' => 'ethics_compliance',
                'tab' => 'integrity',
                'title_en' => 'Ethics & Declarations',
                'title_ar' => 'الأخلاقيات والإفصاحات',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['ethics_compliance_score'] ?? 100))),
                'issues_count' => (int) ($s['ethics_verification_required_count'] ?? 0) + (int) ($s['ethics_advisory_count'] ?? 0),
            ];
        }

        $img = is_array($report['image_integrity'] ?? null) ? $report['image_integrity'] : [];
        if (!empty($img['enabled'])) {
            $categories[] = [
                'key' => 'image_integrity',
                'tab' => 'integrity',
                'title_en' => 'Image Integrity',
                'title_ar' => 'سلامة الصور',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['image_integrity_score'] ?? 100))),
                'issues_count' => (int) ($img['summary']['total_findings_count'] ?? 0),
            ];
        }

        $tr = is_array($report['text_reuse'] ?? null) ? $report['text_reuse'] : [];
        if (!empty($tr['enabled'])) {
            $categories[] = [
                'key' => 'text_reuse',
                'tab' => 'integrity',
                'title_en' => 'Internal Similarity',
                'title_ar' => 'التشابه الداخلي',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['text_reuse_originality_score'] ?? 100))),
                'issues_count' => (int) ($s['text_reuse_findings_count'] ?? 0),
            ];
        }

        $anom = is_array($report['bibliographic_anomalies'] ?? null) ? $report['bibliographic_anomalies'] : [];
        if (!empty($anom['enabled'])) {
            $categories[] = [
                'key' => 'bibliographic_anomalies',
                'tab' => 'citations',
                'title_en' => 'Citation Distribution',
                'title_ar' => 'توزيع الاستشهادات',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['anomaly_health_score'] ?? 100))),
                'issues_count' => (int) ($s['anomaly_total_count'] ?? 0),
            ];
        }

        $ep = is_array($report['editorial_policy'] ?? null) ? $report['editorial_policy'] : [];
        if (!empty($ep['enabled'])) {
            $categories[] = [
                'key' => 'editorial_policy',
                'tab' => 'revisions',
                'title_en' => 'Journal Policy',
                'title_ar' => 'سياسة المجلة',
                'enabled' => true,
                'score' => max(0, min(100, (int) ($s['policy_compliance_score'] ?? 100))),
                'issues_count' => (int) ($ep['summary']['failed_count'] ?? 0),
            ];
        }

        // Compute arithmetic mean across actually enabled categories (no arbitrary or fabricated weights)
        $sumScores = 0;
        foreach ($categories as $cat) {
            $sumScores += (int) $cat['score'];
        }
        $overallScore = $categories !== [] ? (int) round($sumScores / count($categories)) : 0;

        // Real severity tally from standardized findings
        $severityCounts = [
            AuditorFinding::SEVERITY_BLOCKING => 0,
            AuditorFinding::SEVERITY_WARNING => 0,
            AuditorFinding::SEVERITY_ADVISORY => 0,
            AuditorFinding::SEVERITY_INFO => 0,
        ];
        $stdFindings = is_array($report['modules']['standardized_findings'] ?? null)
            ? $report['modules']['standardized_findings']
            : [];
        foreach ($stdFindings as $f) {
            $sev = (string) ($f['severity'] ?? AuditorFinding::SEVERITY_INFO);
            if (isset($severityCounts[$sev])) {
                $severityCounts[$sev]++;
            }
        }

        $recommendations = $this->deriveEditorialRecommendations($report, $severityCounts);

        return [
            'overall_score' => $overallScore,
            'active_categories_count' => count($categories),
            'categories' => $categories,
            'severity_counts' => $severityCounts,
            'editorial_recommendations' => $recommendations,
        ];
    }

    /**
     * Aggregates real journal-level analytics solely from stored OJS submission reports & batches.
     *
     * @param array<int, array<string, mixed>> $storedReports Rows containing submission_id, created_at, summary array
     * @param array<int, array<string, mixed>> $batches Rows from BatchJobRepository
     * @param array<string, mixed> $activePolicy
     * @return array<string, mixed>
     */
    public function computeJournalAnalytics(int $contextId, array $storedReports, array $batches = [], array $activePolicy = []): array
    {
        $totalReports = count($storedReports);
        $uniqueSubs = [];
        $recDist = ['ready' => 0, 'review_needed' => 0, 'high_risk' => 0];

        $scoreSums = [
            'integrity_score' => 0.0,
            'policy_compliance_score' => 0.0,
            'ethics_compliance_score' => 0.0,
            'structure_completeness_score' => 0.0,
            'stat_integrity_score' => 0.0,
            'abstract_consistency_score' => 0.0,
            'context_quality_score' => 0.0,
        ];
        $scoreCounts = array_fill_keys(array_keys($scoreSums), 0);

        $agg = [
            'total_references_audited' => 0,
            'verified_references_total' => 0,
            'suspicious_references_total' => 0,
            'retracted_references_total' => 0,
            'missing_doi_found_total' => 0,
            'policy_blocking_total' => 0,
            'ethics_verification_total' => 0,
        ];

        $latestAuditAt = '';
        $recentAudits = [];

        foreach ($storedReports as $row) {
            $subId = (int) ($row['submission_id'] ?? 0);
            if ($subId > 0) {
                $uniqueSubs[$subId] = true;
            }
            $createdAt = (string) ($row['created_at'] ?? '');
            if ($createdAt > $latestAuditAt) {
                $latestAuditAt = $createdAt;
            }

            $sum = is_array($row['summary'] ?? null) ? $row['summary'] : [];
            $rec = (string) ($sum['recommendation_level'] ?? 'review_needed');
            if (isset($recDist[$rec])) {
                $recDist[$rec]++;
            }

            foreach ($scoreSums as $k => $_) {
                if (isset($sum[$k]) && is_numeric($sum[$k])) {
                    $scoreSums[$k] += (float) $sum[$k];
                    $scoreCounts[$k]++;
                }
            }

            $agg['total_references_audited'] += (int) ($sum['total_references'] ?? 0);
            $agg['verified_references_total'] += (int) ($sum['verified_count'] ?? 0);
            $agg['suspicious_references_total'] += (int) ($sum['suspicious_count'] ?? 0);
            $agg['retracted_references_total'] += (int) ($sum['retracted_count'] ?? 0);
            $agg['missing_doi_found_total'] += (int) ($sum['missing_doi_found_count'] ?? 0);
            $agg['policy_blocking_total'] += (int) ($sum['policy_blocking_count'] ?? 0);
            $agg['ethics_verification_total'] += (int) ($sum['ethics_verification_required_count'] ?? 0);

            if (count($recentAudits) < 12) {
                $recentAudits[] = [
                    'report_id' => $row['report_id'] ?? null,
                    'submission_id' => $subId,
                    'file_name' => (string) ($row['file_name'] ?? ''),
                    'file_checksum' => $row['file_checksum'] ?? null,
                    'integrity_score' => (int) ($sum['integrity_score'] ?? 0),
                    'policy_compliance_score' => $sum['policy_compliance_score'] ?? null,
                    'recommendation_level' => $rec,
                    'created_at' => $createdAt,
                ];
            }
        }

        $averages = [];
        foreach ($scoreSums as $k => $totalVal) {
            $averages[$k] = $scoreCounts[$k] > 0 ? round($totalVal / $scoreCounts[$k], 1) : null;
        }

        $batchStats = [
            'total_batches' => count($batches),
            'active_batches' => 0,
            'completed_items' => 0,
            'failed_items' => 0,
        ];
        foreach ($batches as $b) {
            if (in_array((string) ($b['status'] ?? ''), ['queued', 'running', 'cancelling'], true)) {
                $batchStats['active_batches']++;
            }
            $batchStats['completed_items'] += (int) ($b['completed_items'] ?? 0);
            $batchStats['failed_items'] += (int) ($b['failed_items'] ?? 0);
        }

        return [
            'context_id' => $contextId,
            'has_data' => $totalReports > 0,
            'total_reports' => $totalReports,
            'unique_submissions' => count($uniqueSubs),
            'latest_audit_at' => $latestAuditAt !== '' ? $latestAuditAt : null,
            'recommendation_distribution' => $recDist,
            'average_scores' => $averages,
            'aggregates' => $agg,
            'batch_queue_stats' => $batchStats,
            'active_policy' => $activePolicy !== [] ? [
                'template_id' => $activePolicy['template_id'] ?? 'standard_peer_review',
                'policy_name' => $activePolicy['policy_name'] ?? '',
                'version_number' => $activePolicy['version_number'] ?? 1,
            ] : null,
            'recent_audits' => $recentAudits,
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, int> $severityCounts
     * @return array<int, array<string, string>>
     */
    private function deriveEditorialRecommendations(array $report, array $severityCounts): array
    {
        $recs = [];
        $s = is_array($report['summary'] ?? null) ? $report['summary'] : [];

        if (($s['retracted_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'blocking',
                'tab' => 'references',
                'en' => "Verify {$s['retracted_count']} cited work(s) flagged with retraction notices before peer review.",
                'ar' => "التحقق العاجل من {$s['retracted_count']} مرجع مرصود بإشعار سحب رسمي (Retraction) قبل التحكيم.",
            ];
        }
        if (($s['suspicious_count'] ?? 0) > 0 || ($s['duplicated_doi_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'blocking',
                'tab' => 'references',
                'en' => "Inspect {$s['suspicious_count']} suspicious reference(s) and DOI anomalies with the authors.",
                'ar' => "مراجعة {$s['suspicious_count']} مرجعاً مشكوكاً فيه أو متعارض DOI مع المؤلفين.",
            ];
        }
        if (($s['policy_blocking_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'blocking',
                'tab' => 'revisions',
                'en' => "Resolve {$s['policy_blocking_count']} journal policy blocking requirement(s) prior to editorial progression.",
                'ar' => "معالجة {$s['policy_blocking_count']} متطلب ملزم (Blocking) في سياسة المجلة قبل إحالة البحث.",
            ];
        }
        if (($s['ethics_verification_required_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'warning',
                'tab' => 'integrity',
                'en' => "Request author clarification on {$s['ethics_verification_required_count']} mandatory research ethics/disclosure item(s).",
                'ar' => "توجيه استفسار للمؤلفين حول {$s['ethics_verification_required_count']} إفصاح أخلاقي أو تنظيمي مفقود.",
            ];
        }
        if (($s['abstract_major_discrepancies_count'] ?? 0) > 0 || ($s['stat_deficiencies_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'warning',
                'tab' => 'evidence',
                'en' => 'Review flagged factual/numerical discrepancies across Abstract, Tables, and Statistical Reporting.',
                'ar' => 'مراجعة التعارضات الرقمية ومؤشرات التقارير الإحصائية واتساق المستخلص في مستكشف الأدلة.',
            ];
        }
        if (($s['missing_doi_found_count'] ?? 0) > 0) {
            $recs[] = [
                'priority' => 'advisory',
                'tab' => 'references',
                'en' => "Consider approving and syncing {$s['missing_doi_found_count']} newly discovered official DOI(s) to OJS Citations.",
                'ar' => "يمكن اعتماد ومزامنة {$s['missing_doi_found_count']} معرف DOI رسمي مكتشف حديثاً مع حقل مراجع OJS.",
            ];
        }
        if ($recs === []) {
            $recs[] = [
                'priority' => 'info',
                'tab' => 'overview',
                'en' => 'No blocking integrity or compliance blockers flagged across active auditors.',
                'ar' => 'لم تُرصد معوقات جوهرية عبر المدققات المفعّلة.',
            ];
        }

        return $recs;
    }
}
