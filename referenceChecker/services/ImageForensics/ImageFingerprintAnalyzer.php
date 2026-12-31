<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\ImageForensics;

use APP\plugins\generic\referenceChecker\services\SecurityGuard;

/**
 * Computes cryptographic hashes, multi-orientation perceptual fingerprints
 * (pHash via 2D DCT, dHash, aHash across 8 D4 dihedral symmetries), luma
 * histograms, and extracts EXIF/PNG/XMP metadata without external paid APIs.
 */
class ImageFingerprintAnalyzer
{
    /** @var array<int, string> */
    public const ORIENTATIONS = [
        'orig',
        'rot90',
        'rot180',
        'rot270',
        'flip_h',
        'flip_v',
        'transpose',
        'anti_transpose',
    ];

    /**
     * Analyzes raw image bytes and returns fingerprints, metadata, and an in-memory GD handle if valid.
     *
     * @return array<string, mixed>
     */
    public function analyzeBytes(string $bytes, string $sourceName = ''): array
    {
        $sha256 = hash('sha256', $bytes);
        $sizeBytes = strlen($bytes);
        $imgInfo = @getimagesizefromstring($bytes);
        $width = is_array($imgInfo) ? (int) ($imgInfo[0] ?? 0) : 0;
        $height = is_array($imgInfo) ? (int) ($imgInfo[1] ?? 0) : 0;
        $mime = is_array($imgInfo) ? (string) ($imgInfo['mime'] ?? '') : '';

        $metadata = $this->extractMetadata($bytes, $mime, $width, $height, $sizeBytes, $sourceName);

        if (
            !function_exists('imagecreatefromstring')
            || $width <= 0
            || $height <= 0
            || $width > SecurityGuard::MAX_IMAGE_DIM
            || $height > SecurityGuard::MAX_IMAGE_DIM
            || ($width * $height) > SecurityGuard::MAX_IMAGE_PIXELS
        ) {
            return [
                'valid' => false,
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
                'width' => $width,
                'height' => $height,
                'mime' => $mime,
                'metadata' => $metadata,
                'hashes' => null,
                'gd_ready' => false,
            ];
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return [
                'valid' => false,
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
                'width' => $width,
                'height' => $height,
                'mime' => $mime,
                'metadata' => $metadata,
                'hashes' => null,
                'gd_ready' => false,
            ];
        }

        $width = imagesx($src);
        $height = imagesy($src);

        // Compute normalized 32x32 luma matrix from original image for pHash/dHash/aHash across 8 orientations
        $luma32 = $this->resampleGrayMatrix($src, $width, $height, 32, 32);
        $luma16 = $this->resampleGrayMatrix($src, $width, $height, 16, 16);
        $edge16 = $this->sobelGradientEnergy($luma16, 16, 16);
        $hist16 = $this->lumaHistogram($luma32);
        $stats = $this->matrixStats($luma32);

        $orientHashes = [];
        foreach (self::ORIENTATIONS as $ori) {
            $mat32 = $this->transformMatrix($luma32, 32, $ori);
            $orientHashes[$ori] = [
                'dhash' => $this->computeDhash64($mat32, 32),
                'ahash' => $this->computeAhash64($mat32, 32),
                'phash' => $this->computePhash64($mat32, 32),
            ];
        }

        // Preserve original image preview thumbnail (read-only resized copy)
        $origThumbUri = $this->renderThumbnailDataUri($src, 260);
        imagedestroy($src);

        return [
            'valid' => true,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'mime' => $mime,
            'metadata' => $metadata,
            'stats' => $stats,
            'hashes' => [
                'dhash' => $orientHashes['orig']['dhash'],
                'ahash' => $orientHashes['orig']['ahash'],
                'phash' => $orientHashes['orig']['phash'],
                'orientations' => $orientHashes,
            ],
            'luma16' => $luma16,
            'edge16' => $edge16,
            'hist16' => $hist16,
            'original_preview_data_uri' => $origThumbUri,
            'gd_ready' => true,
        ];
    }

