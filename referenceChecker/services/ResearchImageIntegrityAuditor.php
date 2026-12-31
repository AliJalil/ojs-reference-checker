<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\ImageForensics\ImageFingerprintAnalyzer;
use APP\plugins\generic\referenceChecker\services\ImageForensics\ManuscriptImageExtractor;
use APP\plugins\generic\referenceChecker\services\ImageForensics\RegionAndCropAnalyzer;

/**
 * Independent Research Image Integrity Auditor for scientific manuscripts.
 *
 * Performs local open-source (PHP GD + EXIF + Zlib) image-level forensic checks:
 *   1. Exact duplicate image detection (SHA-256)
 *   2. Near-duplicate image detection (multi-hash + structural NCC + histogram)
 *   3. Repeated internal image regions (intra-image clone/panel reuse)
 *   4. Cropping & transformation comparison (rotations, flips, crop containment)
 *   5. Perceptual hash analysis (pHash 2D-DCT, dHash, aHash across D4 symmetries)
 *   6. Inter-figure similarity matrix within the manuscript
 *   7. Potentially duplicated microscopy / gel / histology panels
 *   8. EXIF / PNG / XMP metadata inspection
 *   9. Figure-to-caption consistency checks
 *
 * Epistemic guardrail: NEVER declares manipulation or misconduct from similarity
 * alone. Clearly distinguishes exact duplication, potential duplication, and
 * inconclusive findings, preserves original images untouched, and generates
 * annotated PNG evidence for suspicious regions.
 */
class ResearchImageIntegrityAuditor
{
    private ManuscriptImageExtractor $imageExtractor;
    private ImageFingerprintAnalyzer $fingerprintAnalyzer;
    private RegionAndCropAnalyzer $regionAnalyzer;

    public function __construct(
        ?ManuscriptImageExtractor $imageExtractor = null,
        ?ImageFingerprintAnalyzer $fingerprintAnalyzer = null,
        ?RegionAndCropAnalyzer $regionAnalyzer = null
    ) {
        $this->imageExtractor = $imageExtractor ?? new ManuscriptImageExtractor();
        $this->fingerprintAnalyzer = $fingerprintAnalyzer ?? new ImageFingerprintAnalyzer();
        $this->regionAnalyzer = $regionAnalyzer ?? new RegionAndCropAnalyzer();
    }

