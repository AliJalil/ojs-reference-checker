<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\form;

use APP\plugins\generic\referenceChecker\ReferenceCheckerPlugin;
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
        $this->setData('minRecentReferencesPct', (int) ($this->plugin->getSetting($contextId, 'minRecentReferencesPct') ?? 30));
        $this->setData('maxSelfCitationPct', (int) ($this->plugin->getSetting($contextId, 'maxSelfCitationPct') ?? 25));
        $this->setData('enableAsyncJobs', $this->plugin->getSetting($contextId, 'enableAsyncJobs') ?? false);
        $this->setData('checkTables', $this->plugin->getSetting($contextId, 'checkTables') ?? true);
        $this->setData('checkFigures', $this->plugin->getSetting($contextId, 'checkFigures') ?? true);
        $this->setData('checkImages', $this->plugin->getSetting($contextId, 'checkImages') ?? true);
        $this->setData('checkEquations', $this->plugin->getSetting($contextId, 'checkEquations') ?? true);
        $this->setData('checkAppendices', $this->plugin->getSetting($contextId, 'checkAppendices') ?? true);
        $this->setData('checkAlgorithms', $this->plugin->getSetting($contextId, 'checkAlgorithms') ?? true);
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
            'minRecentReferencesPct',
            'maxSelfCitationPct',
            'enableAsyncJobs',
            'checkTables',
            'checkFigures',
            'checkImages',
            'checkEquations',
            'checkAppendices',
            'checkAlgorithms',
        ]);
    }

    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign('pluginName', $this->plugin->getName());
        return parent::fetch($request, $template, $display);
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
        $this->plugin->updateSetting($contextId, 'minRecentReferencesPct', max(0, min(100, (int) $this->getData('minRecentReferencesPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'maxSelfCitationPct', max(0, min(100, (int) $this->getData('maxSelfCitationPct'))), 'int');
        $this->plugin->updateSetting($contextId, 'enableAsyncJobs', (bool) $this->getData('enableAsyncJobs'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkTables', (bool) $this->getData('checkTables'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkFigures', (bool) $this->getData('checkFigures'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkImages', (bool) $this->getData('checkImages'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkEquations', (bool) $this->getData('checkEquations'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkAppendices', (bool) $this->getData('checkAppendices'), 'bool');
        $this->plugin->updateSetting($contextId, 'checkAlgorithms', (bool) $this->getData('checkAlgorithms'), 'bool');

        parent::execute(...$functionArgs);
    }
}