    /**
     * Compares two analyzed images globally across all 8 dihedral orientations,
     * luma histograms, and normalized structural vectors.
     *
     * @param array<string, mixed> $imgA
     * @param array<string, mixed> $imgB
     * @return array<string, mixed>
     */
    public function compareGlobal(array $imgA, array $imgB): array
    {
        if (empty($imgA['valid']) || empty($imgB['valid']) || empty($imgA['hashes']) || empty($imgB['hashes'])) {
            return [
                'exact_sha256' => ($imgA['sha256'] ?? '') !== '' && ($imgA['sha256'] ?? '') === ($imgB['sha256'] ?? ''),
                'best_orientation' => 'orig',
                'phash_dist' => 64,
                'dhash_dist' => 64,
                'ahash_dist' => 64,
                'phash_sim' => 0.0,
                'dhash_sim' => 0.0,
                'hist_sim' => 0.0,
                'luma_ncc' => 0.0,
                'combined_score' => 0.0,
            ];
        }

        $exactSha = $imgA['sha256'] === $imgB['sha256'];
        $origA = $imgA['hashes']['orientations']['orig'];

        $bestOri = 'orig';
        $bestPhashDist = 64;
        $bestDhashDist = 64;
        $bestAhashDist = 64;
        $bestHashAvg = 64.0;

        foreach (self::ORIENTATIONS as $ori) {
            $candB = $imgB['hashes']['orientations'][$ori];
            $pDist = $this->hamming64($origA['phash'], $candB['phash']);
            $dDist = $this->hamming64($origA['dhash'], $candB['dhash']);
            $aDist = $this->hamming64($origA['ahash'], $candB['ahash']);
            $avgDist = ($pDist * 0.45) + ($dDist * 0.35) + ($aDist * 0.20);
            if ($avgDist < $bestHashAvg) {
                $bestHashAvg = $avgDist;
                $bestOri = $ori;
                $bestPhashDist = $pDist;
                $bestDhashDist = $dDist;
                $bestAhashDist = $aDist;
            }
        }

        $pSim = max(0.0, 1.0 - ($bestPhashDist / 64.0));
        $dSim = max(0.0, 1.0 - ($bestDhashDist / 64.0));
        $histSim = $this->cosineSimilarity($imgA['hist16'] ?? [], $imgB['hist16'] ?? []);

        $lumaB = $this->transformMatrix($imgB['luma16'] ?? [], 16, $bestOri);
        $lumaNcc = $this->normalizedCrossCorrelation($imgA['luma16'] ?? [], $lumaB);

        $edgeB = $this->transformMatrix($imgB['edge16'] ?? [], 16, $bestOri);
        $edgeCos = $this->cosineSimilarity($imgA['edge16'] ?? [], $edgeB);

        $combined = ($pSim * 0.34) + ($dSim * 0.26) + (max(0.0, $lumaNcc) * 0.24) + ($edgeCos * 0.16);

        return [
            'exact_sha256' => $exactSha,
            'best_orientation' => $bestOri,
            'phash_dist' => $bestPhashDist,
            'dhash_dist' => $bestDhashDist,
            'ahash_dist' => $bestAhashDist,
            'phash_sim' => round($pSim, 4),
            'dhash_sim' => round($dSim, 4),
            'hist_sim' => round($histSim, 4),
            'luma_ncc' => round($lumaNcc, 4),
            'edge_sim' => round($edgeCos, 4),
            'combined_score' => round($combined, 4),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractMetadata(string $bytes, string $mime, int $w, int $h, int $sizeBytes, string $sourceName): array
    {
        $meta = [
            'mime' => $mime,
            'width' => $w,
            'height' => $h,
            'aspect_ratio' => ($h > 0 && $w > 0) ? round($w / $h, 3) : 0.0,
            'size_bytes' => $sizeBytes,
            'dpi_x' => null,
            'dpi_y' => null,
            'software' => '',
            'datetime_original' => '',
            'datetime_modified' => '',
            'camera_make_model' => '',
            'editing_software_detected' => false,
            'exif_present' => false,
            'png_text_keys' => [],
            'xmp_detected' => false,
            'source_name' => $sourceName,
        ];

        // 1. EXIF inspection (JPEG/TIFF)
        if (function_exists('exif_read_data') && ($mime === 'image/jpeg' || $mime === 'image/tiff')) {
            $stream = @fopen('php://memory', 'r+');
            if ($stream !== false) {
                fwrite($stream, $bytes);
                rewind($stream);
                $exif = @exif_read_data($stream, 'ANY_TAG', true);
                fclose($stream);
                if (is_array($exif)) {
                    $meta['exif_present'] = true;
                    $ifd0 = is_array($exif['IFD0'] ?? null) ? $exif['IFD0'] : [];
                    $exifIfd = is_array($exif['EXIF'] ?? null) ? $exif['EXIF'] : [];

                    $sw = trim((string) ($ifd0['Software'] ?? ''));
                    if ($sw !== '') {
                        $meta['software'] = $sw;
                    }
                    $make = trim((string) ($ifd0['Make'] ?? ''));
                    $model = trim((string) ($ifd0['Model'] ?? ''));
                    if ($make !== '' || $model !== '') {
                        $meta['camera_make_model'] = trim($make . ' ' . $model);
                    }
                    $meta['datetime_original'] = trim((string) ($exifIfd['DateTimeOriginal'] ?? ''));
                    $meta['datetime_modified'] = trim((string) ($ifd0['DateTime'] ?? ''));

                    if (!empty($ifd0['XResolution'])) {
                        $meta['dpi_x'] = $this->parseExifRational((string) $ifd0['XResolution']);
                    }
                    if (!empty($ifd0['YResolution'])) {
                        $meta['dpi_y'] = $this->parseExifRational((string) $ifd0['YResolution']);
                    }
                }
            }
        }

        // 2. PNG pHYs + tEXt/iTXt chunks (Software, Creator, ImageJ/Photoshop tags)
        if ($mime === 'image/png' && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $pos = 8;
            $len = strlen($bytes);
            while ($pos + 12 <= $len) {
                $chunkLen = unpack('Nlen', substr($bytes, $pos, 4))['len'] ?? 0;
                $chunkType = substr($bytes, $pos + 4, 4);
                if ($chunkLen < 0 || $pos + 12 + $chunkLen > $len) {
                    break;
                }
                $data = substr($bytes, $pos + 8, $chunkLen);
                if ($chunkType === 'pHYs' && $chunkLen === 9) {
                    $u = unpack('Nx/Ny/Cunit', $data);
                    if (is_array($u) && (int) ($u['unit'] ?? 0) === 1) {
                        $meta['dpi_x'] = (int) round(((int) $u['x']) * 0.0254);
                        $meta['dpi_y'] = (int) round(((int) $u['y']) * 0.0254);
                    }
                } elseif ($chunkType === 'tEXt' || $chunkType === 'iTXt') {
                    $nullPos = strpos($data, "\0");
                    if ($nullPos !== false) {
                        $key = trim(substr($data, 0, $nullPos));
                        $val = trim(str_replace("\0", ' ', substr($data, $nullPos + 1, 200)));
                        if ($key !== '') {
                            $meta['png_text_keys'][] = $key;
                            if (preg_match('/^(?:software|creator|creation\s*tool|author|description)$/i', $key) && $meta['software'] === '') {
                                $meta['software'] = mb_substr($val, 0, 100, 'UTF-8');
                            }
                        }
                    }
                } elseif ($chunkType === 'IEND') {
                    break;
                }
                $pos += 12 + $chunkLen;
            }
        }

        // 3. Embedded XMP packet scan for editing / scientific software provenance
        if (preg_match('/<(?:xmp:CreatorTool|tiff:Software|pdf:Producer)>([^<]{2,120})</i', $bytes, $xm)) {
            $meta['xmp_detected'] = true;
            if ($meta['software'] === '') {
                $meta['software'] = trim($xm[1]);
            }
        }

        if ($meta['software'] !== '' && preg_match('/\b(?:photoshop|gimp|affinity|lightroom|canva|illustrator|inkscape|corel|pixelmator|imagej|fiji)\b/i', $meta['software'])) {
            $meta['editing_software_detected'] = true;
        }

        return $meta;
    }

    private function parseExifRational(string $val): ?int
    {
        if (str_contains($val, '/')) {
            [$n, $d] = array_pad(explode('/', $val, 2), 2, '1');
            $den = (float) $d;
            return $den > 0 ? (int) round(((float) $n) / $den) : null;
        }
        return is_numeric($val) ? (int) round((float) $val) : null;
    }

    /**
     * @return float[]
     */
    private function resampleGrayMatrix($src, int $srcW, int $srcH, int $dstW, int $dstH): array
    {
        $tmp = imagecreatetruecolor($dstW, $dstH);
        imagecopyresampled($tmp, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        $mat = [];
        for ($y = 0; $y < $dstH; $y++) {
            for ($x = 0; $x < $dstW; $x++) {
                $rgb = imagecolorat($tmp, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $mat[] = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
            }
        }
        imagedestroy($tmp);
        return $mat;
    }

    /**
     * Downsamples NxN matrix to MxM via box averaging.
     *
     * @param float[] $mat
     * @return float[]
     */
    private function downsampleMatrix(array $mat, int $n, int $m): array
    {
        if ($n === $m) {
            return $mat;
        }
        $step = $n / $m;
        $out = [];
        for ($y = 0; $y < $m; $y++) {
            $y0 = (int) floor($y * $step);
            $y1 = (int) min($n, ceil(($y + 1) * $step));
            for ($x = 0; $x < $m; $x++) {
                $x0 = (int) floor($x * $step);
                $x1 = (int) min($n, ceil(($x + 1) * $step));
                $sum = 0.0;
                $cnt = 0;
                for ($yy = $y0; $yy < $y1; $yy++) {
                    for ($xx = $x0; $xx < $x1; $xx++) {
                        $sum += $mat[$yy * $n + $xx] ?? 0.0;
                        $cnt++;
                    }
                }
                $out[] = $cnt > 0 ? ($sum / $cnt) : 0.0;
            }
        }
        return $out;
    }

    /**
     * @param float[] $mat
     * @return float[]
     */
    private function transformMatrix(array $mat, int $n, string $ori): array
    {
        if ($ori === 'orig' || count($mat) !== $n * $n) {
            return $mat;
        }
        $out = array_fill(0, $n * $n, 0.0);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $val = $mat[$y * $n + $x];
                [$nx, $ny] = match ($ori) {
                    'rot90' => [$n - 1 - $y, $x],
                    'rot180' => [$n - 1 - $x, $n - 1 - $y],
                    'rot270' => [$y, $n - 1 - $x],
                    'flip_h' => [$n - 1 - $x, $y],
                    'flip_v' => [$x, $n - 1 - $y],
                    'transpose' => [$y, $x],
                    'anti_transpose' => [$n - 1 - $y, $n - 1 - $x],
                    default => [$x, $y],
                };
                $out[$ny * $n + $nx] = $val;
            }
        }
        return $out;
    }

    /**
     * 64-bit difference hash (9x8 adjacent horizontal gradient bits) returned as 16-char hex string.
     *
     * @param float[] $mat32
     */
    private function computeDhash64(array $mat32, int $n): string
    {
        $g = $this->downsampleMatrix($mat32, $n, 9);
        // Use 8 rows x 9 cols from the 9x9 downsampled grid
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $left = $g[$y * 9 + $x];
                $right = $g[$y * 9 + $x + 1];
                $bits .= ($left > $right) ? '1' : '0';
            }
        }
        return $this->bits64ToHex($bits);
    }