    /**
     * Audits embedded images from a manuscript file (DOCX/PDF) or pre-supplied synthetic image list.
     *
     * @param array<int, array<string, mixed>> $paragraphs
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<string, mixed> $options Can include 'images' override, 'enable_image_audit', 'image_sensitivity'
     * @return array<string, mixed>
     */
    public function audit(
        ?string $filePath,
        string $format,
        array $paragraphs = [],
        array $postReferenceItems = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_image_audit', $options) || !empty($options['enable_image_audit']);
        if (!$enabled) {
            return [
                'enabled' => false,
                'status' => 'disabled',
                'sensitivity' => 'disabled',
                'images' => [],
                'similarity_pairs' => [],
                'findings' => [],
                'summary' => [
                    'images_analyzed' => 0,
                    'exact_duplicates_count' => 0,
                    'potential_duplicates_count' => 0,
                    'inconclusive_count' => 0,
                    'metadata_caption_notes_count' => 0,
                    'image_integrity_score' => 100,
                ],
                'editorial_disclaimer_en' => 'Image forensic checks report visual similarity, metadata provenance, and caption checks for human inspection without declaring manipulation.',
                'editorial_disclaimer_ar' => 'ترصد فحوصات سلامة الصور التشابه البصري والبيانات الوصفية واتساق العناوين للمراجعة البشرية فقط دون الجزم بالتلاعب.',
            ];
        }

        $sensitivity = trim((string) ($options['image_sensitivity'] ?? 'balanced'));
        if (!in_array($sensitivity, ['balanced', 'strict', 'conservative'], true)) {
            $sensitivity = 'balanced';
        }
        $thresholds = $this->resolveThresholds($sensitivity);

        $allParagraphs = array_merge($paragraphs, $postReferenceItems);

        // 1. Acquire raw images from DOCX / PDF or supplied in-memory dataset
        $rawImages = [];
        if (isset($options['images']) && is_array($options['images'])) {
            $rawImages = $options['images'];
        } elseif ($filePath !== null && $filePath !== '' && is_file($filePath)) {
            $fmt = strtolower($format);
            if ($fmt === 'docx') {
                $rawImages = $this->imageExtractor->extractFromDocx($filePath, $allParagraphs);
            } elseif ($fmt === 'pdf') {
                $rawImages = $this->imageExtractor->extractFromPdf($filePath, $allParagraphs);
            }
        }

        // Normalize image descriptors, compute fingerprints, metadata & work buffers (limit heavy region scan to first 24 raster images)
        $analyzed = [];
        $workBuffers = [];
        $rawBytesById = [];
        foreach ($rawImages as $idx => $raw) {
            $bytes = (string) ($raw['bytes'] ?? '');
            if ($bytes === '') {
                continue;
            }
            $imgId = (string) ($raw['image_id'] ?? ('IMG_' . ($idx + 1)));
            $sourceName = (string) ($raw['source_path'] ?? ($raw['file_name'] ?? $imgId));
            $fp = $this->fingerprintAnalyzer->analyzeBytes($bytes, $sourceName);

            $captionLink = is_array($raw['caption_link'] ?? null) ? $raw['caption_link'] : null;
            $captionText = (string) ($captionLink['caption'] ?? '');
            $isMicroscopyOrBlot = $this->hasScientificImagingCue($captionText, $fp);

            $entry = [
                'image_index' => (int) ($raw['image_index'] ?? ($idx + 1)),
                'image_id' => $imgId,
                'source_format' => (string) ($raw['source_format'] ?? $format),
                'source_path' => $sourceName,
                'caption_link' => $captionLink,
                'scientific_imaging_cue' => $isMicroscopyOrBlot,
                'valid' => $fp['valid'],
                'sha256' => $fp['sha256'],
                'size_bytes' => $fp['size_bytes'],
                'width' => $fp['width'],
                'height' => $fp['height'],
                'mime' => $fp['mime'],
                'metadata' => $fp['metadata'],
                'stats' => $fp['stats'] ?? ['mean' => 0.0, 'std' => 0.0],
                'hashes' => $fp['hashes'] ? [
                    'phash' => $fp['hashes']['phash'],
                    'dhash' => $fp['hashes']['dhash'],
                    'ahash' => $fp['hashes']['ahash'],
                    'orientations' => $fp['hashes']['orientations'],
                ] : null,
                'luma16' => $fp['luma16'] ?? [],
                'edge16' => $fp['edge16'] ?? [],
                'hist16' => $fp['hist16'] ?? [],
                'original_preview_data_uri' => (string) ($fp['original_preview_data_uri'] ?? ''),
            ];
            $analyzed[] = $entry;
            $rawBytesById[$imgId] = $bytes;

            if ($fp['valid'] && count($workBuffers) < 24) {
                $buf = $this->regionAnalyzer->prepareWorkBuffer($bytes);
                if ($buf !== null) {
                    $workBuffers[$imgId] = $buf;
                }
            }
        }

        $findings = [];
        $similarityPairs = [];

        // 2. Intra-image repeated region / microscopy panel clone checks
        foreach ($analyzed as $img) {
            $id = $img['image_id'];
            if (!isset($workBuffers[$id])) {
                continue;
            }
            $repeats = $this->regionAnalyzer->detectRepeatedRegions(
                $workBuffers[$id],
                $thresholds['region_potential'],
                $thresholds['region_inconclusive']
            );
            foreach ($repeats as $rep) {
                $cls = (string) $rep['classification'];
                $evidenceUri = $this->regionAnalyzer->renderAnnotatedEvidence(
                    $rawBytesById[$id],
                    null,
                    $rep['region_a'],
                    $rep['region_b'],
                    $cls,
                    $id . ($img['caption_link'] ? (' (Fig. ' . $img['caption_link']['figure_number'] . ')') : '')
                );
                $isMicro = !empty($img['scientific_imaging_cue']);
                $oriText = $rep['orientation'] === 'orig' ? 'same orientation' : $rep['orientation'];
                $findings[] = $this->makeFinding(
                    'intra_image_repeated_region',
                    $cls,
                    $cls === 'potential_duplication' ? 'high' : 'medium',
                    [$id],
                    $isMicro
                        ? "Potential repeated region/panel detected inside microscopy/scientific image {$id} ({$oriText}, NCC = {$rep['peak_ncc']}). Visual similarity alone does not establish manipulation; raw original image verification is recommended."
                        : "Repeated internal image regions detected within {$id} ({$oriText}, NCC = {$rep['peak_ncc']}); editorial review of source data advised.",
                    $isMicro
                        ? "رُصد تشابه متكرر بين منطقتين/لوحتين داخل الصورة العلمية {$id} ({$oriText}، معامل الارتباط = {$rep['peak_ncc']}). التشابه البصري لا يثبت التلاعب بحد ذاته ويوصى بفحص الصور الأصلية."
                        : "رُصد تكرار مناطقي داخلي داخل الصورة {$id} ({$oriText}، معامل الارتباط = {$rep['peak_ncc']})؛ يُوصى بالتحقق التحريري.",
                    'Please verify the flagged regions and provide uncropped, uncompressed raw source images for editorial inspection.',
                    'يرجى التحقق من المناطق المحددة وتقديم الملفات الأصلية غير المقصوصة للمراجعة التحريرية.',
                    [
                        'orientation' => $rep['orientation'],
                        'peak_ncc' => $rep['peak_ncc'],
                        'supporting_blocks' => $rep['supporting_blocks'],
                        'region_a' => $rep['region_a'],
                        'region_b' => $rep['region_b'],
                    ],
                    $evidenceUri
                );
            }
        }

        // 3. Pairwise inter-image comparisons (Exact, Near-Duplicate, Rotated/Flipped, Cropped, Shared Panels)
        $nImgs = count($analyzed);
        for ($i = 0; $i < $nImgs; $i++) {
            for ($j = $i + 1; $j < $nImgs; $j++) {
                $imgA = $analyzed[$i];
                $imgB = $analyzed[$j];
                $idA = $imgA['image_id'];
                $idB = $imgB['image_id'];

                $cmp = $this->fingerprintAnalyzer->compareGlobal($imgA, $imgB);

                // Skip tiny identical decorative icons (<48px)? Still report exact match if >= 32px
                if (!empty($cmp['exact_sha256'])) {
                    $evUri = $this->regionAnalyzer->renderAnnotatedEvidence(
                        $rawBytesById[$idA],
                        $rawBytesById[$idB],
                        ['x' => 2, 'y' => 2, 'w' => max(10, $imgA['width'] - 4), 'h' => max(10, $imgA['height'] - 4)],
                        ['x' => 2, 'y' => 2, 'w' => max(10, $imgB['width'] - 4), 'h' => max(10, $imgB['height'] - 4)],
                        'exact_duplication',
                        $idA,
                        $idB
                    );
                    $similarityPairs[] = array_merge($cmp, [
                        'image_a' => $idA,
                        'image_b' => $idB,
                        'classification' => 'exact_duplication',
                    ]);
                    $findings[] = $this->makeFinding(
                        'exact_duplicate_image',
                        'exact_duplication',
                        'high',
                        [$idA, $idB],
                        "Exact byte-identical duplicate detected between {$idA} and {$idB} (SHA-256 match). Verify whether the same image was unintentionally re-inserted or reused without disclosure.",
                        "تطابق تام بالبايت (SHA-256) بين الصورتين {$idA} و{$idB}. يرجى التحقق مما إذا كان تكرار الإدراج غير مقصود أو يتطلب توضيحاً.",
                        "Confirm why {$idA} and {$idB} share identical binary data and replace or clarify Figure captions if distinct experiments were intended.",
                        "يرجى توضيح سبب تطابق الصورتين {$idA} و{$idB} واستبدال الصورة إذا كانت التجربة مختلفة.",
                        $cmp,
                        $evUri
                    );
                    continue;
                }

                $score = (float) ($cmp['combined_score'] ?? 0.0);
                $bestOri = (string) ($cmp['best_orientation'] ?? 'orig');
                $phDist = (int) ($cmp['phash_dist'] ?? 64);
                $lumaNcc = (float) ($cmp['luma_ncc'] ?? 0.0);
                $isTransformed = $bestOri !== 'orig';

                // Check global near-duplicate or transformed duplicate
                $pairCls = null;
                $code = 'near_duplicate_image';
                if (($score >= $thresholds['global_potential'] || ($phDist <= $thresholds['phash_potential'] && $lumaNcc >= 0.86)) && ($imgA['stats']['std'] ?? 0) >= 8.0 && ($imgB['stats']['std'] ?? 0) >= 8.0) {
                    $pairCls = 'potential_duplication';
                    $code = $isTransformed ? 'transformed_duplicate_image' : 'near_duplicate_image';
                } elseif ($score >= $thresholds['global_inconclusive'] && ($imgA['stats']['std'] ?? 0) >= 8.0 && ($imgB['stats']['std'] ?? 0) >= 8.0) {
                    $pairCls = 'inconclusive';
                    $code = $isTransformed ? 'inconclusive_transformed_similarity' : 'inconclusive_visual_similarity';
                }

                if ($pairCls !== null) {
                    $evUri = $this->regionAnalyzer->renderAnnotatedEvidence(
                        $rawBytesById[$idA],
                        $rawBytesById[$idB],
                        ['x' => 2, 'y' => 2, 'w' => max(10, $imgA['width'] - 4), 'h' => max(10, $imgA['height'] - 4)],
                        ['x' => 2, 'y' => 2, 'w' => max(10, $imgB['width'] - 4), 'h' => max(10, $imgB['height'] - 4)],
                        $pairCls,
                        $idA,
                        $idB . ($isTransformed ? " [{$bestOri}]" : '')
                    );
                    $similarityPairs[] = array_merge($cmp, [
                        'image_a' => $idA,
                        'image_b' => $idB,
                        'classification' => $pairCls,
                    ]);
                    $oriNote = $isTransformed ? " (under {$bestOri} transformation)" : '';
                    $findings[] = $this->makeFinding(
                        $code,
                        $pairCls,
                        $pairCls === 'potential_duplication' ? 'high' : 'low',
                        [$idA, $idB],
                        ($pairCls === 'potential_duplication'
                            ? "High perceptual similarity between {$idA} and {$idB}{$oriNote} (score = {$score}, pHash distance = {$phDist}, NCC = {$lumaNcc}). Similarity alone does not prove manipulation; editorial verification is needed."
                            : "Moderate/inconclusive visual similarity between {$idA} and {$idB}{$oriNote} (score = {$score}, pHash distance = {$phDist}); human visual inspection recommended."),
                        ($pairCls === 'potential_duplication'
                            ? "تشابه بصري مرتفع بين {$idA} و{$idB}{$oriNote} (درجة التشابه = {$score}، مسافة pHash = {$phDist}). التشابه وحده لا يعني التلاعب ويستدعي التحقق التحريري."
                            : "تشابه بصري متوسط/غير حاسم بين {$idA} و{$idB} (درجة التشابه = {$score})؛ يُوصى بالمعاينة البشرية."),
                        "Inspect original source files for {$idA} and {$idB} to verify whether visual overlap reflects shared controls, figure export error, or distinct acquisitions.",
                        "يرجى فحص الملفات الأصلية للصورتين {$idA} و{$idB} للتحقق من سبب التشابه البصري.",
                        $cmp,
                        $evUri
                    );
                    continue;
                }

                // 4. Cropping & Shared Microscopy/Scientific Panel Check (when global images differ!)
                if (isset($workBuffers[$idA], $workBuffers[$idB])) {
                    $regMatch = $this->regionAnalyzer->compareInterImageRegions(
                        $workBuffers[$idA],
                        $workBuffers[$idB],
                        $thresholds['region_potential'],
                        $thresholds['region_inconclusive']
                    );
                    if ($regMatch !== null) {
                        $cls = (string) $regMatch['classification'];
                        $kind = (string) $regMatch['match_kind'];
                        $evUri = $this->regionAnalyzer->renderAnnotatedEvidence(
                            $rawBytesById[$idA],
                            $rawBytesById[$idB],
                            $regMatch['region_a'],
                            $regMatch['region_b'],
                            $cls,
                            $idA,
                            $idB
                        );
                        $similarityPairs[] = array_merge($cmp, [
                            'image_a' => $idA,
                            'image_b' => $idB,
                            'classification' => $cls,
                            'region_match_kind' => $kind,
                            'region_peak_ncc' => $regMatch['peak_ncc'],
                        ]);

                        $isCrop = $kind === 'cropped_region_match';
                        $findings[] = $this->makeFinding(
                            $isCrop ? 'cropped_region_reuse' : 'shared_panel_similarity',
                            $cls,
                            $cls === 'potential_duplication' ? 'high' : 'medium',
                            [$idA, $idB],
                            $isCrop
                                ? "Potential cropped sub-region overlap detected between {$idA} and {$idB} (orientation = {$regMatch['orientation']}, NCC = {$regMatch['peak_ncc']}). Verify whether one figure represents a cropped/transformed panel from the other."
                                : "Potential shared sub-panel or microscopy region detected between {$idA} and {$idB} (orientation = {$regMatch['orientation']}, NCC = {$regMatch['peak_ncc']}). Similarity alone does not confirm manipulation.",
                            $isCrop
                                ? "تداخل محتمل يشير إلى قص/تحويل جزء من الصورة بين {$idA} و{$idB} (الوضعية = {$regMatch['orientation']}، معامل الارتباط = {$regMatch['peak_ncc']})."
                                : "تشابه محتمل في لوحة فرعية أو منطقة مجهرية بين {$idA} و{$idB} (الوضعية = {$regMatch['orientation']}، معامل الارتباط = {$regMatch['peak_ncc']}).",
                            "Request raw uncropped microscopy/experimental files for {$idA} and {$idB} to verify panel provenance.",
                            "يُوصى بطلب الملفات الأصلية غير المقصوصة للصورتين {$idA} و{$idB} للتحقق من مصدر اللوحة.",
                            $regMatch,
                            $evUri
                        );
                    }
                }
            }
        }

        // 5. Image Metadata Inspection (#8)
        $findings = array_merge($findings, $this->inspectMetadataConsistency($analyzed));

        // 6. Figure-to-Caption Consistency Checks (#9)
        $findings = array_merge($findings, $this->inspectFigureCaptionConsistency($analyzed, $allParagraphs, $workBuffers));

        // Sanitize analyzed list for lightweight JSON serialization (drop heavy internal matrices & raw bytes)
        $publicImages = array_map(static function (array $img): array {
            unset($img['luma16'], $img['edge16'], $img['hist16']);
            if (isset($img['hashes']['orientations'])) {
                unset($img['hashes']['orientations']);
            }
            return $img;
        }, $analyzed);

        $exactCount = count(array_filter($findings, static fn(array $f): bool => ($f['classification'] ?? '') === 'exact_duplication'));
        $potentialCount = count(array_filter($findings, static fn(array $f): bool => ($f['classification'] ?? '') === 'potential_duplication'));
        $inconclusiveCount = count(array_filter($findings, static fn(array $f): bool => ($f['classification'] ?? '') === 'inconclusive'));
        $metaNotesCount = count(array_filter($findings, static fn(array $f): bool => ($f['classification'] ?? '') === 'metadata_caption_note'));

        $penalty = ($exactCount * 20) + ($potentialCount * 15) + ($inconclusiveCount * 5) + ($metaNotesCount * 4);
        $score = max(0, min(100, 100 - $penalty));
        $status = ($exactCount > 0 || $potentialCount > 0)
            ? 'review_recommended'
            : (($inconclusiveCount > 0 || $metaNotesCount > 0) ? 'advisory_notes' : 'no_duplication_detected');

        return [
            'enabled' => true,
            'status' => $status,
            'sensitivity' => $sensitivity,
            'images' => $publicImages,
            'similarity_pairs' => $similarityPairs,
            'findings' => $findings,
            'summary' => [
                'images_analyzed' => count($publicImages),
                'exact_duplicates_count' => $exactCount,
                'potential_duplicates_count' => $potentialCount,
                'inconclusive_count' => $inconclusiveCount,
                'metadata_caption_notes_count' => $metaNotesCount,
                'total_findings_count' => count($findings),
                'image_integrity_score' => $score,
            ],
            'editorial_disclaimer_en' => 'Image similarity, repeated-region, and metadata signals are screening aids and never establish image manipulation by themselves. Editorial inspection of original uncropped source data is required.',
            'editorial_disclaimer_ar' => 'مؤشرات تشابه الصور وتكرار المناطق والبيانات الوصفية هي أدوات فرز مساعدة ولا تثبت التلاعب بالصور بمفردها؛ ويتطلب البت فيها فحص الملفات الأصلية.',
        ];
    }

