<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker;

use APP\core\Application;
use APP\plugins\generic\referenceChecker\classes\ApiController;
use APP\plugins\generic\referenceChecker\classes\form\ReferenceCheckerSettingsForm;
use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use APP\template\TemplateManager;
use PKP\core\JSONMessage;
use PKP\core\PKPBaseController;
use PKP\facades\Locale;
use PKP\handler\APIHandler;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;

class ReferenceCheckerPlugin extends GenericPlugin
{
    public const DEFAULT_VERIFIED_THRESHOLD = 78;
    public const DEFAULT_PARTIAL_THRESHOLD = 52;

    /**
     * Registers a fallback PSR-4 autoloader for plugin classes & services.
     */
    private static bool $autoloaderRegistered = false;

    public function __construct()
    {
        $this->registerAutoloader();
    }

    private function registerAutoloader(): void
    {
        if (self::$autoloaderRegistered) {
            return;
        }
        self::$autoloaderRegistered = true;

        $baseDir = __DIR__ . DIRECTORY_SEPARATOR;
        spl_autoload_register(static function (string $class) use ($baseDir): void {
            $prefix = 'APP\\plugins\\generic\\referenceChecker\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    public function register($category, $path, $mainContextId = null)
    {
        $this->registerAutoloader();
        $success = parent::register($category, $path, $mainContextId);

        if ($success && $this->getEnabled($mainContextId)) {
            Hook::add('APIHandler::endpoints::submissions', [$this, 'registerApiEndpoints']);
            Hook::add('TemplateManager::display', [$this, 'onTemplateDisplay']);
        }

        return $success;
    }

    public function getDisplayName()
    {
        return __('plugins.generic.referenceChecker.displayName');
    }

    public function getDescription()
    {
        return __('plugins.generic.referenceChecker.description');
    }

    public function getInstallMigration()
    {
        $this->registerAutoloader();
        return new ReferenceCheckerMigration();
    }

    public function getActions($request, $verb)
    {
        $router = $request->getRouter();
        return array_merge(
            $this->getEnabled() ? [
                new LinkAction(
                    'settings',
                    new AjaxModal(
                        $router->url(
                            $request,
                            null,
                            null,
                            'manage',
                            null,
                            [
                                'verb' => 'settings',
                                'plugin' => $this->getName(),
                                'category' => 'generic',
                            ]
                        ),
                        $this->getDisplayName()
                    ),
                    __('manager.plugins.settings'),
                    null
                ),
            ] : [],
            parent::getActions($request, $verb)
        );
    }

    public function manage($args, $request)
    {
        if ($request->getUserVar('verb') === 'settings') {
            $context = $request->getContext();
            $contextId = $context ? (int) $context->getId() : 0;
            $form = new ReferenceCheckerSettingsForm($this, $contextId);

            if ($request->getUserVar('save')) {
                $form->readInputData();
                if ($form->validate()) {
                    $form->execute();
                    return new JSONMessage(true);
                }
            } else {
                $form->initData();
            }

            return new JSONMessage(true, $form->fetch($request));
        }

        return parent::manage($args, $request);
    }

    /**
     * Registers custom REST endpoints under /{context}/api/v1/submissions/{submissionId}/reference-checker*
     */
    public function registerApiEndpoints(string $hookName, PKPBaseController $apiController, APIHandler $apiHandler): bool
    {
        if (!$apiController instanceof \PKP\API\v1\submissions\PKPSubmissionController) {
            return Hook::CONTINUE;
        }

        $controller = new ApiController($this);
        $controller->registerRoutes($apiHandler);
        return Hook::CONTINUE;
    }

    /**
     * Enqueues the Editorial Workflow UI script/styles and runtime config on OJS 3.5 backend pages.
     *
     * @param array<int, mixed> $args
     */
    public function onTemplateDisplay(string $hookName, array $args): bool
    {
        $templateMgr = $args[0] ?? null;
        if (!$templateMgr instanceof TemplateManager) {
            return Hook::CONTINUE;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return Hook::CONTINUE;
        }

        // Only inject on authenticated backend pages
        $user = $request->getUser();
        if (!$user) {
            return Hook::CONTINUE;
        }

        $template = (string) ($args[1] ?? '');
        // Skip unrelated public frontend pages
        if ($template !== '' && str_starts_with($template, 'frontend/')) {
            return Hook::CONTINUE;
        }

        $baseUrl = rtrim((string) $request->getBaseUrl(), '/');
        $pluginUrl = $baseUrl . '/' . ltrim($this->getPluginPath(), '/');
        $apiBase = rtrim((string) $request->getDispatcher()->url($request, Application::ROUTE_API, $context->getPath(), 'submissions'), '/');

        $locale = (string) Locale::getLocale();
        $isRtl = str_starts_with(strtolower($locale), 'ar') || str_starts_with(strtolower($locale), 'fa') || str_starts_with(strtolower($locale), 'he');
        $session = $request->getSession();
        $csrfToken = $session ? (string) $session->token() : '';

        $pluginOptions = $this->getPluginOptions((int) $context->getId());
        $config = [
            'apiBaseUrl' => $apiBase,
            'locale' => $locale,
            'isRtl' => $isRtl,
            'csrfToken' => $csrfToken,
            'defaultCrossRefTypes' => $pluginOptions['cross_ref_types'],
            'labels' => $this->buildUiLabels($isRtl),
        ];

        $configJson = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $templateMgr->addJavaScript(
            'referenceCheckerConfig',
            'window.ojsReferenceCheckerConfig = ' . $configJson . ';',
            [
                'inline' => true,
                'contexts' => ['backend'],
                'priority' => TemplateManager::STYLE_SEQUENCE_NORMAL,
            ]
        );

        $templateMgr->addStyleSheet(
            'referenceCheckerWorkflowCss',
            $pluginUrl . '/css/referenceCheckerWorkflow.css?v=1.2.0',
            [
                'contexts' => ['backend'],
                'priority' => TemplateManager::STYLE_SEQUENCE_NORMAL,
            ]
        );

        $templateMgr->addJavaScript(
            'referenceCheckerWorkflowJs',
            $pluginUrl . '/js/referenceCheckerWorkflow.js?v=1.2.0',
            [
                'contexts' => ['backend'],
                'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
            ]
        );

        return Hook::CONTINUE;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPluginOptions(int $contextId): array
    {
        $contactEmail = trim((string) ($this->getSetting($contextId, 'contactEmail') ?? ''));
        if ($contactEmail === '') {
            $request = Application::get()->getRequest();
            $context = $request->getContext();
            $contactEmail = $context ? (string) ($context->getData('contactEmail') ?? '') : '';
        }
        if ($contactEmail === '') {
            $contactEmail = 'editor@journal.org';
        }

        $verifiedPct = (int) ($this->getSetting($contextId, 'verifiedThreshold') ?? self::DEFAULT_VERIFIED_THRESHOLD);
        $partialPct = (int) ($this->getSetting($contextId, 'partialThreshold') ?? self::DEFAULT_PARTIAL_THRESHOLD);
        $verifiedPct = max(40, min(98, $verifiedPct));
        $partialPct = max(20, min($verifiedPct - 5, $partialPct));

        $crossRefTypes = [];
        $settingMap = [
            'checkTables' => 'tables',
            'checkFigures' => 'figures',
            'checkImages' => 'images',
            'checkEquations' => 'equations',
            'checkAppendices' => 'appendices',
            'checkAlgorithms' => 'algorithms',
        ];
        foreach ($settingMap as $settingKey => $typeKey) {
            if ($this->getBoolSetting($contextId, $settingKey, true)) {
                $crossRefTypes[] = $typeKey;
            }
        }

        return [
            'contact_email' => $contactEmail,
            'verified_threshold' => $verifiedPct / 100.0,
            'partial_threshold' => $partialPct / 100.0,
            'enable_crossref' => $this->getBoolSetting($contextId, 'enableCrossref', true),
            'enable_openalex' => $this->getBoolSetting($contextId, 'enableOpenAlex', true),
            'enable_semantic_scholar' => $this->getBoolSetting($contextId, 'enableSemanticScholar', true),
            'enable_google_books' => $this->getBoolSetting($contextId, 'enableGoogleBooks', true),
            'enable_datacite' => $this->getBoolSetting($contextId, 'enableDataCite', true),
            'enable_europe_pmc' => $this->getBoolSetting($contextId, 'enableEuropePmc', true),
            'enable_doaj' => $this->getBoolSetting($contextId, 'enableDoaj', true),
            'enable_open_library' => $this->getBoolSetting($contextId, 'enableOpenLibrary', true),
            'enable_dblp_arxiv' => $this->getBoolSetting($contextId, 'enableDblpArxiv', true),
            'enable_openaire' => $this->getBoolSetting($contextId, 'enableOpenAire', true),
            'enable_url_check' => $this->getBoolSetting($contextId, 'enableUrlCheck', true),
            'enable_ocr' => $this->getBoolSetting($contextId, 'enableOcr', true),
            'grobid_url' => trim((string) ($this->getSetting($contextId, 'grobidUrl') ?? '')),
            'min_recent_5y_pct' => max(0, min(100, (int) ($this->getSetting($contextId, 'minRecentReferencesPct') ?? 30))),
            'max_self_citation_pct' => max(0, min(100, (int) ($this->getSetting($contextId, 'maxSelfCitationPct') ?? 25))),
            'enable_async_jobs' => $this->getBoolSetting($contextId, 'enableAsyncJobs', false),
            'cross_ref_types' => $crossRefTypes,
        ];
    }

    private function getBoolSetting(int $contextId, string $name, bool $default): bool
    {
        $value = $this->getSetting($contextId, $name);
        if ($value === null) {
            return $default;
        }
        return (bool) $value;
    }

    /**
     * @return array<string, string>
     */
    private function buildUiLabels(bool $isAr): array
    {
        if ($isAr) {
            return [
                'button' => 'فحص المصادر والمراجع',
                'rerun' => 'إعادة الفحص',
                'runNow' => 'فحص المصادر الآن',
                'running' => 'جارٍ استخراج النص والتحقق من قواعد البيانات الأكاديمية...',
                'bannerHint' => 'قبل تحويل البحث إلى التحكيم، راجع تقرير صحة المصادر واستخدامها داخل المتن.',
                'modalTitle' => 'تقرير فحص المصادر والمراجع',
                'breadcrumb' => 'التحقق التحريري',
                'close' => 'إغلاق',
                'export' => 'طباعة / PDF',
                'exportCsv' => 'تصدير CSV',
                'copyAuthorNotes' => 'نسخ ملاحظات للمؤلف',
                'copiedAuthorNotes' => 'تم النسخ',
                'copyEnrichedRefs' => 'نسخ المراجع مع DOI',
                'copiedEnrichedRefs' => 'تم نسخ المراجع',
                'syncCitationsBtn' => 'مزامنة المراجع مع OJS',
                'syncCitationsConfirm' => 'سيتم تحديث حقل المراجع (Citations) لهذا البحث في OJS بالمراجع المستخرجة مع إضافة روابط DOI المؤكدة تلقائياً. هل تريد المتابعة؟',
                'syncCitationsSuccess' => 'تم تحديث حقل المراجع في OJS بنجاح',
                'syncingCitations' => 'جارٍ تحديث المراجع في OJS...',
                'authorNotesMissingDoiHeading' => 'مراجع موثوقة ينقصها رابط DOI الرسمي (يُرجى إضافته):',
                'noIssuesToCopy' => 'لا توجد ملاحظات أو مصادر مخالفة للنسخ.',
                'selectFile' => 'الملف المفحوص:',
                'checkedAt' => 'تاريخ الفحص:',
                'noFiles' => 'لا توجد ملفات Word أو PDF مرفوعة لهذا البحث.',
                'noReportYet' => 'لم يتم إجراء فحص للمصادر بعد. اضغط على "فحص المصادر الآن" للبدء.',
                'searchPlaceholder' => 'تصفية حسب النص أو المؤلف أو DOI...',
                'integrityScore' => 'مؤشر سلامة المصادر',
                'kpiTotal' => 'الإجمالي',
                'kpiVerified' => 'موثوقة',
                'kpiPartial' => 'تطابق جزئي',
                'kpiSuspicious' => 'مشكوك فيها',
                'kpiUnverified' => 'لم يُعثر عليها',
                'kpiUncited' => 'غير مستخدمة',
                'kpiMissingDoiFound' => 'DOI مكتشف',
                'filterAll' => 'الكل',
                'filterSuspicious' => 'مشكوك فيها',
                'filterUncited' => 'غير مستخدمة',
                'filterMissingDoi' => 'DOI مقترح',
                'filterPartial' => 'تطابق جزئي',
                'filterVerified' => 'موثوقة',
                'filterUnverified' => 'لم يُعثر عليها',
                'filterOrphans' => 'اقتباسات يتيمة',
                'suggestedDoiBadge' => 'DOI مقترح',
                'statusVerified' => 'موثوق',
                'statusPartial' => 'تطابق جزئي',
                'statusSuspicious' => 'مشكوك فيه',
                'statusUnverified' => 'لم يُعثر عليه',
                'citedLabel' => 'مستخدم',
                'uncitedLabel' => 'غير مستخدم',
                'citedInBody' => 'المتن',
                'citedInFootnotes' => 'الحواشي',
                'citedInBoth' => 'المتن والحواشي',
                'colIndex' => '#',
                'colReference' => 'المرجع',
                'colVerification' => 'حالة التحقق',
                'colUsage' => 'الاستشهاد بالمتن',
                'colActions' => 'الإجراءات',
                'detailsShow' => 'التفاصيل',
                'detailsHide' => 'إخفاء',
                'matchedRecord' => 'السجل الرسمي المطابق',
                'discrepancyWarning' => 'فروقات مكتشفة',
                'snippetsTitle' => 'مواضع الاستشهاد داخل البحث:',
                'scholarLink' => 'Google Scholar',
                'crossrefLink' => 'Crossref',
                'openDoi' => 'DOI',
                'duplicateBadge' => 'مكرر',
                'orphansHeading' => 'اقتباسات وردت في متن البحث دون مقابل في قائمة المصادر',
                'warningsHeading' => 'ملاحظات استخراج الملف',
                'recReady' => 'مؤشرات المصادر سليمة وجاهزة للتحكيم',
                'recReview' => 'يُنصح بمراجعة الملاحظات الواردة أدناه قبل التحويل للتحكيم',
                'recHighRisk' => 'توجد مصادر مشكوك فيها أو مسحوبة أو نواقص جوهرية يُنصح بمعالجتها قبل التحويل للتحكيم',
                'errorPrefix' => 'حدث خطأ أثناء الفحص: ',
                'emptyFilter' => 'لا توجد نتائج تطابق التصفية المحددة.',
                'reason_doi_verified' => 'تم التحقق مباشرة من DOI',
                'reason_doi_not_found' => 'معرف DOI غير موجود أو مزيف (404)',
                'reason_doi_metadata_mismatch' => 'معرف DOI يعود لبحث مختلف عن العنوان المذكور',
                'reason_doi_partial_mismatch' => 'تطابق جزئي مع بيانات DOI الرسمية',
                'reason_doi_handle_valid_no_metadata' => 'معرف DOI فعّال لكن البيانات التفصيلية غير متاحة',
                'reason_retracted_work' => 'بحث مسحوب رسمياً (Retracted Publication)',
                'reason_year_mismatch' => 'اختلاف سنة النشر عن السجل الرسمي',
                'reason_future_year' => 'سنة نشر مستقبلية أو غير منطقية',
                'reason_malformed_doi' => 'صيغة DOI غير صالحة',
                'reason_metadata_verified' => 'تم التحقق عبر قواعد البيانات الأكاديمية',
                'reason_partial_metadata_match' => 'تطابق جزئي يحتاج مراجعة المحرر',
                'reason_not_found_in_databases' => 'لم يُعثر عليه في القواعد المفتوحة (تحقق يدوياً)',
                'crossRefSelectorLabel' => 'عناصر فحص الإشارة في المتن:',
                'viewReferences' => 'المصادر والمراجع',
                'viewElements' => 'الإشارة لعناصر المتن (الجداول والأشكال)',
                'crossRefNoticePrefix' => 'تم رصد ملاحظات في الإشارة إلى عناصر البحث داخل المتن:',
                'crossRefViewReport' => 'عرض تقرير عناصر المتن',
                'crossRefAllElements' => 'كل العناصر',
                'crossRefIssuesOnly' => 'الملاحظات فقط',
                'crossRefNoElements' => 'لم تُكتشف عناوين عناصر مطابقة للأنواع المحددة داخل هذا الملف.',
                'crossRefMissingHeading' => 'إشارات في المتن لعناصر غير موجودة في البحث',
                'crossRefPositionalHeading' => 'إشارات مكانية غير مرقمة (مثل: الجدول أدناه / figure below)',
                'crossRefStructuralHeading' => 'ملاحظات الترقيم والتسلسل وبنية الملف',
                'crossRefTypeTables' => 'الجداول',
                'crossRefTypeFigures' => 'الأشكال والمخططات',
                'crossRefTypeImages' => 'الصور واللوحات والخرائط',
                'crossRefTypeEquations' => 'المعادلات',
                'crossRefTypeAppendices' => 'الملاحق',
                'crossRefTypeAlgorithms' => 'الخوارزميات والأطر',
                'crossRefColType' => 'النوع',
                'crossRefColNumber' => 'الرقم',
                'crossRefColCaption' => 'العنوان / الوصف',
                'crossRefColUsage' => 'الإشارة في المتن',
                'crossRefColLocation' => 'الموقع',
                'crossRefLocBody' => 'المتن',
                'crossRefLocPostRefs' => 'بعد المراجع',
                'crossRefIssue_uncited' => 'غير مشار إليه في المتن',
                'crossRefIssue_duplicate_number' => 'رقم مكرر',
                'crossRefIssue_sequence_gap' => 'فجوة ترقيم: الرقم المفقود',
                'crossRefIssue_out_of_sequence_mention' => 'إشارة في غير تسلسلها الترقيمي',
                'crossRefIssue_uncaptioned_tables' => 'جداول Word مكتشفة بدون عناوين ترقيمية',
                'crossRefIssue_uncaptioned_images' => 'صور/رسومات Word مكتشفة بدون عناوين ترقيمية',
                'crossRefKpiElements' => 'عناصر المتن',
                'crossRefKpiIssues' => 'ملاحظات العناصر',
                'crossRefComplianceScore' => 'مؤشر سلامة الإشارة للعناصر',
                'crossRefSnippetsTitle' => 'مواضع الإشارة داخل المتن:',
                'crossRefAuthorNotesHeading' => 'ملاحظات الإشارة في المتن إلى الجداول والأشكال والعناصر العلمية:',
                'crossRefSummaryChip' => 'عناصر المتن',
                'reason_url_metadata_verified' => 'تم التحقق مباشرة من بيانات موقع المجلة / OJS',
                'viewForensics' => 'مؤشرات النزاهة والحداثة',
                'badgeBrokenUrl' => 'رابط معطل',
                'badgeDoaj' => 'DOAJ',
                'badgeCorrection' => 'تصحيح رسمي',
                'badgeEnriched' => 'بيانات مدمجة',
                'queuedStatus' => 'تمت جدولة الفحص في الخلفية، جارٍ انتظار المعالجة...',
                'processingStatus' => 'جارٍ تنفيذ الفحص في الخلفية...',
                'runDirectlyNow' => 'تشغيل مباشر الآن',
                'forensicsRecency5y' => 'حداثة آخر 5 سنوات',
                'forensicsRecency10y' => 'حداثة آخر 10 سنوات',
                'forensicsMedianYear' => 'الوسيط الزمني',
                'forensicsSelfCitation' => 'الاستشهاد الذاتي',
                'forensicsStyle' => 'نمط التوثيق',
                'forensicsUrls' => 'الروابط الخارجية',
                'forensicsDoaj' => 'مفهرسة في DOAJ',
                'forensicsAlertsHeading' => 'تنبيهات النزاهة التحريرية',
                'forensicsRecencyCardTitle' => 'توزيع حداثة المصادر والاكتمال الببليوغرافي',
                'forensicsConcentrationCardTitle' => 'تركيز المؤلفين والمجلات والاستشهاد الذاتي',
                'forensicsAuthorNotesHeading' => 'ملاحظات النزاهة التحريرية وحداثة المصادر:',
                'forensics_low_reference_recency' => 'انخفاض نسبة المصادر الحديثة (آخر 5 سنوات):',
                'forensics_excessive_self_citation' => 'ارتفاع نسبة الاستشهاد الذاتي لمؤلفي البحث:',
                'forensics_author_citation_stacking' => 'تركيز مرتفع على مؤلف واحد (Citation Stacking):',
                'forensics_venue_citation_stacking' => 'تركيز مرتفع على مجلة/جهة نشر واحدة:',
                'forensics_mixed_citation_styles' => 'خلط بين أنماط التوثيق داخل المتن (رقمي ومؤلف-سنة):',
                'forensics_broken_external_urls' => 'روابط إلكترونية معطلة (Link Rot):',
                'forensics_suspicious_venue_urls' => 'روابط خارجية لا تطابق عنوان المرجع الرسمي:',
                'forensics_correction_notices_present' => 'مراجع صدرت لها تصحيحات/تنويهات رسمية (Correction/Erratum):',
                'style_numbered' => 'رقمي [1]',
                'style_author_year' => 'مؤلف-سنة (APA)',
                'style_footnotes' => 'حواشي سفلية',
                'style_mixed' => 'مختلط',
                'style_none' => 'غير محدد',
            ];
        }

        return [
            'button' => 'Verify References',
            'rerun' => 'Re-scan',
            'runNow' => 'Run Reference Check',
            'running' => 'Extracting text and verifying references against academic databases...',
            'bannerHint' => 'Before sending to peer review, inspect reference authenticity and in-text citation usage.',
            'modalTitle' => 'Reference & Citation Verification Report',
            'breadcrumb' => 'Editorial Verification',
            'close' => 'Close',
            'export' => 'Print / PDF',
            'exportCsv' => 'Export CSV',
            'copyAuthorNotes' => 'Copy Author Notes',
            'copiedAuthorNotes' => 'Copied',
            'copyEnrichedRefs' => 'Copy Refs with DOI',
            'copiedEnrichedRefs' => 'References Copied',
            'syncCitationsBtn' => 'Sync to OJS Citations',
            'syncCitationsConfirm' => 'This will update the OJS Publication Citations field with the extracted references and append verified DOIs. Continue?',
            'syncCitationsSuccess' => 'OJS Publication Citations updated successfully',
            'syncingCitations' => 'Syncing citations to OJS...',
            'authorNotesMissingDoiHeading' => 'Verified references missing their official DOI (please append):',
            'noIssuesToCopy' => 'No flagged issues to copy.',
            'selectFile' => 'Manuscript file:',
            'checkedAt' => 'Checked at:',
            'noFiles' => 'No Word or PDF files found for this submission.',
            'noReportYet' => 'No report generated yet. Click "Run Reference Check" to start.',
            'searchPlaceholder' => 'Filter by reference text, author, or DOI...',
            'integrityScore' => 'Integrity Score',
            'kpiTotal' => 'Total',
            'kpiVerified' => 'Verified',
            'kpiPartial' => 'Partial',
            'kpiSuspicious' => 'Suspicious',
            'kpiUnverified' => 'Not Found',
            'kpiUncited' => 'Uncited',
            'kpiMissingDoiFound' => 'DOI Found',
            'filterAll' => 'All',
            'filterSuspicious' => 'Suspicious',
            'filterUncited' => 'Uncited',
            'filterMissingDoi' => 'Suggested DOI',
            'filterPartial' => 'Partial Match',
            'filterVerified' => 'Verified',
            'filterUnverified' => 'Not Found',
            'filterOrphans' => 'Orphan Citations',
            'suggestedDoiBadge' => 'Suggested DOI',
            'statusVerified' => 'Verified',
            'statusPartial' => 'Partial Match',
            'statusSuspicious' => 'Suspicious',
            'statusUnverified' => 'Not Found',
            'citedLabel' => 'Cited',
            'uncitedLabel' => 'Not cited',
            'citedInBody' => 'Body',
            'citedInFootnotes' => 'Footnotes',
            'citedInBoth' => 'Body & Footnotes',
            'colIndex' => '#',
            'colReference' => 'Reference',
            'colVerification' => 'Verification',
            'colUsage' => 'In-Text Usage',
            'colActions' => 'Actions',
            'detailsShow' => 'Details',
            'detailsHide' => 'Hide',
            'matchedRecord' => 'Matched Official Record',
            'discrepancyWarning' => 'Detected discrepancies',
            'snippetsTitle' => 'In-text citation excerpts:',
            'scholarLink' => 'Google Scholar',
            'crossrefLink' => 'Crossref',
            'openDoi' => 'DOI',
            'duplicateBadge' => 'Duplicate',
            'orphansHeading' => 'In-text citations missing from bibliography',
            'warningsHeading' => 'File extraction notes',
            'recReady' => 'Reference indicators appear sound and ready for peer review',
            'recReview' => 'Editorial review of the flagged items is advised before peer review',
            'recHighRisk' => 'Suspicious, retracted, or missing references detected; editorial action advised before peer review',
            'errorPrefix' => 'Verification error: ',
            'emptyFilter' => 'No references match the selected filter.',
            'reason_doi_verified' => 'Verified directly via DOI',
            'reason_doi_not_found' => 'DOI not found / likely fake (404)',
            'reason_doi_metadata_mismatch' => 'DOI resolves to a different paper',
            'reason_doi_partial_mismatch' => 'Partial match with official DOI metadata',
            'reason_doi_handle_valid_no_metadata' => 'Valid DOI handle, metadata unavailable',
            'reason_retracted_work' => 'Retracted publication',
            'reason_year_mismatch' => 'Publication year differs from official record',
            'reason_future_year' => 'Future or invalid publication year',
            'reason_malformed_doi' => 'Malformed DOI syntax',
            'reason_metadata_verified' => 'Verified in open academic databases',
            'reason_partial_metadata_match' => 'Partial match requiring editorial review',
            'reason_not_found_in_databases' => 'Not found in open databases (manual check advised)',
            'crossRefSelectorLabel' => 'In-Text Cross-Ref Elements:',
            'viewReferences' => 'References & Citations',
            'viewElements' => 'In-Text Elements (Tables & Figures)',
            'crossRefNoticePrefix' => 'In-text scientific element cross-reference issues detected:',
            'crossRefViewReport' => 'View Element Report',
            'crossRefAllElements' => 'All Elements',
            'crossRefIssuesOnly' => 'Issues Only',
            'crossRefNoElements' => 'No captions matching the selected element categories were detected.',
            'crossRefMissingHeading' => 'In-text mentions of missing elements',
            'crossRefPositionalHeading' => 'Vague unnumbered positional references (e.g., table below)',
            'crossRefStructuralHeading' => 'Numbering, sequencing, and document structure issues',
            'crossRefTypeTables' => 'Tables',
            'crossRefTypeFigures' => 'Figures & Charts',
            'crossRefTypeImages' => 'Images, Plates & Maps',
            'crossRefTypeEquations' => 'Equations',
            'crossRefTypeAppendices' => 'Appendices',
            'crossRefTypeAlgorithms' => 'Algorithms & Boxes',
            'crossRefColType' => 'Type',
            'crossRefColNumber' => 'No.',
            'crossRefColCaption' => 'Caption / Formula',
            'crossRefColUsage' => 'In-Text Reference',
            'crossRefColLocation' => 'Location',
            'crossRefLocBody' => 'Body',
            'crossRefLocPostRefs' => 'After Refs',
            'crossRefIssue_uncited' => 'Not referenced in text',
            'crossRefIssue_duplicate_number' => 'Duplicate number',
            'crossRefIssue_sequence_gap' => 'Sequence gap: missing #',
            'crossRefIssue_out_of_sequence_mention' => 'Mentioned out of sequence',
            'crossRefIssue_uncaptioned_tables' => 'Word tables detected without captions',
            'crossRefIssue_uncaptioned_images' => 'Word images/drawings detected without captions',
            'crossRefKpiElements' => 'Elements',
            'crossRefKpiIssues' => 'Element Issues',
            'crossRefComplianceScore' => 'Cross-Reference Compliance',
            'crossRefSnippetsTitle' => 'In-text mention excerpts:',
            'crossRefAuthorNotesHeading' => 'In-Text Cross-Reference Notes (Tables, Figures & Elements):',
            'crossRefSummaryChip' => 'Elements',
            'reason_url_metadata_verified' => 'Verified via journal / OJS page metadata',
            'viewForensics' => 'Integrity & Forensics',
            'badgeBrokenUrl' => 'Broken URL',
            'badgeDoaj' => 'DOAJ',
            'badgeCorrection' => 'Correction',
            'badgeEnriched' => 'Embedded Meta',
            'queuedStatus' => 'Verification queued in background worker...',
            'processingStatus' => 'Running verification in background...',
            'runDirectlyNow' => 'Run Directly Now',
            'forensicsRecency5y' => 'Last 5 Years',
            'forensicsRecency10y' => 'Last 10 Years',
            'forensicsMedianYear' => 'Median Year',
            'forensicsSelfCitation' => 'Self-Citation',
            'forensicsStyle' => 'Citation Style',
            'forensicsUrls' => 'External URLs',
            'forensicsDoaj' => 'DOAJ Indexed',
            'forensicsAlertsHeading' => 'Editorial Integrity Alerts',
            'forensicsRecencyCardTitle' => 'Reference Recency & Metadata Completeness',
            'forensicsConcentrationCardTitle' => 'Author/Venue Concentration & Self-Citation',
            'forensicsAuthorNotesHeading' => 'Editorial Integrity & Recency Notes:',
            'forensics_low_reference_recency' => 'Low share of recent references (last 5 years):',
            'forensics_excessive_self_citation' => 'Elevated submission author self-citation rate:',
            'forensics_author_citation_stacking' => 'High single-author citation concentration:',
            'forensics_venue_citation_stacking' => 'High single-venue citation concentration:',
            'forensics_mixed_citation_styles' => 'Mixed in-text citation styles detected (numeric & author-year):',
            'forensics_broken_external_urls' => 'Broken external reference URLs (link rot):',
            'forensics_suspicious_venue_urls' => 'External URLs mismatching official reference title:',
            'forensics_correction_notices_present' => 'References with official correction/erratum notices:',
            'style_numbered' => 'Numbered [1]',
            'style_author_year' => 'Author-Year (APA)',
            'style_footnotes' => 'Footnotes',
            'style_mixed' => 'Mixed',
            'style_none' => 'Unknown',
        ];
    }
}