    /**
     * 64-bit average luminance hash (8x8 vs mean) returned as 16-char hex string.
     *
     * @param float[] $mat32
     */
    private function computeAhash64(array $mat32, int $n): string
    {
        $g = $this->downsampleMatrix($mat32, $n, 8);
        $mean = array_sum($g) / 64.0;
        $bits = '';
        for ($i = 0; $i < 64; $i++) {
            $bits .= ($g[$i] >= $mean) ? '1' : '0';
        }
        return $this->bits64ToHex($bits);
    }

    /**
     * 64-bit pHash using 32x32 2D Type-II DCT and low-frequency 8x8 block (excluding DC).
     *
     * @param float[] $mat32
     */
    private function computePhash64(array $mat32, int $n = 32): string
    {
        static $cosTable = null;
        if ($cosTable === null) {
            $cosTable = [];
            for ($u = 0; $u < 9; $u++) {
                $row = [];
                for ($x = 0; $x < $n; $x++) {
                    $row[] = cos((M_PI * (2 * $x + 1) * $u) / (2 * $n));
                }
                $cosTable[$u] = $row;
            }
        }

        // Row-wise 1D DCT for u=0..8
        $temp = array_fill(0, $n * 9, 0.0);
        for ($y = 0; $y < $n; $y++) {
            $rowOffset = $y * $n;
            for ($u = 0; $u < 9; $u++) {
                $sum = 0.0;
                $cRow = $cosTable[$u];
                for ($x = 0; $x < $n; $x++) {
                    $sum += $mat32[$rowOffset + $x] * $cRow[$x];
                }
                $temp[$y * 9 + $u] = $sum;
            }
        }

        // Column-wise 1D DCT for v=0..8
        $dct = [];
        for ($v = 0; $v < 9; $v++) {
            $cCol = $cosTable[$v];
            for ($u = 0; $u < 9; $u++) {
                if ($u === 0 && $v === 0) {
                    continue; // exclude DC component
                }
                if ($u === 8 || $v === 8) {
                    continue; // keep upper-left 8x8 excluding (0,0), add (0,8)/(8,0)? No, keep 64 AC freqs in 0..8
                }
                $sum = 0.0;
                for ($y = 0; $y < $n; $y++) {
                    $sum += $temp[$y * 9 + $u] * $cCol[$y];
                }
                $dct[] = $sum;
            }
        }
        // Include (8, 0) so we have 64 AC coefficients (8x8 minus DC plus 1)
        $sum80 = 0.0;
        for ($y = 0; $y < $n; $y++) {
            $sum80 += $temp[$y * 9 + 8] * $cosTable[0][$y];
        }
        $dct[] = $sum80;

        $sorted = $dct;
        sort($sorted);
        $median = ($sorted[31] + $sorted[32]) / 2.0;

        $bits = '';
        for ($i = 0; $i < 64; $i++) {
            $bits .= ($dct[$i] > $median) ? '1' : '0';
        }
        return $this->bits64ToHex($bits);
    }

