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
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\ReportExporter;
use APP\plugins\generic\referenceChecker\services\SecurityGuard;

session_start();
if (empty($_SESSION['rc_demo_csrf'])) {
    $_SESSION['rc_demo_csrf'] = bin2hex(random_bytes(24));
}
$demoCsrf = (string) $_SESSION['rc_demo_csrf'];

$error = '';
$report = $_SESSION['rc_last_report'] ?? null;
$locale = ($_POST['locale'] ?? $_GET['locale'] ?? 'ar') === 'en' ? 'en' : 'ar';
$selectedCrossRefTypes = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ManuscriptElementAuditor::sanitizeTypes(is_array($_POST['cross_ref_types'] ?? null) ? $_POST['cross_ref_types'] : [])
    : ManuscriptElementAuditor::ALL_TYPES;

if (isset($_GET['export']) && is_array($report)) {
    $exporter = new ReportExporter();
    $format = strtolower((string) ($_GET['format'] ?? 'html'));
    header('X-Content-Type-Options: nosniff');
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="reference-report.csv"');
        echo $exporter->toCsv($report, $locale);
        exit;
    }
    if ($format === 'pdf') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="audit-report.pdf"');
        echo $exporter->toPdfBinary($report, $locale);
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
    $postedCsrf = (string) ($_POST['demo_csrf_token'] ?? '');
    if ($postedCsrf === '' || !hash_equals($demoCsrf, $postedCsrf)) {
        $error = 'Invalid CSRF security token. Please reload the page and retry.';
    } else {
        $upload = $_FILES['manuscript'];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'تعذر رفع الملف (رمز الخطأ: ' . (int) ($upload['error'] ?? -1) . ').';
        } elseif ((int) ($upload['size'] ?? 0) > SecurityGuard::MAX_UPLOAD_BYTES) {
            $error = 'حجم الملف يتجاوز الحد الأقصى المسموح به (50 MB).';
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

            $compUpload = $_FILES['comparison_version'] ?? null;
            $compFile = (is_array($compUpload) && ($compUpload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK)
                ? (string) $compUpload['tmp_name']
                : '';
            $compLabel = (is_array($compUpload) && !empty($compUpload['name']))
                ? (string) $compUpload['name']
                : '';

            $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
            $runOpts = [
                'cross_ref_types' => $selectedCrossRefTypes,
                'submission_authors' => $submissionAuthors,
                'local_llm_url' => trim((string) ($_POST['local_llm_url'] ?? '')),
                'local_llm_model' => trim((string) ($_POST['local_llm_model'] ?? '')),
                'statistical_discipline' => trim((string) ($_POST['statistical_discipline'] ?? 'auto')) ?: 'auto',
                'ethics_journal_policy' => trim((string) ($_POST['ethics_journal_policy'] ?? 'standard_icmje')) ?: 'standard_icmje',
                'ethics_discipline' => trim((string) ($_POST['ethics_discipline'] ?? 'auto')) ?: 'auto',
                'image_sensitivity' => trim((string) ($_POST['image_sensitivity'] ?? 'balanced')) ?: 'balanced',
                'structure_discipline' => trim((string) ($_POST['structure_discipline'] ?? 'auto')) ?: 'auto',
                'structure_template' => trim((string) ($_POST['structure_template'] ?? 'auto_by_discipline')) ?: 'auto_by_discipline',
                'comparison_version_file' => $compFile,
                'comparison_version_label' => $compLabel,
                'target_journal_name' => trim((string) ($_POST['target_journal_name'] ?? '')),
                'context_id' => max(1, (int) ($_POST['demo_journal_context_id'] ?? 1)),
                'policy_template' => trim((string) ($_POST['policy_template'] ?? 'standard_peer_review')) ?: 'standard_peer_review',
                'enable_ocr' => true,
            ];
            if ($compFile !== '' && is_file($compFile)) {
                $baseOpts = $runOpts;
                $baseOpts['comparison_version_file'] = '';
                $runOpts['previous_report'] = $pipeline->run($compFile, $compLabel !== '' ? $compLabel : 'previous.docx', $baseOpts);
                $runOpts['previous_version_label'] = $compLabel !== '' ? $compLabel : 'Previous';
                $runOpts['version_label'] = $originalName;
            }
            $report = $pipeline->run((string) $upload['tmp_name'], $originalName, $runOpts);
            $_SESSION['rc_last_report'] = $report;
        }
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
    'url_metadata_verified' => 'تم التحقق من بيانات موقع المجلة / OJS',
    'apis_unavailable' => 'تعذر الوصول إلى قواعد البيانات الأكاديمية مؤقتاً',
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
        <a class="rc-pkp-btn" href="?export=1&format=pdf&locale=<?= $esc($locale) ?>" target="_blank" rel="noopener noreferrer"><?= $isAr ? 'تنزيل PDF' : 'Export PDF' ?></a>
        <a class="rc-pkp-btn" href="?export=1&locale=<?= $esc($locale) ?>" target="_blank" rel="noopener noreferrer"><?= $isAr ? 'طباعة / HTML' : 'Print / HTML' ?></a>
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
        <input type="hidden" name="demo_csrf_token" value="<?= $esc($demoCsrf) ?>">
        <div class="pkp-form-row">
          <input type="file" name="manuscript" accept=".docx,.pdf,.tex,.bib,.doc,.rtf" required>
          <label style="font-size:12px;color:#555555"><?= $isAr ? 'نسخة سابقة للمقارنة (اختياري):' : 'Previous Version (optional):' ?> <input type="file" name="comparison_version" accept=".docx,.pdf,.tex,.doc,.rtf,.txt"></label>
          <select name="locale" class="rc-select">
            <option value="ar" <?= $isAr ? 'selected' : '' ?>>العربية (RTL)</option>
            <option value="en" <?= !$isAr ? 'selected' : '' ?>>English (LTR)</option>
          </select>
          <input type="text" name="submission_authors" class="rc-search" placeholder="<?= $isAr ? 'مؤلفو البحث (يُستخرج آلياً من الترويسة عند تركه فارغاً)' : 'Submission authors (auto-extracted from header if empty)' ?>" value="<?= $esc((string) ($_POST['submission_authors'] ?? '')) ?>">
          <input type="text" name="target_journal_name" class="rc-search" style="max-width:220px" placeholder="<?= $isAr ? 'اسم المجلة المستهدفة (اختياري)' : 'Target Journal Name (optional)' ?>" value="<?= $esc((string) ($_POST['target_journal_name'] ?? '')) ?>">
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
        <div class="pkp-form-row" style="margin-top:10px;padding-top:10px;border-top:1px solid #eaedee;margin-bottom:0">
          <select name="statistical_discipline" class="rc-select">
            <option value="auto"><?= $isAr ? 'التدقيق الإحصائي: كشف التخصص تلقائياً' : 'Stat Discipline: Auto-detect' ?></option>
            <option value="general_empirical"><?= $isAr ? 'البحث التجريبي العام' : 'General Empirical' ?></option>
            <option value="medicine_clinical"><?= $isAr ? 'العلوم الطبية والسريرية' : 'Medicine & Clinical' ?></option>
            <option value="social_education"><?= $isAr ? 'العلوم الاجتماعية والتربوية (APA)' : 'Social Sciences / APA' ?></option>
            <option value="engineering_cs"><?= $isAr ? 'الهندسة وعلوم الحاسوب' : 'Engineering & CS' ?></option>
            <option value="humanities_qualitative"><?= $isAr ? 'العلوم الإنسانية والنوعية' : 'Humanities & Qualitative' ?></option>
          </select>
          <select name="ethics_journal_policy" class="rc-select">
            <option value="standard_icmje"><?= $isAr ? 'سياسة الأخلاقيات: ICMJE / COPE القياسية' : 'Ethics Policy: Standard ICMJE / COPE' ?></option>
            <option value="strict_biomedical"><?= $isAr ? 'السياسة الطبية الصارمة' : 'Strict Biomedical' ?></option>
            <option value="open_science"><?= $isAr ? 'سياسة العلم المفتوح' : 'Open Science' ?></option>
            <option value="humanities_minimal"><?= $isAr ? 'سياسة العلوم الإنسانية' : 'Humanities & Qualitative' ?></option>
          </select>
          <select name="ethics_discipline" class="rc-select">
            <option value="auto"><?= $isAr ? 'تخصص الأخلاقيات: كشف تلقائي' : 'Ethics Discipline: Auto-detect' ?></option>
            <option value="general_empirical"><?= $isAr ? 'عام / تجريبي' : 'General Empirical' ?></option>
            <option value="medicine_clinical"><?= $isAr ? 'العلوم الطبية والسريرية' : 'Medicine & Clinical' ?></option>
            <option value="animal_preclinical"><?= $isAr ? 'التجارب الحيوانية' : 'Animal Preclinical' ?></option>
            <option value="social_education"><?= $isAr ? 'اجتماعية وتربوية' : 'Social & Education' ?></option>
            <option value="humanities_qualitative"><?= $isAr ? 'علوم إنسانية' : 'Humanities' ?></option>
          </select>
          <select name="image_sensitivity" class="rc-select">
            <option value="balanced"><?= $isAr ? 'سلامة الصور: متوازنة' : 'Image Sensitivity: Balanced' ?></option>
            <option value="strict"><?= $isAr ? 'صارمة' : 'Strict' ?></option>
            <option value="conservative"><?= $isAr ? 'متحفظة' : 'Conservative' ?></option>
          </select>
          <select name="structure_discipline" class="rc-select">
            <option value="auto"><?= $isAr ? 'بنية المخطوطة: كشف التخصص تلقائياً' : 'Structure Discipline: Auto-detect' ?></option>
            <option value="medical_sciences"><?= $isAr ? 'العلوم الطبية' : 'Medical Sciences' ?></option>
            <option value="engineering"><?= $isAr ? 'الهندسة' : 'Engineering' ?></option>
            <option value="computer_science"><?= $isAr ? 'علوم الحاسوب' : 'Computer Science' ?></option>
            <option value="natural_sciences"><?= $isAr ? 'العلوم الطبيعية' : 'Natural Sciences' ?></option>
            <option value="humanities"><?= $isAr ? 'العلوم الإنسانية' : 'Humanities' ?></option>
            <option value="social_sciences"><?= $isAr ? 'العلوم الاجتماعية' : 'Social Sciences' ?></option>
          </select>
          <select name="structure_template" class="rc-select">
            <option value="auto_by_discipline"><?= $isAr ? 'القالب الهيكلي: حسب التخصص' : 'Template: Auto by Discipline' ?></option>
            <option value="imrad_standard"><?= $isAr ? 'IMRaD القياسي' : 'Standard IMRaD' ?></option>
            <option value="ieee_cs_engineering"><?= $isAr ? 'IEEE / الهندسة والحاسوب' : 'IEEE / Engineering & CS' ?></option>
            <option value="apa_social_science"><?= $isAr ? 'APA العلوم الاجتماعية' : 'APA Social Sciences' ?></option>
            <option value="humanities_monograph"><?= $isAr ? 'دراسة علوم إنسانية' : 'Humanities Thematic' ?></option>
          </select>
          <select name="policy_template" id="demoPolicySelect" class="rc-select">
            <?php foreach (PolicyTemplateRegistry::getTemplateCatalog() as $tpl): ?>
              <option value="<?= $esc($tpl['template_id']) ?>" <?= (($_POST['policy_template'] ?? 'standard_peer_review') === $tpl['template_id']) ? 'selected' : '' ?>>
                <?= $esc($isAr ? ('سياسة المجلة: ' . $tpl['name_ar']) : ('Journal Policy: ' . $tpl['name_en'])) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <button type="button" id="demoTogglePolicyPreview" class="rc-pkp-btn"><?= $isAr ? 'عرض السياسة المختارة' : 'View Selected Policy' ?></button>
          <select name="demo_journal_context_id" class="rc-select">
            <option value="1" <?= ((int) ($_POST['demo_journal_context_id'] ?? 1) === 1) ? 'selected' : '' ?>><?= $isAr ? 'سياق المجلة #1' : 'Journal Context #1' ?></option>
            <option value="2" <?= ((int) ($_POST['demo_journal_context_id'] ?? 1) === 2) ? 'selected' : '' ?>><?= $isAr ? 'سياق المجلة #2' : 'Journal Context #2' ?></option>
          </select>
          <input type="url" name="local_llm_url" class="rc-search" placeholder="<?= $isAr ? 'رابط نموذج محلي مفتوح المصدر (اختياري، مثل http://localhost:11434)' : 'Optional Local Open-Source LLM URL (e.g., http://localhost:11434)' ?>" value="<?= $esc((string) ($_POST['local_llm_url'] ?? '')) ?>">
          <input type="text" name="local_llm_model" class="rc-search" style="max-width:200px" placeholder="<?= $isAr ? 'اسم النموذج (مثل qwen2.5:7b)' : 'Model (e.g., qwen2.5:7b)' ?>" value="<?= $esc((string) ($_POST['local_llm_model'] ?? '')) ?>">
        </div>
        <div id="demoSelectedPolicyPreview" class="rc-alert-box rc-row-hidden" style="margin-top:10px"></div>
      </form>
      <script>
        (function () {
          var polTemplates = <?= json_encode(PolicyTemplateRegistry::getTemplates(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
          var isArDemo = <?= json_encode($isAr) ?>;
          var sel = document.getElementById('demoPolicySelect');
          var btn = document.getElementById('demoTogglePolicyPreview');
          var box = document.getElementById('demoSelectedPolicyPreview');
          if (!sel || !btn || !box) return;
          function esc(s) {
            return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
          }
          function renderPreview() {
            var t = polTemplates[sel.value] || polTemplates['standard_peer_review'];
            if (!t) return;
            var name = isArDemo ? (t.name_ar || t.name_en) : t.name_en;
            var desc = isArDemo ? (t.description_ar || t.description_en) : t.description_en;
            var rows = Object.keys(t.rules || {}).map(function (rk) {
              var r = t.rules[rk] || {};
              var copy = Object.assign({}, r);
              var en = copy.enabled !== false;
              var sev = copy.severity || 'recommendation';
              delete copy.enabled;
              delete copy.severity;
              return '<tr><td><strong>' + esc(rk) + '</strong></td><td>' + esc(en ? (isArDemo ? 'مفعّلة' : 'Enabled') : (isArDemo ? 'معطّلة' : 'Disabled')) + '</td><td>' + esc(sev) + '</td><td><code>' + esc(JSON.stringify(copy)) + '</code></td></tr>';
            }).join('');
            box.innerHTML = '<div><strong>' + esc(name) + '</strong> (<code>' + esc(t.template_id) + '</code>)</div>'
              + '<div class="rc-ref-sub" style="margin:4px 0 8px 0">' + esc(desc) + '</div>'
              + '<table class="rc-pkp-table" style="font-size:12px"><thead><tr><th>' + (isArDemo ? 'القاعدة' : 'Rule') + '</th><th>' + (isArDemo ? 'الحالة' : 'State') + '</th><th>' + (isArDemo ? 'المستوى' : 'Severity') + '</th><th>' + (isArDemo ? 'الضوابط' : 'Limits') + '</th></tr></thead><tbody>' + rows + '</tbody></table>';
          }
          btn.addEventListener('click', function () {
            var hidden = box.classList.toggle('rc-row-hidden');
            btn.textContent = hidden ? (isArDemo ? 'عرض السياسة المختارة' : 'View Selected Policy') : (isArDemo ? 'إخفاء السياسة' : 'Hide Policy');
            if (!hidden) renderPreview();
          });
          sel.addEventListener('change', function () {
            if (!box.classList.contains('rc-row-hidden')) renderPreview();
          });
        })();
      </script>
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
      $cc = is_array($report['citation_context'] ?? null) ? $report['citation_context'] : [];
      $ccEnabled = $cc !== [] && is_array($cc['summary'] ?? null);
      $ccSum = $ccEnabled ? $cc['summary'] : [];
      $ccOccs = $ccEnabled && is_array($cc['occurrences'] ?? null) ? $cc['occurrences'] : [];
      $ccUnsupported = $ccEnabled && is_array($cc['unsupported_claims'] ?? null) ? $cc['unsupported_claims'] : [];
      $ccConcAlerts = $ccEnabled && is_array($cc['repeated_and_concentrated']['alerts'] ?? null) ? $cc['repeated_and_concentrated']['alerts'] : [];
      $ccIssuesCount = (int) ($ccSum['potentially_unrelated_count'] ?? 0) + count($ccUnsupported) + count($ccConcAlerts);
      $sa = is_array($report['statistical_audit'] ?? null) ? $report['statistical_audit'] : [];
      $saEnabled = !empty($sa['enabled']);
      $saSum = $saEnabled && is_array($sa['summary'] ?? null) ? $sa['summary'] : [];
      $saFindings = $saEnabled && is_array($sa['findings'] ?? null) ? $sa['findings'] : [];
      $saIssuesCount = (int) ($saSum['deficiencies_count'] ?? 0) + (int) ($saSum['recommendations_count'] ?? 0);
      $ec = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
      $ecEnabled = !empty($ec['enabled']);
      $ecSum = $ecEnabled && is_array($ec['summary'] ?? null) ? $ec['summary'] : [];
      $ecFindings = $ecEnabled && is_array($ec['findings'] ?? null) ? $ec['findings'] : [];
      $ecDecls = $ecEnabled && is_array($ec['declarations'] ?? null) ? $ec['declarations'] : [];
      $ecIssuesCount = (int) ($ecSum['verification_required_count'] ?? 0) + (int) ($ecSum['advisory_count'] ?? 0);
      $ii = is_array($report['image_integrity'] ?? null) ? $report['image_integrity'] : [];
      $iiEnabled = !empty($ii['enabled']);
      $iiSum = $iiEnabled && is_array($ii['summary'] ?? null) ? $ii['summary'] : [];
      $iiFindings = $iiEnabled && is_array($ii['findings'] ?? null) ? $ii['findings'] : [];
      $iiImages = $iiEnabled && is_array($ii['images'] ?? null) ? $ii['images'] : [];
      $iiAlertCount = (int) ($iiSum['exact_duplicates_count'] ?? 0) + (int) ($iiSum['potential_duplicates_count'] ?? 0);
      $ac = is_array($report['abstract_consistency'] ?? null) ? $report['abstract_consistency'] : [];
      $acEnabled = !empty($ac['enabled']);
      $acSum = $acEnabled && is_array($ac['summary'] ?? null) ? $ac['summary'] : [];
      $acFindings = $acEnabled && is_array($ac['findings'] ?? null) ? $ac['findings'] : [];
      $acAlertCount = (int) ($acSum['major_discrepancies_count'] ?? 0) + (int) ($acSum['verification_needed_count'] ?? 0);
      $ms = is_array($report['manuscript_structure'] ?? null) ? $report['manuscript_structure'] : [];
      $msEnabled = !empty($ms['enabled']);
      $msSum = $msEnabled && is_array($ms['summary'] ?? null) ? $ms['summary'] : [];
      $msFindings = $msEnabled && is_array($ms['findings'] ?? null) ? $ms['findings'] : [];
      $msOutline = $msEnabled && is_array($ms['outline'] ?? null) ? $ms['outline'] : [];
      $msDefCount = (int) ($msSum['deficiencies_count'] ?? 0);
      $tr = is_array($report['text_reuse'] ?? null) ? $report['text_reuse'] : [];
      $trEnabled = !empty($tr['enabled']);
      $trSum = $trEnabled && is_array($tr['summary'] ?? null) ? $tr['summary'] : [];
      $trFindings = $trEnabled && is_array($tr['findings'] ?? null) ? $tr['findings'] : [];
      $trRevCount = (int) ($trSum['review_recommended_count'] ?? 0);
      $anom = is_array($report['bibliographic_anomalies'] ?? null) ? $report['bibliographic_anomalies'] : [];
      $anomEnabled = !empty($anom['enabled']);
      $anomSum = $anomEnabled && is_array($anom['summary'] ?? null) ? $anom['summary'] : [];
      $anomFindings = $anomEnabled && is_array($anom['findings'] ?? null) ? $anom['findings'] : [];
      $anomRevCount = (int) ($anomSum['review_needed_count'] ?? 0);
      $ep = is_array($report['editorial_policy'] ?? null) ? $report['editorial_policy'] : [];
      $epEnabled = !empty($ep['enabled']);
      $epSum = $epEnabled && is_array($ep['summary'] ?? null) ? $ep['summary'] : [];
      $epMeta = $epEnabled && is_array($ep['policy_meta'] ?? null) ? $ep['policy_meta'] : [];
      $epRules = $epEnabled && is_array($ep['rules_evaluated'] ?? null) ? $ep['rules_evaluated'] : [];
      $epFailedCount = (int) ($epSum['failed_count'] ?? 0);
      $epAlertCount = (int) ($epSum['blocking_count'] ?? 0) + (int) ($epSum['warnings_count'] ?? 0);
      $revComp = is_array($report['revision_comparison'] ?? null) ? $report['revision_comparison'] : [];
      $revEnabled = !empty($revComp['enabled']);
      $revSum = $revEnabled && is_array($revComp['summary'] ?? null) ? $revComp['summary'] : [];
      $revChanges = (int) ($revSum['references_added_count'] ?? 0) + (int) ($revSum['references_removed_count'] ?? 0) + (int) ($revSum['resolved_issues_count'] ?? 0) + (int) ($revSum['new_issues_count'] ?? 0);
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

    <?php if ($crEnabled || $ccEnabled || $saEnabled || $ecEnabled || $iiEnabled || $acEnabled || $msEnabled || $trEnabled || $anomEnabled): ?>
      <div class="rc-view-switcher">
        <button type="button" class="rc-view-btn is-active" data-demo-view="references">
          <span><?= $isAr ? 'المصادر والمراجع' : 'References & Citations' ?></span>
          <span class="rc-view-btn__count"><?= count($refs) ?></span>
        </button>
        <?php if ($ccEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="context">
            <span><?= $isAr ? 'سياق الاستشهادات' : 'Citation Context' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($ccSum['total_occurrences'] ?? 0) ?></span>
            <?php if ($ccIssuesCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $ccIssuesCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($crEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="elements">
            <span><?= $isAr ? 'الإشارة لعناصر المتن (الجداول والأشكال)' : 'In-Text Elements (Tables & Figures)' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($crSum['total_elements'] ?? 0) ?></span>
            <?php if ($crIssuesCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $crIssuesCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($saEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="statistics">
            <span><?= $isAr ? 'التدقيق الإحصائي' : 'Statistical Audit' ?></span>
            <span class="rc-view-btn__count"><?= $saIssuesCount ?></span>
            <?php if ((int) ($saSum['deficiencies_count'] ?? 0) > 0): ?>
              <span class="rc-view-btn__warn"><?= (int) ($saSum['deficiencies_count'] ?? 0) ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($ecEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="ethics">
            <span><?= $isAr ? 'الأخلاقيات والامتثال' : 'Ethics & Compliance' ?></span>
            <span class="rc-view-btn__count"><?= $ecIssuesCount ?></span>
            <?php if ((int) ($ecSum['verification_required_count'] ?? 0) > 0): ?>
              <span class="rc-view-btn__warn"><?= (int) ($ecSum['verification_required_count'] ?? 0) ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($iiEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="images">
            <span><?= $isAr ? 'سلامة الصور' : 'Image Integrity' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($iiSum['images_analyzed'] ?? 0) ?></span>
            <?php if ($iiAlertCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $iiAlertCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($acEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="abstract">
            <span><?= $isAr ? 'اتساق المستخلص' : 'Abstract Consistency' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($acSum['total_findings_count'] ?? 0) ?></span>
            <?php if ($acAlertCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $acAlertCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($msEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="structure">
            <span><?= $isAr ? 'بنية المخطوطة' : 'Manuscript Structure' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($msSum['issues_count'] ?? 0) ?></span>
            <?php if ($msDefCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $msDefCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($trEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="reuse">
            <span><?= $isAr ? 'التشابه الداخلي والتكرار' : 'Internal Similarity' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($trSum['total_findings_count'] ?? 0) ?></span>
            <?php if ($trRevCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $trRevCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($anomEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="anomalies">
            <span><?= $isAr ? 'مؤشرات الشذوذ الببليوغرافي' : 'Bibliographic Anomalies' ?></span>
            <span class="rc-view-btn__count"><?= (int) ($anomSum['total_anomalies_count'] ?? 0) ?></span>
            <?php if ($anomRevCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $anomRevCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($epEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="policy">
            <span><?= $isAr ? 'سياسة المجلة' : 'Journal Policy' ?></span>
            <span class="rc-view-btn__count"><?= $epFailedCount ?></span>
            <?php if ($epAlertCount > 0): ?>
              <span class="rc-view-btn__warn"><?= $epAlertCount ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
        <?php if ($revEnabled): ?>
          <button type="button" class="rc-view-btn" data-demo-view="revisions">
            <span><?= $isAr ? 'مقارنة النسخ والمراجعة' : 'Revision Comparison' ?></span>
            <span class="rc-view-btn__count"><?= $revChanges ?></span>
            <?php if ((int) ($revSum['new_issues_count'] ?? 0) > 0): ?>
              <span class="rc-view-btn__warn"><?= (int) $revSum['new_issues_count'] ?></span>
            <?php endif; ?>
          </button>
        <?php endif; ?>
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
                        <?php $safeMatchedUrl = SecurityGuard::sanitizeHttpUrl((string) ($matched['url'] ?? '')); ?>
                        <?php if ($safeMatchedUrl !== ''): ?>
                          <a href="<?= $esc($safeMatchedUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($matched['title']) ?></a>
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
                  <?php if (!empty($ver['field_comparison']) && is_array($ver['field_comparison'])): ?>
                    <div class="rc-detail-block" style="grid-column:1 / -1">
                      <div class="rc-detail-block__title"><?= $isAr ? 'مقارنة الحقول الببليوغرافية (8 حقول)' : 'Field-Level Comparison (8 Fields)' ?></div>
                      <table class="rc-pkp-table" style="font-size:11.5px;margin-top:4px">
                        <thead><tr><th><?= $isAr ? 'الحقل' : 'Field' ?></th><th><?= $isAr ? 'المخطوطة' : 'Manuscript' ?></th><th><?= $isAr ? 'المصدر الرسمي' : 'Official Source' ?></th><th><?= $isAr ? 'الحالة / الثقة' : 'Status / Confidence' ?></th></tr></thead>
                        <tbody>
                          <?php foreach (['title', 'authors', 'year', 'journal', 'volume', 'issue', 'pages', 'doi'] as $fk):
                              if (!isset($ver['field_comparison'][$fk])) continue;
                              $fc = $ver['field_comparison'][$fk];
                          ?>
                            <tr>
                              <td><strong><?= $esc($fk) ?></strong></td>
                              <td><?= $esc($fc['parsed'] ?? '—') ?></td>
                              <td><?= $esc($fc['official'] ?? '—') ?></td>
                              <td><?= $esc($fc['status'] ?? '') ?> (<?= (int) round(((float) ($fc['confidence'] ?? 0)) * 100) ?>%)</td>
                            </tr>
                          <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($ver['suggested_correction']['has_suggestion'])): ?>
                    <div class="rc-detail-block" style="grid-column:1 / -1">
                      <div class="rc-detail-block__title"><?= $isAr ? 'تصحيح مقترح (يتطلب موافقة المحرر):' : 'Suggested Correction (Requires Editorial Approval):' ?></div>
                      <div class="rc-ref-sub"><strong><?= $isAr ? 'قبل (الأصل):' : 'Before:' ?></strong> <?= $esc($ver['suggested_correction']['before'] ?? '') ?></div>
                      <div class="rc-ref-sub" style="margin-top:4px;color:#006e51"><strong><?= $isAr ? 'بعد (المقترح):' : 'After:' ?></strong> <?= $esc($ver['suggested_correction']['after'] ?? '') ?></div>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($ver['verification_provenance']['providers_queried'])): ?>
                    <div class="rc-detail-block" style="grid-column:1 / -1">
                      <div class="rc-detail-block__title"><?= $isAr ? 'مصادر التحقق والموثوقية:' : 'Verification Provenance:' ?> (<?= (int) round(((float) ($ver['source_reliability_weight'] ?? 0)) * 100) ?>%)</div>
                      <div class="rc-ref-sub">
                        <?php
                        $pNotes = array_map(static fn(array $p): string => ($p['source'] ?? '') . ' [' . ($p['outcome'] ?? '') . ', HTTP ' . ($p['http_status'] ?? 0) . ']', $ver['verification_provenance']['providers_queried']);
                        echo $esc(implode(' · ', $pNotes));
                        ?>
                      </div>
                    </div>
                  <?php endif; ?>
                </div>
                <div class="rc-detail-links">
                  <?php if (!empty($r['doi'])): ?><a href="https://doi.org/<?= $esc(rawurlencode((string) $r['doi'])) ?>" target="_blank" rel="noopener noreferrer">DOI: <?= $esc($r['doi']) ?></a><?php endif; ?>
                  <?php if (($gsUrl = SecurityGuard::sanitizeHttpUrl((string) ($ver['google_scholar_url'] ?? ''))) !== ''): ?><a href="<?= $esc($gsUrl) ?>" target="_blank" rel="noopener noreferrer">Google Scholar</a><?php endif; ?>
                  <?php if (($crUrl = SecurityGuard::sanitizeHttpUrl((string) ($ver['crossref_search_url'] ?? ''))) !== ''): ?><a href="<?= $esc($crUrl) ?>" target="_blank" rel="noopener noreferrer">Crossref</a><?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <?php if ($ccEnabled): ?>
      <div id="demoContextSection" class="rc-row-hidden">
        <div class="rc-alert-box" style="margin-bottom:12px">
          <?= $isAr ? 'تمييز علمي مهم: التوافق الموضوعي يقيس تقارب الموضوع فقط ولا يثبت أن المرجع يؤيد أو يناقض الادعاء علمياً دون فحص النص الكامل.' : 'Epistemic Note: Topical alignment measures subject similarity from metadata only; it does NOT establish whether a reference empirically supports or contradicts the claim.' ?>
        </div>
        <div class="rc-pkp-summary">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'مواضع الاستشهاد' : 'Occurrences' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ccSum['total_occurrences'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span><?= $isAr ? 'متوافق موضوعياً' : 'Aligned' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ccSum['topically_aligned_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'غير مرتبط' : 'Unrelated' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ccSum['potentially_unrelated_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-uncited"></span><?= $isAr ? 'ادعاءات بلا توثيق' : 'Unsupported Claims' ?></div>
            <div class="rc-pkp-summary__value"><?= count($ccUnsupported) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'تنبيهات التركيز' : 'Concentration' ?></div>
            <div class="rc-pkp-summary__value"><?= count($ccConcAlerts) ?></div>
          </div>
        </div>
        <?php if ($ccUnsupported !== []): ?>
          <div class="rc-alert-box rc-alert-warn">
            <h4><?= $isAr ? 'ادعاءات علمية مهمة ظهرت دون مراجع داعمة' : 'Important scientific claims without supporting references' ?> (<?= count($ccUnsupported) ?>)</h4>
            <ul><?php foreach ($ccUnsupported as $uc): ?><li><strong>[<?= $esc($uc['claim_type'] ?? '') ?>]</strong> <?= $esc($uc['sentence_text'] ?? '') ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
        <?php if ($ccConcAlerts !== []): ?>
          <div class="rc-alert-box rc-alert-warn">
            <h4><?= $isAr ? 'تنبيهات التكرار المفرط وتركيز الاستشهادات' : 'Excessive repetition & concentration alerts' ?> (<?= count($ccConcAlerts) ?>)</h4>
            <ul><?php foreach ($ccConcAlerts as $al): ?><li><strong><?= $esc($al['code'] ?? '') ?></strong>: <?= $esc($al['detail'] ?? '') ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
        <section class="rc-panel">
          <div class="rc-table-wrap">
            <table class="rc-pkp-table">
              <thead>
                <tr>
                  <th style="width:125px"><?= $isAr ? 'الإشارة' : 'Citation' ?></th>
                  <th><?= $isAr ? 'الجملة والفقرة المحيطة' : 'Sentence & Context' ?></th>
                  <th class="rc-col-el-loc"><?= $isAr ? 'المرجع' : 'Target' ?></th>
                  <th class="rc-col-status"><?= $isAr ? 'الارتباط الموضوعي' : 'Topical Relevance' ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($ccOccs as $occ):
                    $tr = $occ['topical_relevance'] ?? [];
                    $ev = $occ['evidential_assessment'] ?? [];
                    $st = (string) ($occ['aggregate_topical_status'] ?? ($tr['status'] ?? 'insufficient_metadata'));
                    $bCls = match ($st) {
                        'topically_aligned' => 'rc-badge-verified',
                        'weakly_related' => 'rc-badge-partial_match',
                        'potentially_unrelated' => 'rc-badge-suspicious',
                        default => 'rc-badge-unverified',
                    };
                    $targets = !empty($occ['target_reference_numbers'])
                        ? implode(', ', array_map(static fn($n): string => '#' . $n, $occ['target_reference_numbers']))
                        : ($isAr ? 'يتيم' : 'Orphan');
                ?>
                  <tr class="rc-row <?= $st === 'potentially_unrelated' ? 'rc-row-suspicious' : '' ?>">
                    <td><strong><?= $esc($occ['citation_marker'] ?? '') ?></strong><div class="rc-ref-sub"><?= $esc($occ['citation_format'] ?? '') ?> &middot; <?= $esc($occ['location'] ?? 'body') ?></div></td>
                    <td>
                      <div class="rc-ref-text"><?= $esc($occ['sentence_text'] ?? '') ?></div>
                      <div class="rc-ref-sub"><?= $esc($occ['claim']['claim_type'] ?? '') ?> &middot; <?= $esc($tr['evidence_notes'] ?? '') ?></div>
                      <div class="rc-ref-sub"><?= $esc($ev['epistemic_note'] ?? '') ?></div>
                    </td>
                    <td><?= $esc($targets) ?></td>
                    <td><span class="rc-badge <?= $bCls ?>"><?= $esc($st) ?></span><div class="rc-ref-sub"><?= (int) round(((float) ($tr['score'] ?? 0.0)) * 100) ?>% &middot; <?= $esc($tr['confidence'] ?? 'low') ?></div></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    <?php endif; ?>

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

        <?php $crFindingsDemo = is_array($cr['findings'] ?? null) ? $cr['findings'] : []; if ($crFindingsDemo !== []): ?>
          <section class="rc-panel" style="margin-bottom:12px">
            <div class="rc-pkp-tabs-bar"><strong style="color:#002C40"><?= $isAr ? 'نتائج تدقيق العناصر العلمية المدعومة بالأدلة والموضع' : 'Evidence-Based Scientific Elements Audit Findings' ?> (<?= count($crFindingsDemo) ?>)</strong></div>
            <div class="rc-table-wrap">
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'الخطورة والرمز' : 'Severity & Code' ?></th><th style="width:175px"><?= $isAr ? 'الفئة والموضع' : 'Type & Location' ?></th><th><?= $isAr ? 'الملاحظة والدليل' : 'Finding & Evidence' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($crFindingsDemo as $crf):
                      $sev = (string) ($crf['severity'] ?? 'advisory');
                      $loc = is_array($crf['location'] ?? null) ? $crf['location'] : [];
                      $locTxt = ($loc['section'] ?? 'body') . (isset($loc['paragraph_index']) ? (' (P' . (((int) $loc['paragraph_index']) + 1) . ')') : '');
                  ?>
                    <tr class="rc-row <?= $sev === 'deficiency' ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $sev === 'deficiency' ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($sev) ?></span><div class="rc-ref-sub"><?= $esc($crf['code'] ?? '') ?></div></td>
                      <td class="rc-ref-sub"><strong><?= $esc($elementTypeLabels[$crf['element_type'] ?? ''] ?? '') ?></strong><br><?= $esc($locTxt) ?></td>
                      <td><div class="rc-ref-text"><?= $esc($isAr ? ($crf['message_ar'] ?? $crf['message_en'] ?? '') : ($crf['message_en'] ?? '')) ?></div><?php if (!empty($crf['evidence'])): ?><div class="rc-ref-sub"><?= $esc($crf['evidence']) ?></div><?php endif; ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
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

    <?php if ($ecEnabled): ?>
      <div class="rc-row-hidden" id="demoEthicsSection">
        <div class="rc-alert-box" style="margin-bottom:12px">
          <div><strong><?= $isAr ? 'سياسة المجلة:' : 'Policy:' ?></strong> <?= $esc($isAr ? ($ec['policy_label_ar'] ?? '') : ($ec['policy_label_en'] ?? '')) ?> &middot; <strong><?= $isAr ? 'التخصص:' : 'Discipline:' ?></strong> <?= $esc($isAr ? ($ec['discipline_label_ar'] ?? '') : ($ec['discipline_label_en'] ?? '')) ?></div>
          <div class="rc-ref-sub" style="margin-top:4px"><?= $esc($isAr ? ($ec['editorial_disclaimer_ar'] ?? '') : ($ec['editorial_disclaimer_en'] ?? '')) ?></div>
        </div>
        <div class="rc-pkp-summary" style="margin-bottom:12px">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'مؤشر الامتثال' : 'Compliance Score' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['compliance_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'تحقق مطلوب' : 'Verification Required' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['verification_required_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'توصيات إرشادية' : 'Advisories' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['advisory_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span><?= $isAr ? 'تعارضات الأقسام' : 'Conflicts' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['conflicts_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel" style="margin-bottom:12px">
          <div class="rc-table-wrap">
            <?php if ($ecFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد ثغرات واضحة أو تعارضات بين الأقسام.' : 'No missing declarations or cross-section conflicts detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'التصنيف' : 'Severity' ?></th><th class="rc-col-el-type"><?= $isAr ? 'الفئة' : 'Category' ?></th><th><?= $isAr ? 'الملاحظة واستفسار المؤلف' : 'Finding & Suggested Author Query' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($ecFindings as $ef):
                      $isVerif = ($ef['severity'] ?? '') === 'verification_required';
                      $qry = $isAr ? ($ef['suggested_query_ar'] ?? $ef['suggested_query_en'] ?? '') : ($ef['suggested_query_en'] ?? '');
                  ?>
                    <tr class="rc-row <?= $isVerif ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $isVerif ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($isVerif ? ($isAr ? 'تحقق مطلوب' : 'Verification') : ($isAr ? 'إرشادي' : 'Advisory')) ?></span></td>
                      <td><span class="rc-badge rc-badge-el-type"><?= $esc($ef['category'] ?? '') ?></span></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($ef['message_ar'] ?? $ef['message_en'] ?? '') : ($ef['message_en'] ?? '')) ?></div>
                        <?php if ($qry !== ''): ?><div class="rc-match-note"><strong><?= $isAr ? 'استفسار المؤلف:' : 'Author Query:' ?></strong> <?= $esc($qry) ?></div><?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
        <section class="rc-panel">
          <div class="rc-table-wrap">
            <table class="rc-pkp-table">
              <thead><tr><th><?= $isAr ? 'البند' : 'Declaration Item' ?></th><th><?= $isAr ? 'السياسة' : 'Policy' ?></th><th><?= $isAr ? 'الحالة' : 'Status' ?></th><th><?= $isAr ? 'الدليل' : 'Evidence' ?></th></tr></thead>
              <tbody>
                <?php foreach ($ecDecls as $d): ?>
                  <tr>
                    <td><strong><?= $esc($isAr ? ($d['label_ar'] ?? '') : ($d['label_en'] ?? '')) ?></strong></td>
                    <td><?= $esc($d['policy_requirement'] ?? '') ?></td>
                    <td><span class="rc-badge rc-badge-el-type"><?= $esc($d['status'] ?? '') ?></span></td>
                    <td class="rc-ref-sub"><?= $esc($d['excerpt'] ?? '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($iiEnabled): ?>
      <div class="rc-row-hidden" id="demoImageSection">
        <div class="rc-alert-box" style="margin-bottom:12px"><?= $esc($isAr ? ($ii['editorial_disclaimer_ar'] ?? '') : ($ii['editorial_disclaimer_en'] ?? '')) ?></div>
        <div class="rc-pkp-summary" style="margin-bottom:12px">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'سلامة الصور' : 'Image Score' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['image_integrity_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span><?= $isAr ? 'الصور المفحوصة' : 'Analyzed' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['images_analyzed'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'تطابق تام' : 'Exact Dup' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['exact_duplicates_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'تشابه محتمل' : 'Potential Dup' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['potential_duplicates_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel" style="margin-bottom:12px">
          <div class="rc-table-wrap">
            <?php if ($iiFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد صور مكررة أو تشابهات مريبة.' : 'No image duplications or suspicious overlaps detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'التصنيف' : 'Classification' ?></th><th class="rc-col-el-type"><?= $isAr ? 'الصور' : 'Images' ?></th><th><?= $isAr ? 'الملاحظة والدليل البصري' : 'Finding & Annotated Evidence' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($iiFindings as $iif):
                      $cls = (string) ($iif['classification'] ?? '');
                      $isFlag = ($cls === 'exact_duplication' || $cls === 'potential_duplication');
                  ?>
                    <tr class="rc-row <?= $isFlag ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $isFlag ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($cls) ?></span></td>
                      <td><?= $esc(implode(', ', is_array($iif['image_ids'] ?? null) ? $iif['image_ids'] : [])) ?></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($iif['message_ar'] ?? $iif['message_en'] ?? '') : ($iif['message_en'] ?? '')) ?></div>
                        <?php if (!empty($iif['annotated_evidence_data_uri'])): ?>
                          <div style="margin-top:8px"><img src="<?= $esc($iif['annotated_evidence_data_uri']) ?>" alt="Evidence" style="max-width:520px;border:1px solid #d5d8dc"></div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($saEnabled): ?>
      <div id="demoStatSection" class="rc-row-hidden">
        <div class="rc-alert-box" style="margin-bottom:12px">
          <strong><?= $isAr ? 'التخصص المعتمد:' : 'Applied Discipline Profile:' ?></strong> <?= $esc($isAr ? ($sa['discipline_label_ar'] ?? $sa['discipline'] ?? '') : ($sa['discipline_label_en'] ?? $sa['discipline'] ?? '')) ?>
          <?php if (!empty($sa['tests_identified'])): ?>
            &middot; <strong><?= $isAr ? 'الاختبارات:' : 'Tests:' ?></strong> <?= $esc(implode(', ', $sa['tests_identified'])) ?>
          <?php endif; ?>
        </div>
        <div class="rc-pkp-summary">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'الدقة الإحصائية' : 'Stat Integrity' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($saSum['statistical_integrity_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'نواقص إلزامية' : 'Deficiencies' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($saSum['deficiencies_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'توصيات اختيارية' : 'Recommendations' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($saSum['recommendations_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel">
          <div class="rc-table-wrap">
            <?php if ($saFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد نواقص إحصائية أو تعارضات رقمية.' : 'No statistical reporting deficiencies or numerical inconsistencies detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead>
                  <tr>
                    <th class="rc-col-status"><?= $isAr ? 'التصنيف' : 'Severity' ?></th>
                    <th class="rc-col-el-type"><?= $isAr ? 'الفئة' : 'Category' ?></th>
                    <th><?= $isAr ? 'الملاحظة والأدلة' : 'Finding & Evidence' ?></th>
                    <th class="rc-col-el-loc"><?= $isAr ? 'الموضع' : 'Location' ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($saFindings as $sf):
                      $isDef = ($sf['severity'] ?? '') === 'deficiency';
                      $loc = is_array($sf['location'] ?? null) ? $sf['location'] : [];
                      $locStr = (($loc['section'] ?? 'body') === 'table' && isset($loc['table_index']))
                          ? ('Table #' . $loc['table_index'])
                          : (($loc['section'] ?? 'body') . ' P' . (((int) ($loc['paragraph_index'] ?? 0)) + 1) . ':S' . (((int) ($loc['sentence_index'] ?? 0)) + 1));
                  ?>
                    <tr class="rc-row <?= $isDef ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $isDef ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($isDef ? ($isAr ? 'نقص إلزامي' : 'Deficiency') : ($isAr ? 'توصية' : 'Recommendation')) ?></span></td>
                      <td><span class="rc-badge rc-badge-el-type"><?= $esc($sf['category'] ?? '') ?></span></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($sf['message_ar'] ?? $sf['message_en'] ?? '') : ($sf['message_en'] ?? '')) ?></div>
                        <?php if (!empty($sf['evidence'])): ?><div class="rc-ref-sub"><?= $esc($sf['evidence']) ?></div><?php endif; ?>
                      </td>
                      <td><?= $esc($locStr) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($ecEnabled): ?>
      <div class="rc-row-hidden" id="demoEthicsSection">
        <div class="rc-alert-box" style="margin-bottom:12px">
          <div><strong><?= $isAr ? 'سياسة المجلة:' : 'Policy:' ?></strong> <?= $esc($isAr ? ($ec['policy_label_ar'] ?? '') : ($ec['policy_label_en'] ?? '')) ?> &middot; <strong><?= $isAr ? 'التخصص:' : 'Discipline:' ?></strong> <?= $esc($isAr ? ($ec['discipline_label_ar'] ?? '') : ($ec['discipline_label_en'] ?? '')) ?></div>
          <div class="rc-ref-sub" style="margin-top:4px"><?= $esc($isAr ? ($ec['editorial_disclaimer_ar'] ?? '') : ($ec['editorial_disclaimer_en'] ?? '')) ?></div>
        </div>
        <div class="rc-pkp-summary" style="margin-bottom:12px">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'مؤشر الامتثال' : 'Compliance Score' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['compliance_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'تحقق مطلوب' : 'Verification Required' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['verification_required_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'توصيات إرشادية' : 'Advisories' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['advisory_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span><?= $isAr ? 'تعارضات الأقسام' : 'Conflicts' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($ecSum['conflicts_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel" style="margin-bottom:12px">
          <div class="rc-table-wrap">
            <?php if ($ecFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد ثغرات واضحة أو تعارضات بين الأقسام.' : 'No missing declarations or cross-section conflicts detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'التصنيف' : 'Severity' ?></th><th class="rc-col-el-type"><?= $isAr ? 'الفئة' : 'Category' ?></th><th><?= $isAr ? 'الملاحظة واستفسار المؤلف' : 'Finding & Suggested Author Query' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($ecFindings as $ef):
                      $isVerif = ($ef['severity'] ?? '') === 'verification_required';
                      $qry = $isAr ? ($ef['suggested_query_ar'] ?? $ef['suggested_query_en'] ?? '') : ($ef['suggested_query_en'] ?? '');
                  ?>
                    <tr class="rc-row <?= $isVerif ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $isVerif ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($isVerif ? ($isAr ? 'تحقق مطلوب' : 'Verification') : ($isAr ? 'إرشادي' : 'Advisory')) ?></span></td>
                      <td><span class="rc-badge rc-badge-el-type"><?= $esc($ef['category'] ?? '') ?></span></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($ef['message_ar'] ?? $ef['message_en'] ?? '') : ($ef['message_en'] ?? '')) ?></div>
                        <?php if ($qry !== ''): ?><div class="rc-match-note"><strong><?= $isAr ? 'استفسار المؤلف:' : 'Author Query:' ?></strong> <?= $esc($qry) ?></div><?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
        <section class="rc-panel">
          <div class="rc-table-wrap">
            <table class="rc-pkp-table">
              <thead><tr><th><?= $isAr ? 'البند' : 'Declaration Item' ?></th><th><?= $isAr ? 'السياسة' : 'Policy' ?></th><th><?= $isAr ? 'الحالة' : 'Status' ?></th><th><?= $isAr ? 'الدليل' : 'Evidence' ?></th></tr></thead>
              <tbody>
                <?php foreach ($ecDecls as $d): ?>
                  <tr>
                    <td><strong><?= $esc($isAr ? ($d['label_ar'] ?? '') : ($d['label_en'] ?? '')) ?></strong></td>
                    <td><?= $esc($d['policy_requirement'] ?? '') ?></td>
                    <td><span class="rc-badge rc-badge-el-type"><?= $esc($d['status'] ?? '') ?></span></td>
                    <td class="rc-ref-sub"><?= $esc($d['excerpt'] ?? '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($iiEnabled): ?>
      <div class="rc-row-hidden" id="demoImageSection">
        <div class="rc-alert-box" style="margin-bottom:12px"><?= $esc($isAr ? ($ii['editorial_disclaimer_ar'] ?? '') : ($ii['editorial_disclaimer_en'] ?? '')) ?></div>
        <div class="rc-pkp-summary" style="margin-bottom:12px">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'سلامة الصور' : 'Image Score' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['image_integrity_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span><?= $isAr ? 'الصور المفحوصة' : 'Analyzed' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['images_analyzed'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'تطابق تام' : 'Exact Dup' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['exact_duplicates_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'تشابه محتمل' : 'Potential Dup' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($iiSum['potential_duplicates_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel" style="margin-bottom:12px">
          <div class="rc-table-wrap">
            <?php if ($iiFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد صور مكررة أو تشابهات مريبة.' : 'No image duplications or suspicious overlaps detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'التصنيف' : 'Classification' ?></th><th class="rc-col-el-type"><?= $isAr ? 'الصور' : 'Images' ?></th><th><?= $isAr ? 'الملاحظة والدليل البصري' : 'Finding & Annotated Evidence' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($iiFindings as $iif):
                      $cls = (string) ($iif['classification'] ?? '');
                      $isFlag = ($cls === 'exact_duplication' || $cls === 'potential_duplication');
                  ?>
                    <tr class="rc-row <?= $isFlag ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $isFlag ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($cls) ?></span></td>
                      <td><?= $esc(implode(', ', is_array($iif['image_ids'] ?? null) ? $iif['image_ids'] : [])) ?></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($iif['message_ar'] ?? $iif['message_en'] ?? '') : ($iif['message_en'] ?? '')) ?></div>
                        <?php if (!empty($iif['annotated_evidence_data_uri'])): ?>
                          <div style="margin-top:8px"><img src="<?= $esc($iif['annotated_evidence_data_uri']) ?>" alt="Evidence" style="max-width:520px;border:1px solid #d5d8dc"></div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($acEnabled): ?>
      <div class="rc-row-hidden" id="demoAbstractSection">
        <div class="rc-alert-box" style="margin-bottom:12px">
          <div><strong><?= $isAr ? 'نوع المستخلص:' : 'Abstract Type:' ?></strong> <?= $esc($ac['abstract_type'] ?? 'not_found') ?></div>
          <div class="rc-ref-sub" style="margin-top:4px"><?= $esc($isAr ? ($ac['editorial_disclaimer_ar'] ?? '') : ($ac['editorial_disclaimer_en'] ?? '')) ?></div>
        </div>
        <div class="rc-pkp-summary" style="margin-bottom:12px">
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span><?= $isAr ? 'مؤشر الاتساق' : 'Score' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($acSum['consistency_score'] ?? 100) ?>%</div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span><?= $isAr ? 'تعارضات جوهرية' : 'Major' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($acSum['major_discrepancies_count'] ?? 0) ?></div>
          </div>
          <div class="rc-pkp-summary__item">
            <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span><?= $isAr ? 'تحقق' : 'Verification' ?></div>
            <div class="rc-pkp-summary__value"><?= (int) ($acSum['verification_needed_count'] ?? 0) ?></div>
          </div>
        </div>
        <section class="rc-panel">
          <div class="rc-table-wrap">
            <?php if ($acFindings === []): ?>
              <div class="rc-state-box" style="border:none"><?= $isAr ? 'لم تُرصد تعارضات حقائق أو أرقام بين المستخلص والمتن.' : 'No Abstract vs. Manuscript inconsistencies detected.' ?></div>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'النوع والثقة' : 'Type & Confidence' ?></th><th><?= $isAr ? 'الموضع في المستخلص مقابل المتن' : 'Abstract vs. Manuscript Locations' ?></th><th><?= $isAr ? 'التفاصيل والإجراء المقترح' : 'Details & Suggested Action' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($acFindings as $acf):
                      $sev = (string) ($acf['severity'] ?? '');
                      $aLoc = is_array($acf['abstract_location'] ?? null) ? $acf['abstract_location'] : [];
                      $mLoc = is_array($acf['manuscript_location'] ?? null) ? $acf['manuscript_location'] : [];
                  ?>
                    <tr class="rc-row <?= $sev === 'major_discrepancy' ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $sev === 'major_discrepancy' ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($acf['inconsistency_type'] ?? '') ?></span><div class="rc-ref-sub"><?= $esc($acf['confidence'] ?? '') ?></div></td>
                      <td class="rc-ref-sub"><strong>Abstract:</strong> <?= $esc($aLoc['excerpt'] ?? '—') ?><br><strong>Body (<?= $esc($mLoc['section'] ?? '') ?>):</strong> <?= $esc($mLoc['excerpt'] ?? '—') ?></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($acf['message_ar'] ?? $acf['message_en'] ?? '') : ($acf['message_en'] ?? '')) ?></div>
                        <div class="rc-match-note"><strong><?= $isAr ? 'الإجراء المقترح:' : 'Suggested Action:' ?></strong> <?= $esc($isAr ? ($acf['suggested_action_ar'] ?? $acf['suggested_action_en'] ?? '') : ($acf['suggested_action_en'] ?? '')) ?></div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($msEnabled): ?>
      <div id="demoStructureSection" class="rc-row-hidden">
        <section class="rc-pkp-panel">
          <div style="padding:14px">
            <div class="rc-alert-box" style="margin-bottom:12px">
              <strong><?= $esc($isAr ? ($ms['discipline_label_ar'] ?? $ms['discipline'] ?? '') : ($ms['discipline_label_en'] ?? $ms['discipline'] ?? '')) ?></strong>
              &middot; <code><?= $esc($ms['template'] ?? 'auto_by_discipline') ?></code>
              &middot; <?= $isAr ? 'المستخلص:' : 'Abstract:' ?> <?= $esc($ms['abstract_analysis']['type'] ?? 'not_found') ?> (<?= (int) ($ms['abstract_analysis']['word_count'] ?? 0) ?>w)
              &middot; <?= $isAr ? 'الكلمات المفتاحية:' : 'Keywords:' ?> <?= (int) ($ms['keywords_analysis']['count'] ?? 0) ?>
            </div>
            <?php if ($msFindings === []): ?>
              <p class="rc-empty"><?= $isAr ? 'بنية المخطوطة مكتملة ومتوافقة مع ملف التخصص المحدد.' : 'Manuscript structure is complete and adheres to the configured discipline profile.' ?></p>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'الخطورة والرمز' : 'Severity & Code' ?></th><th style="width:200px"><?= $isAr ? 'القسم / الموضع' : 'Section / Location' ?></th><th><?= $isAr ? 'التفاصيل' : 'Finding Details' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($msFindings as $msf):
                      $sev = (string) ($msf['severity'] ?? 'advisory');
                  ?>
                    <tr class="rc-row <?= $sev === 'deficiency' ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $sev === 'deficiency' ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($sev) ?></span><div class="rc-ref-sub"><?= $esc($msf['code'] ?? '') ?></div></td>
                      <td class="rc-ref-sub"><?= $esc($msf['heading'] ?? '—') ?></td>
                      <td><div class="rc-ref-text"><?= $esc($isAr ? ($msf['message_ar'] ?? $msf['message_en'] ?? '') : ($msf['message_en'] ?? '')) ?></div></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
            <?php if ($msOutline !== []): ?>
              <h3 style="margin:14px 0 6px 0;font-size:14px;color:#002C40"><?= $isAr ? 'المخطط الهيكلي المكتشف' : 'Detected Manuscript Outline' ?></h3>
              <table class="rc-pkp-table">
                <thead><tr><th style="width:55px"><?= $isAr ? 'المستوى' : 'Lvl' ?></th><th><?= $isAr ? 'العنوان' : 'Heading' ?></th><th style="width:170px"><?= $isAr ? 'التصنيف المعياري' : 'Mapped Section(s)' ?></th><th style="width:85px"><?= $isAr ? 'الكلمات' : 'Words' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($msOutline as $ol):
                      $lvl = max(1, (int) ($ol['level'] ?? 1));
                  ?>
                    <tr class="rc-row">
                      <td style="text-align:center"><strong>H<?= $lvl ?></strong></td>
                      <td style="padding-inline-start:<?= 10 + (($lvl - 1) * 14) ?>px"><?= $esc($ol['raw_heading'] ?? '') ?></td>
                      <td class="rc-ref-sub"><?= $esc(implode(', ', is_array($ol['canonical_types'] ?? null) ? $ol['canonical_types'] : [])) ?></td>
                      <td style="text-align:center"><?= (int) ($ol['total_word_count'] ?? 0) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($trEnabled): ?>
      <div id="demoReuseSection" class="rc-row-hidden">
        <section class="rc-pkp-panel">
          <div style="padding:14px">
            <div class="rc-alert-box" style="margin-bottom:12px">
              <div><?= $esc($isAr ? ($tr['editorial_disclaimer_ar'] ?? '') : ($tr['editorial_disclaimer_en'] ?? '')) ?></div>
              <?php if (!empty($tr['version_comparison']['compared'])): ?>
                <div class="rc-ref-sub" style="margin-top:4px"><strong><?= $isAr ? 'مقارنة النسخة:' : 'Version Comparison:' ?></strong> <?= $esc($tr['version_comparison']['version_label'] ?? '') ?> &mdash; <?= $esc(($tr['version_comparison']['document_similarity_pct'] ?? 0) . '%') ?></div>
              <?php endif; ?>
            </div>
            <?php if ($trFindings === []): ?>
              <p class="rc-empty"><?= $isAr ? 'لم تُرصد فقرات مكررة أو تداخلات نصية غير مبررة داخل المخطوطة.' : 'No repeated paragraphs, duplicated methodology, or unusual text repetition detected.' ?></p>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'النسبة والرمز' : 'Sim % & Code' ?></th><th style="width:300px"><?= $isAr ? 'النصوص المتطابقة والموضع' : 'Matched Excerpts & Locations' ?></th><th><?= $isAr ? 'الملاحظة وطرق القياس' : 'Finding & Metrics' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($trFindings as $trf):
                      $sim = is_array($trf['similarity'] ?? null) ? $trf['similarity'] : [];
                      $sev = (string) ($trf['severity'] ?? 'advisory');
                  ?>
                    <tr class="rc-row <?= $sev === 'review_recommended' ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $sev === 'review_recommended' ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc(($sim['overall_similarity_pct'] ?? 0) . '%') ?></span><div class="rc-ref-sub"><?= $esc($trf['code'] ?? '') ?></div></td>
                      <td class="rc-ref-sub"><strong>P<?= ((int) ($trf['source_location']['paragraph_index'] ?? 0)) + 1 ?>:</strong> <?= $esc($trf['source_excerpt'] ?? '') ?><br><strong>P<?= ((int) ($trf['matched_location']['paragraph_index'] ?? 0)) + 1 ?>:</strong> <?= $esc($trf['matched_excerpt'] ?? '') ?></td>
                      <td><div class="rc-ref-text"><?= $esc($isAr ? ($trf['message_ar'] ?? $trf['message_en'] ?? '') : ($trf['message_en'] ?? '')) ?></div><div class="rc-ref-sub">Exact <?= $esc($sim['exact_pct'] ?? 0) ?>% &middot; N-gram <?= $esc($sim['ngram_pct'] ?? 0) ?>% &middot; TF-IDF <?= $esc($sim['tfidf_pct'] ?? 0) ?>% &middot; Jaccard <?= $esc($sim['jaccard_pct'] ?? 0) ?>%</div></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($anomEnabled): ?>
      <div id="demoAnomalySection" class="rc-row-hidden">
        <section class="rc-pkp-panel">
          <div style="padding:14px">
            <div class="rc-alert-box" style="margin-bottom:12px">
              <div><?= $esc($isAr ? ($anom['editorial_disclaimer_ar'] ?? '') : ($anom['editorial_disclaimer_en'] ?? '')) ?></div>
              <div class="rc-ref-sub" style="margin-top:4px">
                Venue HHI: <?= $esc($anom['statistical_indicators']['venue_hhi'] ?? 0) ?> &middot;
                Author HHI: <?= $esc($anom['statistical_indicators']['author_hhi'] ?? 0) ?> &middot;
                Top-3 Venues: <?= $esc(($anom['statistical_indicators']['top3_venue_share_pct'] ?? 0) . '%') ?>
              </div>
            </div>
            <?php if ($anomFindings === []): ?>
              <p class="rc-empty"><?= $isAr ? 'توزيع الاستشهادات والبيانات الببليوغرافية ضمن النطاقات المتوازنة.' : 'Citation and metadata distributions fall within configured thresholds.' ?></p>
            <?php else: ?>
              <table class="rc-pkp-table">
                <thead><tr><th class="rc-col-status"><?= $isAr ? 'الحالة والمؤشر' : 'Severity & Metric' ?></th><th style="width:170px"><?= $isAr ? 'الفئة والمراجع' : 'Category & Refs' ?></th><th><?= $isAr ? 'النتيجة والتفسير والتوصية' : 'Finding, Context & Recommendation' ?></th></tr></thead>
                <tbody>
                  <?php foreach ($anomFindings as $af):
                      $sev = (string) ($af['severity'] ?? 'advisory');
                  ?>
                    <tr class="rc-row <?= $sev === 'review_needed' ? 'rc-row-suspicious' : '' ?>">
                      <td><span class="rc-badge <?= $sev === 'review_needed' ? 'rc-badge-suspicious' : 'rc-badge-partial_match' ?>"><?= $esc($sev) ?></span><div class="rc-ref-sub"><?= $esc($af['code'] ?? '') ?><br><?= $esc(($af['indicator_value'] ?? 0) . ' ' . ($af['unit'] ?? '')) ?></div></td>
                      <td class="rc-ref-sub"><strong><?= $esc($af['category'] ?? '') ?></strong></td>
                      <td>
                        <div class="rc-ref-text"><?= $esc($isAr ? ($af['message_ar'] ?? $af['message_en'] ?? '') : ($af['message_en'] ?? '')) ?></div>
                        <div class="rc-ref-sub"><?= $esc($isAr ? ($af['contextual_explanation_ar'] ?? '') : ($af['contextual_explanation_en'] ?? '')) ?></div>
                        <div class="rc-match-note"><?= $esc($isAr ? ($af['recommendation_ar'] ?? '') : ($af['recommendation_en'] ?? '')) ?></div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($epEnabled): ?>
      <div id="demoPolicySection" class="rc-row-hidden">
        <section class="rc-pkp-panel">
          <div style="padding:14px">
            <div class="rc-alert-box" style="margin-bottom:12px">
              <strong><?= $esc($epMeta['policy_name'] ?? $epMeta['template_id'] ?? '') ?></strong>
              &middot; <?= $isAr ? 'السياق:' : 'Context:' ?> #<?= $esc($epMeta['context_id'] ?? 0) ?>
              &middot; v<?= $esc($epMeta['version_number'] ?? 1) ?>
              &middot; <?= $isAr ? 'الالتزام:' : 'Compliance:' ?> <?= $esc(($epSum['compliance_score'] ?? 100) . '% (' . ($ep['compliance_status'] ?? 'compliant') . ')') ?>
            </div>
            <table class="rc-pkp-table">
              <thead><tr><th class="rc-col-status"><?= $isAr ? 'الحالة' : 'Status' ?></th><th style="width:200px"><?= $isAr ? 'القاعدة' : 'Rule' ?></th><th><?= $isAr ? 'التقييم والإجراء' : 'Assessment & Action' ?></th></tr></thead>
              <tbody>
                <?php foreach ($epRules as $pr):
                    $st = (string) ($pr['status'] ?? 'passed');
                    $sev = (string) ($pr['severity'] ?? 'recommendation');
                ?>
                  <tr class="rc-row <?= $st === 'failed' && $sev === 'blocking' ? 'rc-row-suspicious' : '' ?>">
                    <td><span class="rc-badge <?= $st === 'failed' ? ($sev === 'blocking' ? 'rc-badge-suspicious' : 'rc-badge-partial_match') : 'rc-badge-verified' ?>"><?= $esc($st) ?></span><div class="rc-ref-sub"><?= $esc($sev) ?></div></td>
                    <td><strong><?= $esc($isAr ? ($pr['title_ar'] ?? $pr['title_en'] ?? '') : ($pr['title_en'] ?? '')) ?></strong><div class="rc-ref-sub"><?= $esc($pr['rule_key'] ?? '') ?></div></td>
                    <td>
                      <div class="rc-ref-text"><?= $esc($isAr ? ($pr['message_ar'] ?? $pr['message_en'] ?? '') : ($pr['message_en'] ?? '')) ?></div>
                      <?php if (!empty($pr['suggested_action_en']) || !empty($pr['suggested_action_ar'])): ?>
                        <div class="rc-match-note"><?= $esc($isAr ? ($pr['suggested_action_ar'] ?? '') : ($pr['suggested_action_en'] ?? '')) ?></div>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    <?php endif; ?>

    <?php if ($revEnabled): ?>
      <div id="demoRevisionSection" class="rc-row-hidden">
        <section class="rc-pkp-panel">
          <div style="padding:14px">
            <div class="rc-alert-box" style="margin-bottom:12px">
              <strong><?= $esc($isAr ? ($revComp['verdict_ar'] ?? $revComp['verdict_en'] ?? '') : ($revComp['verdict_en'] ?? '')) ?></strong>
              <div class="rc-ref-sub" style="margin-top:4px">
                <?= $esc(($revComp['versions']['base']['file_name'] ?? 'Base') . ' (' . substr((string) ($revComp['versions']['base']['file_checksum'] ?? ''), 0, 12) . ') -> ' . ($revComp['versions']['revised']['file_name'] ?? 'Revised') . ' (' . substr((string) ($revComp['versions']['revised']['file_checksum'] ?? ''), 0, 12) . ')') ?>
                &middot; Resolved: <?= (int) ($revSum['resolved_issues_count'] ?? 0) ?>
                &middot; New Issues: <?= (int) ($revSum['new_issues_count'] ?? 0) ?>
                &middot; Refs: +<?= (int) ($revSum['references_added_count'] ?? 0) ?> / -<?= (int) ($revSum['references_removed_count'] ?? 0) ?> / ~<?= (int) ($revSum['references_modified_count'] ?? 0) ?>
              </div>
            </div>
            <table class="rc-pkp-table">
              <thead><tr><th class="rc-col-status"><?= $isAr ? 'النوع' : 'Change' ?></th><th style="width:170px"><?= $isAr ? 'النطاق' : 'Scope' ?></th><th><?= $isAr ? 'التفاصيل' : 'Details' ?></th></tr></thead>
              <tbody>
                <?php foreach (($revComp['issues_diff']['resolved_issues'] ?? []) as $ri): ?>
                  <tr class="rc-row"><td><span class="rc-badge rc-badge-verified">resolved</span></td><td class="rc-ref-sub"><?= $esc($ri['module_id'] ?? '') ?></td><td><?= $esc($isAr ? ($ri['message_ar'] ?? $ri['message_en'] ?? '') : ($ri['message_en'] ?? '')) ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (($revComp['issues_diff']['new_issues'] ?? []) as $ni): ?>
                  <tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">new issue</span></td><td class="rc-ref-sub"><?= $esc($ni['module_id'] ?? '') ?></td><td><?= $esc($isAr ? ($ni['message_ar'] ?? $ni['message_en'] ?? '') : ($ni['message_en'] ?? '')) ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (($revComp['references_diff']['added'] ?? []) as $ra): ?>
                  <tr class="rc-row"><td><span class="rc-badge rc-badge-verified">ref added</span></td><td class="rc-ref-sub">#<?= $esc($ra['revised_index'] ?? '') ?></td><td><?= $esc($ra['raw_text'] ?? '') ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (($revComp['references_diff']['removed'] ?? []) as $rr): ?>
                  <tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">ref removed</span></td><td class="rc-ref-sub">#<?= $esc($rr['base_index'] ?? '') ?></td><td><?= $esc($rr['raw_text'] ?? '') ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (($revComp['declarations_diff']['changed'] ?? []) as $dc): ?>
                  <tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">declaration</span></td><td class="rc-ref-sub"><?= $esc($dc['declaration'] ?? '') ?></td><td><?= $esc(($dc['before_status'] ?? '') . ' -> ' . ($dc['after_status'] ?? '')) ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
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
        var ctxSection = document.getElementById('demoContextSection');
        var statSection = document.getElementById('demoStatSection');
        var ethicsSection = document.getElementById('demoEthicsSection');
        var imageSection = document.getElementById('demoImageSection');
        var abstractSection = document.getElementById('demoAbstractSection');
        var structureSection = document.getElementById('demoStructureSection');
        var reuseSection = document.getElementById('demoReuseSection');
        var anomalySection = document.getElementById('demoAnomalySection');
        var policySection = document.getElementById('demoPolicySection');
        var revisionSection = document.getElementById('demoRevisionSection');
        var orphansBox = document.getElementById('demoOrphansBox');
        document.querySelectorAll('[data-demo-view]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var view = btn.getAttribute('data-demo-view');
            document.querySelectorAll('[data-demo-view]').forEach(function (b) { b.classList.remove('is-active'); });
            btn.classList.add('is-active');
            if (refsSection) refsSection.classList.toggle('rc-row-hidden', view !== 'references');
            if (orphansBox) orphansBox.classList.toggle('rc-row-hidden', view !== 'references');
            if (elSection) elSection.classList.toggle('rc-row-hidden', view !== 'elements');
            if (ctxSection) ctxSection.classList.toggle('rc-row-hidden', view !== 'context');
            if (statSection) statSection.classList.toggle('rc-row-hidden', view !== 'statistics');
            if (ethicsSection) ethicsSection.classList.toggle('rc-row-hidden', view !== 'ethics');
            if (imageSection) imageSection.classList.toggle('rc-row-hidden', view !== 'images');
            if (abstractSection) abstractSection.classList.toggle('rc-row-hidden', view !== 'abstract');
            if (structureSection) structureSection.classList.toggle('rc-row-hidden', view !== 'structure');
            if (reuseSection) reuseSection.classList.toggle('rc-row-hidden', view !== 'reuse');
            if (anomalySection) anomalySection.classList.toggle('rc-row-hidden', view !== 'anomalies');
            if (policySection) policySection.classList.toggle('rc-row-hidden', view !== 'policy');
            if (revisionSection) revisionSection.classList.toggle('rc-row-hidden', view !== 'revisions');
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
