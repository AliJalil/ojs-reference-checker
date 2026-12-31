<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker;

use APP\core\Application;
use APP\plugins\generic\referenceChecker\classes\ApiController;
use APP\plugins\generic\referenceChecker\classes\EditorialPolicyRepository;
use APP\plugins\generic\referenceChecker\classes\form\ReferenceCheckerSettingsForm;
use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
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
            $user = $request->getUser();
            $context = $request->getContext();
            $contextId = $context ? (int) $context->getId() : 0;
            $hasRole = $user && method_exists($user, 'hasRole') && (
                $user->hasRole([\PKP\security\Role::ROLE_ID_SITE_ADMIN, \PKP\security\Role::ROLE_ID_MANAGER], $contextId)
                || $user->hasRole([\PKP\security\Role::ROLE_ID_SITE_ADMIN], \PKP\core\PKPApplication::SITE_CONTEXT_ID)
            );
            if (!$hasRole) {
                return new JSONMessage(false, __('user.authorization.accessDenied'));
            }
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

        $editorialPolicy = null;
        if ($contextId > 0) {
            try {
                $editorialPolicy = (new EditorialPolicyRepository())->getActivePolicy($contextId);
            } catch (\Throwable) {
                $editorialPolicy = null;
            }
        }
        if ($editorialPolicy === null) {
            $editorialPolicy = PolicyTemplateRegistry::sanitizePolicy([
                'context_id' => $contextId,
                'template_id' => 'standard_peer_review',
            ], $contextId);
        }

        return [
            'context_id' => $contextId,
            'editorial_policy' => $editorialPolicy,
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
            'local_llm_url' => trim((string) ($this->getSetting($contextId, 'localLlmUrl') ?? '')),
            'local_llm_model' => trim((string) ($this->getSetting($contextId, 'localLlmModel') ?? '')),
            'min_recent_5y_pct' => max(0, min(100, (int) ($this->getSetting($contextId, 'minRecentReferencesPct') ?? 30))),
            'max_self_citation_pct' => max(0, min(100, (int) ($this->getSetting($contextId, 'maxSelfCitationPct') ?? 25))),
            'enable_async_jobs' => $this->getBoolSetting($contextId, 'enableAsyncJobs', false),
            'enable_statistical_audit' => $this->getBoolSetting($contextId, 'enableStatisticalAudit', true),
            'statistical_discipline' => trim((string) ($this->getSetting($contextId, 'statisticalDiscipline') ?? 'auto')) ?: 'auto',
            'enable_ethics_audit' => $this->getBoolSetting($contextId, 'enableEthicsAudit', true),
            'ethics_journal_policy' => trim((string) ($this->getSetting($contextId, 'ethicsJournalPolicy') ?? 'standard_icmje')) ?: 'standard_icmje',
            'ethics_discipline' => trim((string) ($this->getSetting($contextId, 'ethicsDiscipline') ?? 'auto')) ?: 'auto',
            'ethics_custom_mandatory' => trim((string) ($this->getSetting($contextId, 'ethicsCustomMandatory') ?? '')),
            'enable_image_audit' => $this->getBoolSetting($contextId, 'enableImageAudit', true),
            'image_sensitivity' => trim((string) ($this->getSetting($contextId, 'imageSensitivity') ?? 'balanced')) ?: 'balanced',
            'enable_abstract_audit' => $this->getBoolSetting($contextId, 'enableAbstractAudit', true),
            'enable_structure_audit' => $this->getBoolSetting($contextId, 'enableStructureAudit', true),
            'enable_text_reuse_audit' => $this->getBoolSetting($contextId, 'enableTextReuseAudit', true),
            'enable_anomaly_detector' => $this->getBoolSetting($contextId, 'enableAnomalyDetector', true),
            'anomaly_max_author_pct' => max(10, min(100, (int) ($this->getSetting($contextId, 'anomalyMaxAuthorPct') ?? 30))),
            'anomaly_max_journal_pct' => max(10, min(100, (int) ($this->getSetting($contextId, 'anomalyMaxJournalPct') ?? 35))),
            'anomaly_max_journal_self_pct' => max(0, min(100, (int) ($this->getSetting($contextId, 'anomalyMaxJournalSelfPct') ?? 20))),
            'anomaly_max_institution_pct' => max(10, min(100, (int) ($this->getSetting($contextId, 'anomalyMaxInstitutionPct') ?? 30))),
            'structure_discipline' => trim((string) ($this->getSetting($contextId, 'structureDiscipline') ?? 'auto')) ?: 'auto',
            'structure_template' => trim((string) ($this->getSetting($contextId, 'structureTemplate') ?? 'auto_by_discipline')) ?: 'auto_by_discipline',
            'structure_custom_sections' => trim((string) ($this->getSetting($contextId, 'structureCustomSections') ?? '')),
            'batch_max_concurrency' => max(1, min(8, (int) ($this->getSetting($contextId, 'batchMaxConcurrency') ?? 2))),
            'batch_max_retries' => max(0, min(5, (int) ($this->getSetting($contextId, 'batchMaxRetries') ?? 2))),
            'batch_retry_backoff_seconds' => max(5, min(600, (int) ($this->getSetting($contextId, 'batchRetryBackoffSeconds') ?? 30))),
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
                'crossRefIssue_empty_caption' => 'عنوان العنصر خالٍ من الوصف',
                'crossRefIssue_short_or_placeholder_caption' => 'عنوان العنصر قصير جداً أو نص مؤقت',
                'crossRefIssue_duplicate_caption' => 'عنوان وصفي مكرر بين عنصرين',
                'crossRefIssue_duplicate_table_data' => 'تكرار بيانات جدول مطابق بالكامل',
                'crossRefIssue_duplicate_visual_element' => 'ملف صورة مكرر ومطابق رقمياً',
                'crossRefIssue_incomplete_source_attribution' => 'إسناد/مصدر غير مكتمل لمادة مقتبسة',
                'crossRefIssue_missing_source_declaration' => 'غياب تصريح المصدر لعنصر خارجي/خريطة',
                'crossRefIssue_missing_table_note' => 'غياب مفتاح/ملاحظة رموز الدلالة أسفل الجدول',
                'crossRefIssue_table_text_numerical_mismatch' => 'تعارض رقمي بين المتن والجدول',
                'crossRefIssue_table_text_value_absent' => 'قيمة مذكورة بالمتن غير موجودة في الجدول',
                'crossRefIssue_table_internal_sum_mismatch' => 'خلل في مجموع النسب المئوية بالجدول',
                'crossRefIssue_figure_text_numerical_mismatch' => 'تعارض رقمي بين المتن وبيانات/عنوان الشكل',
                'crossRefIssue_figure_panel_mismatch' => 'إشارة للوحة فرعية غير معلنة بالشكل',
                'crossRefIssue_unnumbered_equation' => 'معادلة رياضية معروضة دون ترقيم',
                'crossRefIssue_out_of_order_declaration' => 'تصريح بعنصر خارج تسلسل الترقيم',
                'crossRefIssue_mixed_numbering_style' => 'خلط في أنماط الترقيم داخل الفئة',
                'crossRefIssue_letter_sequence_gap' => 'فجوة في التسلسل الأبجدي',
                'crossRefIssue_decimal_sequence_gap' => 'فجوة في الترقيم الهرمي/العشري',
                'crossRefIssue_appendix_placement_warning' => 'ملحق مصرح عنه في غير موضع النهاية المعتاد',
                'crossRefFindingsHeading' => 'نتائج التدقيق المدعومة بالأدلة والموضع (الجداول والأشكال والمعادلات والملاحق)',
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
                'viewCitationContext' => 'سياق الاستشهادات',
                'contextKpiOccurrences' => 'مواضع الاستشهاد',
                'contextKpiAligned' => 'متوافق موضوعياً',
                'contextKpiWeak' => 'ارتباط ضعيف',
                'contextKpiUnrelated' => 'غير مرتبط موضوعياً',
                'contextKpiInsufficient' => 'بيانات غير كافية',
                'contextKpiUnsupportedClaims' => 'ادعاءات بلا توثيق',
                'contextKpiConcentration' => 'تنبيهات التكرار/التركيز',
                'contextFilterAll' => 'كل المواضع',
                'contextFilterUnrelated' => 'غير مرتبط موضوعياً',
                'contextFilterWeak' => 'ارتباط ضعيف',
                'contextFilterAligned' => 'متوافق موضوعياً',
                'contextFilterUnsupported' => 'ادعاءات بلا توثيق',
                'contextFilterConcentration' => 'التكرار والتركيز',
                'contextEpistemicNotice' => 'تمييز علمي مهم: التوافق الموضوعي يقيس تقارب الموضوع فقط ولا يثبت أن المرجع يؤيد أو يناقض الادعاء علمياً دون فحص النص الكامل.',
                'contextColMarker' => 'الإشارة',
                'contextColSentence' => 'الجملة والادعاء العلمي',
                'contextColTarget' => 'المرجع المرتبط',
                'contextColRelevance' => 'الارتباط الموضوعي',
                'contextStatus_topically_aligned' => 'متوافق موضوعياً',
                'contextStatus_weakly_related' => 'ارتباط ضعيف',
                'contextStatus_potentially_unrelated' => 'غير مرتبط موضوعياً',
                'contextStatus_insufficient_metadata' => 'بيانات غير كافية',
                'contextConfidence_high' => 'ثقة عالية',
                'contextConfidence_medium' => 'ثقة متوسطة',
                'contextConfidence_low' => 'ثقة منخفضة',
                'contextSurroundingParagraph' => 'الفقرة المحيطة:',
                'contextEvidenceLabel' => 'الأدلة الداعمة وتقييم الاستدلال:',
                'contextUnsupportedHeading' => 'ادعاءات علمية مهمة ظهرت دون مراجع داعمة',
                'contextConcentrationHeading' => 'تنبيهات التكرار المفرط وتركيز الاستشهادات',
                'contextAuthorNotesUnrelatedHeading' => 'استشهادات تبدو غير مرتبطة موضوعياً بالسياق العلمي (يُرجى التحقق):',
                'contextAuthorNotesUnsupportedHeading' => 'ادعاءات علمية مهمة وردت بدون مصادر داعمة:',
                'contextAuthorNotesConcentrationHeading' => 'ملاحظات التكرار المفرط وتركيز الاستشهادات:',
                'contextNoOccurrences' => 'لم تُستخرج مواضع استشهاد نصية في هذا الملف.',
                'reason_apis_unavailable' => 'تعذر الوصول إلى قواعد البيانات الأكاديمية مؤقتاً (لم يُعد المرجع غير صالح)',
                'intelStatus_verified' => 'موثوق',
                'intelStatus_partially_verified' => 'تحقق جزئي',
                'intelStatus_conflicting' => 'متعارض / تنبيه',
                'intelStatus_unverifiable' => 'غير قابل للتحقق حالياً',
                'badgeErratum' => 'تصويب (Erratum)',
                'badgeExpressionOfConcern' => 'تعبير عن قلق (EoC)',
                'badgeDuplicatedDoi' => 'DOI مكرر بين مراجع مختلفة',
                'badgeSuggestedFix' => 'تصحيح مقترح',
                'fieldComparisonTitle' => 'مقارنة الحقول الببليوغرافية (8 حقول)',
                'fieldColName' => 'الحقل',
                'fieldColParsed' => 'في المخطوطة',
                'fieldColOfficial' => 'في المصدر الرسمي',
                'fieldColConfidence' => 'الحالة / الثقة',
                'suggestedCorrectionTitle' => 'تصحيح مقترح للمرجع (يتطلب موافقة المحرر قبل التعديل)',
                'beforeLabel' => 'الأصل المحفوظ (قبل):',
                'afterLabel' => 'المقترح المثرى (بعد):',
                'approveForSyncLabel' => 'اعتماد هذا التعديل عند المزامنة مع OJS',
                'provenanceTitle' => 'سجل مصدر التحقق والموثوقية (Provenance)',
                'corroboratingSourcesLabel' => 'مصادر متوافقة:',
                'interSourceConflictsLabel' => 'تعارضات بين المصادر:',
                'viewStatisticalAudit' => 'التدقيق الإحصائي',
                'statKpiScore' => 'مؤشر الدقة الإحصائية',
                'statKpiDeficiencies' => 'نواقص إلزامية',
                'statKpiRecommendations' => 'توصيات اختيارية',
                'statKpiTests' => 'الاختبارات المكتشفة',
                'statFilterAll' => 'كل الملاحظات',
                'statFilterDeficiencies' => 'النواقص الإلزامية',
                'statFilterRecommendations' => 'التوصيات الاختيارية',
                'statNonEmpiricalNote' => 'لم تُكتشف تحليلات إحصائية استدلالية أو تجريبية مكثفة في هذا البحث؛ تم تطبيق القواعد السياقية بما يتناسب مع طبيعة المخطوطة.',
                'statNoFindings' => 'لم تُرصد نواقص إحصائية أو تعارضات رقمية في هذا البحث.',
                'statColSeverity' => 'التصنيف',
                'statColCategory' => 'الفئة',
                'statColFinding' => 'الملاحظة والأدلة',
                'statColLocation' => 'الموضع',
                'statSeverityDeficiency' => 'نقص إلزامي',
                'statSeverityRecommendation' => 'توصية اختيارية',
                'statDisciplineLabel' => 'التخصص المعتمد:',
                'statAuthorNotesHeading' => 'ملاحظات التدقيق الإحصائي والاتساق الرقمي:',
                'viewEthicsCompliance' => 'الأخلاقيات والامتثال',
                'ethicsKpiScore' => 'مؤشر الامتثال',
                'ethicsKpiVerification' => 'يحتاج تحققاً تحريرياً',
                'ethicsKpiAdvisory' => 'توصيات إرشادية',
                'ethicsKpiConflicts' => 'تعارضات بين الأقسام',
                'ethicsKpiGuidelines' => 'إرشادات النشر',
                'ethicsFilterAll' => 'كل الملاحظات',
                'ethicsFilterVerification' => 'يحتاج تحققاً',
                'ethicsFilterAdvisory' => 'توصيات إرشادية',
                'ethicsFilterConflicts' => 'تعارضات الأقسام',
                'ethicsMatrixHeading' => 'مصفوفة الإفصاحات والامتثال (10 عناصر)',
                'ethicsGuidelinesHeading' => 'فحص إرشادات التبليغ المعيارية (PRISMA / CONSORT / STROBE / CARE / ARRIVE)',
                'ethicsPolicyLabel' => 'سياسة المجلة:',
                'ethicsColItem' => 'البند',
                'ethicsColPolicy' => 'متطلب السياسة',
                'ethicsColStatus' => 'الحالة',
                'ethicsColEvidence' => 'الدليل / المقتطف',
                'ethicsColQuery' => 'استفسار مقترح للمؤلف',
                'ethicsAuthorNotesHeading' => 'استفسارات وملاحظات أخلاقيات البحث والامتثال التحريري (للتحقق):',
                'ethicsSevVerification' => 'يتطلب تحققاً تحريرياً',
                'ethicsSevAdvisory' => 'ملاحظة إرشادية',
                'ethicsNoFindings' => 'لم تُرصد ثغرات واضحة أو تعارضات بين الأقسام في الإفصاحات الأخلاقية وفق السياسة المختارة.',
                'viewImageIntegrity' => 'سلامة الصور',
                'imageKpiScore' => 'مؤشر سلامة الصور',
                'imageKpiAnalyzed' => 'الصور المفحوصة',
                'imageKpiExact' => 'تطابق تام',
                'imageKpiPotential' => 'تشابه محتمل',
                'imageKpiInconclusive' => 'غير حاسم / بيانات وصفية',
                'imageFilterAll' => 'كل الملاحظات',
                'imageFilterExact' => 'تطابق تام',
                'imageFilterPotential' => 'تشابه محتمل',
                'imageFilterInconclusive' => 'غير حاسم',
                'imageFilterMeta' => 'البيانات والعناوين',
                'imageNoFindings' => 'لم تُرصد صور مكررة أو تشابهات مريبة في هذا الملف.',
                'imageNoneExtracted' => 'لم تُستخرج صور نقطية مضمنة من هذا الملف.',
                'imageInventoryHeading' => 'جرد الصور المستخرجة وبصماتها الرقمية',
                'imageEvidenceLabel' => 'دليل بصري مؤشّر (مع حفظ الصور الأصلية دون تعديل):',
                'imageAuthorNotesHeading' => 'ملاحظات فحص سلامة الصور والأشكال العلمية (للتحقق التحريري):',
                'imageClass_exact_duplication' => 'تطابق تام',
                'imageClass_potential_duplication' => 'تشابه محتمل',
                'imageClass_inconclusive' => 'غير حاسم',
                'imageClass_metadata_caption_note' => 'بيانات وصفية / عنوان',
                'viewAbstractConsistency' => 'اتساق المستخلص',
                'absKpiScore' => 'اتساق المستخلص',
                'absKpiMajor' => 'تعارضات جوهرية',
                'absKpiVerif' => 'يحتاج تحققاً',
                'absKpiAdvisory' => 'ملاحظات إرشادية',
                'absFilterAll' => 'كل الملاحظات',
                'absFilterMajor' => 'تعارضات جوهرية',
                'absFilterVerif' => 'يحتاج تحققاً',
                'absFilterAdvisory' => 'إرشادية',
                'absColAbstractLoc' => 'موضع المستخلص',
                'absColBodyLoc' => 'الموضع المقابل بالمتن',
                'absColAction' => 'الإجراء التحريري المقترح',
                'absNoFindings' => 'لم تُرصد تعارضات حقائق أو أرقام بين المستخلص ومتن المخطوطة.',
                'absAuthorNotesHeading' => 'ملاحظات اتساق المستخلص مع متن المخطوطة:',
                'viewTextReuse' => 'التشابه الداخلي والتكرار',
                'reuseKpiScore' => 'مؤشر صفاء النص الداخلي',
                'reuseKpiMaxSim' => 'أعلى تطابق داخلي',
                'reuseKpiTotal' => 'مواضع التكرار',
                'reuseKpiReview' => 'يوصى بمراجعته',
                'reuseKpiVersion' => 'مقارنة النسخة',
                'reuseFilterAll' => 'الكل',
                'reuseFilterReview' => 'يوصى بمراجعته',
                'reuseFilterAdvisory' => 'إرشادية',
                'reuseFilterVersion' => 'مقارنة النسخ',
                'reuseDisclaimer' => 'تنويه مهم: تقيس هذه الفحوصات التشابه والتكرار النصي الداخلي فقط ولا تصنّف أي تطابق داخلي على أنه انتحال علمي.',
                'reuseNoFindings' => 'لم تُرصد فقرات مكررة أو تداخلات نصية غير مبررة داخل المخطوطة.',
                'reuseAuthorNotesHeading' => 'ملاحظات التكرار النصي والتشابه الداخلي (لتحسين الصياغة):',
                'viewAnomalies' => 'مؤشرات الشذوذ الببليوغرافي',
                'anomKpiScore' => 'مؤشر سلامة التوزيع',
                'anomKpiTotal' => 'الأنماط المرصودة',
                'anomKpiReview' => 'يتطلب مراجعة',
                'anomKpiHhi' => 'معامل تركيز المجلات',
                'anomFilterAll' => 'الكل',
                'anomFilterReview' => 'يتطلب مراجعة',
                'anomFilterAdvisory' => 'ملاحظات إرشادية',
                'anomDistinctionHeading' => 'التمييز بين أنواع الاستشهاد الذاتي والتركيز (4 محاور)',
                'anomDisclaimer' => 'ضمان تحريري: المؤشرات الإحصائية لا تفترض بأي حال وجود تلاعب أو سوء سلوك علمي؛ بل تعرض أدلة توزيعية وتفسيرات محتملة وتوصيات للمراجعة التحريرية.',
                'anomNoFindings' => 'توزيع الاستشهادات والسنوات والمؤلفين والمجلات ضمن النطاقات المتوازنة المحددة.',
                'anomAuthorNotesHeading' => 'ملاحظات توزيع الاستشهادات والأنماط الببليوغرافية (للمراجعة التحريرية):',
                'viewManuscriptStructure' => 'بنية المخطوطة',
                'strKpiScore' => 'اكتمال البنية',
                'strKpiSections' => 'الأقسام الرئيسية',
                'strKpiSubsections' => 'الأقسام الفرعية',
                'strKpiDeficiencies' => 'نواقص/أخطاء بنيوية',
                'strKpiAdvisories' => 'توصيات بنيوية',
                'strFilterAll' => 'كل الملاحظات',
                'strFilterDeficiencies' => 'نواقص إلزامية',
                'strFilterAdvisories' => 'توصيات إرشادية',
                'strOutlineHeading' => 'شجرة الأقسام والمستويات الهرمية المكتشفة',
                'strNoFindings' => 'بنية المخطوطة وعناوينها متكاملة ومنسقة وفق التخصص المعتمد.',
                'strAuthorNotesHeading' => 'ملاحظات بنية المخطوطة واكتمال الأقسام:',
                'viewJournalPolicy' => 'سياسة المجلة',
                'policyKpiScore' => 'الالتزام بالسياسة',
                'policyKpiBlocking' => 'مخالفات ملزمة (Blocking)',
                'policyKpiWarnings' => 'تحذيرات السياسة',
                'policyKpiRecs' => 'توصيات السياسة',
                'policyFilterAll' => 'جميع القواعد',
                'policyFilterFailed' => 'غير مستوفاة',
                'policyFilterBlocking' => 'ملزمة فقط',
                'policyFilterPassed' => 'مستوفاة',
                'policyNoViolations' => 'المخطوطة مستوفية لجميع قواعد سياسة المجلة المفعلة.',
                'policyAuthorNotesHeading' => 'ملاحظات الالتزام بسياسة المجلة المعتمدة:',
                'policyVersionLabel' => 'النسخة المعتمدة',
                'viewRevisions' => 'مقارنة النسخ والمراجعة',
                'revRefsAdded' => 'مراجع مضافة',
                'revRefsRemoved' => 'مراجع محذوفة',
                'revRefsModified' => 'مراجع معدّلة',
                'revResolvedIssues' => 'ملاحظات مُعالَجة',
                'revNewIssues' => 'ملاحظات جديدة',
                'revNoChanges' => 'لم تُرصد تغييرات جوهرية بين النسختين في هذا البند.',
                'exportPdf' => 'تنزيل PDF',
                'tabOverview' => 'نظرة عامة والتوصيات',
                'tabEvidence' => 'مستكشف الأدلة',
                'tabReferences' => 'المصادر والتحقق',
                'tabCitations' => 'تحليل الاستشهاد والأنماط',
                'tabStructure' => 'البنية والعناصر العلمية',
                'tabIntegrity' => 'الأخلاقيات والإحصاء والصور',
                'tabRevisions' => 'المراجعات والسياسة',
                'tabAnalytics' => 'تحليلات المجلة',
                'categoryScoresHeading' => 'نتائج المحاور المستقلة',
                'recommendationsHeading' => 'التوصيات التحريرية',
                'severityHeading' => 'توزيع الملاحظات حسب الخطورة',
                'auditHistoryHeading' => 'سجل التدقيق وملفات OJS المرتبطة',
                'analyticsEmpty' => 'لا توجد تقارير محفوظة كافية لهذا السياق بعد؛ ستظهر التحليلات فور اكتمال أول تدقيق.',
                'markResolved' => 'تمت المعالجة',
                'subTabFeedback' => 'مساعد ملاحظات المؤلفين والتقييم الأولي',
                'feedbackNoAutoSendNotice' => 'ضمان تحريري: لا تُرسل أي رسالة للمؤلفين تلقائياً؛ راجع واعتمد الملاحظات ثم انسخها يدوياً إلى مراسلات OJS.',
                'feedbackApprove' => 'اعتماد',
                'feedbackSaveEdit' => 'حفظ التعديل',
                'feedbackReject' => 'رفض',
                'feedbackCopyApproved' => 'نسخ المعتمد فقط (للمؤلف)',
                'feedbackCopyFull' => 'نسخ المسودة الكاملة',
                'viewActivePolicy' => 'عرض السياسة المختارة',
                'hideActivePolicy' => 'إخفاء السياسة',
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
            'crossRefIssue_empty_caption' => 'Element caption lacks descriptive title',
            'crossRefIssue_short_or_placeholder_caption' => 'Short or placeholder caption',
            'crossRefIssue_duplicate_caption' => 'Duplicate or near-identical caption text',
            'crossRefIssue_duplicate_table_data' => 'Identical duplicated table cell data',
            'crossRefIssue_duplicate_visual_element' => 'Byte-identical duplicated media file',
            'crossRefIssue_incomplete_source_attribution' => 'Incomplete source/attribution for adapted/sourced element',
            'crossRefIssue_missing_source_declaration' => 'Missing source declaration for external/map element',
            'crossRefIssue_missing_table_note' => 'Missing significance note/legend beneath table',
            'crossRefIssue_table_text_numerical_mismatch' => 'Numerical mismatch between text and table',
            'crossRefIssue_table_text_value_absent' => 'Value cited in text absent from table data',
            'crossRefIssue_table_internal_sum_mismatch' => 'Table percentage column sum mismatch',
            'crossRefIssue_figure_text_numerical_mismatch' => 'Numerical mismatch between text and figure/chart',
            'crossRefIssue_figure_panel_mismatch' => 'Cited figure sub-panel absent from caption declaration',
            'crossRefIssue_unnumbered_equation' => 'Unnumbered display equation',
            'crossRefIssue_out_of_order_declaration' => 'Element declared out of sequential numbering order',
            'crossRefIssue_mixed_numbering_style' => 'Mixed numbering styles within element category',
            'crossRefIssue_letter_sequence_gap' => 'Alphabetical/panel sequence gap',
            'crossRefIssue_decimal_sequence_gap' => 'Hierarchical decimal sequence gap',
            'crossRefIssue_appendix_placement_warning' => 'Appendix declared early inside main body',
            'crossRefFindingsHeading' => 'Evidence-Based Scientific Elements Audit Findings',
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
            'viewCitationContext' => 'Citation Context',
            'contextKpiOccurrences' => 'Occurrences',
            'contextKpiAligned' => 'Aligned',
            'contextKpiWeak' => 'Weakly Related',
            'contextKpiUnrelated' => 'Potentially Unrelated',
            'contextKpiInsufficient' => 'Insufficient Meta',
            'contextKpiUnsupportedClaims' => 'Unsupported Claims',
            'contextKpiConcentration' => 'Concentration Alerts',
            'contextFilterAll' => 'All Occurrences',
            'contextFilterUnrelated' => 'Potentially Unrelated',
            'contextFilterWeak' => 'Weakly Related',
            'contextFilterAligned' => 'Aligned',
            'contextFilterUnsupported' => 'Unsupported Claims',
            'contextFilterConcentration' => 'Repetition & Concentration',
            'contextEpistemicNotice' => 'Epistemic Note: Topical alignment measures subject similarity from metadata only; it does NOT establish whether a reference empirically supports or contradicts the claim.',
            'contextColMarker' => 'Citation',
            'contextColSentence' => 'Sentence & Scientific Claim',
            'contextColTarget' => 'Linked Reference',
            'contextColRelevance' => 'Topical Relevance',
            'contextStatus_topically_aligned' => 'Topically Aligned',
            'contextStatus_weakly_related' => 'Weakly Related',
            'contextStatus_potentially_unrelated' => 'Potentially Unrelated',
            'contextStatus_insufficient_metadata' => 'Insufficient Metadata',
            'contextConfidence_high' => 'High confidence',
            'contextConfidence_medium' => 'Medium confidence',
            'contextConfidence_low' => 'Low confidence',
            'contextSurroundingParagraph' => 'Surrounding Paragraph:',
            'contextEvidenceLabel' => 'Supporting Evidence & Epistemic Assessment:',
            'contextUnsupportedHeading' => 'Important scientific claims appearing without supporting references',
            'contextConcentrationHeading' => 'Excessive repetition and citation concentration alerts',
            'contextAuthorNotesUnrelatedHeading' => 'Citations appearing topically unrelated to the surrounding discussion (please verify):',
            'contextAuthorNotesUnsupportedHeading' => 'Important scientific claims lacking supporting citations:',
            'contextAuthorNotesConcentrationHeading' => 'Excessive repetition and citation concentration notes:',
            'contextNoOccurrences' => 'No in-text citation occurrences were extracted.',
            'reason_apis_unavailable' => 'Academic APIs temporarily unavailable (not marked invalid)',
            'intelStatus_verified' => 'Verified',
            'intelStatus_partially_verified' => 'Partially Verified',
            'intelStatus_conflicting' => 'Conflicting',
            'intelStatus_unverifiable' => 'Unverifiable',
            'badgeErratum' => 'Erratum',
            'badgeExpressionOfConcern' => 'Expression of Concern',
            'badgeDuplicatedDoi' => 'Duplicated DOI',
            'badgeSuggestedFix' => 'Suggested Fix',
            'fieldComparisonTitle' => 'Field-Level Comparison (8 Fields)',
            'fieldColName' => 'Field',
            'fieldColParsed' => 'Manuscript',
            'fieldColOfficial' => 'Official Source',
            'fieldColConfidence' => 'Status / Confidence',
            'suggestedCorrectionTitle' => 'Suggested Reference Correction (Requires Editorial Approval)',
            'beforeLabel' => 'Original Preserved (Before):',
            'afterLabel' => 'Suggested Update (After):',
            'approveForSyncLabel' => 'Approve this correction for OJS citation sync',
            'provenanceTitle' => 'Verification Provenance & Source Reliability',
            'corroboratingSourcesLabel' => 'Corroborating sources:',
            'interSourceConflictsLabel' => 'Inter-source conflicts:',
            'viewStatisticalAudit' => 'Statistical Audit',
            'statKpiScore' => 'Stat Integrity',
            'statKpiDeficiencies' => 'Mandatory Deficiencies',
            'statKpiRecommendations' => 'Recommendations',
            'statKpiTests' => 'Tests Identified',
            'statFilterAll' => 'All Findings',
            'statFilterDeficiencies' => 'Deficiencies Only',
            'statFilterRecommendations' => 'Recommendations Only',
            'statNonEmpiricalNote' => 'No empirical quantitative/inferential analysis was detected; context-sensitive rules avoided false mandatory penalties.',
            'statNoFindings' => 'No statistical reporting deficiencies or numerical inconsistencies were detected.',
            'statColSeverity' => 'Severity',
            'statColCategory' => 'Category',
            'statColFinding' => 'Finding & Evidence',
            'statColLocation' => 'Location',
            'statSeverityDeficiency' => 'Mandatory Deficiency',
            'statSeverityRecommendation' => 'Optional Recommendation',
            'statDisciplineLabel' => 'Applied Discipline Profile:',
            'statAuthorNotesHeading' => 'Statistical Reporting & Numerical Consistency Notes:',
            'viewEthicsCompliance' => 'Ethics & Compliance',
            'ethicsKpiScore' => 'Compliance Score',
            'ethicsKpiVerification' => 'Verification Required',
            'ethicsKpiAdvisory' => 'Editorial Advisories',
            'ethicsKpiConflicts' => 'Cross-Section Conflicts',
            'ethicsKpiGuidelines' => 'Reporting Guidelines',
            'ethicsFilterAll' => 'All Findings',
            'ethicsFilterVerification' => 'Verification Required',
            'ethicsFilterAdvisory' => 'Advisories Only',
            'ethicsFilterConflicts' => 'Cross-Section Conflicts',
            'ethicsMatrixHeading' => 'Research Ethics & Disclosure Checklist (10 Items)',
            'ethicsGuidelinesHeading' => 'Reporting Guidelines Completeness (PRISMA / CONSORT / STROBE / CARE / ARRIVE)',
            'ethicsPolicyLabel' => 'Journal Policy:',
            'ethicsColItem' => 'Declaration Item',
            'ethicsColPolicy' => 'Policy',
            'ethicsColStatus' => 'Status',
            'ethicsColEvidence' => 'Detected Evidence',
            'ethicsColQuery' => 'Suggested Author Query',
            'ethicsAuthorNotesHeading' => 'Research Ethics & Publication Compliance Queries (Editorial Verification):',
            'ethicsSevVerification' => 'Verification Required',
            'ethicsSevAdvisory' => 'Editorial Advisory',
            'ethicsNoFindings' => 'No missing mandatory declarations or cross-section conflicts detected under the configured journal policy.',
            'viewImageIntegrity' => 'Image Integrity',
            'imageKpiScore' => 'Image Score',
            'imageKpiAnalyzed' => 'Images Analyzed',
            'imageKpiExact' => 'Exact Duplicates',
            'imageKpiPotential' => 'Potential Duplicates',
            'imageKpiInconclusive' => 'Inconclusive / Notes',
            'imageFilterAll' => 'All Findings',
            'imageFilterExact' => 'Exact Duplication',
            'imageFilterPotential' => 'Potential Duplication',
            'imageFilterInconclusive' => 'Inconclusive',
            'imageFilterMeta' => 'Metadata & Captions',
            'imageNoFindings' => 'No image duplications, suspicious region overlaps, or caption issues were detected.',
            'imageNoneExtracted' => 'No embedded raster images were extracted from this manuscript.',
            'imageInventoryHeading' => 'Extracted Image Inventory & Perceptual Fingerprints',
            'imageEvidenceLabel' => 'Annotated Visual Evidence (original images preserved untouched):',
            'imageAuthorNotesHeading' => 'Research Image Integrity Notes (Editorial Verification Required):',
            'imageClass_exact_duplication' => 'Exact Duplication',
            'imageClass_potential_duplication' => 'Potential Duplication',
            'imageClass_inconclusive' => 'Inconclusive',
            'imageClass_metadata_caption_note' => 'Metadata / Caption Note',
            'viewAbstractConsistency' => 'Abstract Consistency',
            'absKpiScore' => 'Abstract Score',
            'absKpiMajor' => 'Major Discrepancies',
            'absKpiVerif' => 'Verification Needed',
            'absKpiAdvisory' => 'Advisories',
            'absFilterAll' => 'All Findings',
            'absFilterMajor' => 'Major Discrepancies',
            'absFilterVerif' => 'Verification Needed',
            'absFilterAdvisory' => 'Advisories',
            'absColAbstractLoc' => 'Abstract Location',
            'absColBodyLoc' => 'Manuscript Location',
            'absColAction' => 'Suggested Editorial Action',
            'absNoFindings' => 'No factual, methodological, or numerical discrepancies detected between Abstract and Manuscript.',
            'absAuthorNotesHeading' => 'Abstract vs. Manuscript Consistency Notes:',
            'viewManuscriptStructure' => 'Structure & Completeness',
            'strKpiScore' => 'Structure Score',
            'strKpiSections' => 'Main Sections',
            'strKpiSubsections' => 'Subsections',
            'strKpiDeficiencies' => 'Deficiencies',
            'strKpiAdvisories' => 'Advisories',
            'strFilterAll' => 'All Findings',
            'strFilterDeficiencies' => 'Deficiencies',
            'strFilterAdvisories' => 'Advisories',
            'strOutlineHeading' => 'Detected Manuscript Section & Heading Hierarchy Outline',
            'strNoFindings' => 'Manuscript section structure, hierarchy, numbering, and keywords are complete for the active profile.',
            'strAuthorNotesHeading' => 'Manuscript Structure & Completeness Notes:',
            'viewTextReuse' => 'Internal Similarity & Reuse',
            'reuseKpiScore' => 'Distinctiveness Score',
            'reuseKpiMaxSim' => 'Max Internal Overlap',
            'reuseKpiTotal' => 'Reuse Findings',
            'reuseKpiReview' => 'Review Recommended',
            'reuseKpiVersion' => 'Version Overlap',
            'reuseFilterAll' => 'All Findings',
            'reuseFilterReview' => 'Review Recommended',
            'reuseFilterAdvisory' => 'Advisories',
            'reuseFilterVersion' => 'Version Comparison',
            'reuseDisclaimer' => 'Important Safeguard: Internal similarity and version-comparison metrics measure textual overlap strictly within supplied manuscript text; they do NOT identify or accuse plagiarism.',
            'reuseNoFindings' => 'No repeated paragraphs, duplicated methodology descriptions, or unusual internal textual repetition detected.',
            'reuseAuthorNotesHeading' => 'Internal Text Reuse & Similarity Notes (Redundancy Review):',
            'viewAnomalies' => 'Bibliographic Anomalies',
            'anomKpiScore' => 'Distribution Health',
            'anomKpiTotal' => 'Anomalies Flagged',
            'anomKpiReview' => 'Review Needed',
            'anomKpiHhi' => 'Venue HHI',
            'anomFilterAll' => 'All Findings',
            'anomFilterReview' => 'Review Needed',
            'anomFilterAdvisory' => 'Advisories',
            'anomDistinctionHeading' => 'Self-Citation & Concentration Distinction (4 Dimensions)',
            'anomDisclaimer' => 'Editorial Safeguard: Statistical concentration and bibliographic anomalies never establish manipulation or misconduct alone; review domain context before editorial action.',
            'anomNoFindings' => 'Citation distributions, author/venue diversity, year spread, and metadata patterns fall within configured bounds.',
            'anomAuthorNotesHeading' => 'Editorial Citation & Bibliographic Pattern Notes (Domain Context Review):',
            'viewJournalPolicy' => 'Journal Policy',
            'policyKpiScore' => 'Policy Compliance',
            'policyKpiBlocking' => 'Blocking Rules',
            'policyKpiWarnings' => 'Policy Warnings',
            'policyKpiRecs' => 'Recommendations',
            'policyFilterAll' => 'All Rules',
            'policyFilterFailed' => 'Non-Compliant',
            'policyFilterBlocking' => 'Blocking Only',
            'policyFilterPassed' => 'Passed',
            'policyNoViolations' => 'Manuscript satisfies all enabled rules of the active journal policy.',
            'policyAuthorNotesHeading' => 'Journal Editorial Policy Compliance Notes:',
            'policyVersionLabel' => 'Policy Version',
            'viewRevisions' => 'Revision Comparison',
            'revRefsAdded' => 'Refs Added',
            'revRefsRemoved' => 'Refs Removed',
            'revRefsModified' => 'Refs Modified',
            'revResolvedIssues' => 'Resolved Issues',
            'revNewIssues' => 'New Issues',
            'revNoChanges' => 'No substantial changes detected in this dimension.',
            'exportPdf' => 'Export PDF',
            'tabOverview' => 'Overview',
            'tabEvidence' => 'Evidence Explorer',
            'tabReferences' => 'References',
            'tabCitations' => 'Citations & Forensics',
            'tabStructure' => 'Structure & Elements',
            'tabIntegrity' => 'Ethics, Stats & Integrity',
            'tabRevisions' => 'Revisions & Policy',
            'tabAnalytics' => 'Journal Analytics',
            'categoryScoresHeading' => 'Independent Category Scores',
            'recommendationsHeading' => 'Editorial Recommendations',
            'severityHeading' => 'Severity Breakdown',
            'auditHistoryHeading' => 'Audit History & Linked OJS Files',
            'analyticsEmpty' => 'No persisted audit reports exist for this journal yet; real metrics populate automatically after completed audits.',
            'markResolved' => 'Mark Reviewed',
            'subTabFeedback' => 'Author Feedback & Pre-Review Assistant',
            'feedbackNoAutoSendNotice' => 'Editorial Safeguard: Messages are NEVER sent automatically to authors. Review, edit, approve/reject items below, then copy to OJS Editorial Communication.',
            'feedbackApprove' => 'Approve',
            'feedbackSaveEdit' => 'Save Edit',
            'feedbackReject' => 'Reject',
            'feedbackCopyApproved' => 'Copy Approved Notes',
            'feedbackCopyFull' => 'Copy Full Pre-Review Draft',
            'viewActivePolicy' => 'View Selected Policy',
            'hideActivePolicy' => 'Hide Policy',
        ];
    }
}
