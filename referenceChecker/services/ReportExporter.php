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
            'نسبة التطابق %',
            'التفسير',
            'العنوان المطابق',
            'قاعدة البيانات المطابقة',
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
            'Confidence %',
            'Reason',
            'Matched Title',
            'Matched Source',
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
        fputcsv($fh, $headers, ',', '"', '');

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

            fputcsv($fh, [
                $ref['explicit_number'] ?? $ref['index'] ?? '',
                (string) ($ref['raw_text'] ?? ''),
                (string) ($ref['language'] ?? ''),
                (string) ($ref['doi'] ?? ''),
                (string) ($ver['discovered_doi'] ?? ''),
                (string) ($ref['enriched_text'] ?? $ref['raw_text'] ?? ''),
                $statusLabels[$status] ?? $status,
                $scorePct,
                $reasonLabels[$reason] ?? $reason,
                (string) ($matched['title'] ?? ''),
                (string) ($ver['matched_source'] ?? ''),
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

            if ($crElements !== [] || $crMissing !== [] || $crPositional !== [] || $crStructural !== []) {
                fputcsv($fh, [], ',', '"', '');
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
                fputcsv($fh, $crHeaders, ',', '"', '');

                foreach ($crElements as $el) {
                    $elIssues = array_map(
                        fn(string $c): string => $this->elementIssueLabel($c, (string) ($el['display_number'] ?? ''), $isAr),
                        is_array($el['issues'] ?? null) ? $el['issues'] : []
                    );
                    $locLabel = (($el['location'] ?? 'body') === 'post_references')
                        ? ($isAr ? 'بعد المراجع' : 'After Refs')
                        : ($isAr ? 'المتن' : 'Body');
                    fputcsv($fh, [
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
                    fputcsv($fh, [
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
                    fputcsv($fh, [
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
                    fputcsv($fh, [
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
            }
        }

        // Append Editorial Forensics summary rows if available
        $forensics = is_array($report['forensics'] ?? null) ? $report['forensics'] : [];
        if ($forensics !== [] && is_array($forensics['recency'] ?? null)) {
            $rec = $forensics['recency'];
            $sc = is_array($forensics['self_citation'] ?? null) ? $forensics['self_citation'] : [];
            $st = is_array($forensics['style_consistency'] ?? null) ? $forensics['style_consistency'] : [];
            $lv = is_array($forensics['links_and_venues'] ?? null) ? $forensics['links_and_venues'] : [];
            fputcsv($fh, [], ',', '"', '');
            fputcsv($fh, $isAr ? ['مؤشر النزاهة التحريرية', 'القيمة'] : ['Editorial Forensics Metric', 'Value'], ',', '"', '');
            fputcsv($fh, [$isAr ? 'حداثة آخر 5 سنوات (%)' : 'Last 5 Years Recency (%)', (int) ($rec['recent_5y_pct'] ?? 0)], ',', '"', '');
            fputcsv($fh, [$isAr ? 'حداثة آخر 10 سنوات (%)' : 'Last 10 Years Recency (%)', (int) ($rec['recent_10y_pct'] ?? 0)], ',', '"', '');
            fputcsv($fh, [$isAr ? 'الوسيط الزمني' : 'Median Year', (string) ($rec['median_year'] ?? '')], ',', '"', '');
            fputcsv($fh, [$isAr ? 'نسبة الاستشهاد الذاتي (%)' : 'Author Self-Citation (%)', (int) ($sc['self_citation_pct'] ?? 0)], ',', '"', '');
            fputcsv($fh, [$isAr ? 'نمط التوثيق السائد' : 'Dominant Citation Style', (string) ($st['dominant_style'] ?? 'none')], ',', '"', '');
            fputcsv($fh, [$isAr ? 'الروابط المعطلة' : 'Broken External URLs', (int) ($lv['broken_urls_count'] ?? 0)], ',', '"', '');
            fputcsv($fh, [$isAr ? 'مراجع مفهرسة في DOAJ' : 'DOAJ Indexed References', (int) ($lv['doaj_indexed_count'] ?? 0)], ',', '"', '');
            fputcsv($fh, [$isAr ? 'تنويهات التصحيح الرسمية' : 'Correction/Erratum Notices', (int) ($lv['correction_notices_count'] ?? 0)], ',', '"', '');
        }

        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return $csv;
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
                $mUrl = $esc($matched['url'] ?? '');
                $matchLabel = $isAr ? 'السجل المطابق' : 'Matched record';
                $isMismatch = $reason === 'doi_metadata_mismatch' || $reason === 'retracted_work';
                $matchHtml = '<div class="match-note' . ($isMismatch ? ' match-note-alert' : '') . '"><strong>' . $matchLabel . ' (' . $mSrc . '):</strong> '
                    . ($mUrl !== '' ? '<a href="' . $mUrl . '" target="_blank" rel="noopener noreferrer">' . $mTitle . '</a>' : $mTitle)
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

            $rowsHtml .= '<tr>'
                . '<td class="col-idx">' . $idx . '</td>'
                . '<td dir="' . $itemDir . '"><div class="raw-ref">' . $esc($raw) . '</div>' . $discoveredDoiHtml . $matchHtml . '</td>'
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

            $crossRefSectionHtml = '<section style="margin-top:26px;padding-top:18px;border-top:2px solid #d5d8dc">'
                . '<h2 style="margin:0 0 8px 0;font-size:16px;color:#002C40">' . $esc($crHeading) . '</h2>'
                . '<div class="notice notice-info">' . $crSummaryLine . '</div>'
                . $crAlerts
                . $crTableHtml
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
</div>
</body>
</html>
HTML;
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
        ] : [
            'uncited' => 'Not referenced in text',
            'duplicate_number' => 'Duplicate number',
            'sequence_gap' => 'Sequence gap: missing #',
            'out_of_sequence_mention' => 'Mentioned out of sequence',
            'uncaptioned_tables' => 'Word tables detected without captions',
            'uncaptioned_images' => 'Word images/drawings detected without captions',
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
}
