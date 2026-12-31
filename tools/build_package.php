<?php

declare(strict_types=1);

/**
 * Builds dist/referenceChecker.tar.gz ready for OJS 3.5.0.7 plugin upload.
 * Top-level archive folder is "referenceChecker/".
 */

$rootDir = dirname(__DIR__);
$pluginDir = $rootDir . DIRECTORY_SEPARATOR . 'referenceChecker';
$distDir = $rootDir . DIRECTORY_SEPARATOR . 'dist';
$tarPath = $distDir . DIRECTORY_SEPARATOR . 'referenceChecker.tar';
$tgzPath = $distDir . DIRECTORY_SEPARATOR . 'referenceChecker.tar.gz';

if (!is_dir($pluginDir)) {
    fwrite(STDERR, "Plugin directory not found: {$pluginDir}\n");
    exit(1);
}

if (!is_dir($distDir) && !mkdir($distDir, 0775, true) && !is_dir($distDir)) {
    fwrite(STDERR, "Failed to create dist directory: {$distDir}\n");
    exit(1);
}

foreach ([$tarPath, $tgzPath] as $oldFile) {
    if (is_file($oldFile)) {
        @unlink($oldFile);
    }
}

$phar = new PharData($tarPath);
$phar->addEmptyDir('referenceChecker');
if (isset($phar['referenceChecker'])) {
    @$phar['referenceChecker']->chmod(0755);
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($pluginDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

$added = 0;
/** @var SplFileInfo $file */
foreach ($iterator as $file) {
    $fullPath = $file->getPathname();
    $relative = str_replace('\\', '/', substr($fullPath, strlen($pluginDir) + 1));

    if (str_starts_with(basename($relative), '.') || str_ends_with($relative, '.tmp')) {
        continue;
    }

    $archivePath = 'referenceChecker/' . $relative;
    if ($file->isDir()) {
        $phar->addEmptyDir($archivePath);
        if (isset($phar[$archivePath])) {
            @$phar[$archivePath]->chmod(0755);
        }
        continue;
    }

    if (!$file->isFile()) {
        continue;
    }

    $phar->addFile($fullPath, $archivePath);
    if (isset($phar[$archivePath])) {
        @$phar[$archivePath]->chmod(0644);
    }
    $added++;
}

$phar->compress(Phar::GZ);
unset($phar);
@unlink($tarPath);

if (!is_file($tgzPath)) {
    fwrite(STDERR, "Failed to generate {$tgzPath}\n");
    exit(1);
}

// Verify archive root contents
$verify = new PharData($tgzPath);
$requiredEntries = [
    'referenceChecker/version.xml',
    'referenceChecker/index.php',
    'referenceChecker/ReferenceCheckerPlugin.php',
    'referenceChecker/locale/ar/locale.po',
    'referenceChecker/locale/en/locale.po',
    'referenceChecker/services/ManuscriptElementAuditor.php',
    'referenceChecker/services/ElementAudit/ElementNumericalConsistencyAnalyzer.php',
    'referenceChecker/services/EditorialForensicsAuditor.php',
    'referenceChecker/services/EditorialAnomalyDetector.php',
    'referenceChecker/services/CitationContextAnalyzer.php',
    'referenceChecker/services/LocalLlmClient.php',
    'referenceChecker/services/ReferenceIntelligenceEngine.php',
    'referenceChecker/services/StatisticalReportingAuditor.php',
    'referenceChecker/services/StatRules/StatisticalRuleInterface.php',
    'referenceChecker/services/StatRules/DisciplineProfileRegistry.php',
    'referenceChecker/services/StatRules/SampleSizeAndDescriptiveRule.php',
    'referenceChecker/services/StatRules/InferentialTestsAndPValueRule.php',
    'referenceChecker/services/StatRules/ProportionsAndCrossConsistencyRule.php',
    'referenceChecker/services/ResearchEthicsComplianceAuditor.php',
    'referenceChecker/services/EthicsRules/EthicsRuleInterface.php',
    'referenceChecker/services/EthicsRules/EthicsPolicyRegistry.php',
    'referenceChecker/services/EthicsRules/HumanAndAnimalEthicsRule.php',
    'referenceChecker/services/EthicsRules/DisclosuresAndTransparencyRule.php',
    'referenceChecker/services/EthicsRules/CrossSectionAndGuidelineRule.php',
    'referenceChecker/services/ResearchImageIntegrityAuditor.php',
    'referenceChecker/services/ImageForensics/ManuscriptImageExtractor.php',
    'referenceChecker/services/ImageForensics/ImageFingerprintAnalyzer.php',
    'referenceChecker/services/ImageForensics/RegionAndCropAnalyzer.php',
    'referenceChecker/services/AbstractConsistencyAuditor.php',
    'referenceChecker/services/AbstractAudit/AbstractAndSectionSegmenter.php',
    'referenceChecker/services/AbstractAudit/FactualSignalExtractor.php',
    'referenceChecker/services/ManuscriptStructureAuditor.php',
    'referenceChecker/services/StructureProfiles/StructureProfileRegistry.php',
    'referenceChecker/services/TextReuseAuditor.php',
    'referenceChecker/services/TextReuse/TextSimilarityEngine.php',
    'referenceChecker/services/GrobidReferenceClient.php',
    'referenceChecker/services/SecurityGuard.php',
    'referenceChecker/classes/jobs/RunReferenceAuditJob.php',
    'referenceChecker/classes/tasks/ReferenceCheckerCleanupTask.php',
];

foreach ($requiredEntries as $entry) {
    if (!isset($verify[$entry])) {
        fwrite(STDERR, "Archive missing required entry: {$entry}\n");
        exit(1);
    }
}

$sizeKb = round((float) filesize($tgzPath) / 1024, 2);
echo "Package built successfully: {$tgzPath} ({$added} files, {$sizeKb} KB)\n";
