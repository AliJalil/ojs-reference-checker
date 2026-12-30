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
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.grobidUrl" description="plugins.generic.referenceChecker.settings.grobidUrlDescription"}
			{fbvElement type="text" id="grobidUrl" value=$grobidUrl maxlength="255" placeholder="http://localhost:8070"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.minRecentReferencesPct" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="minRecentReferencesPct" value=$minRecentReferencesPct maxlength="3"}
		{/fbvFormSection}

		{fbvFormSection label="plugins.generic.referenceChecker.settings.maxSelfCitationPct" size=$fbvStyles.size.MEDIUM}
			{fbvElement type="text" id="maxSelfCitationPct" value=$maxSelfCitationPct maxlength="3"}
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

	{fbvFormButtons submitText="common.save"}
</form>
