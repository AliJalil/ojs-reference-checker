<?php

declare(strict_types=1);

/**
 * Standalone local XAMPP test bench styled identically to the OJS 3.5 Editorial Backend.
 * Open: http://localhost/ojs-plugin/demo/
 */

$baseDir = dirname(__DIR__) . '/referenceChecker';
spl_autoload_register(static function (string $class) use ($baseDir): void {
    $prefix = 'APP\\plugins\\generic\\referenceChecker\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $baseDir . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\ReportExporter;

session_start();

$error = '';
$report = $_SESSION['rc_last_report'] ?? null;
$locale = ($_POST['locale'] ?? $_GET['locale'] ?? 'ar') === 'en' ? 'en' : 'ar';
$selectedCrossRefTypes = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ManuscriptElementAuditor::sanitizeTypes(is_array($_POST['cross_ref_types'] ?? null) ? $_POST['cross_ref_types'] : [])
    : ManuscriptElementAuditor::ALL_TYPES;

if (isset($_GET['export']) && is_array($report)) {
    $exporter = new ReportExporter();
    $format = strtolower((string) ($_GET['format'] ?? 'html'));
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="reference-report.csv"');
        echo $exporter->toCsv($report, $locale);
        exit;
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo $exporter->toPrintableHtml($report, $locale);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['manuscript'])) {
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
    $upload = $_FILES['manuscript'];
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = 'تعذر رفع الملف (رمز الخطأ: ' . (int) ($upload['error'] ?? -1) . ').';
    } else {
        $originalName = (string) ($upload['name'] ?? 'manuscript.docx');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'pdf', 'tex', 'bib', 'doc', 'rtf'], true)) {
            $error = 'الصيغة غير مدعومة. يرجى رفع ملف .docx أو .pdf أو .tex أو .bib أو .rtf أو .doc.';
        } else {
            $cacheDir = sys_get_temp_dir() . '/ojs_rc_demo_cache';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }

            $authorInput = trim((string) ($_POST['submission_authors'] ?? ''));
            $submissionAuthors = $authorInput !== ''
                ? array_values(array_filter(array_map('trim', preg_split('/[,،;؛]+/u', $authorInput) ?: [])))
                : [];

            $verifier = new AcademicVerifier(
                [
                    'contact_email' => 'demo@localhost.local',
                    'enable_crossref' => !empty($_POST['enable_crossref']),
                    'enable_openalex' => !empty($_POST['enable_openalex']),
                    'enable_semantic_scholar' => !empty($_POST['enable_semantic_scholar']),
                    'enable_google_books' => !empty($_POST['enable_google_books']),
                    'enable_datacite' => !empty($_POST['enable_datacite']),
                    'enable_europe_pmc' => !empty($_POST['enable_europe_pmc']),
                    'enable_doaj' => !empty($_POST['enable_doaj']),
                    'enable_open_library' => !empty($_POST['enable_open_library']),
                    'enable_dblp_arxiv' => !empty($_POST['enable_dblp_arxiv']),
                    'enable_openaire' => !empty($_POST['enable_openaire']),
                    'enable_url_check' => !empty($_POST['enable_url_check']),
                ],
                static function (string $key) use ($cacheDir): ?array {
                    $file = $cacheDir . '/' . hash('sha256', $key) . '.json';
                    if (!is_file($file) || (time() - filemtime($file)) > 86400) {
                        return null;
                    }
                    $data = json_decode((string) file_get_contents($file), true);
                    return is_array($data) ? $data : null;
                },
                static function (string $key, array $data) use ($cacheDir): void {
                    $file = $cacheDir . '/' . hash('sha256', $key) . '.json';
                    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
                }
            );

            $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
            $report = $pipeline->run((string) $upload['tmp_name'], $originalName, [
                'cross_ref_types' => $selectedCrossRefTypes,
                'submission_authors' => $submissionAuthors,
                'enable_ocr' => true,
            ]);
            $_SESSION['rc_last_report'] = $report;
        }
    }
}