    private function bits64ToHex(string $bits): string
    {
        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }
        return $hex;
    }

    public function hamming64(string $hexA, string $hexB): int
    {
        if (strlen($hexA) !== 16 || strlen($hexB) !== 16) {
            return 64;
        }
        $dist = 0;
        for ($i = 0; $i < 16; $i++) {
            $xor = hexdec($hexA[$i]) ^ hexdec($hexB[$i]);
            while ($xor > 0) {
                $dist += $xor & 1;
                $xor >>= 1;
            }
        }
        return $dist;
    }

    /**
     * @param float[] $mat
     * @return float[]
     */
    private function sobelGradientEnergy(array $mat, int $w, int $h): array
    {
        $out = array_fill(0, $w * $h, 0.0);
        for ($y = 1; $y < $h - 1; $y++) {
            for ($x = 1; $x < $w - 1; $x++) {
                $gx = -$mat[($y - 1) * $w + ($x - 1)] + $mat[($y - 1) * $w + ($x + 1)]
                    - 2 * $mat[$y * $w + ($x - 1)] + 2 * $mat[$y * $w + ($x + 1)]
                    - $mat[($y + 1) * $w + ($x - 1)] + $mat[($y + 1) * $w + ($x + 1)];
                $gy = -$mat[($y - 1) * $w + ($x - 1)] - 2 * $mat[($y - 1) * $w + $x] - $mat[($y - 1) * $w + ($x + 1)]
                    + $mat[($y + 1) * $w + ($x - 1)] + 2 * $mat[($y + 1) * $w + $x] + $mat[($y + 1) * $w + ($x + 1)];
                $out[$y * $w + $x] = sqrt($gx * $gx + $gy * $gy);
            }
        }
        return $out;
    }

    /**
     * @param float[] $mat
     * @return float[]
     */
    private function lumaHistogram(array $mat): array
    {
        $bins = array_fill(0, 16, 0.0);
        $cnt = max(1, count($mat));
        foreach ($mat as $v) {
            $b = min(15, max(0, (int) floor($v / 16.0)));
            $bins[$b] += 1.0 / $cnt;
        }
        return $bins;
    }

    /**
     * @param float[] $mat
     * @return array{mean: float, std: float}
     */
    private function matrixStats(array $mat): array
    {
        $n = count($mat);
        if ($n === 0) {
            return ['mean' => 0.0, 'std' => 0.0];
        }
        $mean = array_sum($mat) / $n;
        $var = 0.0;
        foreach ($mat as $v) {
            $d = $v - $mean;
            $var += $d * $d;
        }
        return [
            'mean' => round($mean, 2),
            'std' => round(sqrt($var / $n), 2),
        ];
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na += $a[$i] * $a[$i];
            $nb += $b[$i] * $b[$i];
        }
        $denom = sqrt($na) * sqrt($nb);
        return $denom > 1e-9 ? ($dot / $denom) : 0.0;
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    private function normalizedCrossCorrelation(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $ma = array_sum(array_slice($a, 0, $n)) / $n;
        $mb = array_sum(array_slice($b, 0, $n)) / $n;
        $num = 0.0;
        $da = 0.0;
        $db = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $va = $a[$i] - $ma;
            $vb = $b[$i] - $mb;
            $num += $va * $vb;
            $da += $va * $va;
            $db += $vb * $vb;
        }
        $den = sqrt($da * $db);
        return $den > 1e-9 ? ($num / $den) : 0.0;
    }

    private function renderThumbnailDataUri($src, int $maxDim = 260): string
    {
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            return '';
        }
        $scale = min(1.0, $maxDim / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $thumb = imagecreatetruecolor($nw, $nh);
        imagealphablending($thumb, true);
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefill($thumb, 0, 0, $white);
        imagecopyresampled($thumb, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($thumb, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($thumb);
        return $png !== '' ? ('data:image/png;base64,' . base64_encode($png)) : '';
    }
}