    /**
     * @return array<string, float|int>
     */
    private function resolveThresholds(string $sensitivity): array
    {
        return match ($sensitivity) {
            'strict' => [
                'global_potential' => 0.85,
                'global_inconclusive' => 0.74,
                'phash_potential' => 10,
                'region_potential' => 0.88,
                'region_inconclusive' => 0.81,
            ],
            'conservative' => [
                'global_potential' => 0.92,
                'global_inconclusive' => 0.82,
                'phash_potential' => 5,
                'region_potential' => 0.94,
                'region_inconclusive' => 0.88,
            ],
            default => [
                'global_potential' => 0.89,
                'global_inconclusive' => 0.78,
                'phash_potential' => 7,
                'region_potential' => 0.91,
                'region_inconclusive' => 0.84,
            ],
        };
    }

    /**
     * @param array<string, mixed> $fp
     */
    private function hasScientificImagingCue(string $caption, array $fp): bool
    {
        if ($caption !== '' && preg_match('/\b(?:microscop|histolog|immunohistochem|immunofluorescen|confocal|western\s+blot|blot|gel|electrophoresis|stained|cell|tissue|TEM|SEM|MRI|radiograph|x[\-\s]?ray)\b|(?:مجهري|نسيجي|لطخة|هلام|تلوين|خلايا|أنسجة|أشعة)/iu', $caption)) {
            return true;
        }
        $std = (float) ($fp['stats']['std'] ?? 0.0);
        return $std >= 18.0;
    }

