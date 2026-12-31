<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\form;

use APP\plugins\generic\referenceChecker\classes\EditorialPolicyRepository;
use APP\plugins\generic\referenceChecker\ReferenceCheckerPlugin;
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
use APP\plugins\generic\referenceChecker\services\SecurityGuard;
use APP\template\TemplateManager;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorEmail;
use PKP\form\validation\FormValidatorPost;

class ReferenceCheckerSettingsForm extends Form
{
    private ReferenceCheckerPlugin $plugin;
    private int $contextId;

    public function __construct(ReferenceCheckerPlugin $plugin, int $contextId)
    {
        $this->plugin = $plugin;
        $this->contextId = $contextId;

        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorEmail(
            $this,
            'contactEmail',
            'optional',
            'user.profile.form.emailRequired'
        ));
    }

    public function initData(): void
    {
        $contextId = $this->contextId;
        $this->setData('contactEmail', (string) ($this->plugin->getSetting($contextId, 'contactEmail') ?? ''));
        $this->setData('verifiedThreshold', (int) ($this->plugin->getSetting($contextId, 'verifiedThreshold') ?? ReferenceCheckerPlugin::DEFAULT_VERIFIED_THRESHOLD));
        $this->setData('partialThreshold', (int) ($this->plugin->getSetting($contextId, 'partialThreshold') ?? ReferenceCheckerPlugin::DEFAULT_PARTIAL_THRESHOLD));
        $this->setData('enableCrossref', $this->plugin->getSetting($contextId, 'enableCrossref') ?? true);
        $this->setData('enableOpenAlex', $this->plugin->getSetting($contextId, 'enableOpenAlex') ?? true);
        $this->setData('enableSemanticScholar', $this->plugin->getSetting($contextId, 'enableSemanticScholar') ?? true);
        $this->setData('enableGoogleBooks', $this->plugin->getSetting($contextId, 'enableGoogleBooks') ?? true);
        $this->setData('enableDataCite', $this->plugin->getSetting($contextId, 'enableDataCite') ?? true);
        $this->setData('enableEuropePmc', $this->plugin->getSetting($contextId, 'enableEuropePmc') ?? true);
        $this->setData('enableDoaj', $this->plugin->getSetting($contextId, 'enableDoaj') ?? true);
        $this->setData('enableOpenLibrary', $this->plugin->getSetting($contextId, 'enableOpenLibrary') ?? true);
        $this->setData('enableDblpArxiv', $this->plugin->getSetting($contextId, 'enableDblpArxiv') ?? true);
        $this->setData('enableOpenAire', $this->plugin->getSetting($contextId, 'enableOpenAire') ?? true);
        $this->setData('enableUrlCheck', $this->plugin->getSetting($contextId, 'enableUrlCheck') ?? true);
        $this->setData('enableOcr', $this->plugin->getSetting($contextId, 'enableOcr') ?? true);
        $this->setData('grobidUrl', (string) ($this->plugin->getSetting($contextId, 'grobidUrl') ?? ''));
        $this->setData('localLlmUrl', (string) ($this->plugin->getSetting($contextId, 'localLlmUrl') ?? ''));
        $this->setData('localLlmModel', (string) ($this->plugin->getSetting($contextId, 'localLlmModel') ?? ''));
        $this->setData('minRecentReferencesPct', (int) ($this->plugin->getSetting($contextId, 'minRecentReferencesPct') ?? 30));
        $this->setData('maxSelfCitationPct', (int) ($this->plugin->getSetting($contextId, 'maxSelfCitationPct') ?? 25));
        $this->setData('enableAsyncJobs', $this->plugin->getSetting($contextId, 'enableAsyncJobs') ?? false);
        $this->setData('batchMaxConcurrency', (int) ($this->plugin->getSetting($contextId, 'batchMaxConcurrency') ?? 2));
        $this->setData('batchMaxRetries', (int) ($this->plugin->getSetting($contextId, 'batchMaxRetries') ?? 2));
        $this->setData('batchRetryBackoffSeconds', (int) ($this->plugin->getSetting($contextId, 'batchRetryBackoffSeconds') ?? 30));
        $this->setData('enableStatisticalAudit', $this->plugin->getSetting($contextId, 'enableStatisticalAudit') ?? true);
        $this->setData('statisticalDiscipline', (string) ($this->plugin->getSetting($contextId, 'statisticalDiscipline') ?? 'auto'));
        $this->setData('enableEthicsAudit', $this->plugin->getSetting($contextId, 'enableEthicsAudit') ?? true);
        $this->setData('ethicsJournalPolicy', (string) ($this->plugin->getSetting($contextId, 'ethicsJournalPolicy') ?? 'standard_icmje'));
        $this->setData('ethicsDiscipline', (string) ($this->plugin->getSetting($contextId, 'ethicsDiscipline') ?? 'auto'));
        $this->setData('ethicsCustomMandatory', (string) ($this->plugin->getSetting($contextId, 'ethicsCustomMandatory') ?? ''));
        $this->setData('enableImageAudit', $this->plugin->getSetting($contextId, 'enableImageAudit') ?? true);
        $this->setData('imageSensitivity', (string) ($this->plugin->getSetting($contextId, 'imageSensitivity') ?? 'balanced'));
        $this->setData('enableAbstractAudit', $this->plugin->getSetting($contextId, 'enableAbstractAudit') ?? true);
        $this->setData('enableStructureAudit', $this->plugin->getSetting($contextId, 'enableStructureAudit') ?? true);
        $this->setData('enableTextReuseAudit', $this->plugin->getSetting($contextId, 'enableTextReuseAudit') ?? true);
        $this->setData('enableAnomalyDetector', $this->plugin->getSetting($contextId, 'enableAnomalyDetector') ?? true);
        $this->setData('anomalyMaxAuthorPct', (int) ($this->plugin->getSetting($contextId, 'anomalyMaxAuthorPct') ?? 30));
        $this->setData('anomalyMaxJournalPct', (int) ($this->plugin->getSetting($contextId, 'anomalyMaxJournalPct') ?? 35));
        $this->setData('anomalyMaxJournalSelfPct', (int) ($this->plugin->getSetting($contextId, 'anomalyMaxJournalSelfPct') ?? 20));
        $this->setData('anomalyMaxInstitutionPct', (int) ($this->plugin->getSetting($contextId, 'anomalyMaxInstitutionPct') ?? 30));
        $this->setData('structureDiscipline', (string) ($this->plugin->getSetting($contextId, 'structureDiscipline') ?? 'auto'));
        $this->setData('structureTemplate', (string) ($this->plugin->getSetting($contextId, 'structureTemplate') ?? 'auto_by_discipline'));
        $this->setData('structureCustomSections', (string) ($this->plugin->getSetting($contextId, 'structureCustomSections') ?? ''));
        $this->setData('checkTables', $this->plugin->getSetting($contextId, 'checkTables') ?? true);
        $this->setData('checkFigures', $this->plugin->getSetting($contextId, 'checkFigures') ?? true);
        $this->setData('checkImages', $this->plugin->getSetting($contextId, 'checkImages') ?? true);
        $this->setData('checkEquations', $this->plugin->getSetting($contextId, 'checkEquations') ?? true);
        $this->setData('checkAppendices', $this->plugin->getSetting($contextId, 'checkAppendices') ?? true);
        $this->setData('checkAlgorithms', $this->plugin->getSetting($contextId, 'checkAlgorithms') ?? true);

        $activePolicy = null;
        if ($contextId > 0) {
            try {
                $activePolicy = (new EditorialPolicyRepository())->getActivePolicy($contextId);
            } catch (\Throwable) {
                $activePolicy = null;
            }
        }
        if ($activePolicy === null) {
            $activePolicy = PolicyTemplateRegistry::sanitizePolicy([
                'context_id' => $contextId,
                'template_id' => 'standard_peer_review',
            ], $contextId);
        }
        $pRules = $activePolicy['rules'];
        $this->setData('policyTemplate', (string) ($activePolicy['template_id'] ?? 'standard_peer_review'));
        $this->setData('policyName', (string) ($activePolicy['policy_name'] ?? ''));
        $this->setData('policyVersionInfo', 'v' . (int) ($activePolicy['version_number'] ?? 1) . ' (' . substr((string) ($activePolicy['policy_hash'] ?? ''), 0, 10) . ')');
        $this->setData('policyRefMin', (int) ($pRules['reference_count']['min'] ?? 15));
        $this->setData('policyRefMax', (int) ($pRules['reference_count']['max'] ?? 120));
        $this->setData('policyRefSeverity', (string) ($pRules['reference_count']['severity'] ?? 'warning'));
        $this->setData('policyAbsMinWords', (int) ($pRules['abstract_length']['min_words'] ?? 120));
        $this->setData('policyAbsMaxWords', (int) ($pRules['abstract_length']['max_words'] ?? 350));
        $this->setData('policyAbsRequireStructured', !empty($pRules['abstract_length']['require_structured']));
        $this->setData('policyKeywordMin', (int) ($pRules['keyword_count']['min'] ?? 3));
        $this->setData('policyKeywordMax', (int) ($pRules['keyword_count']['max'] ?? 8));
        $this->setData('policyBodyMinWords', (int) ($pRules['manuscript_word_limit']['min_words'] ?? 2000));
        $this->setData('policyBodyMaxWords', (int) ($pRules['manuscript_word_limit']['max_words'] ?? 10000));
        $this->setData('policyMaxTables', (int) ($pRules['figure_table_limits']['max_tables'] ?? 8));
        $this->setData('policyMaxFigures', (int) ($pRules['figure_table_limits']['max_figures'] ?? 8));
        $this->setData('policyRequiredGuidelines', implode(',', $pRules['reporting_guidelines']['required_guidelines'] ?? []));
        $this->setData('policyAllowedStyles', implode(',', $pRules['citation_style']['allowed_styles'] ?? ['numbered', 'author_year', 'footnotes']));
        $this->setData('policyOverridesJson', json_encode($pRules, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $this->setData('policyChangeNote', '');
    }

    public function readInputData(): void
    {
        $this->readUserVars([
            'contactEmail',
            'verifiedThreshold',
            'partialThreshold',
            'enableCrossref',
            'enableOpenAlex',
            'enableSemanticScholar',
            'enableGoogleBooks',
            'enableDataCite',
            'enableEuropePmc',
            'enableDoaj',
            'enableOpenLibrary',
            'enableDblpArxiv',
            'enableOpenAire',
            'enableUrlCheck',
            'enableOcr',
            'grobidUrl',
            'localLlmUrl',
            'localLlmModel',
            'minRecentReferencesPct',
            'maxSelfCitationPct',
            'enableAsyncJobs',
            'batchMaxConcurrency',
            'batchMaxRetries',
            'batchRetryBackoffSeconds',
            'enableStatisticalAudit',
            'statisticalDiscipline',
            'enableEthicsAudit',
            'ethicsJournalPolicy',
            'ethicsDiscipline',
            'ethicsCustomMandatory',
            'enableImageAudit',
            'imageSensitivity',
            'enableAbstractAudit',
            'enableStructureAudit',
            'enableTextReuseAudit',
            'enableAnomalyDetector',
            'anomalyMaxAuthorPct',
            'anomalyMaxJournalPct',
            'anomalyMaxJournalSelfPct',
            'anomalyMaxInstitutionPct',
            'structureDiscipline',
            'structureTemplate',
            'structureCustomSections',
            'checkTables',
            'checkFigures',
            'checkImages',
            'checkEquations',
            'checkAppendices',
            'checkAlgorithms',
            'policyTemplate',
            'policyName',
            'policyRefMin',
            'policyRefMax',
            'policyRefSeverity',
            'policyAbsMinWords',
            'policyAbsMaxWords',
            'policyAbsRequireStructured',
            'policyKeywordMin',
            'policyKeywordMax',
            'policyBodyMinWords',
            'policyBodyMaxWords',
            'policyMaxTables',
            'policyMaxFigures',
            'policyRequiredGuidelines',
            'policyAllowedStyles',
            'policyOverridesJson',
            'policyChangeNote',
        ]);
    }

    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign('pluginName', $this->plugin->getName());
        $templateMgr->assign('statisticalDisciplineOptions', [
            'auto' => __('plugins.generic.referenceChecker.settings.discipline.auto'),
            'general_empirical' => __('plugins.generic.referenceChecker.settings.discipline.general_empirical'),
            'medicine_clinical' => __('plugins.generic.referenceChecker.settings.discipline.medicine_clinical'),
            'social_education' => __('plugins.generic.referenceChecker.settings.discipline.social_education'),
            'engineering_cs' => __('plugins.generic.referenceChecker.settings.discipline.engineering_cs'),
            'humanities_qualitative' => __('plugins.generic.referenceChecker.settings.discipline.humanities_qualitative'),
        ]);
        $templateMgr->assign('imageSensitivityOptions', [
            'balanced' => __('plugins.generic.referenceChecker.settings.imageSensitivity.balanced'),
            'strict' => __('plugins.generic.referenceChecker.settings.imageSensitivity.strict'),
            'conservative' => __('plugins.generic.referenceChecker.settings.imageSensitivity.conservative'),
        ]);
        $templateMgr->assign('ethicsPolicyOptions', [
            'standard_icmje' => __('plugins.generic.referenceChecker.settings.ethicsPolicy.standard_icmje'),
            'strict_biomedical' => __('plugins.generic.referenceChecker.settings.ethicsPolicy.strict_biomedical'),
            'open_science' => __('plugins.generic.referenceChecker.settings.ethicsPolicy.open_science'),
            'humanities_minimal' => __('plugins.generic.referenceChecker.settings.ethicsPolicy.humanities_minimal'),
        ]);
        $templateMgr->assign('ethicsDisciplineOptions', [
            'auto' => __('plugins.generic.referenceChecker.settings.discipline.auto'),
            'general_empirical' => __('plugins.generic.referenceChecker.settings.discipline.general_empirical'),
            'medicine_clinical' => __('plugins.generic.referenceChecker.settings.discipline.medicine_clinical'),
            'animal_preclinical' => __('plugins.generic.referenceChecker.settings.discipline.animal_preclinical'),
            'social_education' => __('plugins.generic.referenceChecker.settings.discipline.social_education'),
            'engineering_cs' => __('plugins.generic.referenceChecker.settings.discipline.engineering_cs'),
            'humanities_qualitative' => __('plugins.generic.referenceChecker.settings.discipline.humanities_qualitative'),
        ]);
        $templateMgr->assign('structureDisciplineOptions', [
            'auto' => __('plugins.generic.referenceChecker.settings.discipline.auto'),
            'medical_sciences' => __('plugins.generic.referenceChecker.settings.structureDisc.medical_sciences'),
            'engineering' => __('plugins.generic.referenceChecker.settings.structureDisc.engineering'),
            'computer_science' => __('plugins.generic.referenceChecker.settings.structureDisc.computer_science'),
            'natural_sciences' => __('plugins.generic.referenceChecker.settings.structureDisc.natural_sciences'),
            'humanities' => __('plugins.generic.referenceChecker.settings.structureDisc.humanities'),
            'social_sciences' => __('plugins.generic.referenceChecker.settings.structureDisc.social_sciences'),
        ]);
        $templateMgr->assign('structureTemplateOptions', [
            'auto_by_discipline' => __('plugins.generic.referenceChecker.settings.structureTpl.auto_by_discipline'),
            'imrad_standard' => __('plugins.generic.referenceChecker.settings.structureTpl.imrad_standard'),
            'ieee_cs_engineering' => __('plugins.generic.referenceChecker.settings.structureTpl.ieee_cs_engineering'),
            'apa_social_science' => __('plugins.generic.referenceChecker.settings.structureTpl.apa_social_science'),
            'humanities_monograph' => __('plugins.generic.referenceChecker.settings.structureTpl.humanities_monograph'),
        ]);
        $templateOptions = [];
        foreach (PolicyTemplateRegistry::getTemplateCatalog() as $tpl) {
            $templateOptions[$tpl['template_id']] = $tpl['name_en'] . ' / ' . $tpl['name_ar'];
        }
        $templateMgr->assign('policyTemplateOptions', $templateOptions);
        $templateMgr->assign('policySeverityOptions', [
            'blocking' => __('plugins.generic.referenceChecker.settings.policySeverity.blocking'),
            'warning' => __('plugins.generic.referenceChecker.settings.policySeverity.warning'),
            'recommendation' => __('plugins.generic.referenceChecker.settings.policySeverity.recommendation'),
        ]);
        return parent::fetch($request, $template, $display);
    }

    public function validate($callHooks = true): bool
    {
        $grobidUrl = trim((string) $this->getData('grobidUrl'));
        if ($grobidUrl !== '' && !SecurityGuard::validateConfiguredServiceUrl($grobidUrl)) {
            $this->addError('grobidUrl', 'Invalid or unsafe GROBID endpoint URL. Only valid HTTP/HTTPS non-metadata endpoints are permitted.');
        }
        $localLlmUrl = trim((string) $this->getData('localLlmUrl'));
        if ($localLlmUrl !== '' && !SecurityGuard::validateConfiguredServiceUrl($localLlmUrl)) {
            $this->addError('localLlmUrl', 'Invalid or unsafe Local LLM endpoint URL. Only valid HTTP/HTTPS non-metadata endpoints are permitted.');
        }
        return parent::validate($callHooks);
    }

    public function execute(...$functionArgs)
    {
        $contextId = $this->contextId;
        $verified = max(40, min(98, (int) $this->getData('verifiedThreshold')));
        $partial = max(20, min($verified - 5, (int) $this->getData('partialThreshold')));

        $this->plugin->updateSetting($contextId, 'contactEmail', trim((string) $this->getData('contactEmail')), 'string');
        $this->plugin->updateSetting($contextId, 'verifiedThreshold', $verified, 'int');
        $this->plugin->updateSetting($contextId, 'partialThreshold', $partial, 'int');
        $this->plugin->updateSetting($contextId, 'enableCrossref', (bool) $this->getData('enableCrossref'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableOpenAlex', (bool) $this->getData('enableOpenAlex'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableSemanticScholar', (bool) $this->getData('enableSemanticScholar'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableGoogleBooks', (bool) $this->getData('enableGoogleBooks'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableDataCite', (bool) $this->getData('enableDataCite'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableEuropePmc', (bool) $this->getData('enableEuropePmc'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableDoaj', (bool) $this->getData('enableDoaj'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableOpenLibrary', (bool) $this->getData('enableOpenLibrary'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableDblpArxiv', (bool) $this->getData('enableDblpArxiv'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableOpenAire', (bool) $this->getData('enableOpenAire'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableUrlCheck', (bool) $this->getData('enableUrlCheck'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableOcr', (bool) $this->getData('enableOcr'), 'bool');
        $this->plugin->updateSetting($contextId, 'grobidUrl', trim((string) $this->getData('grobidUrl')), 'string');
        $this->plugin->updateSetting($contextId, 'localLlmUrl', trim((string) $this->getData('localLlmUrl')), 'string');
        $this->plugin->updateSetting($contextId, 'localLlmModel', trim((string) $this->getData('localLlmModel')), 'string');
        $this->plugin->updateSetting($contextId, 'minRecentReferencesPct', max(0, min(100, (int) $this->getData('minRecentReferencesPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'maxSelfCitationPct', max(0, min(100, (int) $this->getData('maxSelfCitationPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'enableAsyncJobs', (bool) $this->getData('enableAsyncJobs'), 'bool');
        $this->plugin->updateSetting($contextId, 'batchMaxConcurrency', max(1, min(8, (int) $this->getData('batchMaxConcurrency'))), 'int');
        $this->plugin->updateSetting($contextId, 'batchMaxRetries', max(0, min(5, (int) $this->getData('batchMaxRetries'))), 'int');
        $this->plugin->updateSetting($contextId, 'batchRetryBackoffSeconds', max(5, min(600, (int) $this->getData('batchRetryBackoffSeconds'))), 'int');
        $this->plugin->updateSetting($contextId, 'enableStatisticalAudit', (bool) $this->getData('enableStatisticalAudit'), 'bool');
        $disc = trim((string) $this->getData('statisticalDiscipline'));
        $validDiscs = ['auto', 'general_empirical', 'medicine_clinical', 'social_education', 'engineering_cs', 'humanities_qualitative'];
        $this->plugin->updateSetting($contextId, 'statisticalDiscipline', in_array($disc, $validDiscs, true) ? $disc : 'auto', 'string');
        $this->plugin->updateSetting($contextId, 'enableEthicsAudit', (bool) $this->getData('enableEthicsAudit'), 'bool');
        $ePol = trim((string) $this->getData('ethicsJournalPolicy'));
        $validPolicies = ['standard_icmje', 'strict_biomedical', 'open_science', 'humanities_minimal'];
        $this->plugin->updateSetting($contextId, 'ethicsJournalPolicy', in_array($ePol, $validPolicies, true) ? $ePol : 'standard_icmje', 'string');
        $eDisc = trim((string) $this->getData('ethicsDiscipline'));
        $validEDiscs = ['auto', 'general_empirical', 'medicine_clinical', 'animal_preclinical', 'social_education', 'engineering_cs', 'humanities_qualitative'];
        $this->plugin->updateSetting($contextId, 'ethicsDiscipline', in_array($eDisc, $validEDiscs, true) ? $eDisc : 'auto', 'string');
        $this->plugin->updateSetting($contextId, 'ethicsCustomMandatory', trim((string) $this->getData('ethicsCustomMandatory')), 'string');
        $this->plugin->updateSetting($contextId, 'enableImageAudit', (bool) $this->getData('enableImageAudit'), 'bool');
        $imgSens = trim((string) $this->getData('imageSensitivity'));
        $this->plugin->updateSetting($contextId, 'imageSensitivity', in_array($imgSens, ['balanced', 'strict', 'conservative'], true) ? $imgSens : 'balanced', 'string');
        $this->plugin->updateSetting($contextId, 'enableAbstractAudit', (bool) $this->getData('enableAbstractAudit'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableStructureAudit', (bool) $this->getData('enableStructureAudit'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableTextReuseAudit', (bool) $this->getData('enableTextReuseAudit'), 'bool');
        $this->plugin->updateSetting($contextId, 'enableAnomalyDetector', (bool) $this->getData('enableAnomalyDetector'), 'bool');
        $this->plugin->updateSetting($contextId, 'anomalyMaxAuthorPct', max(10, min(100, (int) $this->getData('anomalyMaxAuthorPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'anomalyMaxJournalPct', max(10, min(100, (int) $this->getData('anomalyMaxJournalPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'anomalyMaxJournalSelfPct', max(0, min(100, (int) $this->getData('anomalyMaxJournalSelfPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'anomalyMaxInstitutionPct', max(10, min(100, (int) $this->getData('anomalyMaxInstitutionPct'))), 'int');
        $sDisc = trim((string) $this->getData('structureDiscipline'));
        $validSDiscs = ['auto', 'medical_sciences', 'engineering', 'computer_science', 'natural_sciences', 'humanities', 'social_sciences'];
        $this->plugin->updateSetting($contextId, 'structureDiscipline', in_array($sDisc, $validSDiscs, true) ? $sDisc : 'auto', 'string');
        $sTpl = trim((string) $this->getData('structureTemplate'));
        $validSTpls = ['auto_by_discipline', 'imrad_standard', 'ieee_cs_engineering', 'apa_social_science', 'humanities_monograph'];
        $this->plugin->updateSetting($contextId, 'structureTemplate', in_array($sTpl, $validSTpls, true) ? $sTpl : 'auto_by_discipline', 'string');
        $this->plugin->updateSetting($contextId, 'structureCustomSections', trim((string) $this->getData('structureCustomSections')), 'string');
        $this->plugin->updateSetting($contextId, 'checkTables', (bool) $this->getData('checkTables'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkFigures', (bool) $this->getData('checkFigures'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkImages', (bool) $this->getData('checkImages'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkEquations', (bool) $this->getData('checkEquations'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkAppendices', (bool) $this->getData('checkAppendices'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkAlgorithms', (bool) $this->getData('checkAlgorithms'), 'bool');

        if ($contextId > 0) {
            try {
                $policyRepo = new EditorialPolicyRepository();
                $current = $policyRepo->getActivePolicy($contextId);
                $tplId = trim((string) $this->getData('policyTemplate')) ?: (string) $current['template_id'];

                $jsonOverrides = json_decode((string) $this->getData('policyOverridesJson'), true);
                $rules = is_array($jsonOverrides) ? $jsonOverrides : ($current['rules'] ?? []);

                $rules['reference_count']['min'] = (int) $this->getData('policyRefMin');
                $rules['reference_count']['max'] = (int) $this->getData('policyRefMax');
                $rules['reference_count']['severity'] = (string) $this->getData('policyRefSeverity');
                $rules['reference_recency']['min_recent_5y_pct'] = max(0, min(100, (int) $this->getData('minRecentReferencesPct')));
                $rules['citation_style']['allowed_styles'] = array_values(array_filter(array_map('trim', explode(',', (string) $this->getData('policyAllowedStyles')))));
                $rules['abstract_length']['min_words'] = (int) $this->getData('policyAbsMinWords');
                $rules['abstract_length']['max_words'] = (int) $this->getData('policyAbsMaxWords');
                $rules['abstract_length']['require_structured'] = (bool) $this->getData('policyAbsRequireStructured');
                $rules['keyword_count']['min'] = (int) $this->getData('policyKeywordMin');
                $rules['keyword_count']['max'] = (int) $this->getData('policyKeywordMax');
                $rules['manuscript_word_limit']['min_words'] = (int) $this->getData('policyBodyMinWords');
                $rules['manuscript_word_limit']['max_words'] = (int) $this->getData('policyBodyMaxWords');
                $rules['figure_table_limits']['max_tables'] = (int) $this->getData('policyMaxTables');
                $rules['figure_table_limits']['max_figures'] = (int) $this->getData('policyMaxFigures');
                $reqGuidelines = array_values(array_filter(array_map('trim', explode(',', (string) $this->getData('policyRequiredGuidelines')))));
                $rules['reporting_guidelines']['required_guidelines'] = $reqGuidelines;
                $rules['reporting_guidelines']['enabled'] = $reqGuidelines !== [];
                $rules['ethics_disclosures']['ethics_policy'] = in_array($ePol, $validPolicies, true) ? $ePol : 'standard_icmje';
                if (trim((string) $this->getData('ethicsCustomMandatory')) !== '') {
                    $rules['ethics_disclosures']['mandatory_declarations'] = array_values(array_filter(array_map('trim', explode(',', (string) $this->getData('ethicsCustomMandatory')))));
                }
                if (trim((string) $this->getData('structureCustomSections')) !== '') {
                    $rules['required_sections']['sections'] = array_values(array_filter(array_map('trim', explode(',', (string) $this->getData('structureCustomSections')))));
                }

                $candidate = PolicyTemplateRegistry::sanitizePolicy([
                    'context_id' => $contextId,
                    'template_id' => $tplId,
                    'policy_name' => trim((string) $this->getData('policyName')),
                    'rules' => $rules,
                ], $contextId);

                $note = trim((string) $this->getData('policyChangeNote'));
                if ($candidate['policy_hash'] !== ($current['policy_hash'] ?? '')
                    || $candidate['policy_name'] !== ($current['policy_name'] ?? '')
                    || $note !== ''
                ) {
                    $policyRepo->savePolicyVersion($contextId, $candidate, null, $note !== '' ? $note : 'Updated from OJS Journal Settings');
                }
            } catch (\Throwable) {
                // Keep core plugin settings save atomic even if policy table fails
            }
        }

        parent::execute(...$functionArgs);
    }
}
