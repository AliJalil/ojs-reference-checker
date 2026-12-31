<script>
	$(function() {ldelim}
		$('#referenceCheckerSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="referenceCheckerSettingsForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="referenceCheckerSettingsNotification"}

	<p class="description">{translate key="plugins.generic.referenceChecker.settings.description"}</p>

	{fbvFormArea id="referenceCheckerMainArea" title="plugins.generic.referenceChecker.settings.title"}
		{fbvFormSection label="plugins.generic.referenceChecker.settings.contactEmail" description="plugins.generic.referenceChecker.settings.contactEmailDescription"}
			{fbvElement type="text" id="contactEmail" value=$contactEmail maxlength="150" placeholder="editor@yourjournal.org"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.verifiedThreshold" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="verifiedThreshold" value=$verifiedThreshold maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.partialThreshold" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="partialThreshold" value=$partialThreshold maxlength="3"}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerDatabasesArea" title="plugins.generic.referenceChecker.settings.databases"}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="enableCrossref" label="plugins.generic.referenceChecker.settings.enableCrossref" checked=$enableCrossref|compare:true}
			{fbvElement type="checkbox" id="enableOpenAlex" label="plugins.generic.referenceChecker.settings.enableOpenAlex" checked=$enableOpenAlex|compare:true}
			{fbvElement type="checkbox" id="enableSemanticScholar" label="plugins.generic.referenceChecker.settings.enableSemanticScholar" checked=$enableSemanticScholar|compare:true}
			{fbvElement type="checkbox" id="enableGoogleBooks" label="plugins.generic.referenceChecker.settings.enableGoogleBooks" checked=$enableGoogleBooks|compare:true}
			{fbvElement type="checkbox" id="enableDataCite" label="plugins.generic.referenceChecker.settings.enableDataCite" checked=$enableDataCite|compare:true}
			{fbvElement type="checkbox" id="enableEuropePmc" label="plugins.generic.referenceChecker.settings.enableEuropePmc" checked=$enableEuropePmc|compare:true}
			{fbvElement type="checkbox" id="enableDoaj" label="plugins.generic.referenceChecker.settings.enableDoaj" checked=$enableDoaj|compare:true}
			{fbvElement type="checkbox" id="enableOpenLibrary" label="plugins.generic.referenceChecker.settings.enableOpenLibrary" checked=$enableOpenLibrary|compare:true}
			{fbvElement type="checkbox" id="enableDblpArxiv" label="plugins.generic.referenceChecker.settings.enableDblpArxiv" checked=$enableDblpArxiv|compare:true}
			{fbvElement type="checkbox" id="enableOpenAire" label="plugins.generic.referenceChecker.settings.enableOpenAire" checked=$enableOpenAire|compare:true}
			{fbvElement type="checkbox" id="enableUrlCheck" label="plugins.generic.referenceChecker.settings.enableUrlCheck" checked=$enableUrlCheck|compare:true}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerAdvancedArea" title="plugins.generic.referenceChecker.settings.advancedTitle"}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="enableOcr" label="plugins.generic.referenceChecker.settings.enableOcr" checked=$enableOcr|compare:true}
			{fbvElement type="checkbox" id="enableAsyncJobs" label="plugins.generic.referenceChecker.settings.enableAsyncJobs" checked=$enableAsyncJobs|compare:true}
			{fbvElement type="checkbox" id="enableStatisticalAudit" label="plugins.generic.referenceChecker.settings.enableStatisticalAudit" checked=$enableStatisticalAudit|compare:true}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.statisticalDiscipline" description="plugins.generic.referenceChecker.settings.statisticalDisciplineDescription"}
			{fbvElement type="select" id="statisticalDiscipline" from=$statisticalDisciplineOptions selected=$statisticalDiscipline translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.grobidUrl" description="plugins.generic.referenceChecker.settings.grobidUrlDescription"}
			{fbvElement type="text" id="grobidUrl" value=$grobidUrl maxlength="255" placeholder="http://localhost:8070"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.localLlmUrl" description="plugins.generic.referenceChecker.settings.localLlmUrlDescription"}
			{fbvElement type="text" id="localLlmUrl" value=$localLlmUrl maxlength="255" placeholder="http://localhost:11434"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.localLlmModel" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="localLlmModel" value=$localLlmModel maxlength="120" placeholder="qwen2.5:7b"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.minRecentReferencesPct" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="minRecentReferencesPct" value=$minRecentReferencesPct maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.maxSelfCitationPct" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="maxSelfCitationPct" value=$maxSelfCitationPct maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.batchMaxConcurrency" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="batchMaxConcurrency" value=$batchMaxConcurrency maxlength="2"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.batchMaxRetries" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="batchMaxRetries" value=$batchMaxRetries maxlength="2"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.batchRetryBackoffSeconds" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="batchRetryBackoffSeconds" value=$batchRetryBackoffSeconds maxlength="3"}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerEthicsArea" title="plugins.generic.referenceChecker.settings.ethicsTitle"}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="enableEthicsAudit" label="plugins.generic.referenceChecker.settings.enableEthicsAudit" checked=$enableEthicsAudit|compare:true}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.ethicsJournalPolicy" description="plugins.generic.referenceChecker.settings.ethicsJournalPolicyDescription"}
			{fbvElement type="select" id="ethicsJournalPolicy" from=$ethicsPolicyOptions selected=$ethicsJournalPolicy translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.ethicsDiscipline"}
			{fbvElement type="select" id="ethicsDiscipline" from=$ethicsDisciplineOptions selected=$ethicsDiscipline translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.ethicsCustomMandatory" description="plugins.generic.referenceChecker.settings.ethicsCustomMandatoryDescription"}
			{fbvElement type="text" id="ethicsCustomMandatory" value=$ethicsCustomMandatory maxlength="255" placeholder="ethics_approval,conflict_of_interest,funding,data_availability"}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerImageArea" title="plugins.generic.referenceChecker.settings.imageTitle"}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="enableImageAudit" label="plugins.generic.referenceChecker.settings.enableImageAudit" checked=$enableImageAudit|compare:true}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.imageSensitivity"}
			{fbvElement type="select" id="imageSensitivity" from=$imageSensitivityOptions selected=$imageSensitivity translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

        {fbvFormSection list=true}
            {fbvElement type="checkbox" id="enableAbstractAudit" label="plugins.generic.referenceChecker.settings.enableAbstractAudit" checked=$enableAbstractAudit|compare:true}
            {fbvElement type="checkbox" id="enableStructureAudit" label="plugins.generic.referenceChecker.settings.enableStructureAudit" checked=$enableStructureAudit|compare:true}
            {fbvElement type="checkbox" id="enableTextReuseAudit" label="plugins.generic.referenceChecker.settings.enableTextReuseAudit" checked=$enableTextReuseAudit|compare:true}
            {fbvElement type="checkbox" id="enableAnomalyDetector" label="plugins.generic.referenceChecker.settings.enableAnomalyDetector" checked=$enableAnomalyDetector|compare:true}
        {/fbvFormSection}

        {fbvFormSection label="plugins.generic.referenceChecker.settings.anomalyMaxAuthorPct" size=$fbvStyles.size.MEDIUM}
            {fbvElement type="text" id="anomalyMaxAuthorPct" value=$anomalyMaxAuthorPct maxlength="3"}
        {/fbvFormSection}

        {fbvFormSection label="plugins.generic.referenceChecker.settings.anomalyMaxJournalPct" size=$fbvStyles.size.MEDIUM}
            {fbvElement type="text" id="anomalyMaxJournalPct" value=$anomalyMaxJournalPct maxlength="3"}
        {/fbvFormSection}

        {fbvFormSection label="plugins.generic.referenceChecker.settings.anomalyMaxJournalSelfPct" size=$fbvStyles.size.MEDIUM}
            {fbvElement type="text" id="anomalyMaxJournalSelfPct" value=$anomalyMaxJournalSelfPct maxlength="3"}
        {/fbvFormSection}

        {fbvFormSection label="plugins.generic.referenceChecker.settings.anomalyMaxInstitutionPct" size=$fbvStyles.size.MEDIUM}
            {fbvElement type="text" id="anomalyMaxInstitutionPct" value=$anomalyMaxInstitutionPct maxlength="3"}
        {/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.structureDiscipline"}
			{fbvElement type="select" id="structureDiscipline" from=$structureDisciplineOptions selected=$structureDiscipline translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.structureTemplate"}
			{fbvElement type="select" id="structureTemplate" from=$structureTemplateOptions selected=$structureTemplate translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.structureCustomSections"}
			{fbvElement type="text" id="structureCustomSections" value=$structureCustomSections maxlength="255" placeholder="abstract,keywords,introduction,methods,results,discussion,conclusion,references"}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerCrossRefArea" title="plugins.generic.referenceChecker.settings.crossRefTitle"}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="checkTables" label="plugins.generic.referenceChecker.settings.checkTables" checked=$checkTables|compare:true}
			{fbvElement type="checkbox" id="checkFigures" label="plugins.generic.referenceChecker.settings.checkFigures" checked=$checkFigures|compare:true}
			{fbvElement type="checkbox" id="checkImages" label="plugins.generic.referenceChecker.settings.checkImages" checked=$checkImages|compare:true}
			{fbvElement type="checkbox" id="checkEquations" label="plugins.generic.referenceChecker.settings.checkEquations" checked=$checkEquations|compare:true}
			{fbvElement type="checkbox" id="checkAppendices" label="plugins.generic.referenceChecker.settings.checkAppendices" checked=$checkAppendices|compare:true}
			{fbvElement type="checkbox" id="checkAlgorithms" label="plugins.generic.referenceChecker.settings.checkAlgorithms" checked=$checkAlgorithms|compare:true}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="referenceCheckerPolicyEngineArea" title="plugins.generic.referenceChecker.settings.policyEngineTitle"}
		<p class="description"><strong>{translate key="plugins.generic.referenceChecker.settings.policyActiveVersion"}:</strong> {$policyVersionInfo|escape}</p>

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyTemplate" description="plugins.generic.referenceChecker.settings.policyTemplateDescription"}
			{fbvElement type="select" id="policyTemplate" from=$policyTemplateOptions selected=$policyTemplate translate=false size=$fbvStyles.size.LARGE}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyName" size=$fbvStyles.size.LARGE}
			{fbvElement type="text" id="policyName" value=$policyName maxlength="190"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyRefMin" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyRefMin" value=$policyRefMin maxlength="4"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyRefMax" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyRefMax" value=$policyRefMax maxlength="4"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyRefSeverity"}
			{fbvElement type="select" id="policyRefSeverity" from=$policySeverityOptions selected=$policyRefSeverity translate=false size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyAllowedStyles"}
			{fbvElement type="text" id="policyAllowedStyles" value=$policyAllowedStyles maxlength="120" placeholder="numbered,author_year,footnotes"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyAbsMinWords" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyAbsMinWords" value=$policyAbsMinWords maxlength="4"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyAbsMaxWords" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyAbsMaxWords" value=$policyAbsMaxWords maxlength="4"}
		{/fbvFormSection}

		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="policyAbsRequireStructured" label="plugins.generic.referenceChecker.settings.policyAbsRequireStructured" checked=$policyAbsRequireStructured|compare:true}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyKeywordMin" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyKeywordMin" value=$policyKeywordMin maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyKeywordMax" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyKeywordMax" value=$policyKeywordMax maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyBodyMinWords" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyBodyMinWords" value=$policyBodyMinWords maxlength="6"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyBodyMaxWords" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyBodyMaxWords" value=$policyBodyMaxWords maxlength="6"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyMaxTables" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyMaxTables" value=$policyMaxTables maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyMaxFigures" size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="policyMaxFigures" value=$policyMaxFigures maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyRequiredGuidelines"}
			{fbvElement type="text" id="policyRequiredGuidelines" value=$policyRequiredGuidelines maxlength="150" placeholder="CONSORT,PRISMA,STROBE,CARE,ARRIVE"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyOverridesJson" description="plugins.generic.referenceChecker.settings.policyOverridesJsonDescription"}
			{fbvElement type="textarea" id="policyOverridesJson" value=$policyOverridesJson rows=8}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.policyChangeNote" size=$fbvStyles.size.LARGE}
			{fbvElement type="text" id="policyChangeNote" value=$policyChangeNote maxlength="255" placeholder="Editorial board update reason..."}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