    /**
     * @param array<int, array<string, mixed>> $images
     * @return array<int, array<string, mixed>>
     */
    private function inspectMetadataConsistency(array $images): array
    {
        $findings = [];
        $exifPresentCount = 0;
        $exifMissingCount = 0;
        $softwares = [];

        foreach ($images as $img) {
            $meta = is_array($img['metadata'] ?? null) ? $img['metadata'] : [];
            $id = (string) $img['image_id'];

            if (!empty($meta['exif_present'])) {
                $exifPresentCount++;
            } elseif (($img['mime'] ?? '') === 'image/jpeg') {
                $exifMissingCount++;
            }

            $sw = trim((string) ($meta['software'] ?? ''));
            if ($sw !== '') {
                $softwares[$id] = $sw;
                if (!empty($meta['editing_software_detected'])) {
                    $findings[] = $this->makeFinding(
                        'editing_software_metadata',
                        'metadata_caption_note',
                        'low',
                        [$id],
                        "Metadata in {$id} records image-processing software ({$sw}). Normal figure preparation commonly uses these tools; note provided for metadata provenance transparency.",
                        "تحتوي البيانات الوصفية للصورة {$id} على توقيع برنامج معالجة صور ({$sw})؛ يُعد ذلك معلوماً طبيعياً في تجهيز الأشكال العلمية ويُعرض للشفافية فقط.",
                        "Retain unedited original acquisition exports alongside figure layouts prepared in {$sw}.",
                        "يُفضّل الاحتفاظ بنسخ الالتقاط الأصلية قبل المعالجة في {$sw}.",
                        $meta,
                        ''
                    );
                }
            }

            $w = (int) ($img['width'] ?? 0);
            $h = (int) ($img['height'] ?? 0);
            $dpiX = $meta['dpi_x'] ?? null;
            if (($w > 0 && $w < 140) || ($h > 0 && $h < 100) || ($dpiX !== null && (int) $dpiX > 0 && (int) $dpiX < 72)) {
                $findings[] = $this->makeFinding(
                    'low_image_resolution_or_dpi',
                    'metadata_caption_note',
                    'low',
                    [$id],
                    "Image {$id} has low pixel dimensions ({$w}×{$h}px)" . ($dpiX !== null ? " or DPI ({$dpiX})" : '') . '; verify print legibility.',
                    "تتميز الصورة {$id} بأبعاد منخفضة ({$w}×{$h} بكسل)" . ($dpiX !== null ? " أو دقة DPI ({$dpiX})" : '') . '؛ يرجى التحقق من وضوحها للطباعة.',
                    "Please provide a higher-resolution (>= 300 DPI) export for {$id} if this is a scientific figure rather than an inline symbol.",
                    "يرجى تزويد المجلة بنسخة عالية الدقة (300 DPI فأعلى) للصورة {$id} إن كانت شكلاً علمياً رئيسياً.",
                    $meta,
                    ''
                );
            }
        }

        if ($exifPresentCount > 0 && $exifMissingCount > 0) {
            $findings[] = $this->makeFinding(
                'mixed_exif_metadata_provenance',
                'inconclusive',
                'low',
                [],
                "Inconsistent JPEG EXIF metadata presence across manuscript figures ({$exifPresentCount} retain EXIF headers while {$exifMissingCount} do not). Export tools often strip EXIF; noted for provenance awareness.",
                "تباين في وجود بيانات EXIF بين صور المخطوطة ({$exifPresentCount} تحوي بيانات EXIF مقابل {$exifMissingCount} خالية منها).",
                'No immediate concern; ensure original camera/microscope files are available upon editorial request.',
                'لا يعني بالضرورة وجود مشكلة؛ يُنصح بحفظ الملفات الأصلية عند الطلب.',
                ['exif_present_count' => $exifPresentCount, 'exif_missing_count' => $exifMissingCount],
                ''
            );
        }

        return $findings;
    }