$isAr = $locale === 'ar';
$esc = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$statusLabels = $isAr ? [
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

$reasonLabels = $isAr ? [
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
];

$elementTypeLabels = $isAr ? [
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

$elementIssueLabel = static function (string $code, string $detail = '') use ($isAr): string {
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
};
?>
<!DOCTYPE html>
<html lang="<?= $isAr ? 'ar' : 'en' ?>" dir="<?= $isAr ? 'rtl' : 'ltr' ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $isAr ? 'فحص المصادر والمراجع — OJS 3.5' : 'Reference Verification — OJS 3.5' ?></title>
  <link rel="stylesheet" href="../referenceChecker/css/referenceCheckerWorkflow.css?v=2">
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      background: #eaedee;
      font-family: "Noto Sans", "Noto Sans Arabic", "Open Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Tahoma, sans-serif;
      color: #222222;
      font-size: 13px;
    }
    .pkp-topbar {
      background: #002C40;
      color: #ffffff;
      height: 44px;
      padding: 0 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 13px;
    }
    .pkp-topbar__brand {
      font-weight: 700;
      letter-spacing: 0.01em;
    }
    .pkp-topbar__meta {
      font-size: 12px;
      color: rgba(255, 255, 255, 0.78);
    }
    .pkp-page-wrap {
      max-width: 1180px;
      margin: 20px auto;
      padding: 0 20px 36px;
    }
    .pkp-page-header {
      display: flex;
      align-items: flex-end;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 14px;
      flex-wrap: wrap;
    }
    .pkp-page-header h1 {
      margin: 0;
      font-size: 20px;
      font-weight: 700;
      color: #002C40;
    }
    .pkp-page-header p {
      margin: 3px 0 0;
      font-size: 12.5px;
      color: #555555;
    }
    .pkp-form-panel {
      background: #ffffff;
      border: 1px solid #dddddd;
      border-radius: 2px;
      margin-bottom: 16px;
    }
    .pkp-form-panel__head {
      padding: 10px 16px;
      background: #f8f9fa;
      border-bottom: 1px solid #dddddd;
      font-weight: 700;
      color: #002C40;
      font-size: 13px;
    }
    .pkp-form-panel__body {
      padding: 14px 16px;
    }
    .pkp-form-row {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
      align-items: center;
      margin-bottom: 10px;
    }
    .pkp-db-list {
      display: flex;
      gap: 16px;
      flex-wrap: wrap;
      font-size: 12.5px;
      color: #444444;
    }
    .pkp-db-list label {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      cursor: pointer;
    }
  </style>
</head>
<body>
<header class="pkp-topbar">
  <span class="pkp-topbar__brand">Open Journal Systems 3.5 &middot; <?= $isAr ? 'فاحص المصادر والمراجع' : 'Reference Checker' ?></span>
  <span class="pkp-topbar__meta"><?= $isAr ? 'بيئة اختبار محلية (XAMPP)' : 'Local Test Environment (XAMPP)' ?></span>
</header>

<main class="pkp-page-wrap">
  <div class="pkp-page-header">
    <div>
      <h1><?= $isAr ? 'تقرير التحقق من المصادر والمراجع' : 'Reference & Citation Verification' ?></h1>
      <p><?= $isAr ? 'فحص صحة المصادر عبر قواعد البيانات المفتوحة ومطابقة الاستشهادات في المتن والحواشي قبل التحويل للتحكيم.' : 'Verify reference authenticity across open scholarly databases and cross-check in-text & footnote usage before peer review.' ?></p>
    </div>
    <?php if (is_array($report)): ?>
      <div class="rc-toolbar-group">
        <button type="button" class="rc-pkp-btn" id="demoCopyEnriched"><?= $isAr ? 'نسخ المراجع مع DOI' : 'Copy Refs with DOI' ?></button>
        <button type="button" class="rc-pkp-btn" id="demoCopyNotes"><?= $isAr ? 'نسخ ملاحظات للمؤلف' : 'Copy Author Notes' ?></button>
        <a class="rc-pkp-btn" href="?export=1&format=csv&locale=<?= $esc($locale) ?>"><?= $isAr ? 'تصدير CSV' : 'Export CSV' ?></a>
        <a class="rc-pkp-btn" href="?export=1&locale=<?= $esc($locale) ?>" target="_blank" rel="noopener noreferrer"><?= $isAr ? 'طباعة / PDF' : 'Print / PDF' ?></a>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($error !== ''): ?>
    <div class="rc-error-banner"><?= $esc($error) ?></div>
  <?php endif; ?>

  <section class="pkp-form-panel">
    <div class="pkp-form-panel__head"><?= $isAr ? 'ملف البحث وإعدادات الفحص' : 'Manuscript File & Sources' ?></div>
    <div class="pkp-form-panel__body">
      <form method="post" enctype="multipart/form-data">
        <div class="pkp-form-row">
          <input type="file" name="manuscript" accept=".docx,.pdf,.tex,.bib,.doc,.rtf" required>
          <select name="locale" class="rc-select">
            <option value="ar" <?= $isAr ? 'selected' : '' ?>>العربية (RTL)</option>
            <option value="en" <?= !$isAr ? 'selected' : '' ?>>English (LTR)</option>
          </select>
          <input type="text" name="submission_authors" class="rc-search" placeholder="<?= $isAr ? 'مؤلفو البحث (اختياري لفحص الاستشهاد الذاتي)' : 'Submission authors (optional for self-citation)' ?>" value="<?= $esc((string) ($_POST['submission_authors'] ?? '')) ?>">
          <button type="submit" class="rc-pkp-btn rc-pkp-btn--primary"><?= $isAr ? 'فحص المصادر الآن' : 'Run Reference Check' ?></button>
        </div>
        <div class="pkp-db-list">
          <label><input type="checkbox" name="enable_crossref" value="1" checked> Crossref &amp; DOI.org</label>
          <label><input type="checkbox" name="enable_openalex" value="1" checked> OpenAlex</label>
          <label><input type="checkbox" name="enable_semantic_scholar" value="1" checked> Semantic Scholar</label>
          <label><input type="checkbox" name="enable_google_books" value="1" checked> Google Books</label>
          <label><input type="checkbox" name="enable_datacite" value="1" checked> DataCite</label>
          <label><input type="checkbox" name="enable_europe_pmc" value="1" checked> Europe PMC</label>
          <label><input type="checkbox" name="enable_doaj" value="1" checked> DOAJ</label>
          <label><input type="checkbox" name="enable_open_library" value="1" checked> Open Library</label>
          <label><input type="checkbox" name="enable_dblp_arxiv" value="1" checked> DBLP &amp; arXiv</label>
          <label><input type="checkbox" name="enable_openaire" value="1" checked> OpenAIRE</label>
          <label><input type="checkbox" name="enable_url_check" value="1" checked> <?= $isAr ? 'فحص الروابط وOJS' : 'URL & OJS Meta' ?></label>
        </div>
        <div class="pkp-db-list" style="margin-top:10px;padding-top:10px;border-top:1px solid #eaedee">
          <strong style="color:#002C40"><?= $isAr ? 'فحص الإشارة في متن النص إلى:' : 'In-Text Cross-Ref Elements:' ?></strong>
          <?php foreach (ManuscriptElementAuditor::ALL_TYPES as $tKey): ?>
            <label><input type="checkbox" name="cross_ref_types[]" value="<?= $esc($tKey) ?>" <?= in_array($tKey, $selectedCrossRefTypes, true) ? 'checked' : '' ?>> <?= $esc($elementTypeLabels[$tKey] ?? $tKey) ?></label>
          <?php endforeach; ?>
        </div>
      </form>
    </div>
  </section>

  <?php if (is_array($report)):
      $s = $report['summary'] ?? [];
      $rec = (string) ($s['recommendation_level'] ?? 'review_needed');
      $refs = $report['references'] ?? [];
      $orphans = $report['orphan_citations'] ?? [];
      $warnings = $report['warnings'] ?? [];
      $cr = is_array($report['cross_references'] ?? null) ? $report['cross_references'] : [];
      $crEnabled = !empty($cr['enabled']);
      $crSum = is_array($cr['summary'] ?? null) ? $cr['summary'] : [];
      $crElements = $crEnabled && is_array($cr['elements'] ?? null) ? $cr['elements'] : [];
      $crMissing = $crEnabled && is_array($cr['missing_targets'] ?? null) ? $cr['missing_targets'] : [];
      $crPositional = $crEnabled && is_array($cr['positional_warnings'] ?? null) ? $cr['positional_warnings'] : [];
      $crStructural = $crEnabled && is_array($cr['structural_issues'] ?? null) ? $cr['structural_issues'] : [];
      $crIssuesCount = (int) ($crSum['total_issues_count'] ?? 0);
      $score = max(0, min(100, (int) ($s['integrity_score'] ?? 0)));
      $recText = match ($rec) {
          'ready' => $isAr ? 'مؤشرات المصادر سليمة وجاهزة للتحكيم' : 'Reference indicators appear sound and ready for peer review',
          'high_risk' => $isAr ? 'توجد مصادر مشكوك فيها أو مسحوبة أو نواقص جوهرية قبل التحويل للتحكيم' : 'Suspicious, retracted, or missing references detected before review',
          default => $isAr ? 'يُنصح بمراجعة الملاحظات الواردة أدناه قبل التحويل للتحكيم' : 'Editorial review of flagged items is advised before review',
      };
  ?>
    <div class="rc-pkp-notice rc-pkp-notice--<?= $esc($rec) ?>">
      <span>
        <strong><?= $esc($recText) ?></strong>
        <span style="color:#555555"> &middot; <?= $esc($report['meta']['file_name'] ?? '') ?> (<?= (int) ($report['meta']['duration_ms'] ?? 0) ?> ms)</span>
      </span>
      <span class="rc-score-inline">
        <span><?= $isAr ? 'مؤشر سلامة المصادر' : 'Integrity Score' ?>: <?= $score ?>%</span>
        <span class="rc-score-track"><span style="width:<?= $score ?>%"></span></span>
      </span>
    </div>

    <div class="rc-pkp-summary">
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'الإجمالي' : 'Total' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['total_references'] ?? 0) ?></div>
      </div>
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span><?= $isAr ? 'موثوقة' : 'Verified' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['verified_count'] ?? 0) ?></div>
      </div>
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'تطابق جزئي' : 'Partial' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['partial_count'] ?? 0) ?></div>
      </div>
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'مشكوك فيها' : 'Suspicious' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['suspicious_count'] ?? 0) ?></div>
      </div>
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span><?= $isAr ? 'لم يُعثر عليها' : 'Not Found' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['unverified_count'] ?? 0) ?></div>
      </div>
      <div class="rc-pkp-summary__item">
        <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-uncited"></span><?= $isAr ? 'غير مستخدمة' : 'Uncited' ?></div>
        <div class="rc-pkp-summary__value"><?= (int) ($s['uncited_count'] ?? 0) ?></div>
      </div>
      <?php if ((int) ($s['missing_doi_found_count'] ?? 0) > 0): ?>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-doi"></span><?= $isAr ? 'DOI مكتشف' : 'DOI Found' ?></div>
          <div class="rc-pkp-summary__value"><?= (int) ($s['missing_doi_found_count'] ?? 0) ?></div>
        </div>
      <?php endif; ?>
      <?php if ($crEnabled): ?>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot <?= $crIssuesCount > 0 ? 'rc-dot-partial' : 'rc-dot-verified' ?>"></span><?= $isAr ? 'عناصر المتن' : 'Elements' ?></div>
          <div class="rc-pkp-summary__value"><?= (int) ($crSum['total_elements'] ?? 0) ?></div>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($crEnabled): ?>
      <div class="rc-view-switcher">
        <button type="button" class="rc-view-btn is-active" data-demo-view="references">
          <span><?= $isAr ? 'المصادر والمراجع' : 'References & Citations' ?></span>
          <span class="rc-view-btn__count"><?= count($refs) ?></span>
        </button>
        <button type="button" class="rc-view-btn" data-demo-view="elements">
          <span><?= $isAr ? 'الإشارة لعناصر المتن (الجداول والأشكال)' : 'In-Text Elements (Tables & Figures)' ?></span>
          <span class="rc-view-btn__count"><?= (int) ($crSum['total_elements'] ?? 0) ?></span>
          <?php if ($crIssuesCount > 0): ?>
            <span class="rc-view-btn__warn"><?= $crIssuesCount ?></span>
          <?php endif; ?>
        </button>
      </div>
    <?php endif; ?>

    <?php if ($warnings !== []): ?>
      <div class="rc-alert-box">
        <h4><?= $isAr ? 'ملاحظات استخراج الملف' : 'Extraction notes' ?></h4>
        <ul><?php foreach ($warnings as $w): ?><li><?= $esc($w) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>

    <?php if ($orphans !== []): ?>
      <div class="rc-alert-box rc-alert-warn" id="demoOrphansBox">
        <h4><?= $isAr ? 'اقتباسات وردت في المتن دون مقابل في قائمة المصادر' : 'In-text citations missing from bibliography' ?> (<?= count($orphans) ?>)</h4>
        <ul><?php foreach ($orphans as $o): ?><li><strong><?= $esc($o['citation']) ?></strong> &mdash; <?= $esc($o['snippet']) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>

    <section class="rc-panel" id="demoRefsSection">
      <div class="rc-pkp-tabs-bar">
        <div class="rc-pkp-tabs" role="tablist">
          <button type="button" class="rc-pkp-tab is-active" data-filter="all"><?= $isAr ? 'الكل' : 'All' ?> <span class="rc-pkp-tab__count"><?= count($refs) ?></span></button>
          <button type="button" class="rc-pkp-tab" data-filter="suspicious"><?= $isAr ? 'مشكوك فيها' : 'Suspicious' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['suspicious_count'] ?? 0) ?></span></button>
          <button type="button" class="rc-pkp-tab" data-filter="uncited"><?= $isAr ? 'غير مستخدمة' : 'Uncited' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['uncited_count'] ?? 0) ?></span></button>
          <?php if ((int) ($s['missing_doi_found_count'] ?? 0) > 0): ?>
            <button type="button" class="rc-pkp-tab" data-filter="missing_doi"><?= $isAr ? 'DOI مقترح' : 'Suggested DOI' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['missing_doi_found_count'] ?? 0) ?></span></button>
          <?php endif; ?>
          <button type="button" class="rc-pkp-tab" data-filter="partial_match"><?= $isAr ? 'تطابق جزئي' : 'Partial' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['partial_count'] ?? 0) ?></span></button>
          <button type="button" class="rc-pkp-tab" data-filter="verified"><?= $isAr ? 'موثوقة' : 'Verified' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['verified_count'] ?? 0) ?></span></button>
          <button type="button" class="rc-pkp-tab" data-filter="unverified"><?= $isAr ? 'لم يُعثر عليها' : 'Not Found' ?> <span class="rc-pkp-tab__count"><?= (int) ($s['unverified_count'] ?? 0) ?></span></button>
        </div>
        <div class="rc-tabs-search">
          <input type="search" class="rc-search" id="demoSearch" placeholder="<?= $isAr ? 'تصفية حسب النص أو المؤلف أو DOI...' : 'Filter by text, author, or DOI...' ?>">
        </div>
      </div>

      <div class="rc-table-wrap">
        <table class="rc-pkp-table" id="demoTable">
          <thead>
            <tr>
              <th class="rc-col-idx">#</th>
              <th><?= $isAr ? 'المرجع' : 'Reference' ?></th>
              <th class="rc-col-status"><?= $isAr ? 'حالة التحقق' : 'Verification' ?></th>
              <th class="rc-col-usage"><?= $isAr ? 'الاستشهاد بالمتن' : 'In-Text Usage' ?></th>
              <th class="rc-col-actions"><?= $isAr ? 'الإجراءات' : 'Actions' ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($refs as $r):
                $ver = $r['verification'] ?? [];
                $st = (string) ($ver['verification_status'] ?? 'unverified');
                $reasonCode = (string) ($ver['reason_code'] ?? '');
                $pct = (int) round(((float) ($ver['confidence_score'] ?? 0)) * 100);
                $idx = $r['explicit_number'] ?? $r['index'];
                $rowKey = (string) ($r['index'] ?? $idx);
                $itemDir = (($r['language'] ?? 'en') === 'ar') ? 'rtl' : 'ltr';
                $isCited = !empty($r['is_cited']);
                $citedIn = (string) ($r['cited_in'] ?? 'none');
                $locLabel = match ($citedIn) {
                    'footnotes' => $isAr ? 'الحواشي' : 'Footnotes',
                    'both' => $isAr ? 'المتن والحواشي' : 'Body & Footnotes',
                    'body' => $isAr ? 'المتن' : 'Body',
                    default => '',
                };
                $matched = $ver['matched_record'] ?? null;
                $isAlert = $reasonCode === 'doi_metadata_mismatch' || $reasonCode === 'retracted_work';
            ?>
            <tr class="rc-row <?= $st === 'suspicious' ? 'rc-row-suspicious' : '' ?>"
                data-status="<?= $esc($st) ?>"
                data-cited="<?= $isCited ? '1' : '0' ?>"
                data-missing-doi="<?= (empty($r['doi']) && !empty($ver['discovered_doi'])) ? '1' : '0' ?>"
                data-key="<?= $esc($rowKey) ?>">
              <td class="rc-col-idx"><?= $esc($idx) ?></td>
              <td dir="<?= $itemDir ?>">
                <div class="rc-ref-text"><?= $esc($r['raw_text'] ?? '') ?></div>
                <div class="rc-ref-sub">
                  <?= $esc($reasonLabels[$reasonCode] ?? $reasonCode) ?>
                  <?php if (!empty($r['doi'])): ?>
                    &middot; <a href="https://doi.org/<?= $esc(rawurlencode((string) $r['doi'])) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($r['doi']) ?></a>
                  <?php elseif (!empty($ver['discovered_doi'])): ?>
                    &middot; <span class="rc-badge rc-badge-doi-found"><?= $isAr ? 'DOI مقترح' : 'Suggested DOI' ?></span> <a href="https://doi.org/<?= $esc(rawurlencode((string) $ver['discovered_doi'])) ?>" target="_blank" rel="noopener noreferrer">https://doi.org/<?= $esc($ver['discovered_doi']) ?></a>
                  <?php endif; ?>
                  <?php if (!empty($r['is_duplicate'])): ?>
                    &middot; <span class="rc-badge rc-badge-duplicate"><?= $isAr ? 'مكرر' : 'Duplicate' ?> #<?= $esc($r['duplicate_of'] ?? '') ?></span>
                  <?php endif; ?>
                </div>
              </td>
              <td class="rc-col-status">
                <span class="rc-badge rc-badge-<?= $esc($st) ?>"><?= $esc($statusLabels[$st] ?? $st) ?></span>
                <div class="rc-ref-sub"><?= $pct ?>%<?= !empty($ver['matched_source']) ? ' &middot; ' . $esc($ver['matched_source']) : '' ?></div>
              </td>
              <td class="rc-col-usage">
                <span class="rc-badge <?= $isCited ? 'rc-badge-cited' : 'rc-badge-uncited' ?>">
                  <?= $isCited ? ($isAr ? 'مستخدم (' . (int) ($r['citation_count'] ?? 0) . ')' : 'Cited (' . (int) ($r['citation_count'] ?? 0) . ')') : ($isAr ? 'غير مستخدم' : 'Not cited') ?>
                </span>
                <?php if ($locLabel !== ''): ?><div class="rc-ref-sub"><?= $esc($locLabel) ?></div><?php endif; ?>
              </td>
              <td class="rc-col-actions">
                <button type="button" class="rc-pkp-btn--link" data-toggle="<?= $esc($rowKey) ?>"><?= $isAr ? 'التفاصيل' : 'Details' ?></button>
              </td>
            </tr>
            <tr class="rc-detail-row rc-row-hidden" data-detail-for="<?= $esc($rowKey) ?>">
              <td></td>
              <td colspan="4">
                <div class="rc-detail-grid">
                  <?php if (is_array($matched) && !empty($matched['title'])): ?>
                    <div class="rc-detail-block <?= $isAlert ? 'is-alert' : '' ?>">
                      <div class="rc-detail-block__title"><?= $isAr ? 'السجل الرسمي المطابق' : 'Matched Official Record' ?> (<?= $esc($ver['matched_source'] ?? '') ?>)</div>
                      <div>
                        <?php if (!empty($matched['url'])): ?>
                          <a href="<?= $esc($matched['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($matched['title']) ?></a>
                        <?php else: ?>
                          <?= $esc($matched['title']) ?>
                        <?php endif; ?>
                        <?= !empty($matched['year']) ? '(' . $esc($matched['year']) . ')' : '' ?>
                      </div>
                    </div>
                  <?php endif; ?>
                  <?php if ($isCited && !empty($r['citation_snippets'])): ?>
                    <div class="rc-detail-block">
                      <div class="rc-detail-block__title"><?= $isAr ? 'مواضع الاستشهاد داخل البحث:' : 'In-text citation excerpts:' ?></div>
                      <ul><?php foreach ($r['citation_snippets'] as $sn): ?><li><?= $esc(is_array($sn) ? $sn['text'] : $sn) ?></li><?php endforeach; ?></ul>
                    </div>
                  <?php endif; ?>
                </div>
                <div class="rc-detail-links">
                  <?php if (!empty($r['doi'])): ?><a href="https://doi.org/<?= $esc(rawurlencode((string) $r['doi'])) ?>" target="_blank" rel="noopener noreferrer">DOI: <?= $esc($r['doi']) ?></a><?php endif; ?>
                  <?php if (!empty($ver['google_scholar_url'])): ?><a href="<?= $esc($ver['google_scholar_url']) ?>" target="_blank" rel="noopener noreferrer">Google Scholar</a><?php endif; ?>
                  <?php if (!empty($ver['crossref_search_url'])): ?><a href="<?= $esc($ver['crossref_search_url']) ?>" target="_blank" rel="noopener noreferrer">Crossref</a><?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <?php if ($crEnabled): ?>
      <div id="demoElementsSection" class="rc-row-hidden">
        <div class="rc-pkp-summary">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'مؤشر سلامة الإشارة' : 'Compliance' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($crSum['compliance_score'] ?? 100) ?>%</div>
          </div>
          <?php foreach (($cr['enabled_types'] ?? []) as $tKey):
              $info = $crSum['by_type'][$tKey] ?? ['total' => 0, 'uncited' => 0, 'missing' => 0, 'positional' => 0, 'numbering_issues' => 0];
              $ic = (int) ($info['uncited'] ?? 0) + (int) ($info['missing'] ?? 0) + (int) ($info['positional'] ?? 0) + (int) ($info['numbering_issues'] ?? 0);
          ?>
            <div class="rc-pkp-summary__item">
              <div class="rc-pkp-summary__label"><span class="rc-dot <?= $ic > 0 ? 'rc-dot-partial' : 'rc-dot-verified' ?>"></span><?= $esc($elementTypeLabels[$tKey] ?? $tKey) ?></div>
              <div class="rc-pkp-summary__value"><?= (int) ($info['total'] ?? 0) ?><?php if ($ic > 0): ?> <span class="rc-badge rc-badge-uncited" style="font-size:10.5px;vertical-align:middle"><?= $ic ?></span><?php endif; ?></div>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if ($crMissing !== []): ?>
          <div class="rc-alert-box rc-alert-warn">
            <h4><?= $isAr ? 'إشارات في المتن لعناصر غير موجودة في البحث' : 'In-text mentions of missing elements' ?> (<?= count($crMissing) ?>)</h4>
            <ul><?php foreach ($crMissing as $mt): ?><li><strong><?= $esc($elementTypeLabels[$mt['type'] ?? ''] ?? '') ?> &middot; <?= $esc($mt['mention'] ?? '') ?></strong> &mdash; <?= $esc($mt['snippet'] ?? '') ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>

        <?php if ($crPositional !== []): ?>
          <div class="rc-alert-box rc-alert-warn">
            <h4><?= $isAr ? 'إشارات مكانية غير مرقمة (مثل: الجدول أدناه / figure below)' : 'Vague unnumbered positional references' ?> (<?= count($crPositional) ?>)</h4>
            <ul><?php foreach ($crPositional as $pw): ?><li><strong><?= $esc($elementTypeLabels[$pw['type'] ?? ''] ?? '') ?> &middot; <?= $esc($pw['phrase'] ?? '') ?></strong> &mdash; <?= $esc($pw['snippet'] ?? '') ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>

        <?php if ($crStructural !== []): ?>
          <div class="rc-alert-box">
            <h4><?= $isAr ? 'ملاحظات الترقيم والتسلسل وبنية الملف' : 'Numbering & structural issues' ?> (<?= count($crStructural) ?>)</h4>
            <ul><?php foreach ($crStructural as $si): ?><li><strong><?= $esc($elementTypeLabels[$si['type'] ?? ''] ?? '') ?></strong>: <?= $esc($elementIssueLabel((string) ($si['code'] ?? ''), (string) ($si['detail'] ?? ''))) ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>

        <section class="rc-panel">
          <div class="rc-pkp-tabs-bar">
            <div class="rc-pkp-tabs" role="tablist">
              <button type="button" class="rc-pkp-tab is-active" data-el-filter="all"><?= $isAr ? 'كل العناصر' : 'All Elements' ?> <span class="rc-pkp-tab__count"><?= count($crElements) ?></span></button>
              <button type="button" class="rc-pkp-tab" data-el-filter="issues"><?= $isAr ? 'الملاحظات فقط' : 'Issues Only' ?> <span class="rc-pkp-tab__count"><?= count(array_filter($crElements, static fn(array $e): bool => empty($e['is_cited']) || !empty($e['issues']))) ?></span></button>
              <?php foreach (($cr['enabled_types'] ?? []) as $tKey):
                  $tCnt = (int) ($crSum['by_type'][$tKey]['total'] ?? 0);
                  if ($tCnt <= 0) continue;
              ?>
                <button type="button" class="rc-pkp-tab" data-el-filter="<?= $esc($tKey) ?>"><?= $esc($elementTypeLabels[$tKey] ?? $tKey) ?> <span class="rc-pkp-tab__count"><?= $tCnt ?></span></button>
              <?php endforeach; ?>
            </div>
            <div class="rc-tabs-search">
              <input type="search" class="rc-search" id="demoElSearch" placeholder="<?= $isAr ? 'تصفية العناصر...' : 'Filter elements...' ?>">
            </div>
          </div>

          <div class="rc-table-wrap">
            <?php if ($crElements === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُكتشف عناوين عناصر مطابقة للفئات المحددة.' : 'No captions matching selected categories were detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table" id="demoElTable">
                <thead>
                  <tr>
                    <th class="rc-col-el-type"><?= $isAr ? 'النوع' : 'Type' ?></th>
                    <th class="rc-col-el-num"><?= $isAr ? 'الرقم' : 'No.' ?></th>
                    <th><?= $isAr ? 'العنوان / الوصف' : 'Caption / Formula' ?></th>
                    <th class="rc-col-el-loc"><?= $isAr ? 'الموقع' : 'Location' ?></th>
                    <th class="rc-col-usage"><?= $isAr ? 'الإشارة بالمتن' : 'In-Text Usage' ?></th>
                    <th class="rc-col-actions"><?= $isAr ? 'الإجراءات' : 'Actions' ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($crElements as $el):
                      $elKey = (string) ($el['id'] ?? 0);
                      $elCited = !empty($el['is_cited']);
                      $elIssues = is_array($el['issues'] ?? null) ? $el['issues'] : [];
                      $elLoc = (($el['location'] ?? 'body') === 'post_references')
                          ? ($isAr ? 'بعد المراجع' : 'After Refs')
                          : ($isAr ? 'المتن' : 'Body');
                  ?>
                    <tr class="rc-row <?= (!$elCited || count(array_diff($elIssues, ['uncited'])) > 0) ? 'rc-row-suspicious' : '' ?>"
                        data-el-type="<?= $esc($el['type'] ?? '') ?>"
                        data-el-issue="<?= (!$elCited || $elIssues !== []) ? '1' : '0' ?>"
                        data-el-key="<?= $esc($elKey) ?>">
                      <td class="rc-col-el-type"><span class="rc-badge rc-badge-el-type"><?= $esc($elementTypeLabels[$el['type'] ?? ''] ?? '') ?></span></td>
                      <td class="rc-col-el-num"><?= $esc($el['display_number'] ?? $el['canonical_id'] ?? '') ?></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($el['caption'] ?? $el['label'] ?? '') ?></div>
                        <?php $nonUncited = array_filter($elIssues, static fn(string $c): bool => $c !== 'uncited'); if ($nonUncited !== []): ?>
                          <div class="rc-ref-sub">
                            <?php foreach ($nonUncited as $ic): ?>
                              <span class="rc-badge rc-badge-el-issue"><?= $esc($elementIssueLabel($ic, (string) ($el['display_number'] ?? ''))) ?></span>
                            <?php endforeach; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="rc-col-el-loc"><?= $esc($elLoc) ?></td>
                      <td class="rc-col-usage">
                        <span class="rc-badge <?= $elCited ? 'rc-badge-cited' : 'rc-badge-uncited' ?>">
                          <?= $elCited ? ($isAr ? 'مشار إليه (' . (int) ($el['mention_count'] ?? 0) . ')' : 'Cited (' . (int) ($el['mention_count'] ?? 0) . ')') : ($isAr ? 'غير مشار إليه' : 'Not cited') ?>
                        </span>
                      </td>
                      <td class="rc-col-actions">
                        <?php if ($elCited && !empty($el['mentions'])): ?>
                          <button type="button" class="rc-pkp-btn--link" data-el-toggle="<?= $esc($elKey) ?>"><?= $isAr ? 'التفاصيل' : 'Details' ?></button>
                        <?php endif; ?>
                      </td>
                    </tr>
                    <?php if ($elCited && !empty($el['mentions'])): ?>
                      <tr class="rc-detail-row rc-row-hidden" data-el-detail-for="<?= $esc($elKey) ?>">
                        <td></td>
                        <td colspan="5">
                          <div class="rc-detail-block">
                            <div class="rc-detail-block__title"><?= $isAr ? 'مواضع الإشارة داخل المتن:' : 'In-text mention excerpts:' ?></div>
                            <ul><?php foreach ($el['mentions'] as $mn): ?><li><?= $esc(is_array($mn) ? $mn['text'] : $mn) ?></li><?php endforeach; ?></ul>
                          </div>
                        </td>
                      </tr>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <script>
      (function () {
        var activeFilter = 'all';
        var searchInput = document.getElementById('demoSearch');
        var rows = Array.prototype.slice.call(document.querySelectorAll('#demoTable tbody tr.rc-row'));

        function applyFilters() {
          var q = (searchInput ? searchInput.value : '').trim().toLowerCase();
          rows.forEach(function (row) {
            var st = row.getAttribute('data-status') || '';
            var cited = row.getAttribute('data-cited') === '1';
            var key = row.getAttribute('data-key');
            var detail = document.querySelector('[data-detail-for="' + key + '"]');
            var show = true;
            if (activeFilter === 'suspicious' && st !== 'suspicious') show = false;
            if (activeFilter === 'partial_match' && st !== 'partial_match') show = false;
            if (activeFilter === 'verified' && st !== 'verified') show = false;
            if (activeFilter === 'unverified' && st !== 'unverified') show = false;
            if (activeFilter === 'uncited' && cited) show = false;
            if (activeFilter === 'missing_doi' && row.getAttribute('data-missing-doi') !== '1') show = false;
            if (show && q) {
              var txt = row.textContent.toLowerCase();
              if (txt.indexOf(q) === -1) show = false;
            }
            row.classList.toggle('rc-row-hidden', !show);
            if (!show && detail) {
              detail.classList.add('rc-row-hidden');
            }
          });
        }

        document.querySelectorAll('.rc-pkp-tab[data-filter]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            document.querySelectorAll('.rc-pkp-tab[data-filter]').forEach(function (b) { b.classList.remove('is-active'); });
            btn.classList.add('is-active');
            activeFilter = btn.getAttribute('data-filter') || 'all';
            applyFilters();
          });
        });

        if (searchInput) {
          searchInput.addEventListener('input', applyFilters);
        }

        document.querySelectorAll('[data-toggle]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-toggle');
            var detail = document.querySelector('[data-detail-for="' + key + '"]');
            if (!detail) return;
            var hidden = detail.classList.toggle('rc-row-hidden');
            btn.textContent = hidden ? <?= json_encode($isAr ? 'التفاصيل' : 'Details', JSON_UNESCAPED_UNICODE) ?> : <?= json_encode($isAr ? 'إخفاء' : 'Hide', JSON_UNESCAPED_UNICODE) ?>;
          });
        });

        var refsSection = document.getElementById('demoRefsSection');
        var elSection = document.getElementById('demoElementsSection');
        var orphansBox = document.getElementById('demoOrphansBox');
        document.querySelectorAll('[data-demo-view]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var view = btn.getAttribute('data-demo-view');
            document.querySelectorAll('[data-demo-view]').forEach(function (b) { b.classList.remove('is-active'); });
            btn.classList.add('is-active');
            var showEls = view === 'elements';
            if (refsSection) refsSection.classList.toggle('rc-row-hidden', showEls);
            if (orphansBox) orphansBox.classList.toggle('rc-row-hidden', showEls);
            if (elSection) elSection.classList.toggle('rc-row-hidden', !showEls);
          });
        });

        var elFilter = 'all';
        var elSearch = document.getElementById('demoElSearch');
        var elRows = Array.prototype.slice.call(document.querySelectorAll('#demoElTable tbody tr.rc-row'));
        function applyElFilters() {
          var q = (elSearch ? elSearch.value : '').trim().toLowerCase();
          elRows.forEach(function (row) {
            var t = row.getAttribute('data-el-type') || '';
            var isIssue = row.getAttribute('data-el-issue') === '1';
            var key = row.getAttribute('data-el-key');
            var detail = document.querySelector('[data-el-detail-for="' + key + '"]');
            var show = true;
            if (elFilter === 'issues' && !isIssue) show = false;
            if (elFilter !== 'all' && elFilter !== 'issues' && t !== elFilter) show = false;
            if (show && q && row.textContent.toLowerCase().indexOf(q) === -1) show = false;
            row.classList.toggle('rc-row-hidden', !show);
            if (!show && detail) detail.classList.add('rc-row-hidden');
          });
        }
        document.querySelectorAll('[data-el-filter]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            document.querySelectorAll('[data-el-filter]').forEach(function (b) { b.classList.remove('is-active'); });
            btn.classList.add('is-active');
            elFilter = btn.getAttribute('data-el-filter') || 'all';
            applyElFilters();
          });
        });
        if (elSearch) {
          elSearch.addEventListener('input', applyElFilters);
        }
        document.querySelectorAll('[data-el-toggle]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-el-toggle');
            var detail = document.querySelector('[data-el-detail-for="' + key + '"]');
            if (!detail) return;
            var hidden = detail.classList.toggle('rc-row-hidden');
            btn.textContent = hidden ? <?= json_encode($isAr ? 'التفاصيل' : 'Details', JSON_UNESCAPED_UNICODE) ?> : <?= json_encode($isAr ? 'إخفاء' : 'Hide', JSON_UNESCAPED_UNICODE) ?>;
          });
        });

        var copyEnrichedBtn = document.getElementById('demoCopyEnriched');
        if (copyEnrichedBtn) {
          copyEnrichedBtn.addEventListener('click', function () {
            var enriched = <?= json_encode((string) ($report['enriched_citations_raw'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
            if (!enriched) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
              navigator.clipboard.writeText(enriched).then(function () {
                copyEnrichedBtn.textContent = <?= json_encode($isAr ? 'تم نسخ المراجع' : 'References Copied', JSON_UNESCAPED_UNICODE) ?>;
                setTimeout(function () {
                  copyEnrichedBtn.textContent = <?= json_encode($isAr ? 'نسخ المراجع مع DOI' : 'Copy Refs with DOI', JSON_UNESCAPED_UNICODE) ?>;
                }, 1800);
              });
            }
          });
        }

        var copyBtn = document.getElementById('demoCopyNotes');
        if (copyBtn) {
          copyBtn.addEventListener('click', function () {
            var notes = <?= json_encode(
                (static function (array $refs, array $orphans, array $cr, array $reasonLabels, array $elementTypeLabels, callable $elementIssueLabel, bool $isAr): string {
                    $lines = [];
                    $missingDois = [];
                    foreach ($refs as $r) {
                        $ver = $r['verification'] ?? [];
                        $st = (string) ($ver['verification_status'] ?? 'unverified');
                        $cited = !empty($r['is_cited']);
                        $dup = !empty($r['is_duplicate']);
                        $idx = $r['explicit_number'] ?? $r['index'];
                        if ($st === 'suspicious' || $st === 'unverified' || !$cited || $dup) {
                            $flags = [];
                            if ($st === 'suspicious' || $st === 'unverified') {
                                $rc = (string) ($ver['reason_code'] ?? '');
                                $flags[] = $reasonLabels[$rc] ?? $st;
                            }
                            if (!$cited) {
                                $flags[] = $isAr ? 'غير مستخدم في المتن' : 'Not cited in text';
                            }
                            if ($dup) {
                                $flags[] = $isAr ? ('مكرر #' . ($r['duplicate_of'] ?? '')) : ('Duplicate #' . ($r['duplicate_of'] ?? ''));
                            }
                            $lines[] = '- [#' . $idx . '] ' . implode(' | ', $flags) . "\n  " . ($r['raw_text'] ?? '');
                        }
                        if (empty($r['doi']) && !empty($ver['discovered_doi'])) {
                            $missingDois[] = '- [#' . $idx . '] https://doi.org/' . $ver['discovered_doi'] . "\n  " . ($r['raw_text'] ?? '');
                        }
                    }
                    if ($missingDois !== []) {
                        $lines[] = '';
                        $lines[] = $isAr ? 'مراجع موثوقة ينقصها رابط DOI الرسمي (يُرجى إضافته):' : 'Verified references missing their official DOI (please append):';
                        foreach ($missingDois as $md) {
                            $lines[] = $md;
                        }
                    }
                    if ($orphans !== []) {
                        $lines[] = '';
                        $lines[] = $isAr ? 'اقتباسات مذكورة في المتن بدون مصدر في القائمة:' : 'In-text citations missing from bibliography:';
                        foreach ($orphans as $o) {
                            $lines[] = '- ' . ($o['citation'] ?? '');
                        }
                    }
                    if ($lines !== []) {
                        array_unshift($lines, $isAr ? "ملاحظات مراجعة المصادر والمراجع:\n" : "Reference & Citation Review Notes:\n");
                    }
                    if (!empty($cr['enabled'])) {
                        $crLines = [];
                        foreach (($cr['elements'] ?? []) as $el) {
                            if (empty($el['is_cited'])) {
                                $crLines[] = '- [' . ($elementTypeLabels[$el['type'] ?? ''] ?? '') . ' #' . ($el['display_number'] ?? '') . '] ' . ($isAr ? 'غير مشار إليه في المتن: ' : 'Not referenced in text: ') . ($el['caption'] ?? '');
                            }
                        }
                        foreach (($cr['missing_targets'] ?? []) as $mt) {
                            $crLines[] = '- [' . ($elementTypeLabels[$mt['type'] ?? ''] ?? '') . '] ' . ($isAr ? 'إشارة لعنصر غير موجود: ' : 'Mention of missing element: ') . ($mt['mention'] ?? '');
                        }
                        foreach (($cr['positional_warnings'] ?? []) as $pw) {
                            $crLines[] = '- [' . ($elementTypeLabels[$pw['type'] ?? ''] ?? '') . '] ' . ($isAr ? 'إشارة مكانية غير مرقمة: ' : 'Vague positional reference: ') . ($pw['phrase'] ?? '');
                        }
                        foreach (($cr['structural_issues'] ?? []) as $si) {
                            $crLines[] = '- [' . ($elementTypeLabels[$si['type'] ?? ''] ?? '') . '] ' . $elementIssueLabel((string) ($si['code'] ?? ''), (string) ($si['detail'] ?? ''));
                        }
                        if ($crLines !== []) {
                            if ($lines !== []) {
                                $lines[] = '';
                            }
                            $lines[] = $isAr ? "ملاحظات الإشارة في المتن إلى الجداول والأشكال والعناصر العلمية:\n" : "In-Text Cross-Reference Notes (Tables, Figures & Elements):\n";
                            foreach ($crLines as $cl) {
                                $lines[] = $cl;
                            }
                        }
                    }
                    if ($lines === []) {
                        return '';
                    }
                    return implode("\n", $lines);
                })($refs, $orphans, $cr, $reasonLabels, $elementTypeLabels, $elementIssueLabel, $isAr),
                JSON_UNESCAPED_UNICODE
            ) ?>;
            if (!notes) {
              copyBtn.textContent = <?= json_encode($isAr ? 'لا توجد ملاحظات' : 'No issues', JSON_UNESCAPED_UNICODE) ?>;
              return;
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
              navigator.clipboard.writeText(notes).then(function () {
                copyBtn.textContent = <?= json_encode($isAr ? 'تم النسخ' : 'Copied', JSON_UNESCAPED_UNICODE) ?>;
                setTimeout(function () {
                  copyBtn.textContent = <?= json_encode($isAr ? 'نسخ ملاحظات للمؤلف' : 'Copy Author Notes', JSON_UNESCAPED_UNICODE) ?>;
                }, 1800);
              });
            }
          });
        }
      })();
    </script>
  <?php endif; ?>
</main>
</body>
</html>
