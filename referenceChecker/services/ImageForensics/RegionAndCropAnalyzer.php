<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\ImageForensics;

use APP\plugins\generic\referenceChecker\services\SecurityGuard;

/**
 * Performs local GD-based intra-image repeated-region (clone) detection,
 * inter-image crop/transformation comparison, microscopy panel reuse
 * detection, and renders non-destructive annotated PNG evidence images.
 */
class RegionAndCropAnalyzer
{
    private const WORK_MAX_DIM = 160;
    private const MIN_BLOCK_STD = 12.0;
    private const MIN_EDGE_ENERGY = 5.5;

    /**
     * Builds a normalized floating-point grayscale working buffer (max dim 160px).
     *
     * @return array<string, mixed>|null
     */
    public function prepareWorkBuffer(string $bytes): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info)) {
            return null;
        }
        $preW = (int) ($info[0] ?? 0);
        $preH = (int) ($info[1] ?? 0);
        if ($preW < 24 || $preH < 24 || $preW > SecurityGuard::MAX_IMAGE_DIM || $preH > SecurityGuard::MAX_IMAGE_DIM || ($preW * $preH) > SecurityGuard::MAX_IMAGE_PIXELS) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $origW = imagesx($src);
        $origH = imagesy($src);
        if ($origW < 24 || $origH < 24) {
            imagedestroy($src);
            return null;
        }

        $scale = min(1.0, self::WORK_MAX_DIM / max($origW, $origH));
        $w = max(24, (int) round($origW * $scale));
        $h = max(24, (int) round($origH * $scale));

        $tmp = imagecreatetruecolor($w, $h);
        imagecopyresampled($tmp, $src, 0, 0, 0, 0, $w, $h, $origW, $origH);
        imagedestroy($src);

        $luma = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($tmp, $x, $y);
                $luma[] = (0.299 * (($rgb >> 16) & 0xFF))
                    + (0.587 * (($rgb >> 8) & 0xFF))
                    + (0.114 * ($rgb & 0xFF));
            }
        }
        imagedestroy($tmp);

        return [
            'w' => $w,
            'h' => $h,
            'orig_w' => $origW,
            'orig_h' => $origH,
            'scale_x' => $origW / $w,
            'scale_y' => $origH / $h,
            'luma' => $luma,
        ];
    }

    /**
     * Detects internal repeated regions / duplicated microscopy or gel panels
     * within the SAME image (checking direct, horizontally flipped, and 180°-rotated matches).
     *
     * @param array<string, mixed> $buf
     * @return array<int, array<string, mixed>>
     */
    public function detectRepeatedRegions(array $buf, float $potentialThreshold = 0.91, float $inconclusiveThreshold = 0.85): array
    {
        $w = (int) $buf['w'];
        $h = (int) $buf['h'];
        $minSide = min($w, $h);
        if ($minSide < 48) {
            return [];
        }

        $bw = max(18, min(28, (int) round($minSide * 0.22)));
        $step = max(6, (int) round($bw / 3));
        $blocks = $this->extractTexturedBlocks($buf, $bw, $step);
        if (count($blocks) < 2) {
            return [];
        }

        $orientations = ['orig', 'flip_h', 'rot180'];
        $minSpatialDist = $bw * 0.95;
        $rawHits = [];

        $cnt = count($blocks);
        for ($i = 0; $i < $cnt; $i++) {
            $a = $blocks[$i];
            for ($j = $i + 1; $j < $cnt; $j++) {
                $b = $blocks[$j];
                $dx = $a['x'] - $b['x'];
                $dy = $a['y'] - $b['y'];
                $dist = sqrt($dx * $dx + $dy * $dy);
                if ($dist < $minSpatialDist) {
                    continue;
                }

                // Quick prefilter on 4x4 descriptors across orientations
                $bestOri = '';
                $bestSigSim = -1.0;
                foreach ($orientations as $ori) {
                    $sim = $this->dot($a['sig16'], $b['sigs16'][$ori]);
                    if ($sim > $bestSigSim) {
                        $bestSigSim = $sim;
                        $bestOri = $ori;
                    }
                }
                if ($bestSigSim < 0.88) {
                    continue;
                }

                $ncc = $this->patchNcc($buf['luma'], $w, $a['x'], $a['y'], $buf['luma'], $w, $b['x'], $b['y'], $bw, $bw, $bestOri);
                if ($ncc >= $inconclusiveThreshold) {
                    $rawHits[] = [
                        'ax' => $a['x'], 'ay' => $a['y'],
                        'bx' => $b['x'], 'by' => $b['y'],
                        'bw' => $bw, 'bh' => $bw,
                        'orientation' => $bestOri,
                        'ncc' => $ncc,
                        'std' => min($a['std'], $b['std']),
                    ];
                }
            }
        }

        if ($rawHits === []) {
            return [];
        }

        // Cluster nearby hits into consolidated suspicious region pairs
        usort($rawHits, static fn(array $p, array $q): int => $q['ncc'] <=> $p['ncc']);
        $clusters = [];
        foreach ($rawHits as $hit) {
            $merged = false;
            foreach ($clusters as &$cl) {
                $nearA = abs($hit['ax'] - $cl['ax0']) <= $bw && abs($hit['ay'] - $cl['ay0']) <= $bw;
                $nearB = abs($hit['bx'] - $cl['bx0']) <= $bw && abs($hit['by'] - $cl['by0']) <= $bw;
                if ($nearA && $nearB && $hit['orientation'] === $cl['orientation']) {
                    $cl['ax_min'] = min($cl['ax_min'], $hit['ax']);
                    $cl['ay_min'] = min($cl['ay_min'], $hit['ay']);
                    $cl['ax_max'] = max($cl['ax_max'], $hit['ax'] + $hit['bw']);
                    $cl['ay_max'] = max($cl['ay_max'], $hit['ay'] + $hit['bh']);
                    $cl['bx_min'] = min($cl['bx_min'], $hit['bx']);
                    $cl['by_min'] = min($cl['by_min'], $hit['by']);
                    $cl['bx_max'] = max($cl['bx_max'], $hit['bx'] + $hit['bw']);
                    $cl['by_max'] = max($cl['by_max'], $hit['by'] + $hit['bh']);
                    $cl['hits']++;
                    $cl['peak_ncc'] = max($cl['peak_ncc'], $hit['ncc']);
                    $cl['min_std'] = max($cl['min_std'], $hit['std']);
                    $merged = true;
                    break;
                }
            }
            unset($cl);

            if (!$merged && count($clusters) < 4) {
                $clusters[] = [
                    'ax0' => $hit['ax'], 'ay0' => $hit['ay'],
                    'bx0' => $hit['bx'], 'by0' => $hit['by'],
                    'ax_min' => $hit['ax'], 'ay_min' => $hit['ay'],
                    'ax_max' => $hit['ax'] + $hit['bw'], 'ay_max' => $hit['ay'] + $hit['bh'],
                    'bx_min' => $hit['bx'], 'by_min' => $hit['by'],
                    'bx_max' => $hit['bx'] + $hit['bw'], 'by_max' => $hit['by'] + $hit['bh'],
                    'orientation' => $hit['orientation'],
                    'hits' => 1,
                    'peak_ncc' => $hit['ncc'],
                    'min_std' => $hit['std'],
                ];
            }
        }

        $out = [];
        $sx = (float) $buf['scale_x'];
        $sy = (float) $buf['scale_y'];
        foreach ($clusters as $cl) {
            // Require >= 2 supporting overlapping hits OR a single very strong textured match (NCC >= 0.94, std >= 18)
            if ($cl['hits'] < 2 && ($cl['peak_ncc'] < 0.94 || $cl['min_std'] < 18.0)) {
                continue;
            }
            $classification = $cl['peak_ncc'] >= $potentialThreshold ? 'potential_duplication' : 'inconclusive';
            $out[] = [
                'classification' => $classification,
                'match_kind' => 'intra_image_repeated_region',
                'orientation' => $cl['orientation'],
                'peak_ncc' => round($cl['peak_ncc'], 4),
                'supporting_blocks' => $cl['hits'],
                'region_a' => [
                    'x' => (int) round($cl['ax_min'] * $sx),
                    'y' => (int) round($cl['ay_min'] * $sy),
                    'w' => (int) round(($cl['ax_max'] - $cl['ax_min']) * $sx),
                    'h' => (int) round(($cl['ay_max'] - $cl['ay_min']) * $sy),
                ],
                'region_b' => [
                    'x' => (int) round($cl['bx_min'] * $sx),
                    'y' => (int) round($cl['by_min'] * $sy),
                    'w' => (int) round(($cl['bx_max'] - $cl['bx_min']) * $sx),
                    'h' => (int) round(($cl['by_max'] - $cl['by_min']) * $sy),
                ],
            ];
        }

        return $out;
    }

    /**
     * Compares two distinct images for (a) cropped sub-region reuse or (b) shared
     * microscopy/scientific sub-panel duplication.
     *
     * @param array<string, mixed> $bufA
     * @param array<string, mixed> $bufB
     * @return array<string, mixed>|null
     */
    public function compareInterImageRegions(array $bufA, array $bufB, float $potentialThreshold = 0.91, float $inconclusiveThreshold = 0.85): ?array
    {
        // 1. Check whole-image crop containment (is B a cropped sub-region of A, or A a crop of B?)
        $cropAB = $this->findCropContainment($bufA, $bufB, $inconclusiveThreshold);
        if ($cropAB !== null) {
            return [
                'classification' => $cropAB['ncc'] >= $potentialThreshold ? 'potential_duplication' : 'inconclusive',
                'match_kind' => 'cropped_region_match',
                'crop_direction' => 'b_in_a',
                'orientation' => $cropAB['orientation'],
                'peak_ncc' => round($cropAB['ncc'], 4),
                'supporting_blocks' => 1,
                'region_a' => $cropAB['region_a'],
                'region_b' => ['x' => 0, 'y' => 0, 'w' => (int) $bufB['orig_w'], 'h' => (int) $bufB['orig_h']],
            ];
        }

        $cropBA = $this->findCropContainment($bufB, $bufA, $inconclusiveThreshold);
        if ($cropBA !== null) {
            return [
                'classification' => $cropBA['ncc'] >= $potentialThreshold ? 'potential_duplication' : 'inconclusive',
                'match_kind' => 'cropped_region_match',
                'crop_direction' => 'a_in_b',
                'orientation' => $cropBA['orientation'],
                'peak_ncc' => round($cropBA['ncc'], 4),
                'supporting_blocks' => 1,
                'region_a' => ['x' => 0, 'y' => 0, 'w' => (int) $bufA['orig_w'], 'h' => (int) $bufA['orig_h']],
                'region_b' => $cropBA['region_a'],
            ];
        }

        // 2. Shared sub-panel detection across multi-panel scientific figures (microscopy / blots / charts)
        $bwA = max(20, min(32, (int) round(min($bufA['w'], $bufA['h']) * 0.28)));
        $bwB = max(20, min(32, (int) round(min($bufB['w'], $bufB['h']) * 0.28)));
        $bw = min($bwA, $bwB);
        if ($bw < 18) {
            return null;
        }

        $step = max(6, (int) round($bw / 3));
        $blocksA = $this->extractTexturedBlocks($bufA, $bw, $step);
        $blocksB = $this->extractTexturedBlocks($bufB, $bw, $step);
        if ($blocksA === [] || $blocksB === []) {
            return null;
        }

        $orientations = ['orig', 'flip_h', 'rot180'];
        $bestHit = null;
        $supportingHits = 0;

        foreach ($blocksA as $ba) {
            foreach ($blocksB as $bb) {
                $bestOri = '';
                $bestSim = -1.0;
                foreach ($orientations as $ori) {
                    $sim = $this->dot($ba['sig16'], $bb['sigs16'][$ori]);
                    if ($sim > $bestSim) {
                        $bestSim = $sim;
                        $bestOri = $ori;
                    }
                }
                if ($bestSim < 0.88) {
                    continue;
                }

                $ncc = $this->patchNcc($bufA['luma'], (int) $bufA['w'], $ba['x'], $ba['y'], $bufB['luma'], (int) $bufB['w'], $bb['x'], $bb['y'], $bw, $bw, $bestOri);
                if ($ncc >= $inconclusiveThreshold) {
                    $supportingHits++;
                    if ($bestHit === null || $ncc > $bestHit['ncc']) {
                        $bestHit = [
                            'ax' => $ba['x'], 'ay' => $ba['y'],
                            'bx' => $bb['x'], 'by' => $bb['y'],
                            'bw' => $bw, 'bh' => $bw,
                            'orientation' => $bestOri,
                            'ncc' => $ncc,
                            'min_std' => min($ba['std'], $bb['std']),
                        ];
                    }
                }
            }
        }

        if ($bestHit === null || ($supportingHits < 2 && ($bestHit['ncc'] < 0.94 || $bestHit['min_std'] < 18.0))) {
            return null;
        }

        return [
            'classification' => $bestHit['ncc'] >= $potentialThreshold ? 'potential_duplication' : 'inconclusive',
            'match_kind' => 'shared_panel_or_region',
            'orientation' => $bestHit['orientation'],
            'peak_ncc' => round($bestHit['ncc'], 4),
            'supporting_blocks' => $supportingHits,
            'region_a' => [
                'x' => (int) round($bestHit['ax'] * (float) $bufA['scale_x']),
                'y' => (int) round($bestHit['ay'] * (float) $bufA['scale_y']),
                'w' => (int) round($bestHit['bw'] * (float) $bufA['scale_x']),
                'h' => (int) round($bestHit['bh'] * (float) $bufA['scale_y']),
            ],
            'region_b' => [
                'x' => (int) round($bestHit['bx'] * (float) $bufB['scale_x']),
                'y' => (int) round($bestHit['by'] * (float) $bufB['scale_y']),
                'w' => (int) round($bestHit['bw'] * (float) $bufB['scale_x']),
                'h' => (int) round($bestHit['bh'] * (float) $bufB['scale_y']),
            ],
        ];
    }

    /**
     * Checks if smaller/sub-region buffer `$needle` appears cropped inside `$haystack`.
     *
     * @param array<string, mixed> $haystack
     * @param array<string, mixed> $needle
     * @return array<string, mixed>|null
     */
    private function findCropContainment(array $haystack, array $needle, float $minNcc): ?array
    {
        $hw = (int) $haystack['w'];
        $hh = (int) $haystack['h'];
        $nw = (int) $needle['w'];
        $nh = (int) $needle['h'];
        $needleAspect = $nh > 0 ? ($nw / $nh) : 1.0;

        // Require non-flat needle
        $needleStats = $this->regionStats($needle['luma'], $nw, 0, 0, $nw, $nh);
        if ($needleStats['std'] < self::MIN_BLOCK_STD) {
            return null;
        }

        // Test candidate window widths proportional to haystack (30%..80% of haystack)
        $best = null;
        $fractions = [0.35, 0.45, 0.55, 0.68, 0.80];
        $orientations = ['orig', 'flip_h'];

        foreach ($fractions as $frac) {
            $winW = (int) round($hw * $frac);
            $winH = (int) round($winW / max(0.25, $needleAspect));
            if ($winW < 22 || $winH < 22 || $winW > $hw || $winH > $hh) {
                continue;
            }
            $nResampled = $this->resampleBuffer($needle['luma'], $nw, $nh, $winW, $winH);
            $stepX = max(4, (int) round($winW / 8));
            $stepY = max(4, (int) round($winH / 8));

            for ($y = 0; $y <= $hh - $winH; $y += $stepY) {
                for ($x = 0; $x <= $hw - $winW; $x += $stepX) {
                    $hStats = $this->regionStats($haystack['luma'], $hw, $x, $y, $winW, $winH);
                    if ($hStats['std'] < self::MIN_BLOCK_STD) {
                        continue;
                    }
                    foreach ($orientations as $ori) {
                        $ncc = $this->patchNcc($haystack['luma'], $hw, $x, $y, $nResampled, $winW, 0, 0, $winW, $winH, $ori);
                        if ($ncc >= $minNcc && ($best === null || $ncc > $best['ncc'])) {
                            $best = [
                                'ncc' => $ncc,
                                'orientation' => $ori,
                                'x' => $x,
                                'y' => $y,
                                'w' => $winW,
                                'h' => $winH,
                            ];
                        }
                    }
                }
            }
        }

        if ($best === null) {
            return null;
        }

        return [
            'ncc' => $best['ncc'],
            'orientation' => $best['orientation'],
            'region_a' => [
                'x' => (int) round($best['x'] * (float) $haystack['scale_x']),
                'y' => (int) round($best['y'] * (float) $haystack['scale_y']),
                'w' => (int) round($best['w'] * (float) $haystack['scale_x']),
                'h' => (int) round($best['h'] * (float) $haystack['scale_y']),
            ],
        ];
    }

    /**
     * Generates a non-destructive annotated PNG evidence composite showing read-only copies
     * of the original image(s) with highlighted bounding boxes on suspicious regions.
     *
     * @param array<string, mixed>|null $boxA
     * @param array<string, mixed>|null $boxB
     */
    public function renderAnnotatedEvidence(
        string $bytesA,
        ?string $bytesB,
        ?array $boxA,
        ?array $boxB,
        string $classification,
        string $labelA = 'Image A',
        string $labelB = 'Image B'
    ): string {
        if (!function_exists('imagecreatefromstring')) {
            return '';
        }
        $imA = @imagecreatefromstring($bytesA);
        if ($imA === false) {
            return '';
        }
        $imB = ($bytesB !== null && $bytesB !== '') ? @imagecreatefromstring($bytesB) : false;

        $panelMax = 280;
        $pad = 14;
        $headerH = 22;

        $aw = imagesx($imA);
        $ah = imagesy($imA);
        $sA = min(1.0, $panelMax / max(1, $aw, $ah));
        $dwA = max(40, (int) round($aw * $sA));
        $dhA = max(40, (int) round($ah * $sA));

        if ($imB !== false) {
            $bw = imagesx($imB);
            $bh = imagesy($imB);
            $sB = min(1.0, $panelMax / max(1, $bw, $bh));
            $dwB = max(40, (int) round($bw * $sB));
            $dhB = max(40, (int) round($bh * $sB));
            $canvasW = $pad + $dwA + $pad + $dwB + $pad;
            $canvasH = $headerH + max($dhA, $dhB) + $pad * 2;
        } else {
            $dwB = 0;
            $dhB = 0;
            $sB = 1.0;
            $canvasW = $pad + $dwA + $pad;
            $canvasH = $headerH + $dhA + $pad * 2;
        }

        $canvas = imagecreatetruecolor($canvasW, $canvasH);
        $bg = imagecolorallocate($canvas, 248, 249, 250);
        $border = imagecolorallocate($canvas, 213, 216, 220);
        $txtColor = imagecolorallocate($canvas, 0, 44, 64);
        $boxColorA = ($classification === 'inconclusive')
            ? imagecolorallocate($canvas, 178, 107, 0)
            : imagecolorallocate($canvas, 208, 10, 108);
        $boxColorB = imagecolorallocate($canvas, 0, 103, 152);

        imagefill($canvas, 0, 0, $bg);
        imagerectangle($canvas, 0, 0, $canvasW - 1, $canvasH - 1, $border);

        $yImg = $headerH + 6;
        imagestring($canvas, 2, $pad, 6, substr($labelA, 0, 34), $txtColor);
        imagecopyresampled($canvas, $imA, $pad, $yImg, 0, 0, $dwA, $dhA, $aw, $ah);

        if ($boxA !== null) {
            $this->drawThickRect($canvas, $pad + (int) round($boxA['x'] * $sA), $yImg + (int) round($boxA['y'] * $sA), max(8, (int) round($boxA['w'] * $sA)), max(8, (int) round($boxA['h'] * $sA)), $boxColorA);
        }

        if ($imB !== false) {
            $xB = $pad + $dwA + $pad;
            imagestring($canvas, 2, $xB, 6, substr($labelB, 0, 34), $txtColor);
            imagecopyresampled($canvas, $imB, $xB, $yImg, 0, 0, $dwB, $dhB, $bw, $bh);
            if ($boxB !== null) {
                $this->drawThickRect($canvas, $xB + (int) round($boxB['x'] * $sB), $yImg + (int) round($boxB['y'] * $sB), max(8, (int) round($boxB['w'] * $sB)), max(8, (int) round($boxB['h'] * $sB)), $boxColorB);
            }
            imagedestroy($imB);
        } elseif ($boxB !== null) {
            // Intra-image second region on same image A
            $this->drawThickRect($canvas, $pad + (int) round($boxB['x'] * $sA), $yImg + (int) round($boxB['y'] * $sA), max(8, (int) round($boxB['w'] * $sA)), max(8, (int) round($boxB['h'] * $sA)), $boxColorB);
        }

        imagedestroy($imA);

        ob_start();
        imagepng($canvas, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($canvas);

        return $png !== '' ? ('data:image/png;base64,' . base64_encode($png)) : '';
    }

    private function drawThickRect($im, int $x, int $y, int $w, int $h, int $color): void
    {
        $maxW = imagesx($im) - 1;
        $maxH = imagesy($im) - 1;
        for ($t = 0; $t < 3; $t++) {
            $x1 = max(0, min($maxW, $x + $t));
            $y1 = max(0, min($maxH, $y + $t));
            $x2 = max(0, min($maxW, $x + $w - $t));
            $y2 = max(0, min($maxH, $y + $h - $t));
            if ($x2 > $x1 && $y2 > $y1) {
                imagerectangle($im, $x1, $y1, $x2, $y2, $color);
            }
        }
    }

    /**
     * @param array<string, mixed> $buf
     * @return array<int, array<string, mixed>>
     */
    private function extractTexturedBlocks(array $buf, int $bw, int $step): array
    {
        $w = (int) $buf['w'];
        $h = (int) $buf['h'];
        $luma = $buf['luma'];
        $blocks = [];

        for ($y = 0; $y <= $h - $bw; $y += $step) {
            for ($x = 0; $x <= $w - $bw; $x += $step) {
                $st = $this->regionStats($luma, $w, $x, $y, $bw, $bw);
                if ($st['std'] < self::MIN_BLOCK_STD || $st['edge'] < self::MIN_EDGE_ENERGY) {
                    continue;
                }
                $sigOrig = $this->blockSig16($luma, $w, $x, $y, $bw, 'orig');
                $blocks[] = [
                    'x' => $x,
                    'y' => $y,
                    'std' => $st['std'],
                    'sig16' => $sigOrig,
                    'sigs16' => [
                        'orig' => $sigOrig,
                        'flip_h' => $this->blockSig16($luma, $w, $x, $y, $bw, 'flip_h'),
                        'rot180' => $this->blockSig16($luma, $w, $x, $y, $bw, 'rot180'),
                    ],
                ];
            }
        }

        return $blocks;
    }

    /**
     * @param float[] $luma
     * @return array{mean: float, std: float, edge: float}
     */
    private function regionStats(array $luma, int $stride, int $x0, int $y0, int $bw, int $bh): array
    {
        $n = $bw * $bh;
        $sum = 0.0;
        $edgeSum = 0.0;
        for ($y = 0; $y < $bh; $y++) {
            $row = ($y0 + $y) * $stride + $x0;
            for ($x = 0; $x < $bw; $x++) {
                $v = $luma[$row + $x];
                $sum += $v;
                if ($x > 0) {
                    $edgeSum += abs($v - $luma[$row + $x - 1]);
                }
            }
        }
        $mean = $sum / max(1, $n);
        $var = 0.0;
        for ($y = 0; $y < $bh; $y++) {
            $row = ($y0 + $y) * $stride + $x0;
            for ($x = 0; $x < $bw; $x++) {
                $d = $luma[$row + $x] - $mean;
                $var += $d * $d;
            }
        }
        return [
            'mean' => $mean,
            'std' => sqrt($var / max(1, $n)),
            'edge' => $edgeSum / max(1, ($bw - 1) * $bh),
        ];
    }

    /**
     * @param float[] $luma
     * @return float[]
     */
    private function blockSig16(array $luma, int $stride, int $x0, int $y0, int $bw, string $ori): array
    {
        $g = array_fill(0, 16, 0.0);
        $cell = $bw / 4.0;
        for ($cy = 0; $cy < 4; $cy++) {
            $sy0 = (int) floor($cy * $cell);
            $sy1 = (int) min($bw, ceil(($cy + 1) * $cell));
            for ($cx = 0; $cx < 4; $cx++) {
                $sx0 = (int) floor($cx * $cell);
                $sx1 = (int) min($bw, ceil(($cx + 1) * $cell));
                $sum = 0.0;
                $cnt = 0;
                for ($yy = $sy0; $yy < $sy1; $yy++) {
                    $row = ($y0 + $yy) * $stride + $x0;
                    for ($xx = $sx0; $xx < $sx1; $xx++) {
                        $sum += $luma[$row + $xx];
                        $cnt++;
                    }
                }
                $tcx = $cx;
                $tcy = $cy;
                if ($ori === 'flip_h') {
                    $tcx = 3 - $cx;
                } elseif ($ori === 'rot180') {
                    $tcx = 3 - $cx;
                    $tcy = 3 - $cy;
                }
                $g[$tcy * 4 + $tcx] = $cnt > 0 ? ($sum / $cnt) : 0.0;
            }
        }
        $mean = array_sum($g) / 16.0;
        $norm = 0.0;
        for ($i = 0; $i < 16; $i++) {
            $g[$i] -= $mean;
            $norm += $g[$i] * $g[$i];
        }
        $denom = sqrt($norm);
        if ($denom > 1e-6) {
            for ($i = 0; $i < 16; $i++) {
                $g[$i] /= $denom;
            }
        }
        return $g;
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    private function dot(array $a, array $b): float
    {
        $s = 0.0;
        for ($i = 0; $i < 16; $i++) {
            $s += $a[$i] * $b[$i];
        }
        return $s;
    }

    /**
     * @param float[] $lumaA
     * @param float[] $lumaB
     */
    private function patchNcc(array $lumaA, int $strideA, int $ax0, int $ay0, array $lumaB, int $strideB, int $bx0, int $by0, int $bw, int $bh, string $oriB): float
    {
        $n = $bw * $bh;
        $sumA = 0.0;
        $sumB = 0.0;
        for ($y = 0; $y < $bh; $y++) {
            $rA = ($ay0 + $y) * $strideA + $ax0;
            for ($x = 0; $x < $bw; $x++) {
                $sumA += $lumaA[$rA + $x];
                [$ox, $oy] = match ($oriB) {
                    'flip_h' => [$bw - 1 - $x, $y],
                    'flip_v' => [$x, $bh - 1 - $y],
                    'rot180' => [$bw - 1 - $x, $bh - 1 - $y],
                    default => [$x, $y],
                };
                $sumB += $lumaB[($by0 + $oy) * $strideB + ($bx0 + $ox)];
            }
        }
        $mA = $sumA / $n;
        $mB = $sumB / $n;
        $num = 0.0;
        $da = 0.0;
        $db = 0.0;
        for ($y = 0; $y < $bh; $y++) {
            $rA = ($ay0 + $y) * $strideA + $ax0;
            for ($x = 0; $x < $bw; $x++) {
                $va = $lumaA[$rA + $x] - $mA;
                [$ox, $oy] = match ($oriB) {
                    'flip_h' => [$bw - 1 - $x, $y],
                    'flip_v' => [$x, $bh - 1 - $y],
                    'rot180' => [$bw - 1 - $x, $bh - 1 - $y],
                    default => [$x, $y],
                };
                $vb = $lumaB[($by0 + $oy) * $strideB + ($bx0 + $ox)] - $mB;
                $num += $va * $vb;
                $da += $va * $va;
                $db += $vb * $vb;
            }
        }
        $den = sqrt($da * $db);
        return $den > 1e-6 ? ($num / $den) : 0.0;
    }

    /**
     * @param float[] $src
     * @return float[]
     */
    private function resampleBuffer(array $src, int $srcW, int $srcH, int $dstW, int $dstH): array
    {
        $out = [];
        $sxRatio = $srcW / $dstW;
        $syRatio = $srcH / $dstH;
        for ($y = 0; $y < $dstH; $y++) {
            $sy = min($srcH - 1, (int) floor(($y + 0.5) * $syRatio));
            for ($x = 0; $x < $dstW; $x++) {
                $sx = min($srcW - 1, (int) floor(($x + 0.5) * $sxRatio));
                $out[] = $src[$sy * $srcW + $sx];
            }
        }
        return $out;
    }
}