    /**
     * @param array<int, array<string, mixed>> $images
     * @param array<int, array<string, mixed>> $paragraphs
     * @param array<string, array<string, mixed>> $workBuffers
     * @return array<int, array<string, mixed>>
     */
    private function inspectFigureCaptionConsistency(array $images, array $paragraphs, array $workBuffers): array
    {
        if ($images === []) {
            return [];
        }

        $findings = [];
        $captionEntries = [];
        foreach ($paragraphs as $pIdx => $p) {
            $t = TextNormalizer::normalizeDigits(trim((string) ($p['text'] ?? '')));
            if ($t !== '' && preg_match('/^(?:Figure|Fig\.?|Image|Plate|الشكل|شكل|صورة|لوحة)\s*[\(\[]?\s*(\d{1,3})/iu', $t, $m)) {
                $captionEntries[] = [
                    'figure_number' => $m[1],
                    'caption' => $t,
                    'paragraph_index' => (int) $pIdx,
                ];
            }
        }

        // Check uncaptioned embedded images (ignoring small icon-sized graphics < 80px)
        $scientificImages = array_values(array_filter(
            $images,
            static fn(array $img): bool => (int) ($img['width'] ?? 0) >= 80 && (int) ($img['height'] ?? 0) >= 80
        ));
        $uncaptionedIds = [];
        foreach ($scientificImages as $img) {
            if (empty($img['caption_link'])) {
                $uncaptionedIds[] = $img['image_id'];
            }
        }
        if ($uncaptionedIds !== [] && count($scientificImages) > count($captionEntries)) {
            $idList = implode(', ', array_slice($uncaptionedIds, 0, 5));
            $findings[] = $this->makeFinding(
                'uncaptioned_embedded_images',
                'metadata_caption_note',
                'medium',
                $uncaptionedIds,
                'Embedded raster image(s) detected without matching Figure captions (' . $idList . ').',
                'تم رصد صور مضمنة داخل الملف دون عناوين ترقيمية مطابقة لها (' . $idList . ').',
                'Please verify whether ' . $idList . ' require numbered Figure captions or are decorative headers/logos.',
                'يرجى التحقق مما إذا كانت الصور (' . $idList . ') تتطلب عناوين أشكال مرقمة أو أنها شعارات زخرفية.',
                ['uncaptioned_images' => $uncaptionedIds, 'captions_count' => count($captionEntries)],
                ''
            );
        }

        // Multi-panel caption vs composite image divider check
        foreach ($scientificImages as $img) {
            $cap = is_array($img['caption_link'] ?? null) ? $img['caption_link'] : null;
            if ($cap === null) {
                continue;
            }
            $capText = (string) ($cap['caption'] ?? '');
            $id = (string) $img['image_id'];

            // Count distinct sub-panel labels mentioned in caption e.g. (A), (B), (C), (D)
            preg_match_all('/(?:^|[\s,;])(?:\(([A-F])\)|([A-F])\))(?:\s|[A-Z])/u', $capText, $pm);
            $panelLetters = array_values(array_unique(array_filter(array_merge($pm[1] ?? [], $pm[2] ?? []))));

            if (count($panelLetters) >= 3 && isset($workBuffers[$id])) {
                $estimatedSubPanels = $this->estimateCompositePanels($workBuffers[$id]);
                if ($estimatedSubPanels === 1 && (int) ($img['width'] ?? 0) >= 120) {
                    $findings[] = $this->makeFinding(
                        'caption_multipanel_mismatch',
                        'inconclusive',
                        'low',
                        [$id],
                        "Caption for Figure {$cap['figure_number']} references multiple sub-panels (" . implode(', ', $panelLetters) . "), whereas {$id} appears to be a single continuous frame without clear gutter dividers.",
                        "يشير عنوان الشكل {$cap['figure_number']} إلى عدة لوحات فرعية (" . implode('، ', $panelLetters) . ") بينما تبدو الصورة {$id} كإطار واحد متصل دون فواصل واضحة بين اللوحات.",
                        "Verify whether all panels (" . implode(', ', $panelLetters) . ") for Figure {$cap['figure_number']} are included in {$id} or provided in separate image files.",
                        "يرجى التأكد من شمول كافة اللوحات الفرعية (" . implode('، ', $panelLetters) . ") في الشكل {$cap['figure_number']}.",
                        ['caption_panels' => $panelLetters, 'estimated_panels' => $estimatedSubPanels],
                        ''
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Heuristic panel count estimator using uniform vertical/horizontal separator bands.
     *
     * @param array<string, mixed> $buf
     */
    private function estimateCompositePanels(array $buf): int
    {
        $w = (int) $buf['w'];
        $h = (int) $buf['h'];
        $luma = $buf['luma'];

        $colSeparators = 0;
        $inGap = false;
        for ($x = (int) round($w * 0.12); $x < (int) round($w * 0.88); $x++) {
            $colVals = [];
            for ($y = (int) round($h * 0.10); $y < (int) round($h * 0.90); $y++) {
                $colVals[] = $luma[$y * $w + $x];
            }
            $mean = array_sum($colVals) / max(1, count($colVals));
            $maxDev = 0.0;
            foreach ($colVals as $v) {
                $maxDev = max($maxDev, abs($v - $mean));
            }
            $isGap = ($maxDev < 8.0) && ($mean > 235.0 || $mean < 20.0);
            if ($isGap && !$inGap) {
                $colSeparators++;
                $inGap = true;
            } elseif (!$isGap) {
                $inGap = false;
            }
        }

        $rowSeparators = 0;
        $inGap = false;
        for ($y = (int) round($h * 0.12); $y < (int) round($h * 0.88); $y++) {
            $rowVals = [];
            for ($x = (int) round($w * 0.10); $x < (int) round($w * 0.90); $x++) {
                $rowVals[] = $luma[$y * $w + $x];
            }
            $mean = array_sum($rowVals) / max(1, count($rowVals));
            $maxDev = 0.0;
            foreach ($rowVals as $v) {
                $maxDev = max($maxDev, abs($v - $mean));
            }
            $isGap = ($maxDev < 8.0) && ($mean > 235.0 || $mean < 20.0);
            if ($isGap && !$inGap) {
                $rowSeparators++;
                $inGap = true;
            } elseif (!$isGap) {
                $inGap = false;
            }
        }

        return ($colSeparators + 1) * ($rowSeparators + 1);
    }

    /**
     * @param string[] $imageIds
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $classification,
        string $confidence,
        array $imageIds,
        string $msgEn,
        string $msgAr,
        string $queryEn,
        string $queryAr,
        array $metrics,
        string $annotatedEvidenceUri
    ): array {
        return [
            'code' => $code,
            'classification' => $classification,
            'confidence' => $confidence,
            'image_ids' => $imageIds,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_query_en' => $queryEn,
            'suggested_query_ar' => $queryAr,
            'metrics' => $metrics,
            'annotated_evidence_data_uri' => $annotatedEvidenceUri,
        ];
    }
}
