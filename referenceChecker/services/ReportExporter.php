<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class ReportExporter
{
    /**
     * Generates a UTF-8 BOM CSV export compatible with Microsoft Excel (Arabic & English).
     *
     * @param array<string, mixed> $report
     */
    public function toCsv(array $report, string $locale = 'ar'): string
    {
        $isAr = str_starts_with(strtolower($locale), 'ar');
        $statusLabels = $this->statusLabels($isAr);
        $reasonLabels = $this->reasonLabels($isAr);

        $headers = $isAr ? [
            '#',
            'المرجع',
            'اللغة',
            'DOI',
            'DOI المكتشف',
            'المرجع المُثرى بـ DOI',
            'حالة التحقق',
            'الحالة التحليلية',
            'نسبة التطابق %',
            'التفسير',
            'العنوان المطابق',
            'قاعدة البيانات المطابقة',
            'مصادر متوافقة',
            'مقارنة الحقول / التعديلات المقترحة',
            'مستخدم في المتن',
            'عدد الاستشهادات',
            'موضع الاستشهاد',
        ] : [
            '#',
            'Reference',
            'Language',
            'DOI',
            'Discovered DOI',
            'Enriched Reference',
            'Verification Status',
            'Intelligence Status',
            'Confidence %',
            'Reason',
            'Matched Title',
            'Matched Source',
            'Corroborating Sources',
            'Suggested Correction (Requires Approval)',
            'Cited in Text',
            'Citation Count',
            'Cited Location',
        ];

        $fh = fopen('php://temp', 'w+b');
        if ($fh === false) {
            return '';
        }

        // UTF-8 BOM so Excel opens Arabic characters cleanly
        fwrite($fh, "\xEF\xBB\xBF");
        $this->writeCsvRow($fh, $headers, ',', '"', '');

        $references = $report['references'] ?? [];
        foreach ($references as $ref) {
            $ver = $ref['verification'] ?? [];
            $status = (string) ($ver['verification_status'] ?? 'unverified');
            $reason = (string) ($ver['reason_code'] ?? '');
            $scorePct = (int) round(((float) ($ver['confidence_score'] ?? 0.0)) * 100);
            $isCited = !empty($ref['is_cited']);
            $citedIn = (string) ($ref['cited_in'] ?? 'none');
            $matched = is_array($ver['matched_record'] ?? null) ? $ver['matched_record'] : [];

            $citedLocationLabel = match ($citedIn) {
                'body' => $isAr ? 'المتن' : 'Body',
                'footnotes' => $isAr ? 'الحواشي' : 'Footnotes',
                'both' => $isAr ? 'المتن والحواشي' : 'Body & Footnotes',
                default => $isAr ? 'غير مستخدم' : 'None',
            };

            $corroborating = implode(' + ', is_array($ver['corroborating_sources'] ?? null) ? $ver['corroborating_sources'] : []);
            $intelStatus = (string) ($ver['intelligence_status'] ?? '');
            $sugText = !empty($ver['suggested_correction']['has_suggestion'])
                ? (string) ($ver['suggested_correction']['after'] ?? '')
                : '';

            $this->writeCsvRow($fh, [
                $ref['explicit_number'] ?? $ref['index'] ?? '',
                (string) ($ref['raw_text'] ?? ''),
                (string) ($ref['language'] ?? ''),
                (string) ($ref['doi'] ?? ''),
                (string) ($ver['discovered_doi'] ?? ''),
                (string) ($ref['enriched_text'] ?? $ref['raw_text'] ?? ''),
                $statusLabels[$status] ?? $status,
                $intelStatus,
                $scorePct,
                $reasonLabels[$reason] ?? $reason,
                (string) ($matched['title'] ?? ''),
                (string) ($ver['matched_source'] ?? ''),
                $corroborating,
                $sugText,
                $isCited ? ($isAr ? 'نعم' : 'Yes') : ($isAr ? 'لا' : 'No'),
                (int) ($ref['citation_count'] ?? 0),
                $citedLocationLabel,
            ], ',', '"', '');
        }

        // Append selectable In-Text Cross-Reference Audit rows if enabled and present
        $cr = is_array($report['cross_references'] ?? null) ? $report['cross_references'] : [];
        if (!empty($cr['enabled'])) {
            $crElements = is_array($cr['elements'] ?? null) ? $cr['elements'] : [];
            $crMissing = is_array($cr['missing_targets'] ?? null) ? $cr['missing_targets'] : [];
            $crPositional = is_array($cr['positional_warnings'] ?? null) ? $cr['positional_warnings'] : [];
            $crStructural = is_array($cr['structural_issues'] ?? null) ? $cr['structural_issues'] : [];
            $crFindings = is_array($cr['findings'] ?? null) ? $cr['findings'] : [];

            if ($crElements !== [] || $crMissing !== [] || $crPositional !== [] || $crStructural !== [] || $crFindings !== []) {
                $this->writeCsvRow($fh, [], ',', '"', '');
                $typeLabels = $this->elementTypeLabels($isAr);
                $crHeaders = $isAr ? [
                    'فئة العنصر',
                    'النوع',
                    'الرقم / الإشارة',
                    'العنوان / الوصف / الموضع',
                    'الموقع',
                    'مشار إليه في المتن',
                    'عدد الإشارات',
                    'الملاحظات',
                ] : [
                    'Element Category',
                    'Type',
                    'Number / Mention',
                    'Caption / Excerpt',
                    'Location',
                    'Referenced in Text',
                    'Mention Count',
                    'Issues',
                ];
                $this->writeCsvRow($fh, $crHeaders, ',', '"', '');

                foreach ($crElements as $el) {
                    $elIssues = array_map(
                        fn(string $c): string => $this->elementIssueLabel($c, (string) ($el['display_number'] ?? ''), $isAr),
                        is_array($el['issues'] ?? null) ? $el['issues'] : []
                    );
                    $locLabel = (($el['location'] ?? 'body') === 'post_references')
                        ? ($isAr ? 'بعد المراجع' : 'After Refs')
                        : ($isAr ? 'المتن' : 'Body');
                    $this->writeCsvRow($fh, [
                        $typeLabels[$el['type'] ?? ''] ?? ($el['type'] ?? ''),
                        $isAr ? 'عنصر مرقم' : 'Declared Element',
                        (string) ($el['display_number'] ?? $el['canonical_id'] ?? ''),
                        (string) ($el['caption'] ?? $el['label'] ?? ''),
                        $locLabel,
                        !empty($el['is_cited']) ? ($isAr ? 'نعم' : 'Yes') : ($isAr ? 'لا' : 'No'),
                        (int) ($el['mention_count'] ?? 0),
                        implode(' | ', $elIssues),
                    ], ',', '"', '');
                }
                foreach ($crMissing as $mt) {
                    $this->writeCsvRow($fh, [
                        $typeLabels[$mt['type'] ?? ''] ?? ($mt['type'] ?? ''),
                        $isAr ? 'إشارة لعنصر مفقود' : 'Missing Target',
                        (string) ($mt['mention'] ?? ''),
                        (string) ($mt['snippet'] ?? ''),
                        (string) ($mt['source'] ?? 'body'),
                        $isAr ? 'نعم' : 'Yes',
                        1,
                        $isAr ? 'عنصر غير موجود في البحث' : 'Referenced element not found',
                    ], ',', '"', '');
                }
                foreach ($crPositional as $pw) {
                    $this->writeCsvRow($fh, [
                        $typeLabels[$pw['type'] ?? ''] ?? ($pw['type'] ?? ''),
                        $isAr ? 'إشارة مكانية غير مرقمة' : 'Positional Warning',
                        (string) ($pw['phrase'] ?? ''),
                        (string) ($pw['snippet'] ?? ''),
                        (string) ($pw['source'] ?? 'body'),
                        $isAr ? 'نعم' : 'Yes',
                        1,
                        $isAr ? 'استخدم رقماً محدداً بدلاً من الإشارة المكانية' : 'Use explicit element number',
                    ], ',', '"', '');
                }
                foreach ($crStructural as $si) {
                    $this->writeCsvRow($fh, [
                        $typeLabels[$si['type'] ?? ''] ?? ($si['type'] ?? ''),
                        $isAr ? 'ملاحظة ترقيم/بنية' : 'Structural Issue',
                        (string) ($si['detail'] ?? ''),
                        '',
                        '',
                        '',
                        0,
                        $this->elementIssueLabel((string) ($si['code'] ?? ''), (string) ($si['detail'] ?? ''), $isAr),
                    ], ',', '"', '');
                }
                foreach ($crFindings as $crf) {
                    $loc = is_array($crf['location'] ?? null) ? $crf['location'] : [];
                    $pNum = isset($loc['paragraph_index']) ? ('P' . (((int) $loc['paragraph_index']) + 1)) : '';
                    $locStr = trim(($loc['section'] ?? 'body') . ($pNum !== '' ? " ({$pNum})" : ''));
                    $this->writeCsvRow($fh, [
                        $typeLabels[$crf['element_type'] ?? ''] ?? ($crf['element_type'] ?? ''),
                        $isAr ? 'تدقيق العناصر (' . ($crf['severity'] ?? '') . ')' : 'Element Finding (' . ($crf['severity'] ?? '') . ')',
                        (string) ($crf['code'] ?? ''),
                        mb_substr((string) ($crf['evidence'] ?? ''), 0, 140, 'UTF-8'),
                        $locStr,
                        '',
                        0,
                        $isAr ? (string) ($crf['message_ar'] ?? $crf['message_en'] ?? '') : (string) ($crf['message_en'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        // Append Editorial Forensics summary rows if available
        $forensics = is_array($report['forensics'] ?? null) ? $report['forensics'] : [];
        if ($forensics !== [] && is_array($forensics['recency'] ?? null)) {
            $rec = $forensics['recency'];
            $sc = is_array($forensics['self_citation'] ?? null) ? $forensics['self_citation'] : [];
            $st = is_array($forensics['style_consistency'] ?? null) ? $forensics['style_consistency'] : [];
            $lv = is_array($forensics['links_and_venues'] ?? null) ? $forensics['links_and_venues'] : [];
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, $isAr ? ['مؤشر النزاهة التحريرية', 'القيمة'] : ['Editorial Forensics Metric', 'Value'], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'حداثة آخر 5 سنوات (%)' : 'Last 5 Years Recency (%)', (int) ($rec['recent_5y_pct'] ?? 0)], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'حداثة آخر 10 سنوات (%)' : 'Last 10 Years Recency (%)', (int) ($rec['recent_10y_pct'] ?? 0)], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'الوسيط الزمني' : 'Median Year', (string) ($rec['median_year'] ?? '')], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'نسبة الاستشهاد الذاتي (%)' : 'Author Self-Citation (%)', (int) ($sc['self_citation_pct'] ?? 0)], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'نمط التوثيق السائد' : 'Dominant Citation Style', (string) ($st['dominant_style'] ?? 'none')], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'الروابط المعطلة' : 'Broken External URLs', (int) ($lv['broken_urls_count'] ?? 0)], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'مراجع مفهرسة في DOAJ' : 'DOAJ Indexed References', (int) ($lv['doaj_indexed_count'] ?? 0)], ',', '"', '');
            $this->writeCsvRow($fh, [$isAr ? 'تنويهات التصحيح الرسمية' : 'Correction/Erratum Notices', (int) ($lv['correction_notices_count'] ?? 0)], ',', '"', '');
        }

        // Append Citation Context Intelligence rows if available
        $cc = is_array($report['citation_context'] ?? null) ? $report['citation_context'] : [];
        if ($cc !== [] && is_array($cc['summary'] ?? null)) {
            $ccOccs = is_array($cc['occurrences'] ?? null) ? $cc['occurrences'] : [];
            $ccUnsupported = is_array($cc['unsupported_claims'] ?? null) ? $cc['unsupported_claims'] : [];
            $ccConc = is_array($cc['repeated_and_concentrated'] ?? null) ? $cc['repeated_and_concentrated'] : [];
            $ccAlerts = is_array($ccConc['alerts'] ?? null) ? $ccConc['alerts'] : [];

            if ($ccOccs !== [] || $ccUnsupported !== [] || $ccAlerts !== []) {
                $this->writeCsvRow($fh, [], ',', '"', '');
                $this->writeCsvRow($fh, $isAr ? [
                    'معرف الموضع',
                    'الإشارة',
                    'النسق',
                    'الموقع',
                    'المراجع المرتبطة',
                    'الجملة الكاملة',
                    'نوع الادعاء العلمي',
                    'الارتباط الموضوعي',
                    'درجة الارتباط %',
                    'الثقة',
                    'تقييم الاستدلال العلمي',
                    'الفقرة المحيطة',
                ] : [
                    'Occurrence ID',
                    'Citation Marker',
                    'Format',
                    'Location',
                    'Target References',
                    'Complete Sentence',
                    'Claim Type',
                    'Topical Relevance',
                    'Relevance %',
                    'Confidence',
                    'Epistemic Evidence Note',
                    'Surrounding Paragraph',
                ], ',', '"', '');

                foreach ($ccOccs as $occ) {
                    $tr = is_array($occ['topical_relevance'] ?? null) ? $occ['topical_relevance'] : [];
                    $ev = is_array($occ['evidential_assessment'] ?? null) ? $occ['evidential_assessment'] : [];
                    $tStatus = (string) ($tr['status'] ?? 'insufficient_metadata');
                    $tScorePct = (int) round(((float) ($tr['score'] ?? 0.0)) * 100);
                    $targets = implode(', ', array_map(static fn($n): string => '#' . $n, (array) ($occ['target_reference_numbers'] ?? [])));

                    $this->writeCsvRow($fh, [
                        (string) ($occ['occurrence_id'] ?? ''),
                        (string) ($occ['citation_marker'] ?? ''),
                        (string) ($occ['citation_format'] ?? ''),
                        (string) ($occ['location'] ?? 'body'),
                        $targets,
                        (string) ($occ['sentence_text'] ?? ''),
                        (string) ($occ['claim']['claim_type'] ?? ''),
                        $this->topicalStatusLabel($tStatus, $isAr),
                        $tScorePct,
                        (string) ($tr['confidence'] ?? 'low'),
                        (string) ($ev['epistemic_note'] ?? ''),
                        (string) ($occ['paragraph_text'] ?? ''),
                    ], ',', '"', '');
                }

                if ($ccUnsupported !== []) {
                    $this->writeCsvRow($fh, [], ',', '"', '');
                    $this->writeCsvRow($fh, $isAr ? ['ادعاءات علمية بلا توثيق', 'نوع الادعاء', 'الثقة', 'الجملة'] : ['Unsupported Scientific Claim', 'Claim Type', 'Confidence', 'Sentence'], ',', '"', '');
                    foreach ($ccUnsupported as $uc) {
                        $this->writeCsvRow($fh, [
                            (string) ($uc['claim_text'] ?? ''),
                            (string) ($uc['claim_type'] ?? ''),
                            (string) ($uc['confidence'] ?? ''),
                            (string) ($uc['sentence_text'] ?? ''),
                        ], ',', '"', '');
                    }
                }

                if ($ccAlerts !== []) {
                    $this->writeCsvRow($fh, [], ',', '"', '');
                    $this->writeCsvRow($fh, $isAr ? ['تنبيه التكرار/التركيز', 'الشدة', 'التفاصيل'] : ['Concentration/Repetition Alert', 'Severity', 'Detail'], ',', '"', '');
                    foreach ($ccAlerts as $al) {
                        $this->writeCsvRow($fh, [
                            (string) ($al['code'] ?? ''),
                            (string) ($al['severity'] ?? ''),
                            (string) ($al['detail'] ?? ''),
                        ], ',', '"', '');
                    }
                }
            }
        }

        // Append Statistical Reporting Audit rows if enabled and present
        $sa = is_array($report['statistical_audit'] ?? null) ? $report['statistical_audit'] : [];
        if (!empty($sa['enabled'])) {
            $saFindings = is_array($sa['findings'] ?? null) ? $sa['findings'] : [];
            $saSum = is_array($sa['summary'] ?? null) ? $sa['summary'] : [];
            if ($saFindings !== [] || !empty($sa['is_statistical_manuscript'])) {
                $this->writeCsvRow($fh, [], ',', '"', '');
                $this->writeCsvRow($fh, $isAr ? [
                    'التدقيق الإحصائي — التخصص',
                    'التصنيف',
                    'الفئة',
                    'الرمز',
                    'الملاحظة',
                    'الموضع',
                    'الأدلة',
                ] : [
                    'Statistical Audit — Discipline',
                    'Severity',
                    'Category',
                    'Code',
                    'Finding',
                    'Location',
                    'Evidence',
                ], ',', '"', '');
                if ($saFindings === []) {
                    $this->writeCsvRow($fh, [
                        (string) ($sa['discipline'] ?? ''),
                        'ok',
                        'summary',
                        'no_deficiencies',
                        $isAr ? 'لم تُرصد نواقص إحصائية (الدقة: ' . ($saSum['statistical_integrity_score'] ?? 100) . '%)' : 'No statistical deficiencies detected (Score: ' . ($saSum['statistical_integrity_score'] ?? 100) . '%)',
                        '',
                        '',
                    ], ',', '"', '');
                } else {
                    foreach ($saFindings as $sf) {
                        $loc = is_array($sf['location'] ?? null) ? $sf['location'] : [];
                        $locStr = (($loc['section'] ?? 'body') === 'table' && isset($loc['table_index']))
                            ? ('Table #' . $loc['table_index'])
                            : (($loc['section'] ?? 'body') . ' P' . (((int) ($loc['paragraph_index'] ?? 0)) + 1) . ':S' . (((int) ($loc['sentence_index'] ?? 0)) + 1));
                        $this->writeCsvRow($fh, [
                            (string) ($sa['discipline'] ?? ''),
                            (string) ($sf['severity'] ?? ''),
                            (string) ($sf['category'] ?? ''),
                            (string) ($sf['code'] ?? ''),
                            $isAr ? (string) ($sf['message_ar'] ?? $sf['message_en'] ?? '') : (string) ($sf['message_en'] ?? ''),
                            $locStr,
                            (string) ($sf['evidence'] ?? ''),
                        ], ',', '"', '');
                    }
                }
            }
        }

        // Append Research Ethics & Publication Compliance Audit rows if enabled and present
        $ec = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
        if (!empty($ec['enabled'])) {
            $ecFindings = is_array($ec['findings'] ?? null) ? $ec['findings'] : [];
            $ecSum = is_array($ec['summary'] ?? null) ? $ec['summary'] : [];
            $ecGuidelines = is_array($ec['guidelines_detected'] ?? null) ? implode(';', $ec['guidelines_detected']) : '';
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, $isAr ? [
                'أخلاقيات البحث والامتثال — السياسة',
                'التصنيف',
                'الفئة',
                'الرمز',
                'الملاحظة',
                'استفسار مقترح للمؤلف',
                'إرشادات النشر',
                'الأدلة',
            ] : [
                'Research Ethics & Compliance — Policy',
                'Severity',
                'Category',
                'Code',
                'Finding',
                'Suggested Author Query',
                'Guidelines Detected',
                'Evidence',
            ], ',', '"', '');

            if ($ecFindings === []) {
                $this->writeCsvRow($fh, [
                    (string) ($ec['policy'] ?? ''),
                    'ok',
                    'summary',
                    'no_gaps_detected',
                    $isAr ? 'لم تُرصد ثغرات واضحة في الإفصاحات وفق السياسة المختارة (المؤشر: ' . ($ecSum['compliance_score'] ?? 100) . '%)' : 'No missing declarations or conflicts detected under policy (Score: ' . ($ecSum['compliance_score'] ?? 100) . '%)',
                    '',
                    $ecGuidelines,
                    '',
                ], ',', '"', '');
            } else {
                foreach ($ecFindings as $ef) {
                    $this->writeCsvRow($fh, [
                        (string) ($ec['policy'] ?? ''),
                        (string) ($ef['severity'] ?? ''),
                        (string) ($ef['category'] ?? ''),
                        (string) ($ef['code'] ?? ''),
                        $isAr ? (string) ($ef['message_ar'] ?? $ef['message_en'] ?? '') : (string) ($ef['message_en'] ?? ''),
                        $isAr ? (string) ($ef['suggested_query_ar'] ?? $ef['suggested_query_en'] ?? '') : (string) ($ef['suggested_query_en'] ?? ''),
                        $ecGuidelines,
                        (string) ($ef['evidence'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        // Append Research Image Integrity rows if enabled and present
        $ii = is_array($report['image_integrity'] ?? null) ? $report['image_integrity'] : [];
        if (!empty($ii['enabled'])) {
            $iiFindings = is_array($ii['findings'] ?? null) ? $ii['findings'] : [];
            $iiSum = is_array($ii['summary'] ?? null) ? $ii['summary'] : [];
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, $isAr ? [
                'سلامة الصور — الحساسية',
                'التصنيف',
                'الرمز',
                'الصور المعنية',
                'الملاحظة',
                'استفسار مقترح للمؤلف',
            ] : [
                'Research Image Integrity — Sensitivity',
                'Classification',
                'Code',
                'Images Involved',
                'Finding',
                'Suggested Author Query',
            ], ',', '"', '');
            if ($iiFindings === []) {
                $this->writeCsvRow($fh, [
                    (string) ($ii['sensitivity'] ?? ''),
                    'ok',
                    'no_duplication_detected',
                    (string) ($iiSum['images_analyzed'] ?? 0) . ' analyzed',
                    $isAr ? 'لم تُرصد صور مكررة أو تشابهات مريبة (المؤشر: ' . ($iiSum['image_integrity_score'] ?? 100) . '%)' : 'No image duplications detected (Score: ' . ($iiSum['image_integrity_score'] ?? 100) . '%)',
                    '',
                ], ',', '"', '');
            } else {
                foreach ($iiFindings as $iif) {
                    $this->writeCsvRow($fh, [
                        (string) ($ii['sensitivity'] ?? ''),
                        (string) ($iif['classification'] ?? ''),
                        (string) ($iif['code'] ?? ''),
                        implode(', ', is_array($iif['image_ids'] ?? null) ? $iif['image_ids'] : []),
                        $isAr ? (string) ($iif['message_ar'] ?? $iif['message_en'] ?? '') : (string) ($iif['message_en'] ?? ''),
                        $isAr ? (string) ($iif['suggested_query_ar'] ?? $iif['suggested_query_en'] ?? '') : (string) ($iif['suggested_query_en'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        // Append Abstract & Manuscript Consistency Audit rows if enabled and present
        $ac = is_array($report['abstract_consistency'] ?? null) ? $report['abstract_consistency'] : [];
        if (!empty($ac['enabled'])) {
            $acFindings = is_array($ac['findings'] ?? null) ? $ac['findings'] : [];
            $acSum = is_array($ac['summary'] ?? null) ? $ac['summary'] : [];
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, $isAr ? [
                'اتساق المستخلص — النوع',
                'التصنيف',
                'نوع التناقض',
                'الثقة',
                'موضع المستخلص',
                'موضع المتن',
                'الملاحظة',
                'الإجراء التحريري المقترح',
            ] : [
                'Abstract Consistency — Type',
                'Severity',
                'Inconsistency Type',
                'Confidence',
                'Abstract Location',
                'Manuscript Location',
                'Finding',
                'Suggested Editorial Action',
            ], ',', '"', '');
            if ($acFindings === []) {
                $this->writeCsvRow($fh, [
                    (string) ($ac['abstract_type'] ?? ''),
                    'ok',
                    'consistent',
                    'high',
                    '',
                    '',
                    $isAr ? 'لم تُرصد تعارضات حقائق أو أرقام (المؤشر: ' . ($acSum['consistency_score'] ?? 100) . '%)' : 'No abstract inconsistencies detected (Score: ' . ($acSum['consistency_score'] ?? 100) . '%)',
                    '',
                ], ',', '"', '');
            } else {
                foreach ($acFindings as $acf) {
                    $aLoc = is_array($acf['abstract_location'] ?? null) ? $acf['abstract_location'] : [];
                    $mLoc = is_array($acf['manuscript_location'] ?? null) ? $acf['manuscript_location'] : [];
                    $this->writeCsvRow($fh, [
                        (string) ($ac['abstract_type'] ?? ''),
                        (string) ($acf['severity'] ?? ''),
                        (string) ($acf['inconsistency_type'] ?? ''),
                        (string) ($acf['confidence'] ?? ''),
                        (string) ($aLoc['section'] ?? ($aLoc['subsection'] ?? '')) . ': ' . mb_substr((string) ($aLoc['excerpt'] ?? ''), 0, 80, 'UTF-8'),
                        (string) ($mLoc['section'] ?? '') . ': ' . mb_substr((string) ($mLoc['excerpt'] ?? ''), 0, 80, 'UTF-8'),
                        $isAr ? (string) ($acf['message_ar'] ?? $acf['message_en'] ?? '') : (string) ($acf['message_en'] ?? ''),
                        $isAr ? (string) ($acf['suggested_action_ar'] ?? $acf['suggested_action_en'] ?? '') : (string) ($acf['suggested_action_en'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        $ms = is_array($report['manuscript_structure'] ?? null) ? $report['manuscript_structure'] : [];
        if (!empty($ms['enabled'])) {
            $msSum = is_array($ms['summary'] ?? null) ? $ms['summary'] : [];
            $msFindings = is_array($ms['findings'] ?? null) ? $ms['findings'] : [];

            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== تدقيق بنية المخطوطة واكتمالها ===' : '=== Manuscript Structure & Completeness Audit ===',
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'التخصص' : 'Discipline',
                $isAr ? 'الخطورة' : 'Severity',
                $isAr ? 'الرمز' : 'Code',
                $isAr ? 'الثقة' : 'Confidence',
                $isAr ? 'القسم / الفقرة' : 'Heading / Paragraph',
                $isAr ? 'التفاصيل' : 'Details',
            ], ',', '"', '');

            if ($msFindings === []) {
                $this->writeCsvRow($fh, [
                    $isAr ? (string) ($ms['discipline_label_ar'] ?? $ms['discipline'] ?? '') : (string) ($ms['discipline_label_en'] ?? $ms['discipline'] ?? ''),
                    'ok',
                    'complete_and_valid',
                    'high',
                    '',
                    $isAr
                        ? 'البنية مكتملة ومتسقة للتخصص المحدد (المؤشر: ' . ($msSum['completeness_score'] ?? 100) . '%)'
                        : 'Manuscript structure is complete and well-formed for the selected profile (Score: ' . ($msSum['completeness_score'] ?? 100) . '%)',
                ], ',', '"', '');
            } else {
                foreach ($msFindings as $msf) {
                    $pIdx = (int) ($msf['paragraph_index'] ?? -1);
                    $locLabel = trim((string) ($msf['heading'] ?? ''));
                    if ($pIdx >= 0) {
                        $locLabel = ($locLabel !== '' ? $locLabel . ' ' : '') . '(P' . ($pIdx + 1) . ')';
                    }
                    $this->writeCsvRow($fh, [
                        $isAr ? (string) ($ms['discipline_label_ar'] ?? $ms['discipline'] ?? '') : (string) ($ms['discipline_label_en'] ?? $ms['discipline'] ?? ''),
                        (string) ($msf['severity'] ?? ''),
                        (string) ($msf['code'] ?? ''),
                        (string) ($msf['confidence'] ?? ''),
                        $locLabel,
                        $isAr ? (string) ($msf['message_ar'] ?? $msf['message_en'] ?? '') : (string) ($msf['message_en'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        $tr = is_array($report['text_reuse'] ?? null) ? $report['text_reuse'] : [];
        if (!empty($tr['enabled'])) {
            $trSum = is_array($tr['summary'] ?? null) ? $tr['summary'] : [];
            $trFindings = is_array($tr['findings'] ?? null) ? $tr['findings'] : [];

            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== تدقيق التشابه الداخلي وإعادة استخدام النص (ليس انتحالاً) ===' : '=== Text Reuse & Internal Similarity Audit (Non-Plagiarism Self-Overlap) ===',
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'الرمز والخطورة' : 'Code & Severity',
                $isAr ? 'نسبة التشابه الكلية (%)' : 'Overall Similarity (%)',
                $isAr ? 'تفاصيل الطرق (Exact/Ngram/TF-IDF/Jaccard)' : 'Method Breakdown',
                $isAr ? 'الموضع الأول' : 'Source Location',
                $isAr ? 'الموضع المقابل' : 'Matched Location',
                $isAr ? 'الدليل والتوجيه التحريري' : 'Details & Evidence',
            ], ',', '"', '');

            if ($trFindings === []) {
                $this->writeCsvRow($fh, [
                    'clean_internal_text',
                    '0%',
                    implode(', ', is_array($tr['methods_used'] ?? null) ? $tr['methods_used'] : []),
                    '',
                    '',
                    $isAr
                        ? 'لم تُرصد فقرات مكررة أو تداخلات نصية جوهرية (مؤشر صفاء النص: ' . ($trSum['internal_originality_score'] ?? 100) . '%)'
                        : 'No internal text reuse or repetitive passages detected (Distinctiveness Score: ' . ($trSum['internal_originality_score'] ?? 100) . '%)',
                ], ',', '"', '');
            } else {
                foreach ($trFindings as $trf) {
                    $sim = is_array($trf['similarity'] ?? null) ? $trf['similarity'] : [];
                    $sLoc = is_array($trf['source_location'] ?? null) ? $trf['source_location'] : [];
                    $mLoc = is_array($trf['matched_location'] ?? null) ? $trf['matched_location'] : [];
                    $methodSummary = sprintf(
                        'Exact %s%% | N-gram %s%% | TF-IDF %s%% | Jaccard %s%%%s',
                        $sim['exact_pct'] ?? 0,
                        $sim['ngram_pct'] ?? 0,
                        $sim['tfidf_pct'] ?? 0,
                        $sim['jaccard_pct'] ?? 0,
                        isset($sim['semantic_pct']) && $sim['semantic_pct'] !== null ? (' | Semantic ' . $sim['semantic_pct'] . '%') : ''
                    );
                    $sLocTxt = ($sLoc['section'] ?? 'body') . ' P' . (((int) ($sLoc['paragraph_index'] ?? 0)) + 1);
                    $mLocTxt = ($mLoc['section'] ?? 'body') . ' P' . (((int) ($mLoc['paragraph_index'] ?? 0)) + 1);
                    $this->writeCsvRow($fh, [
                        ($trf['code'] ?? '') . ' (' . ($trf['severity'] ?? '') . ')',
                        ($sim['overall_similarity_pct'] ?? 0) . '%',
                        $methodSummary,
                        $sLocTxt . ': ' . mb_substr((string) ($trf['source_excerpt'] ?? ''), 0, 80, 'UTF-8'),
                        $mLocTxt . ': ' . mb_substr((string) ($trf['matched_excerpt'] ?? ''), 0, 80, 'UTF-8'),
                        $isAr ? (string) ($trf['message_ar'] ?? $trf['message_en'] ?? '') : (string) ($trf['message_en'] ?? ''),
                    ], ',', '"', '');
                }
            }
        }

        $anom = is_array($report['bibliographic_anomalies'] ?? null) ? $report['bibliographic_anomalies'] : [];
        if (!empty($anom['enabled'])) {
            $anomSum = is_array($anom['summary'] ?? null) ? $anom['summary'] : [];
            $anomInd = is_array($anom['statistical_indicators'] ?? null) ? $anom['statistical_indicators'] : [];
            $anomFindings = is_array($anom['findings'] ?? null) ? $anom['findings'] : [];

            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== كشف الشذوذ الببليوغرافي وأنماط الاستشهاد ===' : '=== Editorial Citation & Bibliographic Anomaly Detection ===',
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'الخطورة والرمز' : 'Severity & Code',
                $isAr ? 'الفئة' : 'Category',
                $isAr ? 'المؤشر مقابل الحد' : 'Indicator vs Threshold',
                $isAr ? 'المراجع المتأثرة' : 'Affected Refs',
                $isAr ? 'التفسير السياقي والنتيجة' : 'Finding & Contextual Explanation',
                $isAr ? 'التوصية التحريرية' : 'Editorial Recommendation',
            ], ',', '"', '');

            if ($anomFindings === []) {
                $this->writeCsvRow($fh, [
                    'no_anomalies_detected',
                    'summary',
                    'Venue HHI=' . ($anomInd['venue_hhi'] ?? 0) . ' | Author HHI=' . ($anomInd['author_hhi'] ?? 0),
                    '',
                    $isAr
                        ? 'توزيع الاستشهادات والسنوات والمؤلفين ضمن النطاقات المتوازنة (المؤشر: ' . ($anomSum['anomaly_health_score'] ?? 100) . '%)'
                        : 'Citation and metadata distributions fall within configured thresholds (Health: ' . ($anomSum['anomaly_health_score'] ?? 100) . '%)',
                    '',
                ], ',', '"', '');
            } else {
                foreach ($anomFindings as $af) {
                    $msg = $isAr ? (string) ($af['message_ar'] ?? $af['message_en'] ?? '') : (string) ($af['message_en'] ?? '');
                    $ctx = $isAr ? (string) ($af['contextual_explanation_ar'] ?? $af['contextual_explanation_en'] ?? '') : (string) ($af['contextual_explanation_en'] ?? '');
                    $rec = $isAr ? (string) ($af['recommendation_ar'] ?? $af['recommendation_en'] ?? '') : (string) ($af['recommendation_en'] ?? '');
                    $refsList = implode(', ', array_map(static fn($i): string => '#' . $i, is_array($af['affected_reference_indices'] ?? null) ? $af['affected_reference_indices'] : []));
                    $this->writeCsvRow($fh, [
                        ($af['severity'] ?? '') . ' / ' . ($af['code'] ?? ''),
                        (string) ($af['category'] ?? ''),
                        ($af['indicator_value'] ?? 0) . ' ' . ($af['unit'] ?? '') . ' (thr ' . ($af['threshold'] ?? 0) . ')',
                        $refsList,
                        trim($msg . ($ctx !== '' ? ' | ' . $ctx : '')),
                        $rec,
                    ], ',', '"', '');
                }
            }
        }

        $ep = is_array($report['editorial_policy'] ?? null) ? $report['editorial_policy'] : [];
        if (!empty($ep['enabled'])) {
            $epMeta = is_array($ep['policy_meta'] ?? null) ? $ep['policy_meta'] : [];
            $epSum = is_array($ep['summary'] ?? null) ? $ep['summary'] : [];
            $epRules = is_array($ep['rules_evaluated'] ?? null) ? $ep['rules_evaluated'] : [];
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== محرك السياسات التحريرية للمجلة ===' : '=== Journal Editorial Policy Compliance ===',
                (string) ($epMeta['policy_name'] ?? $epMeta['template_id'] ?? ''),
                'v' . ($epMeta['version_number'] ?? 1),
                'Score: ' . ($epSum['compliance_score'] ?? 100) . '%',
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'الحالة' : 'Status',
                $isAr ? 'الإلزام' : 'Severity',
                $isAr ? 'القاعدة' : 'Rule',
                $isAr ? 'التفاصيل' : 'Assessment',
                $isAr ? 'الإجراء المقترح' : 'Suggested Action',
            ], ',', '"', '');
            foreach ($epRules as $pr) {
                $title = $isAr ? (string) ($pr['title_ar'] ?? $pr['title_en'] ?? '') : (string) ($pr['title_en'] ?? '');
                $msg = $isAr ? (string) ($pr['message_ar'] ?? $pr['message_en'] ?? '') : (string) ($pr['message_en'] ?? '');
                $act = $isAr ? (string) ($pr['suggested_action_ar'] ?? $pr['suggested_action_en'] ?? '') : (string) ($pr['suggested_action_en'] ?? '');
                $this->writeCsvRow($fh, [
                    (string) ($pr['status'] ?? ''),
                    (string) ($pr['severity'] ?? ''),
                    $title,
                    $msg,
                    $act,
                ], ',', '"', '');
            }
        }

        $revComp = is_array($report['revision_comparison'] ?? null) ? $report['revision_comparison'] : [];
        if (!empty($revComp['enabled'])) {
            $revSum = is_array($revComp['summary'] ?? null) ? $revComp['summary'] : [];
            $versions = is_array($revComp['versions'] ?? null) ? $revComp['versions'] : [];
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== مقارنة النسخ وتتبع المراجعة ===' : '=== Manuscript Version Comparison & Revision Tracking ===',
                (string) ($versions['base']['file_name'] ?? ''),
                (string) ($versions['revised']['file_name'] ?? ''),
                'BaseHash=' . substr((string) ($versions['base']['file_checksum'] ?? ''), 0, 12) . ' -> RevHash=' . substr((string) ($versions['revised']['file_checksum'] ?? ''), 0, 12),
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'نوع التغيير' : 'Change Category',
                $isAr ? 'القيمة / الرمز' : 'Count / Code',
                $isAr ? 'التفاصيل' : 'Details',
            ], ',', '"', '');
            $this->writeCsvRow($fh, ['references_diff', '+' . ($revSum['references_added_count'] ?? 0) . ' / -' . ($revSum['references_removed_count'] ?? 0) . ' / mod ' . ($revSum['references_modified_count'] ?? 0), $isAr ? ($revComp['verdict_ar'] ?? '') : ($revComp['verdict_en'] ?? '')], ',', '"', '');
            foreach (($revComp['issues_diff']['resolved_issues'] ?? []) as $ri) {
                $this->writeCsvRow($fh, ['resolved_issue', (string) ($ri['code'] ?? ''), (string) ($isAr ? ($ri['message_ar'] ?? $ri['message_en'] ?? '') : ($ri['message_en'] ?? ''))], ',', '"', '');
            }
            foreach (($revComp['issues_diff']['new_issues'] ?? []) as $ni) {
                $this->writeCsvRow($fh, ['new_issue', (string) ($ni['code'] ?? ''), (string) ($isAr ? ($ni['message_ar'] ?? $ni['message_en'] ?? '') : ($ni['message_en'] ?? ''))], ',', '"', '');
            }
        }

        $fb = is_array($report['editorial_feedback'] ?? null) ? $report['editorial_feedback'] : [];
        if (!empty($fb['enabled'])) {
            $this->writeCsvRow($fh, [], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? '=== مساعد التغذية الراجعة والتصحيحات للمؤلفين ===' : '=== Editorial Feedback & Author Correction Assistant ===',
                (string) ($fb['pre_review_assessment']['recommendation_level'] ?? ''),
                'Mandatory=' . ($fb['summary']['mandatory_count'] ?? 0) . ' | Rec=' . ($fb['summary']['recommendation_count'] ?? 0),
            ], ',', '"', '');
            $this->writeCsvRow($fh, [
                $isAr ? 'القسم' : 'Section',
                $isAr ? 'المستوى' : 'Level',
                $isAr ? 'القرار التحريري' : 'Decision',
                $isAr ? 'الموضع' : 'Location',
                $isAr ? 'الملاحظة للمؤلف' : 'Author Comment',
            ], ',', '"', '');
            foreach (is_array($fb['items'] ?? null) ? $fb['items'] : [] as $fi) {
                $this->writeCsvRow($fh, [
                    (string) ($isAr ? ($fi['section_title_ar'] ?? $fi['section_title_en'] ?? '') : ($fi['section_title_en'] ?? '')),
                    (string) ($fi['requirement_level'] ?? ''),
                    (string) ($fi['decision_status'] ?? 'pending'),
                    (string) ($fi['location'] ?? ''),
                    (string) ($isAr ? ($fi['effective_comment_ar'] ?? $fi['comment_ar'] ?? '') : ($fi['effective_comment_en'] ?? $fi['comment_en'] ?? '')),
                ], ',', '"', '');
            }
        }

        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }

    /**
     * Writes a single CSV row after neutralizing spreadsheet formula triggers (CWE-1236).
     *
     * @param resource $fh
     * @param array<int, mixed> $fields
     */
    private function writeCsvRow($fh, array $fields, string $separator = ',', string $enclosure = '"', string $escape = ''): void
    {
        $sanitized = array_map(
            static fn($val): string|int|float => SecurityGuard::sanitizeCsvCell($val),
            $fields
        );
        fputcsv($fh, $sanitized, $separator, $enclosure, $escape);
    }

    /**
     * Renders a formal, print-ready HTML report following PKP OJS 3.5 visual conventions.
     *
     * @param array<string, mixed> $report
     */
    public function toPrintableHtml(array $report, string $locale = 'ar', string $submissionTitle = ''): string
    {
        $isAr = str_starts_with(strtolower($locale), 'ar');
        $dir = $isAr ? 'rtl' : 'ltr';
        $lang = $isAr ? 'ar' : 'en';

        $meta = $report['meta'] ?? [];
        $summary = $report['summary'] ?? [];
        $references = $report['references'] ?? [];
        $orphans = $report['orphan_citations'] ?? [];
        $warnings = $report['warnings'] ?? [];

        $esc = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $statusLabels = $this->statusLabels($isAr);
        $reasonLabels = $this->reasonLabels($isAr);

        $recLevel = (string) ($summary['recommendation_level'] ?? 'review_needed');
        $recText = match ($recLevel) {
            'ready' => $isAr ? 'مؤشرات المصادر سليمة وجاهزة للتحكيم' : 'Reference indicators appear sound and ready for peer review',
            'high_risk' => $isAr ? 'توجد مصادر مشكوك فيها أو مسحوبة أو نواقص جوهرية يُنصح بمعالجتها قبل التحويل للتحكيم' : 'Suspicious, retracted, or missing references detected; editorial action advised before peer review',
            default => $isAr ? 'يُنصح بمراجعة الملاحظات الواردة أدناه قبل التحويل للتحكيم' : 'Editorial review of the flagged items is advised before peer review',
        };

        $title = $isAr ? 'تقرير فحص المصادر والمراجع' : 'Reference & Citation Verification Report';
        $printBtn = $isAr ? 'طباعة / حفظ كملف PDF' : 'Print / Save as PDF';

        $rowsHtml = '';
        foreach ($references as $ref) {
            $idx = (int) ($ref['explicit_number'] ?? $ref['index'] ?? 0);
            $raw = (string) ($ref['raw_text'] ?? '');
            $itemDir = (($ref['language'] ?? 'en') === 'ar') ? 'rtl' : 'ltr';
            $ver = $ref['verification'] ?? [];
            $status = (string) ($ver['verification_status'] ?? 'unverified');
            $reason = (string) ($ver['reason_code'] ?? '');
            $scorePct = (int) round(((float) ($ver['confidence_score'] ?? 0.0)) * 100);
            $isCited = !empty($ref['is_cited']);
            $citCount = (int) ($ref['citation_count'] ?? 0);
            $citedIn = (string) ($ref['cited_in'] ?? 'none');
            $locText = match ($citedIn) {
                'footnotes' => $isAr ? 'الحواشي' : 'Footnotes',
                'both' => $isAr ? 'المتن والحواشي' : 'Body & Footnotes',
                default => $isAr ? 'المتن' : 'Body',
            };
            $citedText = $isCited
                ? ($isAr ? "مستخدم ({$citCount}) — {$locText}" : "Cited ({$citCount}) — {$locText}")
                : ($isAr ? 'غير مستخدم في المتن' : 'Not cited');

            $matchHtml = '';
            $matched = $ver['matched_record'] ?? null;
            if (is_array($matched) && !empty($matched['title'])) {
                $mTitle = $esc($matched['title']);
                $mYear = $esc($matched['year'] ?? '');
                $mSrc = $esc($ver['matched_source'] ?? '');
                $mUrl = trim((string) ($matched['url'] ?? ''));
                $matchLabel = $isAr ? 'السجل المطابق' : 'Matched record';
                $isMismatch = $reason === 'doi_metadata_mismatch' || $reason === 'retracted_work';
                $matchHtml = '<div class="match-note' . ($isMismatch ? ' match-note-alert' : '') . '"><strong>' . $matchLabel . ' (' . $mSrc . '):</strong> '
                    . ($mUrl !== '' ? '<a href="' . $esc(SecurityGuard::sanitizeHttpUrl($mUrl)) . '" target="_blank" rel="noopener noreferrer">' . $mTitle . '</a>' : $mTitle)
                    . ($mYear !== '' ? ' (' . $mYear . ')' : '')
                    . '</div>';
            }

            $dupTag = !empty($ref['is_duplicate'])
                ? ' <span class="tag tag-neutral">' . $esc($isAr ? 'مكرر #' . ($ref['duplicate_of'] ?? '') : 'Duplicate #' . ($ref['duplicate_of'] ?? '')) . '</span>'
                : '';

            $discoveredDoi = (string) ($ver['discovered_doi'] ?? '');
            $discoveredDoiHtml = ($discoveredDoi !== '' && empty($ref['doi']))
                ? '<div class="cell-meta"><span class="tag tag-cited">' . $esc($isAr ? 'DOI مقترح' : 'Suggested DOI') . '</span> <a href="https://doi.org/' . $esc(rawurlencode($discoveredDoi)) . '" target="_blank" rel="noopener noreferrer">https://doi.org/' . $esc($discoveredDoi) . '</a></div>'
                : '';

            $sugHtml = '';
            $sug = $ver['suggested_correction'] ?? null;
            if (is_array($sug) && !empty($sug['has_suggestion'])) {
                $sugHtml = '<div class="match-note"><strong>' . $esc($isAr ? 'تصحيح مقترح (يتطلب موافقة المحرر):' : 'Suggested update (requires editorial approval):') . '</strong> ' . $esc($sug['after'] ?? '') . '</div>';
            }

            $rowsHtml .= '<tr>'
                . '<td class="col-idx">' . $idx . '</td>'
                . '<td dir="' . $itemDir . '"><div class="raw-ref">' . $esc($raw) . '</div>' . $discoveredDoiHtml . $matchHtml . $sugHtml . '</td>'
                . '<td><span class="tag tag-' . $esc($status) . '">' . $esc($statusLabels[$status] ?? $status) . '</span>' . $dupTag
                . '<div class="cell-meta">' . $scorePct . '% &middot; ' . $esc($reasonLabels[$reason] ?? $reason) . '</div></td>'
                . '<td><span class="tag ' . ($isCited ? 'tag-cited' : 'tag-uncited') . '">' . $esc($citedText) . '</span></td>'
                . '</tr>';
        }

        $orphanHtml = '';
        if ($orphans !== []) {
            $items = '';
            foreach ($orphans as $o) {
                $items .= '<li><strong>' . $esc($o['citation'] ?? '') . '</strong> &mdash; <span class="cell-meta">' . $esc($o['snippet'] ?? '') . '</span></li>';
            }
            $orphanHeading = $isAr ? 'اقتباسات مذكورة في المتن دون مقابل في قائمة المصادر' : 'In-text citations missing from bibliography';
            $orphanHtml = '<section class="notice notice-warn"><h3>' . $orphanHeading . ' (' . count($orphans) . ')</h3><ul>' . $items . '</ul></section>';
        }

        $warningsHtml = '';
        if ($warnings !== []) {
            $items = '';
            foreach ($warnings as $w) {
                $items .= '<li>' . $esc($w) . '</li>';
            }
            $warningsHtml = '<section class="notice notice-info"><h3>' . ($isAr ? 'ملاحظات استخراج الملف' : 'Extraction notes') . '</h3><ul>' . $items . '</ul></section>';
        }

        $fileName = $esc($meta['file_name'] ?? '');
        $generatedAt = $esc($meta['generated_at'] ?? gmdate('Y-m-d H:i:s') . ' UTC');
        $subTitleLine = $submissionTitle !== '' ? '<p class="subtitle">' . $esc($submissionTitle) . '</p>' : '';

        $crossRefSectionHtml = '';
        $cr = is_array($report['cross_references'] ?? null) ? $report['cross_references'] : [];
        if (!empty($cr['enabled'])) {
            $crSum = is_array($cr['summary'] ?? null) ? $cr['summary'] : [];
            $crElements = is_array($cr['elements'] ?? null) ? $cr['elements'] : [];
            $crMissing = is_array($cr['missing_targets'] ?? null) ? $cr['missing_targets'] : [];
            $crPositional = is_array($cr['positional_warnings'] ?? null) ? $cr['positional_warnings'] : [];
            $crStructural = is_array($cr['structural_issues'] ?? null) ? $cr['structural_issues'] : [];
            $crFindings = is_array($cr['findings'] ?? null) ? $cr['findings'] : [];
            $typeLabels = $this->elementTypeLabels($isAr);

            $crHeading = $isAr
                ? 'فحص الإشارة في متن النص إلى الجداول والأشكال وعناصر البحث'
                : 'In-Text Cross-Reference Audit (Tables, Figures & Elements)';
            $crSummaryLine = ($isAr ? 'مؤشر سلامة الإشارة للعناصر' : 'Cross-Reference Compliance')
                . ': <strong>' . $esc($crSum['compliance_score'] ?? 100) . '%</strong> &middot; '
                . ($isAr ? 'إجمالي العناصر' : 'Elements') . ': <strong>' . $esc($crSum['total_elements'] ?? 0) . '</strong> &middot; '
                . ($isAr ? 'غير مشار إليها' : 'Uncited') . ': <strong>' . $esc($crSum['uncited_elements'] ?? 0) . '</strong> &middot; '
                . ($isAr ? 'ملاحظات أخرى' : 'Other Issues') . ': <strong>' . $esc(($crSum['missing_targets_count'] ?? 0) + ($crSum['positional_warnings_count'] ?? 0) + ($crSum['numbering_issues_count'] ?? 0)) . '</strong>';

            $crAlerts = '';
            if ($crMissing !== []) {
                $li = '';
                foreach ($crMissing as $mt) {
                    $li .= '<li><strong>' . $esc($typeLabels[$mt['type'] ?? ''] ?? '') . ' &middot; ' . $esc($mt['mention'] ?? '') . '</strong> &mdash; <span class="cell-meta">' . $esc($mt['snippet'] ?? '') . '</span></li>';
                }
                $crAlerts .= '<div class="notice notice-warn"><h3>' . $esc($isAr ? 'إشارات في المتن لعناصر غير موجودة' : 'In-text mentions of missing elements') . ' (' . count($crMissing) . ')</h3><ul>' . $li . '</ul></div>';
            }
            if ($crPositional !== []) {
                $li = '';
                foreach ($crPositional as $pw) {
                    $li .= '<li><strong>' . $esc($typeLabels[$pw['type'] ?? ''] ?? '') . ' &middot; ' . $esc($pw['phrase'] ?? '') . '</strong> &mdash; <span class="cell-meta">' . $esc($pw['snippet'] ?? '') . '</span></li>';
                }
                $crAlerts .= '<div class="notice notice-warn"><h3>' . $esc($isAr ? 'إشارات مكانية غير مرقمة' : 'Vague unnumbered positional references') . ' (' . count($crPositional) . ')</h3><ul>' . $li . '</ul></div>';
            }
            if ($crStructural !== []) {
                $li = '';
                foreach ($crStructural as $si) {
                    $li .= '<li><strong>' . $esc($typeLabels[$si['type'] ?? ''] ?? '') . '</strong>: ' . $esc($this->elementIssueLabel((string) ($si['code'] ?? ''), (string) ($si['detail'] ?? ''), $isAr)) . '</li>';
                }
                $crAlerts .= '<div class="notice notice-info"><h3>' . $esc($isAr ? 'ملاحظات الترقيم والتسلسل وبنية الملف' : 'Numbering & structural issues') . ' (' . count($crStructural) . ')</h3><ul>' . $li . '</ul></div>';
            }

            $crRows = '';
            foreach ($crElements as $el) {
                $isCitedEl = !empty($el['is_cited']);
                $cntEl = (int) ($el['mention_count'] ?? 0);
                $locLbl = (($el['location'] ?? 'body') === 'post_references')
                    ? ($isAr ? 'بعد المراجع' : 'After Refs')
                    : ($isAr ? 'المتن' : 'Body');
                $extraIssues = '';
                foreach (($el['issues'] ?? []) as $ic) {
                    if ($ic === 'uncited') {
                        continue;
                    }
                    $extraIssues .= ' <span class="tag tag-suspicious">' . $esc($this->elementIssueLabel((string) $ic, (string) ($el['display_number'] ?? ''), $isAr)) . '</span>';
                }
                $crRows .= '<tr>'
                    . '<td><span class="tag tag-neutral">' . $esc($typeLabels[$el['type'] ?? ''] ?? '') . '</span></td>'
                    . '<td class="col-idx">' . $esc($el['display_number'] ?? $el['canonical_id'] ?? '') . '</td>'
                    . '<td>' . $esc($el['caption'] ?? $el['label'] ?? '') . $extraIssues . '</td>'
                    . '<td>' . $esc($locLbl) . '</td>'
                    . '<td><span class="tag ' . ($isCitedEl ? 'tag-cited' : 'tag-uncited') . '">'
                    . $esc($isCitedEl ? ($isAr ? "مشار إليه ({$cntEl})" : "Cited ({$cntEl})") : ($isAr ? 'غير مشار إليه' : 'Not referenced'))
                    . '</span></td>'
                    . '</tr>';
            }

            $crTableHtml = $crElements !== []
                ? '<table><thead><tr><th style="width:140px">' . $esc($isAr ? 'النوع' : 'Type') . '</th><th class="col-idx">' . $esc($isAr ? 'الرقم' : 'No.') . '</th><th>' . $esc($isAr ? 'العنوان / الوصف' : 'Caption / Formula') . '</th><th style="width:100px">' . $esc($isAr ? 'الموقع' : 'Location') . '</th><th style="width:145px">' . $esc($isAr ? 'الإشارة بالمتن' : 'In-Text Usage') . '</th></tr></thead><tbody>' . $crRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُكتشف عناوين عناصر مطابقة للفئات المحددة.' : 'No element captions detected for the selected categories.') . '</p>';

            $crFindingsHtml = '';
            if ($crFindings !== []) {
                $fRows = '';
                foreach ($crFindings as $crf) {
                    $sev = (string) ($crf['severity'] ?? 'advisory');
                    $tagCls = $sev === 'deficiency' ? 'tag-suspicious' : 'tag-partial_match';
                    $loc = is_array($crf['location'] ?? null) ? $crf['location'] : [];
                    $pNum = isset($loc['paragraph_index']) ? ('P' . (((int) $loc['paragraph_index']) + 1)) : '';
                    $locTxt = trim(($loc['section'] ?? 'body') . ($pNum !== '' ? " ({$pNum})" : ''));
                    $msg = $isAr ? (string) ($crf['message_ar'] ?? $crf['message_en'] ?? '') : (string) ($crf['message_en'] ?? '');
                    $ev = trim((string) ($crf['evidence'] ?? ''));
                    $fRows .= '<tr>'
                        . '<td><span class="tag ' . $tagCls . '">' . $esc($sev) . '</span><div class="cell-meta">' . $esc($crf['code'] ?? '') . '</div></td>'
                        . '<td class="cell-meta">' . $esc($typeLabels[$crf['element_type'] ?? ''] ?? '') . '<br>' . $esc($locTxt) . '</td>'
                        . '<td><div>' . $esc($msg) . '</div>' . ($ev !== '' ? '<div class="cell-meta">' . $esc($ev) . '</div>' : '') . '</td>'
                        . '</tr>';
                }
                $crFindingsHtml = '<h3 style="margin:14px 0 6px 0;font-size:13.5px;color:#002C40">' . $esc($isAr ? 'نتائج تدقيق العناصر العلمية المدعومة بالأدلة والموضع' : 'Evidence-Based Scientific Elements Audit Findings') . ' (' . count($crFindings) . ')</h3>'
                    . '<table><thead><tr><th style="width:155px">' . $esc($isAr ? 'الخطورة والرمز' : 'Severity & Code') . '</th><th style="width:140px">' . $esc($isAr ? 'الفئة والموضع' : 'Type & Location') . '</th><th>' . $esc($isAr ? 'التفاصيل والدليل' : 'Finding & Manuscript Evidence') . '</th></tr></thead><tbody>' . $fRows . '</tbody></table>';
            }

            $crossRefSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($crHeading) . '</h2>'
                . '<div class="notice notice-info">' . $crSummaryLine . '</div>'
                . $crAlerts
                . $crTableHtml
                . $crFindingsHtml
                . '</section>';
        }

        $forensicsSectionHtml = '';
        $forensics = is_array($report['forensics'] ?? null) ? $report['forensics'] : [];
        if ($forensics !== [] && is_array($forensics['recency'] ?? null)) {
            $rec = $forensics['recency'];
            $sc = is_array($forensics['self_citation'] ?? null) ? $forensics['self_citation'] : [];
            $lv = is_array($forensics['links_and_venues'] ?? null) ? $forensics['links_and_venues'] : [];
            $fAlerts = is_array($forensics['alerts'] ?? null) ? $forensics['alerts'] : [];

            $fHeading = $isAr ? 'مؤشرات النزاهة التحريرية وحداثة المصادر' : 'Editorial Integrity & Reference Forensics';
            $fAlertsHtml = '';
            if ($fAlerts !== []) {
                $li = '';
                foreach ($fAlerts as $fa) {
                    $li .= '<li>' . $esc($this->forensicAlertLabel((string) ($fa['code'] ?? ''), (string) ($fa['detail'] ?? ''), $isAr)) . '</li>';
                }
                $fAlertsHtml = '<div class="notice notice-warn"><h3>' . $esc($isAr ? 'تنبيهات النزاهة التحريرية' : 'Integrity Alerts') . '</h3><ul>' . $li . '</ul></div>';
            }

            $forensicsSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($fHeading) . '</h2>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($rec['recent_5y_pct'] ?? 0) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'آخر 5 سنوات' : 'Last 5 Years') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($rec['recent_10y_pct'] ?? 0) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'آخر 10 سنوات' : 'Last 10 Years') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($rec['median_year'] ?? '—') . '</div><div class="summary-lbl">' . $esc($isAr ? 'الوسيط الزمني' : 'Median Year') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc(!empty($sc['submission_authors_provided']) ? (($sc['self_citation_pct'] ?? 0) . '%') : '—') . '</div><div class="summary-lbl">' . $esc($isAr ? 'الاستشهاد الذاتي' : 'Self-Citation') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($lv['broken_urls_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'روابط معطلة' : 'Broken URLs') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($lv['doaj_indexed_count'] ?? 0) . '</div><div class="summary-lbl">DOAJ</div></div>'
                . '</div>'
                . $fAlertsHtml
                . '</section>';
        }

        $contextSectionHtml = '';
        $cc = is_array($report['citation_context'] ?? null) ? $report['citation_context'] : [];
        if ($cc !== [] && is_array($cc['summary'] ?? null)) {
            $ccSum = $cc['summary'];
            $ccUnrelated = is_array($cc['unrelated_citations'] ?? null) ? $cc['unrelated_citations'] : [];
            $ccUnsupported = is_array($cc['unsupported_claims'] ?? null) ? $cc['unsupported_claims'] : [];
            $ccAlerts = is_array($cc['repeated_and_concentrated']['alerts'] ?? null) ? $cc['repeated_and_concentrated']['alerts'] : [];
            $ccOccs = is_array($cc['occurrences'] ?? null) ? $cc['occurrences'] : [];

            $ccHeading = $isAr ? 'تحليل سياق الاستشهادات والادعاءات العلمية' : 'Citation Context Intelligence & Scientific Claims';
            $ccEpistemic = $isAr
                ? 'تمييز علمي مهم: التوافق الموضوعي يقيس تقارب الموضوع فقط ولا يثبت أن المرجع يؤيد أو يناقض الادعاء علمياً دون فحص النص الكامل.'
                : 'Epistemic Note: Topical alignment measures subject similarity from metadata only; it does NOT establish whether a reference empirically supports or contradicts the claim.';

            $ccBoxes = '';
            if ($ccUnrelated !== []) {
                $li = '';
                foreach ($ccUnrelated as $u) {
                    $li .= '<li><strong>' . $esc($u['citation_marker'] ?? '') . '</strong> &mdash; ' . $esc($u['sentence_text'] ?? '') . '<div class="cell-meta">' . $esc($u['evidence_notes'] ?? '') . '</div></li>';
                }
                $ccBoxes .= '<div class="notice notice-high_risk"><h3>' . $esc($isAr ? 'استشهادات تبدو غير مرتبطة بالسياق العلمي' : 'Citations appearing topically unrelated to discussion') . ' (' . count($ccUnrelated) . ')</h3><ul>' . $li . '</ul></div>';
            }
            if ($ccUnsupported !== []) {
                $li = '';
                foreach ($ccUnsupported as $uc) {
                    $li .= '<li>' . $esc($uc['sentence_text'] ?? '') . ' <span class="tag tag-neutral">' . $esc($uc['claim_type'] ?? '') . '</span></li>';
                }
                $ccBoxes .= '<div class="notice notice-warn"><h3>' . $esc($isAr ? 'ادعاءات علمية مهمة بدون مراجع داعمة' : 'Important scientific claims without supporting citations') . ' (' . count($ccUnsupported) . ')</h3><ul>' . $li . '</ul></div>';
            }
            if ($ccAlerts !== []) {
                $li = '';
                foreach ($ccAlerts as $al) {
                    $li .= '<li><strong>' . $esc($al['code'] ?? '') . '</strong>: ' . $esc($al['detail'] ?? '') . '</li>';
                }
                $ccBoxes .= '<div class="notice notice-warn"><h3>' . $esc($isAr ? 'تنبيهات التكرار المفرط وتركيز الاستشهادات' : 'Excessive repetition & concentration alerts') . ' (' . count($ccAlerts) . ')</h3><ul>' . $li . '</ul></div>';
            }

            $ccRows = '';
            foreach (array_slice($ccOccs, 0, 60) as $occ) {
                $tr = is_array($occ['topical_relevance'] ?? null) ? $occ['topical_relevance'] : [];
                $tStatus = (string) ($tr['status'] ?? 'insufficient_metadata');
                $tTagClass = match ($tStatus) {
                    'topically_aligned' => 'tag-verified',
                    'weakly_related' => 'tag-partial_match',
                    'potentially_unrelated' => 'tag-suspicious',
                    default => 'tag-unverified',
                };
                $targets = implode(', ', array_map(static fn($n): string => '#' . $n, (array) ($occ['target_reference_numbers'] ?? [])));
                $ccRows .= '<tr>'
                    . '<td><strong>' . $esc($occ['citation_marker'] ?? '') . '</strong><div class="cell-meta">' . $esc($occ['citation_format'] ?? '') . ' &middot; ' . $esc($occ['location'] ?? 'body') . '</div></td>'
                    . '<td><div>' . $esc($occ['sentence_text'] ?? '') . '</div><div class="cell-meta">' . $esc($occ['claim']['claim_type'] ?? '') . '</div></td>'
                    . '<td>' . $esc($targets !== '' ? $targets : ($isAr ? 'يتيم' : 'Orphan')) . '</td>'
                    . '<td><span class="tag ' . $tTagClass . '">' . $esc($this->topicalStatusLabel($tStatus, $isAr)) . '</span><div class="cell-meta">' . (int) round(((float) ($tr['score'] ?? 0.0)) * 100) . '% &middot; ' . $esc($tr['confidence'] ?? 'low') . '</div></td>'
                    . '</tr>';
            }

            $ccTableHtml = $ccRows !== ''
                ? '<table><thead><tr><th style="width:125px">' . $esc($isAr ? 'الإشارة' : 'Citation') . '</th><th>' . $esc($isAr ? 'الجملة والادعاء' : 'Sentence & Claim') . '</th><th style="width:95px">' . $esc($isAr ? 'المرجع' : 'Target') . '</th><th style="width:170px">' . $esc($isAr ? 'الارتباط الموضوعي' : 'Topical Relevance') . '</th></tr></thead><tbody>' . $ccRows . '</tbody></table>'
                : '';

            $contextSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($ccHeading) . '</h2>'
                . '<div class="notice notice-info">' . $esc($ccEpistemic) . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($ccSum['total_occurrences'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'مواضع الاستشهاد' : 'Occurrences') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#006e51">' . $esc($ccSum['topically_aligned_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'متوافق موضوعياً' : 'Aligned') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($ccSum['potentially_unrelated_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'غير مرتبط' : 'Unrelated') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($ccSum['unsupported_claims_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'ادعاءات بلا توثيق' : 'Unsupported Claims') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($ccSum['concentration_alerts_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تنبيهات التركيز' : 'Concentration') . '</div></div>'
                . '</div>'
                . $ccBoxes
                . $ccTableHtml
                . '</section>';
        }

        $statSectionHtml = '';
        $sa = is_array($report['statistical_audit'] ?? null) ? $report['statistical_audit'] : [];
        if (!empty($sa['enabled'])) {
            $saSum = is_array($sa['summary'] ?? null) ? $sa['summary'] : [];
            $saFindings = is_array($sa['findings'] ?? null) ? $sa['findings'] : [];
            $saTests = is_array($sa['tests_identified'] ?? null) ? $sa['tests_identified'] : [];
            $saHeading = $isAr ? 'التدقيق الإحصائي والاتساق الرقمي' : 'Statistical Reporting & Numerical Consistency Audit';
            $discLabel = $isAr ? (string) ($sa['discipline_label_ar'] ?? $sa['discipline'] ?? '') : (string) ($sa['discipline_label_en'] ?? $sa['discipline'] ?? '');

            $saRows = '';
            foreach ($saFindings as $sf) {
                $isDef = ($sf['severity'] ?? '') === 'deficiency';
                $msg = $isAr ? (string) ($sf['message_ar'] ?? $sf['message_en'] ?? '') : (string) ($sf['message_en'] ?? '');
                $loc = is_array($sf['location'] ?? null) ? $sf['location'] : [];
                $locStr = (($loc['section'] ?? 'body') === 'table' && isset($loc['table_index']))
                    ? ('Table #' . $loc['table_index'])
                    : (($loc['section'] ?? 'body') . ' P' . (((int) ($loc['paragraph_index'] ?? 0)) + 1) . ':S' . (((int) ($loc['sentence_index'] ?? 0)) + 1));
                $saRows .= '<tr>'
                    . '<td><span class="tag ' . ($isDef ? 'tag-suspicious' : 'tag-partial_match') . '">' . $esc($isDef ? ($isAr ? 'نقص إلزامي' : 'Deficiency') : ($isAr ? 'توصية' : 'Recommendation')) . '</span></td>'
                    . '<td>' . $esc($sf['category'] ?? '') . '</td>'
                    . '<td><div>' . $esc($msg) . '</div>' . (!empty($sf['evidence']) ? '<div class="cell-meta">' . $esc($sf['evidence']) . '</div>' : '') . '</td>'
                    . '<td>' . $esc($locStr) . '</td>'
                    . '</tr>';
            }

            $saTableHtml = $saRows !== ''
                ? '<table><thead><tr><th style="width:120px">' . $esc($isAr ? 'التصنيف' : 'Severity') . '</th><th style="width:125px">' . $esc($isAr ? 'الفئة' : 'Category') . '</th><th>' . $esc($isAr ? 'الملاحظة والأدلة' : 'Finding & Evidence') . '</th><th style="width:115px">' . $esc($isAr ? 'الموضع' : 'Location') . '</th></tr></thead><tbody>' . $saRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد نواقص إحصائية أو تعارضات رقمية.' : 'No statistical reporting deficiencies or numerical inconsistencies detected.') . '</p>';

            $statSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($saHeading) . '</h2>'
                . '<div class="notice notice-info"><strong>' . $esc($isAr ? 'التخصص المعتمد:' : 'Discipline Profile:') . '</strong> ' . $esc($discLabel)
                . ($saTests !== [] ? ' &middot; <strong>' . $esc($isAr ? 'الاختبارات:' : 'Tests:') . '</strong> ' . $esc(implode(', ', $saTests)) : '') . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($saSum['statistical_integrity_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'الدقة الإحصائية' : 'Stat Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($saSum['deficiencies_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'نواقص إلزامية' : 'Deficiencies') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($saSum['recommendations_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'توصيات' : 'Recommendations') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc(count($saTests)) . '</div><div class="summary-lbl">' . $esc($isAr ? 'الاختبارات' : 'Tests') . '</div></div>'
                . '</div>'
                . $saTableHtml
                . '</section>';
        }

        $ethicsSectionHtml = '';
        $ec = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
        if (!empty($ec['enabled'])) {
            $ecSum = is_array($ec['summary'] ?? null) ? $ec['summary'] : [];
            $ecFindings = is_array($ec['findings'] ?? null) ? $ec['findings'] : [];
            $ecDecls = is_array($ec['declarations'] ?? null) ? $ec['declarations'] : [];
            $ecGuidelines = is_array($ec['guidelines_detected'] ?? null) ? $ec['guidelines_detected'] : [];
            $ecHeading = $isAr ? 'تدقيق أخلاقيات البحث والامتثال لسياسات النشر' : 'Research Ethics & Publication Compliance Audit';
            $polLabel = $isAr ? (string) ($ec['policy_label_ar'] ?? $ec['policy'] ?? '') : (string) ($ec['policy_label_en'] ?? $ec['policy'] ?? '');
            $ecDiscLabel = $isAr ? (string) ($ec['discipline_label_ar'] ?? $ec['discipline'] ?? '') : (string) ($ec['discipline_label_en'] ?? $ec['discipline'] ?? '');
            $ecDisclaimer = $isAr ? (string) ($ec['editorial_disclaimer_ar'] ?? '') : (string) ($ec['editorial_disclaimer_en'] ?? '');

            $declRows = '';
            foreach ($ecDecls as $d) {
                $dSt = (string) ($d['status'] ?? 'missing_evidence');
                $dLbl = $isAr ? (string) ($d['label_ar'] ?? $d['key'] ?? '') : (string) ($d['label_en'] ?? $d['key'] ?? '');
                $tagCls = match ($dSt) {
                    'present_complete', 'exempt_or_negative' => 'tag-verified',
                    'conflicting' => 'tag-suspicious',
                    'present_incomplete' => 'tag-partial_match',
                    default => 'tag-unverified',
                };
                $declRows .= '<tr>'
                    . '<td><strong>' . $esc($dLbl) . '</strong></td>'
                    . '<td>' . $esc($d['policy_requirement'] ?? '') . '</td>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($dSt) . '</span></td>'
                    . '<td class="cell-meta">' . $esc($d['excerpt'] ?? '') . '</td>'
                    . '</tr>';
            }
            $declTableHtml = $declRows !== ''
                ? '<h3 style="margin:14px 0 6px 0;font-size:13.5px;color:#002C40">' . $esc($isAr ? 'مصفوفة الإفصاحات الـ10' : '10-Item Ethics & Disclosure Matrix') . '</h3>'
                . '<table><thead><tr><th style="width:210px">' . $esc($isAr ? 'البند' : 'Declaration Item') . '</th><th style="width:100px">' . $esc($isAr ? 'السياسة' : 'Policy') . '</th><th style="width:130px">' . $esc($isAr ? 'الحالة' : 'Status') . '</th><th>' . $esc($isAr ? 'الدليل المرصود' : 'Extracted Evidence') . '</th></tr></thead><tbody>' . $declRows . '</tbody></table>'
                : '';

            $ecRows = '';
            foreach ($ecFindings as $ef) {
                $isVerif = ($ef['severity'] ?? '') === 'verification_required';
                $msg = $isAr ? (string) ($ef['message_ar'] ?? $ef['message_en'] ?? '') : (string) ($ef['message_en'] ?? '');
                $qry = $isAr ? (string) ($ef['suggested_query_ar'] ?? $ef['suggested_query_en'] ?? '') : (string) ($ef['suggested_query_en'] ?? '');
                $ecRows .= '<tr>'
                    . '<td><span class="tag ' . ($isVerif ? 'tag-suspicious' : 'tag-partial_match') . '">' . $esc($isVerif ? ($isAr ? 'تحقق تحريري مطلوب' : 'Verification Required') : ($isAr ? 'توصية إرشادية' : 'Editorial Advisory')) . '</span></td>'
                    . '<td>' . $esc($ef['category'] ?? '') . '</td>'
                    . '<td><div>' . $esc($msg) . '</div>'
                    . ($qry !== '' ? '<div class="match-note"><strong>' . $esc($isAr ? 'استفسار مقترح للمؤلف:' : 'Suggested Author Query:') . '</strong> ' . $esc($qry) . '</div>' : '')
                    . (!empty($ef['evidence']) ? '<div class="cell-meta">' . $esc($ef['evidence']) . '</div>' : '') . '</td>'
                    . '</tr>';
            }
            $ecFindingsHtml = $ecRows !== ''
                ? '<h3 style="margin:14px 0 6px 0;font-size:13.5px;color:#002C40">' . $esc($isAr ? 'الملاحظات التحريرية واستفسارات المؤلفين' : 'Editorial Findings & Suggested Author Queries') . '</h3>'
                . '<table><thead><tr><th style="width:140px">' . $esc($isAr ? 'التصنيف' : 'Severity') . '</th><th style="width:140px">' . $esc($isAr ? 'الفئة' : 'Category') . '</th><th>' . $esc($isAr ? 'الملاحظة والاستفسار المقترح' : 'Finding & Suggested Author Query') . '</th></tr></thead><tbody>' . $ecRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد ثغرات واضحة أو تعارضات بين الأقسام في الإفصاحات وفق السياسة المختارة.' : 'No missing mandatory declarations or cross-section conflicts detected under the configured policy.') . '</p>';

            $ethicsSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($ecHeading) . '</h2>'
                . '<div class="notice notice-info"><div><strong>' . $esc($isAr ? 'سياسة المجلة:' : 'Journal Policy:') . '</strong> ' . $esc($polLabel)
                . ' &middot; <strong>' . $esc($isAr ? 'التخصص:' : 'Discipline:') . '</strong> ' . $esc($ecDiscLabel)
                . ($ecGuidelines !== [] ? ' &middot; <strong>' . $esc($isAr ? 'إرشادات النشر:' : 'Guidelines:') . '</strong> ' . $esc(implode(', ', $ecGuidelines)) : '') . '</div>'
                . ($ecDisclaimer !== '' ? '<div class="cell-meta" style="margin-top:4px">' . $esc($ecDisclaimer) . '</div>' : '')
                . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($ecSum['compliance_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'مؤشر الامتثال' : 'Compliance Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($ecSum['verification_required_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تحقق مطلوب' : 'Verification Required') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($ecSum['advisory_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'توصيات إرشادية' : 'Advisories') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($ecSum['conflicts_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تعارضات الأقسام' : 'Conflicts') . '</div></div>'
                . '</div>'
                . $ecFindingsHtml
                . $declTableHtml
                . '</section>';
        }

        $imageSectionHtml = '';
        $ii = is_array($report['image_integrity'] ?? null) ? $report['image_integrity'] : [];
        if (!empty($ii['enabled'])) {
            $iiSum = is_array($ii['summary'] ?? null) ? $ii['summary'] : [];
            $iiFindings = is_array($ii['findings'] ?? null) ? $ii['findings'] : [];
            $iiImages = is_array($ii['images'] ?? null) ? $ii['images'] : [];
            $iiHeading = $isAr ? 'تدقيق سلامة الصور العلمية والأشكال' : 'Research Image Integrity & Forensic Similarity Audit';
            $iiDisc = $isAr ? (string) ($ii['editorial_disclaimer_ar'] ?? '') : (string) ($ii['editorial_disclaimer_en'] ?? '');

            $iiRows = '';
            foreach ($iiFindings as $iif) {
                $cls = (string) ($iif['classification'] ?? 'inconclusive');
                $tagCls = ($cls === 'exact_duplication' || $cls === 'potential_duplication') ? 'tag-suspicious' : ($cls === 'inconclusive' ? 'tag-partial_match' : 'tag-neutral');
                $msg = $isAr ? (string) ($iif['message_ar'] ?? $iif['message_en'] ?? '') : (string) ($iif['message_en'] ?? '');
                $qry = $isAr ? (string) ($iif['suggested_query_ar'] ?? $iif['suggested_query_en'] ?? '') : (string) ($iif['suggested_query_en'] ?? '');
                $evImgUri = SecurityGuard::sanitizeImageDataUri($iif['annotated_evidence_data_uri'] ?? '');
                $evImg = $evImgUri !== ''
                    ? '<div style="margin-top:8px"><img src="' . $esc($evImgUri) . '" alt="Annotated evidence" style="max-width:520px;border:1px solid #d5d8dc;border-radius:2px"></div>'
                    : '';
                $iiRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($cls) . '</span></td>'
                    . '<td>' . $esc(implode(', ', is_array($iif['image_ids'] ?? null) ? $iif['image_ids'] : [])) . '</td>'
                    . '<td><div>' . $esc($msg) . '</div>'
                    . ($qry !== '' ? '<div class="match-note"><strong>' . $esc($isAr ? 'توصية التحقق:' : 'Verification Query:') . '</strong> ' . $esc($qry) . '</div>' : '')
                    . $evImg . '</td>'
                    . '</tr>';
            }

            $iiFindingsHtml = $iiRows !== ''
                ? '<table><thead><tr><th style="width:145px">' . $esc($isAr ? 'التصنيف' : 'Classification') . '</th><th style="width:130px">' . $esc($isAr ? 'الصور' : 'Images') . '</th><th>' . $esc($isAr ? 'الملاحظة والدليل البصري المؤشر' : 'Finding & Annotated Evidence') . '</th></tr></thead><tbody>' . $iiRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد صور مكررة أو تشابهات مناطقية مريبة في المخطوطة.' : 'No image duplications or suspicious region overlaps detected in this manuscript.') . '</p>';

            $iiInvRows = '';
            foreach ($iiImages as $img) {
                $hashes = is_array($img['hashes'] ?? null) ? $img['hashes'] : [];
                $metaImg = is_array($img['metadata'] ?? null) ? $img['metadata'] : [];
                $cap = is_array($img['caption_link'] ?? null) ? (string) ($img['caption_link']['caption'] ?? '') : '';
                $thumbUri = SecurityGuard::sanitizeImageDataUri($img['original_preview_data_uri'] ?? '');
                $thumb = $thumbUri !== '' ? '<img src="' . $esc($thumbUri) . '" alt="' . $esc($img['image_id'] ?? '') . '" style="max-width:72px;max-height:72px;border:1px solid #d5d8dc">' : '—';
                $iiInvRows .= '<tr>'
                    . '<td>' . $thumb . '</td>'
                    . '<td><strong>' . $esc($img['image_id'] ?? '') . '</strong><div class="cell-meta">' . $esc($img['source_path'] ?? '') . '</div></td>'
                    . '<td>' . $esc(($img['width'] ?? 0) . '×' . ($img['height'] ?? 0) . ' px') . '<div class="cell-meta">' . $esc($img['mime'] ?? '') . '</div></td>'
                    . '<td class="cell-meta">pHash: <code>' . $esc($hashes['phash'] ?? '—') . '</code><br>dHash: <code>' . $esc($hashes['dhash'] ?? '—') . '</code><br>SHA: <code>' . $esc(substr((string) ($img['sha256'] ?? ''), 0, 12)) . '</code></td>'
                    . '<td class="cell-meta">' . $esc(($metaImg['software'] ?? '') !== '' ? ('SW: ' . $metaImg['software']) : '—') . ($cap !== '' ? '<br>' . $esc(mb_substr($cap, 0, 80, 'UTF-8')) : '') . '</td>'
                    . '</tr>';
            }
            $iiInvHtml = $iiInvRows !== ''
                ? '<h3 style="margin:14px 0 6px 0;font-size:13.5px;color:#002C40">' . $esc($isAr ? 'جرد الصور المستخرجة وبصماتها' : 'Extracted Image Inventory & Fingerprints') . '</h3>'
                . '<table><thead><tr><th style="width:84px">' . $esc($isAr ? 'الأصل' : 'Preview') . '</th><th style="width:140px">' . $esc($isAr ? 'المعرف' : 'Image ID') . '</th><th style="width:110px">' . $esc($isAr ? 'الأبعاد' : 'Dimensions') . '</th><th style="width:210px">pHash / dHash / SHA</th><th>' . $esc($isAr ? 'البيانات والعنوان' : 'Metadata & Caption') . '</th></tr></thead><tbody>' . $iiInvRows . '</tbody></table>'
                : '';

            $imageSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($iiHeading) . '</h2>'
                . ($iiDisc !== '' ? '<div class="notice notice-info">' . $esc($iiDisc) . '</div>' : '')
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($iiSum['image_integrity_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'سلامة الصور' : 'Image Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($iiSum['images_analyzed'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'الصور المفحوصة' : 'Analyzed') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($iiSum['exact_duplicates_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تطابق تام' : 'Exact Dup') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($iiSum['potential_duplicates_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تشابه محتمل' : 'Potential Dup') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($iiSum['inconclusive_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'غير حاسم' : 'Inconclusive') . '</div></div>'
                . '</div>'
                . $iiFindingsHtml
                . $iiInvHtml
                . '</section>';
        }

        $abstractSectionHtml = '';
        $ac = is_array($report['abstract_consistency'] ?? null) ? $report['abstract_consistency'] : [];
        if (!empty($ac['enabled'])) {
            $acSum = is_array($ac['summary'] ?? null) ? $ac['summary'] : [];
            $acFindings = is_array($ac['findings'] ?? null) ? $ac['findings'] : [];
            $acHeading = $isAr ? 'تدقيق اتساق المستخلص مع متن المخطوطة' : 'Abstract & Manuscript Consistency Audit';
            $acDisc = $isAr ? (string) ($ac['editorial_disclaimer_ar'] ?? '') : (string) ($ac['editorial_disclaimer_en'] ?? '');

            $acRows = '';
            foreach ($acFindings as $acf) {
                $sev = (string) ($acf['severity'] ?? 'advisory');
                $tagCls = $sev === 'major_discrepancy' ? 'tag-suspicious' : ($sev === 'verification_needed' ? 'tag-partial_match' : 'tag-neutral');
                $msg = $isAr ? (string) ($acf['message_ar'] ?? $acf['message_en'] ?? '') : (string) ($acf['message_en'] ?? '');
                $act = $isAr ? (string) ($acf['suggested_action_ar'] ?? $acf['suggested_action_en'] ?? '') : (string) ($acf['suggested_action_en'] ?? '');
                $aLoc = is_array($acf['abstract_location'] ?? null) ? $acf['abstract_location'] : [];
                $mLoc = is_array($acf['manuscript_location'] ?? null) ? $acf['manuscript_location'] : [];
                $aLocTxt = ($aLoc['section'] ?? ($aLoc['subsection'] ?? 'abstract')) . ' (P' . (((int) ($aLoc['paragraph_index'] ?? 0)) + 1) . ':S' . (((int) ($aLoc['sentence_index'] ?? 0)) + 1) . ')';
                $mLocTxt = ($mLoc['section'] ?? 'body') . ' (P' . (((int) ($mLoc['paragraph_index'] ?? 0)) + 1) . ':S' . (((int) ($mLoc['sentence_index'] ?? 0)) + 1) . ')';

                $acRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($acf['inconsistency_type'] ?? '') . '</span><div class="cell-meta">' . $esc($acf['confidence'] ?? '') . '</div></td>'
                    . '<td class="cell-meta"><strong>' . $esc($aLocTxt) . '</strong><br>' . $esc($aLoc['excerpt'] ?? '') . '</td>'
                    . '<td class="cell-meta"><strong>' . $esc($mLocTxt) . '</strong><br>' . $esc($mLoc['excerpt'] ?? '') . '</td>'
                    . '<td><div>' . $esc($msg) . '</div>' . ($act !== '' ? '<div class="match-note"><strong>' . $esc($isAr ? 'الإجراء المقترح:' : 'Suggested Action:') . '</strong> ' . $esc($act) . '</div>' : '') . '</td>'
                    . '</tr>';
            }

            $acTableHtml = $acRows !== ''
                ? '<table><thead><tr><th style="width:145px">' . $esc($isAr ? 'النوع والثقة' : 'Type & Confidence') . '</th><th style="width:190px">' . $esc($isAr ? 'موضع المستخلص' : 'Abstract Location') . '</th><th style="width:190px">' . $esc($isAr ? 'الموضع المقابل بالمتن' : 'Manuscript Location') . '</th><th>' . $esc($isAr ? 'التفاصيل والإجراء المقترح' : 'Finding & Suggested Action') . '</th></tr></thead><tbody>' . $acRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد تعارضات حقائق أو أرقام بين المستخلص ومتن المخطوطة.' : 'No factual, numerical, or methodological discrepancies detected between Abstract and Manuscript.') . '</p>';

            $abstractSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($acHeading) . '</h2>'
                . '<div class="notice notice-info"><strong>' . $esc($isAr ? 'نوع المستخلص:' : 'Abstract Format:') . '</strong> ' . $esc($ac['abstract_type'] ?? 'not_found')
                . ($acDisc !== '' ? '<div class="cell-meta" style="margin-top:4px">' . $esc($acDisc) . '</div>' : '') . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($acSum['consistency_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'مؤشر الاتساق' : 'Consistency Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($acSum['major_discrepancies_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تعارضات جوهرية' : 'Major Discrepancies') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($acSum['verification_needed_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'يحتاج تحققاً' : 'Verification Needed') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($acSum['advisory_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'إرشادية' : 'Advisories') . '</div></div>'
                . '</div>'
                . $acTableHtml
                . '</section>';
        }

        $structureSectionHtml = '';
        $ms = is_array($report['manuscript_structure'] ?? null) ? $report['manuscript_structure'] : [];
        if (!empty($ms['enabled'])) {
            $msSum = is_array($ms['summary'] ?? null) ? $ms['summary'] : [];
            $msFindings = is_array($ms['findings'] ?? null) ? $ms['findings'] : [];
            $msOutline = is_array($ms['outline'] ?? null) ? $ms['outline'] : [];
            $msHeading = $isAr ? 'تدقيق بنية المخطوطة واكتمالها' : 'Manuscript Structure & Completeness Audit';
            $msDiscLabel = $isAr
                ? (string) ($ms['discipline_label_ar'] ?? $ms['discipline'] ?? '')
                : (string) ($ms['discipline_label_en'] ?? $ms['discipline'] ?? '');
            $msAbs = is_array($ms['abstract_analysis'] ?? null) ? $ms['abstract_analysis'] : [];
            $msKw = is_array($ms['keywords_analysis'] ?? null) ? $ms['keywords_analysis'] : [];

            $msRows = '';
            foreach ($msFindings as $msf) {
                $sev = (string) ($msf['severity'] ?? 'advisory');
                $tagCls = $sev === 'deficiency' ? 'tag-suspicious' : 'tag-partial_match';
                $msg = $isAr ? (string) ($msf['message_ar'] ?? $msf['message_en'] ?? '') : (string) ($msf['message_en'] ?? '');
                $pIdx = (int) ($msf['paragraph_index'] ?? -1);
                $hd = trim((string) ($msf['heading'] ?? ''));
                $locTxt = $hd !== '' ? $hd : ($isAr ? 'بنية عامة' : 'Document level');
                if ($pIdx >= 0) {
                    $locTxt .= ' (P' . ($pIdx + 1) . ')';
                }
                $msRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($sev) . '</span><div class="cell-meta">' . $esc($msf['code'] ?? '') . ' &middot; ' . $esc($msf['confidence'] ?? '') . '</div></td>'
                    . '<td class="cell-meta">' . $esc($locTxt) . '</td>'
                    . '<td>' . $esc($msg) . '</td>'
                    . '</tr>';
            }

            $msOutlineRows = '';
            foreach ($msOutline as $ol) {
                $lvl = max(1, (int) ($ol['level'] ?? 1));
                $padPx = ($lvl - 1) * 14;
                $canon = is_array($ol['canonical_types'] ?? null) && $ol['canonical_types'] !== []
                    ? implode(', ', $ol['canonical_types'])
                    : '—';
                $msOutlineRows .= '<tr>'
                    . '<td class="col-idx">H' . $esc($lvl) . '</td>'
                    . '<td style="padding-inline-start:' . (10 + $padPx) . 'px">' . $esc($ol['raw_heading'] ?? '') . '</td>'
                    . '<td class="cell-meta">' . $esc($canon) . '</td>'
                    . '<td class="col-idx">' . $esc($ol['total_word_count'] ?? 0) . '</td>'
                    . '</tr>';
            }

            $msTableHtml = $msRows !== ''
                ? '<table><thead><tr><th style="width:165px">' . $esc($isAr ? 'الحالة والرمز' : 'Severity & Code') . '</th><th style="width:190px">' . $esc($isAr ? 'الموضع' : 'Section / Location') . '</th><th>' . $esc($isAr ? 'تفاصيل الملاحظة الهيكلية' : 'Structural Finding') . '</th></tr></thead><tbody>' . $msRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'بنية المخطوطة مكتملة ومتوافقة مع ملف التخصص المحدد دون نواقص جوهرية.' : 'Manuscript structure is complete and well-ordered for the configured discipline profile.') . '</p>';

            $msOutlineHtml = $msOutlineRows !== ''
                ? '<h3 style="margin:14px 0 6px 0;font-size:13.5px;color:#002C40">' . $esc($isAr ? 'المخطط الهيكلي المكتشف' : 'Detected Manuscript Outline') . '</h3>'
                  . '<table><thead><tr><th style="width:52px">' . $esc($isAr ? 'المستوى' : 'Level') . '</th><th>' . $esc($isAr ? 'العنوان' : 'Heading') . '</th><th style="width:170px">' . $esc($isAr ? 'التصنيف المعياري' : 'Mapped Section(s)') . '</th><th style="width:85px">' . $esc($isAr ? 'الكلمات' : 'Words') . '</th></tr></thead><tbody>' . $msOutlineRows . '</tbody></table>'
                : '';

            $structureSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($msHeading) . '</h2>'
                . '<div class="notice notice-info">'
                . '<strong>' . $esc($isAr ? 'التخصص والقالب:' : 'Profile & Template:') . '</strong> ' . $esc($msDiscLabel)
                . ' &middot; <code>' . $esc($ms['template'] ?? 'auto_by_discipline') . '</code>'
                . ' &middot; ' . $esc($isAr ? 'المستخلص:' : 'Abstract:') . ' ' . $esc($msAbs['type'] ?? 'not_found') . ' (' . $esc($msAbs['word_count'] ?? 0) . ' ' . $esc($isAr ? 'كلمة' : 'words') . ')'
                . ' &middot; ' . $esc($isAr ? 'الكلمات المفتاحية:' : 'Keywords:') . ' ' . $esc($msKw['count'] ?? 0)
                . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($msSum['completeness_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'مؤشر الاكتمال' : 'Completeness Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($msSum['sections_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'الأقسام الرئيسية' : 'Top Sections') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($msSum['subsections_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'العناوين الفرعية' : 'Subsections') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($msSum['deficiencies_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'نواقص هيكلية' : 'Deficiencies') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($msSum['advisories_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تنبيهات إرشادية' : 'Advisories') . '</div></div>'
                . '</div>'
                . $msTableHtml
                . $msOutlineHtml
                . '</section>';
        }

        $textReuseSectionHtml = '';
        $tr = is_array($report['text_reuse'] ?? null) ? $report['text_reuse'] : [];
        if (!empty($tr['enabled'])) {
            $trSum = is_array($tr['summary'] ?? null) ? $tr['summary'] : [];
            $trFindings = is_array($tr['findings'] ?? null) ? $tr['findings'] : [];
            $trVer = is_array($tr['version_comparison'] ?? null) ? $tr['version_comparison'] : [];
            $trHeading = $isAr ? 'تدقيق إعادة استخدام النص والتشابه الداخلي' : 'Text Reuse & Internal Similarity Audit';
            $trDisclaimer = $isAr
                ? (string) ($tr['editorial_disclaimer_ar'] ?? '')
                : (string) ($tr['editorial_disclaimer_en'] ?? '');

            $trRows = '';
            foreach ($trFindings as $trf) {
                $sev = (string) ($trf['severity'] ?? 'advisory');
                $tagCls = $sev === 'review_recommended' ? 'tag-suspicious' : 'tag-partial_match';
                $sim = is_array($trf['similarity'] ?? null) ? $trf['similarity'] : [];
                $sLoc = is_array($trf['source_location'] ?? null) ? $trf['source_location'] : [];
                $mLoc = is_array($trf['matched_location'] ?? null) ? $trf['matched_location'] : [];
                $sTxt = ($sLoc['section'] ?? 'body') . ' P' . (((int) ($sLoc['paragraph_index'] ?? 0)) + 1);
                $mTxt = ($mLoc['section'] ?? 'body') . ' P' . (((int) ($mLoc['paragraph_index'] ?? 0)) + 1);
                $msg = $isAr ? (string) ($trf['message_ar'] ?? $trf['message_en'] ?? '') : (string) ($trf['message_en'] ?? '');
                $breakdown = 'Exact ' . ($sim['exact_pct'] ?? 0) . '% &middot; N-gram ' . ($sim['ngram_pct'] ?? 0) . '% &middot; TF-IDF ' . ($sim['tfidf_pct'] ?? 0) . '% &middot; Jaccard ' . ($sim['jaccard_pct'] ?? 0) . '%';
                if (isset($sim['semantic_pct']) && $sim['semantic_pct'] !== null) {
                    $breakdown .= ' &middot; Semantic ' . $sim['semantic_pct'] . '%';
                }
                $trRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc(($sim['overall_similarity_pct'] ?? 0) . '%') . '</span><div class="cell-meta">' . $esc($trf['code'] ?? '') . '</div></td>'
                    . '<td class="cell-meta"><strong>' . $esc($sTxt) . ':</strong> ' . $esc($trf['source_excerpt'] ?? '') . '<br><strong>' . $esc($mTxt) . ':</strong> ' . $esc($trf['matched_excerpt'] ?? '') . '</td>'
                    . '<td><div>' . $esc($msg) . '</div><div class="cell-meta">' . $breakdown . '</div></td>'
                    . '</tr>';
            }

            $trTableHtml = $trRows !== ''
                ? '<table><thead><tr><th style="width:140px">' . $esc($isAr ? 'النسبة والنوع' : 'Similarity & Code') . '</th><th style="width:320px">' . $esc($isAr ? 'النصوص والمواضع المتطابقة' : 'Matched Segments & Locations') . '</th><th>' . $esc($isAr ? 'التفاصيل وطرق القياس' : 'Finding & Similarity Breakdown') . '</th></tr></thead><tbody>' . $trRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد فقرات مكررة أو تداخلات نصية جوهرية داخل المخطوطة.' : 'No significant internal text repetition or cross-section overlap detected.') . '</p>';

            $verBanner = !empty($trVer['compared'])
                ? '<div class="notice notice-info"><strong>' . $esc($isAr ? 'مقارنة النسخة:' : 'Version Comparison:') . '</strong> ' . $esc($trVer['version_label'] ?? '') . ' &mdash; <strong>' . $esc($trVer['document_similarity_pct'] ?? 0) . '%</strong></div>'
                : '';

            $textReuseSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($trHeading) . '</h2>'
                . '<div class="notice notice-info">' . $esc($trDisclaimer) . '</div>'
                . $verBanner
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($trSum['internal_originality_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'صفاء النص' : 'Distinctiveness') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($trSum['max_internal_similarity_pct'] ?? 0) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'أعلى تطابق' : 'Max Overlap') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($trSum['repeated_paragraphs_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'فقرات مكررة' : 'Repeated Paras') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($trSum['duplicate_sentences_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'جمل مكررة' : 'Dup Sentences') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($trSum['abstract_duplication_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تكرار المستخلص' : 'Abstract Reuse') . '</div></div>'
                . '</div>'
                . $trTableHtml
                . '</section>';
        }

        $anomalySectionHtml = '';
        $anom = is_array($report['bibliographic_anomalies'] ?? null) ? $report['bibliographic_anomalies'] : [];
        if (!empty($anom['enabled'])) {
            $anomSum = is_array($anom['summary'] ?? null) ? $anom['summary'] : [];
            $anomInd = is_array($anom['statistical_indicators'] ?? null) ? $anom['statistical_indicators'] : [];
            $anomDist = is_array($anom['distinction_breakdown'] ?? null) ? $anom['distinction_breakdown'] : [];
            $anomFindings = is_array($anom['findings'] ?? null) ? $anom['findings'] : [];
            $anomHeading = $isAr ? 'كشف الشذوذ الببليوغرافي وأنماط الاستشهاد التحريرية' : 'Editorial Citation & Bibliographic Anomaly Detection';
            $anomDisclaimer = $isAr
                ? (string) ($anom['editorial_disclaimer_ar'] ?? '')
                : (string) ($anom['editorial_disclaimer_en'] ?? '');

            $aRows = '';
            foreach ($anomFindings as $af) {
                $sev = (string) ($af['severity'] ?? 'advisory');
                $tagCls = $sev === 'review_needed' ? 'tag-suspicious' : 'tag-partial_match';
                $msg = $isAr ? (string) ($af['message_ar'] ?? $af['message_en'] ?? '') : (string) ($af['message_en'] ?? '');
                $ctx = $isAr ? (string) ($af['contextual_explanation_ar'] ?? $af['contextual_explanation_en'] ?? '') : (string) ($af['contextual_explanation_en'] ?? '');
                $rec = $isAr ? (string) ($af['recommendation_ar'] ?? $af['recommendation_en'] ?? '') : (string) ($af['recommendation_en'] ?? '');
                $refsStr = implode(', ', array_map(static fn($i): string => '#' . $i, is_array($af['affected_reference_indices'] ?? null) ? $af['affected_reference_indices'] : []));
                $aRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($sev) . '</span><div class="cell-meta">' . $esc($af['code'] ?? '') . '<br>' . $esc(($af['indicator_value'] ?? 0) . ' ' . ($af['unit'] ?? '')) . '</div></td>'
                    . '<td class="cell-meta"><strong>' . $esc($af['category'] ?? '') . '</strong>' . ($refsStr !== '' ? '<br>' . $esc($refsStr) : '') . '</td>'
                    . '<td><div>' . $esc($msg) . '</div>'
                    . ($ctx !== '' ? '<div class="cell-meta"><strong>' . $esc($isAr ? 'التفسير السياقي:' : 'Context:') . '</strong> ' . $esc($ctx) . '</div>' : '')
                    . ($rec !== '' ? '<div class="match-note"><strong>' . $esc($isAr ? 'التوصية:' : 'Recommendation:') . '</strong> ' . $esc($rec) . '</div>' : '')
                    . '</td>'
                    . '</tr>';
            }

            $anomTableHtml = $aRows !== ''
                ? '<table><thead><tr><th style="width:155px">' . $esc($isAr ? 'الحالة والمؤشر' : 'Severity & Metric') . '</th><th style="width:165px">' . $esc($isAr ? 'الفئة والمراجع' : 'Category & Refs') . '</th><th>' . $esc($isAr ? 'النتيجة والتفسير والتوصية' : 'Anomaly, Contextual Explanation & Recommendation') . '</th></tr></thead><tbody>' . $aRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'توزيع الاستشهادات والبيانات الببليوغرافية ضمن النطاقات المتوازنة دون مؤشرات شذوذ لافتة.' : 'All citation distributions, HHI metrics, year spreads, and metadata checks fall within configured thresholds.') . '</p>';

            $aSelf = $anomDist['author_self_citation'] ?? [];
            $jSelf = $anomDist['journal_self_citation'] ?? [];
            $iConc = $anomDist['institutional_concentration'] ?? [];
            $oConc = $anomDist['overall_concentration'] ?? [];
            $distLine = '<strong>' . $esc($isAr ? 'تمييز التركيز:' : 'Concentration Distinction:') . '</strong> '
                . ($isAr ? 'ذاتي للمؤلف:' : 'Author Self:') . ' ' . $esc(!empty($aSelf['applicable']) ? (($aSelf['percentage'] ?? 0) . '%') : 'N/A')
                . ' &middot; ' . ($isAr ? 'ذاتي للمجلة:' : 'Journal Self:') . ' ' . $esc(!empty($jSelf['applicable']) ? (($jSelf['percentage'] ?? 0) . '%') : 'N/A')
                . ' &middot; ' . ($isAr ? 'تركيز مؤسسي:' : 'Institutional:') . ' ' . $esc(($iConc['percentage'] ?? 0) . '%')
                . ' &middot; ' . ($isAr ? 'معامل HHI للمجلات:' : 'Overall Venue HHI:') . ' ' . $esc($oConc['venue_hhi'] ?? 0);

            $anomalySectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($anomHeading) . '</h2>'
                . '<div class="notice notice-info">' . $esc($anomDisclaimer) . '<div class="cell-meta" style="margin-top:4px">' . $distLine . '</div></div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($anomSum['anomaly_health_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'مؤشر التوزيع' : 'Distribution Score') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($anomSum['review_needed_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'يتطلب مراجعة' : 'Review Needed') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($anomSum['advisory_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'ملاحظات إرشادية' : 'Advisories') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($anomInd['top3_venue_share_pct'] ?? 0) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'حصة أعلى 3 مجلات' : 'Top-3 Venues') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($anomInd['median_year'] ?? '—') . '</div><div class="summary-lbl">' . $esc($isAr ? 'وسيط السنوات' : 'Median Year') . '</div></div>'
                . '</div>'
                . $anomTableHtml
                . '</section>';
        }

        $policySectionHtml = '';
        $ep = is_array($report['editorial_policy'] ?? null) ? $report['editorial_policy'] : [];
        if (!empty($ep['enabled'])) {
            $epMeta = is_array($ep['policy_meta'] ?? null) ? $ep['policy_meta'] : [];
            $epSum = is_array($ep['summary'] ?? null) ? $ep['summary'] : [];
            $epRules = is_array($ep['rules_evaluated'] ?? null) ? $ep['rules_evaluated'] : [];
            $epHeading = $isAr ? 'تقرير الالتزام بسياسة المجلة التحريرية' : 'Journal Editorial Policy Compliance';
            $pRows = '';
            foreach ($epRules as $pr) {
                $st = (string) ($pr['status'] ?? 'passed');
                $sev = (string) ($pr['severity'] ?? 'recommendation');
                $tagCls = $st === 'failed'
                    ? ($sev === 'blocking' ? 'tag-suspicious' : 'tag-partial_match')
                    : ($st === 'passed' ? 'tag-verified' : 'tag-unverified');
                $titleTxt = $isAr ? (string) ($pr['title_ar'] ?? $pr['title_en'] ?? '') : (string) ($pr['title_en'] ?? '');
                $msgTxt = $isAr ? (string) ($pr['message_ar'] ?? $pr['message_en'] ?? '') : (string) ($pr['message_en'] ?? '');
                $actTxt = $isAr ? (string) ($pr['suggested_action_ar'] ?? $pr['suggested_action_en'] ?? '') : (string) ($pr['suggested_action_en'] ?? '');
                $pRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($st) . '</span><div class="cell-meta">' . $esc($sev) . '</div></td>'
                    . '<td class="cell-meta"><strong>' . $esc($titleTxt) . '</strong><br>' . $esc($pr['rule_key'] ?? '') . '</td>'
                    . '<td><div>' . $esc($msgTxt) . '</div>'
                    . ($actTxt !== '' ? '<div class="match-note"><strong>' . $esc($isAr ? 'الإجراء:' : 'Action:') . '</strong> ' . $esc($actTxt) . '</div>' : '')
                    . '</td>'
                    . '</tr>';
            }
            $policyTableHtml = $pRows !== ''
                ? '<table><thead><tr><th style="width:140px">' . $esc($isAr ? 'الحالة والإلزام' : 'Status & Severity') . '</th><th style="width:190px">' . $esc($isAr ? 'القاعدة' : 'Rule') . '</th><th>' . $esc($isAr ? 'التقييم والإجراء' : 'Assessment & Action') . '</th></tr></thead><tbody>' . $pRows . '</tbody></table>'
                : '';
            $policySectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($epHeading) . '</h2>'
                . '<div class="notice notice-info"><strong>' . $esc($epMeta['policy_name'] ?? $epMeta['template_id'] ?? '') . '</strong> &middot; '
                . $esc($isAr ? 'النسخة:' : 'Version:') . ' v' . $esc($epMeta['version_number'] ?? 1)
                . ' &middot; Template: ' . $esc($epMeta['template_id'] ?? 'standard_peer_review')
                . ' &middot; Context #' . $esc($epMeta['context_id'] ?? 0) . '</div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($epSum['compliance_score'] ?? 100) . '%</div><div class="summary-lbl">' . $esc($isAr ? 'الالتزام' : 'Compliance') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($epSum['blocking_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'ملزمة' : 'Blocking') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#8c5300">' . $esc($epSum['warnings_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'تحذيرات' : 'Warnings') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($epSum['recommendations_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'توصيات' : 'Recommendations') . '</div></div>'
                . '</div>'
                . $policyTableHtml
                . '</section>';
        }

        $revisionSectionHtml = '';
        $revComp = is_array($report['revision_comparison'] ?? null) ? $report['revision_comparison'] : [];
        if (!empty($revComp['enabled'])) {
            $revSum = is_array($revComp['summary'] ?? null) ? $revComp['summary'] : [];
            $versions = is_array($revComp['versions'] ?? null) ? $revComp['versions'] : [];
            $baseV = is_array($versions['base'] ?? null) ? $versions['base'] : [];
            $revV = is_array($versions['revised'] ?? null) ? $versions['revised'] : [];
            $revHeading = $isAr ? 'مقارنة النسخ وتتبع المراجعات العلمية' : 'Manuscript Version Comparison & Revision Tracking';
            $verdictLine = $isAr ? (string) ($revComp['verdict_ar'] ?? $revComp['verdict_en'] ?? '') : (string) ($revComp['verdict_en'] ?? '');
            $revRows = '';
            foreach (($revComp['issues_diff']['resolved_issues'] ?? []) as $ri) {
                $revRows .= '<tr><td><span class="tag tag-verified">' . $esc($isAr ? 'تمت معالجته' : 'Resolved') . '</span></td><td class="cell-meta">' . $esc($ri['module_id'] ?? '') . '</td><td>' . $esc($isAr ? ($ri['message_ar'] ?? $ri['message_en'] ?? '') : ($ri['message_en'] ?? '')) . '</td></tr>';
            }
            foreach (($revComp['issues_diff']['new_issues'] ?? []) as $ni) {
                $revRows .= '<tr><td><span class="tag tag-suspicious">' . $esc($isAr ? 'مشكلة جديدة' : 'New Issue') . '</span></td><td class="cell-meta">' . $esc($ni['module_id'] ?? '') . '</td><td>' . $esc($isAr ? ($ni['message_ar'] ?? $ni['message_en'] ?? '') : ($ni['message_en'] ?? '')) . '</td></tr>';
            }
            foreach (($revComp['references_diff']['added'] ?? []) as $ra) {
                $revRows .= '<tr><td><span class="tag tag-verified">' . $esc($isAr ? 'مرجع مضاف' : 'Ref Added') . '</span></td><td class="cell-meta">#' . $esc($ra['revised_index'] ?? '') . '</td><td>' . $esc($ra['raw_text'] ?? '') . '</td></tr>';
            }
            foreach (($revComp['references_diff']['removed'] ?? []) as $rr) {
                $revRows .= '<tr><td><span class="tag tag-suspicious">' . $esc($isAr ? 'مرجع محذوف' : 'Ref Removed') . '</span></td><td class="cell-meta">#' . $esc($rr['base_index'] ?? '') . '</td><td>' . $esc($rr['raw_text'] ?? '') . '</td></tr>';
            }
            $revTableHtml = $revRows !== ''
                ? '<table><thead><tr><th style="width:130px">' . $esc($isAr ? 'نوع التغيير' : 'Change') . '</th><th style="width:170px">' . $esc($isAr ? 'المصدر' : 'Scope') . '</th><th>' . $esc($isAr ? 'التفاصيل' : 'Details') . '</th></tr></thead><tbody>' . $revRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لم تُرصد فروقات أو تغييرات في المراجع والمشكلات بين النسختين.' : 'No reference or issue deltas between the compared versions.') . '</p>';

            $revisionSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($revHeading) . '</h2>'
                . '<div class="notice notice-info"><strong>' . $esc($verdictLine) . '</strong><div class="cell-meta" style="margin-top:4px">'
                . $esc(($baseV['file_name'] ?? 'Base') . ' (' . substr((string) ($baseV['file_checksum'] ?? ''), 0, 12) . ') -> ' . ($revV['file_name'] ?? 'Revised') . ' (' . substr((string) ($revV['file_checksum'] ?? ''), 0, 12) . ')')
                . '</div></div>'
                . '<div class="summary-strip">'
                . '<div class="summary-cell"><div class="summary-val" style="color:#006e51">' . $esc($revSum['resolved_issues_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'مُعالَجة' : 'Resolved') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val" style="color:#b5085d">' . $esc($revSum['new_issues_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'جديدة' : 'New Issues') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">+' . $esc($revSum['references_added_count'] ?? 0) . ' / -' . $esc($revSum['references_removed_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'المراجع' : 'Refs +/-') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($revSum['sections_changed_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'الأقسام' : 'Sections') . '</div></div>'
                . '<div class="summary-cell"><div class="summary-val">' . $esc($revSum['elements_changed_count'] ?? 0) . '</div><div class="summary-lbl">' . $esc($isAr ? 'الأشكال/الجداول' : 'Elements') . '</div></div>'
                . '</div>'
                . $revTableHtml
                . '</section>';
        }

        $feedbackSectionHtml = '';
        $fb = is_array($report['editorial_feedback'] ?? null) ? $report['editorial_feedback'] : [];
        if (!empty($fb['enabled'])) {
            $pre = is_array($fb['pre_review_assessment'] ?? null) ? $fb['pre_review_assessment'] : [];
            $fbHeading = $isAr ? 'تقرير التقييم المسبق للتحكيم وملاحظات التصحيح للمؤلفين' : 'Pre-Review Assessment & Author Correction Notes';
            $preText = $isAr ? (string) ($pre['readiness_summary_ar'] ?? $pre['readiness_summary_en'] ?? '') : (string) ($pre['readiness_summary_en'] ?? '');
            $fbRows = '';
            foreach (is_array($fb['items'] ?? null) ? $fb['items'] : [] as $fi) {
                $lvl = (string) ($fi['requirement_level'] ?? 'recommendation');
                $dec = (string) ($fi['decision_status'] ?? 'pending');
                $tagCls = $lvl === 'mandatory' ? 'tag-suspicious' : 'tag-partial_match';
                $secTxt = $isAr ? (string) ($fi['section_title_ar'] ?? $fi['section_title_en'] ?? '') : (string) ($fi['section_title_en'] ?? '');
                $cmt = $isAr ? (string) ($fi['effective_comment_ar'] ?? $fi['comment_ar'] ?? '') : (string) ($fi['effective_comment_en'] ?? $fi['comment_en'] ?? '');
                $fbRows .= '<tr>'
                    . '<td><span class="tag ' . $tagCls . '">' . $esc($lvl) . '</span><div class="cell-meta">' . $esc($dec) . '</div></td>'
                    . '<td class="cell-meta"><strong>' . $esc($secTxt) . '</strong><br>' . $esc($fi['location'] ?? '') . '</td>'
                    . '<td>' . $esc($cmt) . '</td>'
                    . '</tr>';
            }
            $fbTable = $fbRows !== ''
                ? '<table><thead><tr><th style="width:130px">' . $esc($isAr ? 'الإلزام والقرار' : 'Level & Decision') . '</th><th style="width:200px">' . $esc($isAr ? 'القسم والموضع' : 'Section & Location') . '</th><th>' . $esc($isAr ? 'الملاحظة المعتمدة للمؤلف' : 'Author-Facing Note') . '</th></tr></thead><tbody>' . $fbRows . '</tbody></table>'
                : '<p class="meta">' . $esc($isAr ? 'لا توجد ملاحظات تصحيحية مطلوبة.' : 'No author-facing correction notes generated.') . '</p>';

            $feedbackSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($fbHeading) . '</h2>'
                . '<div class="notice notice-info"><strong>' . $esc($preText) . '</strong></div>'
                . $fbTable
                . '</section>';
        }

        $overview = is_array($report['dashboard_overview'] ?? null)
            ? $report['dashboard_overview']
            : (new DashboardAnalyticsService())->computeManuscriptOverview($report);
        $overviewSectionHtml = '';
        $ovCats = is_array($overview['categories'] ?? null) ? $overview['categories'] : [];
        $ovRecs = is_array($overview['editorial_recommendations'] ?? null) ? $overview['editorial_recommendations'] : [];
        if ($ovCats !== []) {
            $catCells = '';
            foreach ($ovCats as $cat) {
                $lbl = $isAr ? (string) ($cat['title_ar'] ?? $cat['title_en'] ?? '') : (string) ($cat['title_en'] ?? '');
                $sc = (int) ($cat['score'] ?? 0);
                $clr = $sc >= 82 ? '#006e51' : ($sc >= 60 ? '#8c5300' : '#b5085d');
                $catCells .= '<div class="summary-cell"><div class="summary-val" style="color:' . $clr . '">' . $esc($sc) . '%</div><div class="summary-lbl">' . $esc($lbl) . ' (' . $esc($cat['issues_count'] ?? 0) . ')</div></div>';
            }
            $recLis = '';
            foreach ($ovRecs as $r) {
                $txt = $isAr ? (string) ($r['ar'] ?? $r['en'] ?? '') : (string) ($r['en'] ?? '');
                $recLis .= '<li><strong>[' . $esc(strtoupper((string) ($r['priority'] ?? 'info'))) . ']</strong> ' . $esc($txt) . '</li>';
            }
            $overviewSectionHtml = '<div style="margin-bottom:16px">'
                . '<h2 style="margin:0 0 6px 0;font-size:14px;color:#002C40">' . $esc($isAr ? 'نظرة عامة ونتائج المحاور المستقلة' : 'Independent Category Integrity Overview') . ' &mdash; ' . $esc($overview['overall_score'] ?? 0) . '%</h2>'
                . '<div class="summary-strip">' . $catCells . '</div>'
                . ($recLis !== '' ? '<div class="notice"><h3>' . $esc($isAr ? 'التوصيات التحريرية' : 'Editorial Recommendations') . '</h3><ul>' . $recLis . '</ul></div>' : '')
                . '</div>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}" dir="{$dir}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$esc($title)}</title>
<style>
  body { font-family: "Noto Sans", "Noto Sans Arabic", "Open Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Tahoma, sans-serif; margin: 0; padding: 24px; background: #eaedee; color: #222222; font-size: 13px; line-height: 1.5; }
  .sheet { max-width: 1120px; margin: 0 auto; background: #ffffff; border: 1px solid #d5d8dc; border-radius: 2px; padding: 28px 32px; }
  header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 1px solid #d5d8dc; padding-bottom: 14px; margin-bottom: 18px; gap: 16px; flex-wrap: wrap; }
  .eyebrow { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #006798; margin-bottom: 4px; }
  h1 { margin: 0 0 4px 0; font-size: 20px; font-weight: 700; color: #002C40; }
  .subtitle { margin: 0 0 4px 0; font-weight: 600; color: #222222; font-size: 14px; }
  .meta { font-size: 12px; color: #555555; }
  .btn-print { background: #ffffff; color: #006798; border: 1px solid #dddddd; padding: 6px 14px; border-radius: 2px; font-weight: 700; cursor: pointer; font-size: 12.5px; }
  .btn-print:hover { border-color: #006798; color: #005177; }
  .notice { padding: 10px 14px; margin: 0 0 16px 0; background: #f8f9fa; border: 1px solid #dddddd; border-inline-start: 3px solid #006798; border-radius: 2px; font-size: 12.5px; }
  .notice h3 { margin: 0 0 6px 0; font-size: 13px; color: #002C40; }
  .notice ul { margin: 0; padding-inline-start: 18px; }
  .notice-ready { border-inline-start-color: #006e51; background: #f4f9f7; }
  .notice-review_needed, .notice-warn { border-inline-start-color: #b26b00; background: #fdfaf3; }
  .notice-high_risk { border-inline-start-color: #d00a6c; background: #fdf4f8; }
  .summary-strip { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); border: 1px solid #d5d8dc; border-radius: 2px; margin-bottom: 18px; background: #ffffff; }
  .summary-cell { padding: 10px 12px; border-inline-end: 1px solid #eaedee; }
  .summary-cell:last-child { border-inline-end: none; }
  .summary-val { font-size: 20px; font-weight: 700; color: #002C40; line-height: 1.2; }
  .summary-lbl { font-size: 11.5px; color: #555555; margin-top: 2px; }
  table { width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 12.5px; }
  th, td { border: 1px solid #d5d8dc; padding: 9px 10px; vertical-align: top; text-align: start; }
  th { background: #f8f9fa; color: #002C40; font-weight: 700; font-size: 12px; }
  .col-idx { width: 44px; text-align: center; font-weight: 700; color: #555555; }
  .raw-ref { color: #222222; line-height: 1.5; }
  .match-note { margin-top: 6px; padding: 6px 8px; background: #f8f9fa; border: 1px solid #e1e4e8; border-inline-start: 2px solid #006798; font-size: 12px; color: #333333; }
  .match-note-alert { border-inline-start-color: #d00a6c; background: #fdf4f8; color: #7a063e; }
  .match-note a { color: #006798; text-decoration: none; font-weight: 600; }
  .match-note a:hover { text-decoration: underline; }
  .tag { display: inline-block; padding: 2px 7px; border-radius: 2px; font-size: 11px; font-weight: 700; border: 1px solid transparent; }
  .tag-verified { background: #edf7f3; color: #006e51; border-color: #b7dfd1; }
  .tag-partial_match { background: #fdf7eb; color: #8c5300; border-color: #ecd09c; }
  .tag-suspicious { background: #fdf0f6; color: #b5085d; border-color: #eebad3; }
  .tag-unverified { background: #f2f4f5; color: #444444; border-color: #d5d8dc; }
  .tag-cited { background: #eef6fa; color: #005177; border-color: #bddae8; }
  .tag-uncited { background: #fdf7eb; color: #8c5300; border-color: #ecd09c; }
  .tag-neutral { background: #f2f4f5; color: #444444; border-color: #d5d8dc; }
  .cell-meta { font-size: 11.5px; color: #555555; margin-top: 4px; }
  @media print {
    body { background: #ffffff; padding: 0; }
    .sheet { border: none; padding: 0; max-width: none; }
    .btn-print { display: none; }
    tr { page-break-inside: avoid; }
  }
</style>
</head>
<body>
<div class="sheet">
  <header>
    <div>
      <div class="eyebrow">Open Journal Systems &middot; Editorial Verification</div>
      <h1>{$esc($title)}</h1>
      {$subTitleLine}
      <div class="meta">{$esc($isAr ? 'الملف' : 'File')}: <strong>{$fileName}</strong> &middot; {$esc($isAr ? 'تاريخ الفحص' : 'Checked at')}: {$generatedAt}</div>
    </div>
    <button class="btn-print" onclick="window.print()">{$esc($printBtn)}</button>
  </header>

  <div class="notice notice-{$esc($recLevel)}">
    <strong>{$esc($recText)}</strong> &middot; {$esc($isAr ? 'مؤشر سلامة المصادر' : 'Integrity Score')}: <strong>{$esc($summary['integrity_score'] ?? 0)}%</strong>
  </div>

  <div class="summary-strip">
    <div class="summary-cell"><div class="summary-val">{$esc($summary['total_references'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'إجمالي المصادر' : 'Total References')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#006e51">{$esc($summary['verified_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'موثوقة' : 'Verified')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#8c5300">{$esc($summary['partial_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'تطابق جزئي' : 'Partial Match')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#b5085d">{$esc($summary['suspicious_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'مشكوك فيها' : 'Suspicious')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#444444">{$esc($summary['unverified_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'لم يُعثر عليها' : 'Not Found')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#8c5300">{$esc($summary['uncited_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'غير مستخدمة' : 'Uncited')}</div></div>
    <div class="summary-cell"><div class="summary-val" style="color:#006798">{$esc($summary['missing_doi_found_count'] ?? 0)}</div><div class="summary-lbl">{$esc($isAr ? 'DOI مكتشف' : 'DOI Found')}</div></div>
  </div>

  {$overviewSectionHtml}
  {$warningsHtml}
  {$orphanHtml}

  <table>
    <thead>
      <tr>
        <th class="col-idx">#</th>
        <th>{$esc($isAr ? 'المرجع والسجل المطابق' : 'Reference & Matched Record')}</th>
        <th style="width:200px">{$esc($isAr ? 'حالة التحقق' : 'Verification')}</th>
        <th style="width:165px">{$esc($isAr ? 'الاستشهاد في المتن' : 'In-Text Usage')}</th>
      </tr>
    </thead>
    <tbody>
      {$rowsHtml}
    </tbody>
  </table>

  {$crossRefSectionHtml}
  {$forensicsSectionHtml}
  {$contextSectionHtml}
  {$statSectionHtml}
  {$ethicsSectionHtml}
  {$imageSectionHtml}
  {$abstractSectionHtml}
  {$structureSectionHtml}
  {$textReuseSectionHtml}
  {$anomalySectionHtml}
  {$policySectionHtml}
  {$revisionSectionHtml}
  {$feedbackSectionHtml}
</div>
</body>
</html>
HTML;
    }

    /**
     * Exports a standalone PDF 1.4 report binary containing overall manuscript integrity,
     * independent category scores, severity counts, editorial recommendations, and flagged findings.
     * Uses Dompdf automatically if available on host; falls back to pure-PHP PDF 1.4 writer.
     *
     * @param array<string, mixed> $report
     */
    public function toPdfBinary(array $report, string $locale = 'en', string $submissionTitle = ''): string
    {
        if (class_exists(\Dompdf\Dompdf::class)) {
            try {
                $html = $this->toPrintableHtml($report, $locale, $submissionTitle);
                $dompdf = new \Dompdf\Dompdf();
                $dompdf->loadHtml($html);
                $dompdf->setPaper('A4', 'portrait');
                $dompdf->render();
                $out = $dompdf->output();
                if (is_string($out) && str_starts_with($out, '%PDF-')) {
                    return $out;
                }
            } catch (\Throwable) {
                // Fall back to pure-PHP PDF generator below
            }
        }

        $overview = is_array($report['dashboard_overview'] ?? null)
            ? $report['dashboard_overview']
            : (new DashboardAnalyticsService())->computeManuscriptOverview($report);
        $meta = is_array($report['meta'] ?? null) ? $report['meta'] : [];
        $s = is_array($report['summary'] ?? null) ? $report['summary'] : [];
        $sev = is_array($overview['severity_counts'] ?? null) ? $overview['severity_counts'] : [];

        $lines = [
            'OJS 3.5 Editorial Manuscript Audit Report',
            'File: ' . ($meta['file_name'] ?? 'manuscript') . ' | Format: ' . strtoupper((string) ($meta['format'] ?? '')),
            'Generated: ' . ($meta['generated_at'] ?? gmdate('Y-m-d\TH:i:s\Z')),
        ];
        if (!empty($meta['file_checksum'])) {
            $lines[] = 'SHA-256: ' . (string) $meta['file_checksum'];
        }
        if ($submissionTitle !== '') {
            $lines[] = 'Title: ' . $this->pdfSafeAscii($submissionTitle, 90);
        }
        $lines[] = str_repeat('-', 72);
        $lines[] = sprintf(
            'Overall Score: %d%% | Recommendation: %s',
            (int) ($overview['overall_score'] ?? 0),
            (string) ($s['recommendation_level'] ?? 'review_needed')
        );
        $lines[] = sprintf(
            'Severity Counts -> Blocking: %d | Warning: %d | Advisory: %d | Info: %d',
            (int) ($sev['blocking'] ?? 0),
            (int) ($sev['warning'] ?? 0),
            (int) ($sev['advisory'] ?? 0),
            (int) ($sev['info'] ?? 0)
        );
        $lines[] = ' ';
        $lines[] = 'Independent Category Scores:';
        foreach (($overview['categories'] ?? []) as $cat) {
            $lines[] = sprintf(
                '  - %-30s %3d%% (%d items)',
                (string) ($cat['title_en'] ?? $cat['key'] ?? ''),
                (int) ($cat['score'] ?? 0),
                (int) ($cat['issues_count'] ?? 0)
            );
        }

        $lines[] = ' ';
        $lines[] = 'Editorial Recommendations:';
        foreach (($overview['editorial_recommendations'] ?? []) as $rec) {
            $lines[] = '  * [' . strtoupper((string) ($rec['priority'] ?? 'info')) . '] ' . $this->pdfSafeAscii((string) ($rec['en'] ?? ''), 82);
        }

        $stdFindings = is_array($report['modules']['standardized_findings'] ?? null) ? $report['modules']['standardized_findings'] : [];
        if ($stdFindings !== []) {
            $lines[] = ' ';
            $lines[] = 'Top Findings (Max 20):';
            foreach (array_slice($stdFindings, 0, 20) as $f) {
                $lines[] = sprintf(
                    '  - [%s | %s] %s',
                    strtoupper((string) ($f['severity'] ?? 'info')),
                    (string) ($f['module_id'] ?? ''),
                    $this->pdfSafeAscii((string) ($f['message_en'] ?? ''), 70)
                );
            }
        }

        return $this->renderMinimalPdfPages($lines);
    }

    /**
     * @param string[] $lines
     */
    private function renderMinimalPdfPages(array $lines): string
    {
        $perPage = 44;
        $chunks = array_chunk($lines, $perPage);
        if ($chunks === []) {
            $chunks = [['Empty Report']];
        }

        $objects = [];
        $addObj = static function (string $body) use (&$objects): int {
            $id = count($objects) + 1;
            $objects[$id] = $body;
            return $id;
        };

        $fontId = $addObj('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>');
        $pagesId = $addObj(''); // placeholder
        $pageIds = [];

        foreach ($chunks as $pageLines) {
            $stream = "BT\n/F1 10 Tf\n48 760 Td\n14 TL\n";
            foreach ($pageLines as $i => $ln) {
                $esc = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ln);
                $stream .= ($i === 0 ? "({$esc}) Tj\n" : "T* ({$esc}) Tj\n");
            }
            $stream .= "ET\n";
            $len = strlen($stream);
            $contentId = $addObj("<< /Length {$len} >>\nstream\n{$stream}endstream");
            $pageId = $addObj("<< /Type /Page /Parent {$pagesId} 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 {$fontId} 0 R >> >> /Contents {$contentId} 0 R >>");
            $pageIds[] = $pageId;
        }

        $kidsStr = implode(' ', array_map(static fn(int $id): string => "{$id} 0 R", $pageIds));
        $objects[$pagesId] = "<< /Type /Pages /Kids [{$kidsStr}] /Count " . count($pageIds) . " >>";
        $catalogId = $addObj("<< /Type /Catalog /Pages {$pagesId} 0 R >>");

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root {$catalogId} 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

        return $pdf;
    }

    private function pdfSafeAscii(string $txt, int $maxLen): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $txt) ?? $txt;
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));
        return strlen($clean) > $maxLen ? substr($clean, 0, $maxLen - 3) . '...' : $clean;
    }

    /**
     * @return array<string, string>
     */
    private function statusLabels(bool $isAr): array
    {
        return $isAr ? [
            'verified' => 'موثوق',
            'partial_match' => 'تطابق جزئي',
            'suspicious' => 'مشكوك فيه',
            'unverified' => 'لم يُعثر عليه',
        ] : [
            'verified' => 'Verified',
            'partial_match' => 'Partial Match',
            'suspicious' => 'Suspicious',
            'unverified' => 'Not Found',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function reasonLabels(bool $isAr): array
    {
        return $isAr ? [
            'doi_verified' => 'تم التحقق مباشرة من DOI',
            'doi_not_found' => 'معرف DOI غير موجود أو مزيف (404)',
            'doi_metadata_mismatch' => 'معرف DOI يعود لبحث مختلف عن العنوان المذكور',
            'doi_partial_mismatch' => 'تطابق جزئي مع بيانات DOI الرسمية',
            'doi_handle_valid_no_metadata' => 'معرف DOI فعّال لكن البيانات التفصيلية غير متاحة',
            'retracted_work' => 'بحث مسحوب رسمياً (Retracted Publication)',
            'year_mismatch' => 'اختلاف سنة النشر عن السجل الرسمي',
            'future_year' => 'سنة نشر مستقبلية أو غير منطقية',
            'malformed_doi' => 'صيغة DOI غير صالحة',
            'metadata_verified' => 'تم التحقق عبر قواعد البيانات الأكاديمية',
            'partial_metadata_match' => 'تطابق جزئي يحتاج مراجعة المحرر',
            'not_found_in_databases' => 'لم يُعثر عليه في القواعد المفتوحة',
            'url_metadata_verified' => 'تم التحقق من بيانات موقع المجلة / OJS',
            'apis_unavailable' => 'تعذر الوصول إلى قواعد البيانات مؤقتاً',
        ] : [
            'doi_verified' => 'Verified directly via DOI',
            'doi_not_found' => 'DOI not found / likely fake (404)',
            'doi_metadata_mismatch' => 'DOI resolves to a different paper',
            'doi_partial_mismatch' => 'Partial match with DOI metadata',
            'doi_handle_valid_no_metadata' => 'Valid DOI handle, metadata unavailable',
            'retracted_work' => 'Retracted publication',
            'year_mismatch' => 'Publication year differs from official record',
            'future_year' => 'Future or invalid publication year',
            'malformed_doi' => 'Malformed DOI syntax',
            'metadata_verified' => 'Verified in open academic databases',
            'partial_metadata_match' => 'Partial match requiring editorial review',
            'not_found_in_databases' => 'Not found in open databases',
            'url_metadata_verified' => 'Verified via journal / OJS metadata',
            'apis_unavailable' => 'Academic APIs temporarily unavailable',
        ];
    }

    private function forensicAlertLabel(string $code, string $detail, bool $isAr): string
    {
        $map = $isAr ? [
            'low_reference_recency' => 'انخفاض نسبة المصادر الحديثة (آخر 5 سنوات):',
            'excessive_self_citation' => 'ارتفاع نسبة الاستشهاد الذاتي لمؤلفي البحث:',
            'author_citation_stacking' => 'تركيز مرتفع على مؤلف واحد:',
            'venue_citation_stacking' => 'تركيز مرتفع على مجلة/جهة نشر واحدة:',
            'mixed_citation_styles' => 'خلط بين أنماط التوثيق داخل المتن:',
            'broken_external_urls' => 'روابط إلكترونية معطلة (Link Rot):',
            'suspicious_venue_urls' => 'روابط خارجية لا تطابق عنوان المرجع الرسمي:',
            'correction_notices_present' => 'مراجع صدرت لها تصحيحات رسمية:',
        ] : [
            'low_reference_recency' => 'Low share of recent references (last 5 years):',
            'excessive_self_citation' => 'Elevated submission author self-citation rate:',
            'author_citation_stacking' => 'High single-author citation concentration:',
            'venue_citation_stacking' => 'High single-venue citation concentration:',
            'mixed_citation_styles' => 'Mixed in-text citation styles detected:',
            'broken_external_urls' => 'Broken external reference URLs:',
            'suspicious_venue_urls' => 'External URLs mismatching official title:',
            'correction_notices_present' => 'References with official correction notices:',
        ];
        $base = $map[$code] ?? $code;
        return $detail !== '' ? $base . ' ' . $detail : $base;
    }

    /**
     * @return array<string, string>
     */
    private function elementTypeLabels(bool $isAr): array
    {
        return $isAr ? [
            'tables' => 'الجداول',
            'figures' => 'الأشكال والمخططات',
            'images' => 'الصور واللوحات والخرائط',
            'equations' => 'المعادلات',
            'appendices' => 'الملاحق',
            'algorithms' => 'الخوارزميات والأطر',
        ] : [
            'tables' => 'Tables',
            'figures' => 'Figures & Charts',
            'images' => 'Images, Plates & Maps',
            'equations' => 'Equations',
            'appendices' => 'Appendices',
            'algorithms' => 'Algorithms & Boxes',
        ];
    }

    private function elementIssueLabel(string $code, string $detail, bool $isAr): string
    {
        $map = $isAr ? [
            'uncited' => 'غير مشار إليه في المتن',
            'duplicate_number' => 'رقم مكرر',
            'sequence_gap' => 'فجوة ترقيم: الرقم المفقود',
            'out_of_sequence_mention' => 'إشارة في غير تسلسلها الترقيمي',
            'uncaptioned_tables' => 'جداول Word مكتشفة بدون عناوين ترقيمية',
            'uncaptioned_images' => 'صور/رسومات Word مكتشفة بدون عناوين ترقيمية',
            'empty_caption' => 'عنوان العنصر خالٍ من الوصف',
            'short_or_placeholder_caption' => 'عنوان قصير جداً أو نص مؤقت',
            'duplicate_caption' => 'عنوان وصفي مكرر',
            'duplicate_table_data' => 'جدول مكرر مطابق البيانات',
            'duplicate_visual_element' => 'ملف صورة مكرر',
            'incomplete_source_attribution' => 'إسناد مصدر غير مكتمل',
            'missing_source_declaration' => 'غياب تصريح المصدر',
            'missing_table_note' => 'غياب ملاحظة رموز الدلالة بالجدول',
            'table_text_numerical_mismatch' => 'تعارض رقمي بين المتن والجدول',
            'table_text_value_absent' => 'قيمة بالمتن غير مرصودة بالجدول',
            'table_internal_sum_mismatch' => 'خلل بمجموع النسب في الجدول',
            'figure_text_numerical_mismatch' => 'تعارض رقمي بين المتن والشكل',
            'figure_panel_mismatch' => 'لوحة فرعية غير معلنة بعنوان الشكل',
            'unnumbered_equation' => 'معادلة معروضة دون ترقيم',
            'out_of_order_declaration' => 'ترتيب تصريح غير تسلسلي',
            'mixed_numbering_style' => 'خلط في أنماط الترقيم',
            'letter_sequence_gap' => 'فجوة في التسلسل الأبجدي',
            'decimal_sequence_gap' => 'فجوة في الترقيم العشري/الهرمي',
            'appendix_placement_warning' => 'ملحق مبكر في المتن',
        ] : [
            'uncited' => 'Not referenced in text',
            'duplicate_number' => 'Duplicate number',
            'sequence_gap' => 'Sequence gap: missing #',
            'out_of_sequence_mention' => 'Mentioned out of sequence',
            'uncaptioned_tables' => 'Word tables detected without captions',
            'uncaptioned_images' => 'Word images/drawings detected without captions',
            'empty_caption' => 'Caption lacks descriptive title',
            'short_or_placeholder_caption' => 'Short or placeholder caption',
            'duplicate_caption' => 'Duplicate caption text',
            'duplicate_table_data' => 'Duplicated table cell matrix',
            'duplicate_visual_element' => 'Duplicated embedded media file',
            'incomplete_source_attribution' => 'Incomplete source attribution',
            'missing_source_declaration' => 'Missing source declaration',
            'missing_table_note' => 'Missing table significance note',
            'table_text_numerical_mismatch' => 'Table-to-text numerical mismatch',
            'table_text_value_absent' => 'Value absent from extracted table',
            'table_internal_sum_mismatch' => 'Table percentage sum mismatch',
            'figure_text_numerical_mismatch' => 'Figure-to-text numerical mismatch',
            'figure_panel_mismatch' => 'Sub-panel missing from figure caption',
            'unnumbered_equation' => 'Unnumbered display equation',
            'out_of_order_declaration' => 'Out-of-order declaration',
            'mixed_numbering_style' => 'Mixed numbering styles',
            'letter_sequence_gap' => 'Letter/panel sequence gap',
            'decimal_sequence_gap' => 'Hierarchical decimal sequence gap',
            'appendix_placement_warning' => 'Early appendix placement in body',
        ];
        $base = $map[$code] ?? $code;
        if ($detail !== '') {
            if ($code === 'sequence_gap' || $code === 'out_of_sequence_mention' || $code === 'duplicate_number') {
                return $base . ' ' . $detail;
            }
            if ($code === 'uncaptioned_tables' || $code === 'uncaptioned_images') {
                return $base . ' (' . $detail . ')';
            }
        }
        return $base;
    }

    private function topicalStatusLabel(string $status, bool $isAr): string
    {
        return match ($status) {
            'topically_aligned' => $isAr ? 'متوافق موضوعياً' : 'Topically Aligned',
            'weakly_related' => $isAr ? 'ارتباط ضعيف' : 'Weakly Related',
            'potentially_unrelated' => $isAr ? 'غير مرتبط موضوعياً' : 'Potentially Unrelated',
            default => $isAr ? 'بيانات غير كافية' : 'Insufficient Metadata',
        };
    }
}
