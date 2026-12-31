<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\ImageForensics;

use APP\plugins\generic\referenceChecker\services\SecurityGuard;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;
use DOMDocument;
use DOMElement;
use ZipArchive;

/**
 * Extracts embedded images from DOCX archives (word/media/* linked to document order
 * and nearby figure captions) and PDF files (DCTDecode JPEGs and FlateDecode raster
 * XObjects converted to PNG via GD), preserving original bytes in memory.
 */
class ManuscriptImageExtractor
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array<int, array<string, mixed>>
     */
    public function extractFromDocx(string $filePath, array $paragraphs = []): array
    {
        if (!is_file($filePath) || !class_exists(ZipArchive::class)) {
            return [];
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return [];
        }
        if ($zip->numFiles > SecurityGuard::MAX_ZIP_ENTRIES) {
            $zip->close();
            return [];
        }

        $cumulativeBytes = 0;
        $relsXml = SecurityGuard::safeReadZipEntry($zip, 'word/_rels/document.xml.rels', $cumulativeBytes) ?? '';
        $mediaRels = $this->parseMediaRelationships($relsXml);
        $orderedRids = [];
        $paragraphImageHints = [];

        $docXml = SecurityGuard::safeReadZipEntry($zip, 'word/document.xml', $cumulativeBytes);
        if (is_string($docXml) && $docXml !== '') {
            $dom = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $ok = $dom->loadXML($docXml, LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            if ($ok) {
                $pNodes = $dom->getElementsByTagNameNS(self::W_NS, 'p');
                $textParaCursor = 0;
                foreach ($pNodes as $pNode) {
                    if (!$pNode instanceof DOMElement) {
                        continue;
                    }
                    $pText = trim($pNode->textContent ?? '');
                    $foundRids = $this->collectImageRelIdsInElement($pNode);
                    foreach ($foundRids as $rid) {
                        if (!isset($mediaRels[$rid])) {
                            continue;
                        }
                        $orderedRids[] = $rid;
                        $paragraphImageHints[$rid] = [
                            'approx_paragraph_index' => $textParaCursor,
                            'inline_text' => TextNormalizer::cleanWhitespace($pText),
                        ];
                    }
                    if ($pText !== '') {
                        $textParaCursor++;
                    }
                }
            }
        }

        // Fallback: enumerate word/media/* directly if XML traversal missed any embedded media
        $seenZipPaths = [];
        $usedCaptionIndices = [];
        $images = [];
        $idx = 1;

        foreach ($orderedRids as $rid) {
            $target = $mediaRels[$rid] ?? '';
            if ($target === '') {
                continue;
            }
            $zipPath = SecurityGuard::normalizeSafeDocxEntryPath($target);
            if ($zipPath === null || isset($seenZipPaths[$zipPath])) {
                continue;
            }
            $bytes = SecurityGuard::safeReadZipEntry($zip, $zipPath, $cumulativeBytes);
            if (!is_string($bytes) || $bytes === '') {
                continue;
            }
            $seenZipPaths[$zipPath] = true;
            $hint = $paragraphImageHints[$rid] ?? ['approx_paragraph_index' => null, 'inline_text' => ''];
            $caption = $this->findNearestCaption($paragraphs, $hint['approx_paragraph_index'], $hint['inline_text'], $usedCaptionIndices);

            $images[] = [
                'image_index' => $idx++,
                'image_id' => 'FIG_IMG_' . ($idx - 1),
                'source_format' => 'docx',
                'source_path' => $zipPath,
                'rel_id' => $rid,
                'approx_paragraph_index' => $hint['approx_paragraph_index'],
                'caption_link' => $caption,
                'bytes' => $bytes,
            ];
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_starts_with($name, 'word/media/') || isset($seenZipPaths[$name])) {
                continue;
            }
            if (!preg_match('/\.(?:png|jpe?g|gif|bmp|webp)$/i', $name)) {
                continue;
            }
            $bytes = SecurityGuard::safeReadZipIndex($zip, $i, $cumulativeBytes);
            if (!is_string($bytes) || $bytes === '') {
                continue;
            }
            $images[] = [
                'image_index' => $idx++,
                'image_id' => 'FIG_IMG_' . ($idx - 1),
                'source_format' => 'docx',
                'source_path' => $name,
                'rel_id' => '',
                'approx_paragraph_index' => null,
                'caption_link' => null,
                'bytes' => $bytes,
            ];
        }

        $zip->close();
        return $images;
    }

    /**
     * Extracts embedded raster XObject images (/Subtype /Image) from a PDF binary
     * in pure PHP (supports /DCTDecode JPEGs and /FlateDecode DeviceRGB / DeviceGray bitmaps).
     *
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array<int, array<string, mixed>>
     */
    public function extractFromPdf(string $filePath, array $paragraphs = []): array
    {
        if (!is_file($filePath)) {
            return [];
        }
        $pdfSize = @filesize($filePath);
        if ($pdfSize === false || $pdfSize > SecurityGuard::MAX_UPLOAD_BYTES) {
            return [];
        }
        $binary = @file_get_contents($filePath);
        if (!is_string($binary) || $binary === '') {
            return [];
        }

        $images = [];
        $idx = 1;

        if (!preg_match_all('/(\d+)\s+0\s+obj\s*<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $binary, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $figureCaptions = $this->collectAllFigureCaptions($paragraphs);

        foreach ($matches as $m) {
            $objNum = (int) $m[1];
            $dict = (string) $m[2];
            $rawStream = (string) $m[3];

            if (!preg_match('/\/Subtype\s*\/Image\b/i', $dict)) {
                continue;
            }

            $width = preg_match('/\/Width\s+(\d+)/', $dict, $wm) ? (int) $wm[1] : 0;
            $height = preg_match('/\/Height\s+(\d+)/', $dict, $hm) ? (int) $hm[1] : 0;

            $pngOrJpgBytes = null;
            if (preg_match('/\/Filter\s*(?:\[?\s*)?\/DCTDecode\b/i', $dict)) {
                $pngOrJpgBytes = $rawStream;
            } elseif (preg_match('/\/Filter\s*(?:\[?\s*)?\/FlateDecode\b/i', $dict) && $width > 0 && $height > 0 && $width <= SecurityGuard::MAX_IMAGE_DIM && $height <= SecurityGuard::MAX_IMAGE_DIM && ($width * $height) <= SecurityGuard::MAX_IMAGE_PIXELS) {
                $decoded = @gzuncompress($rawStream, SecurityGuard::MAX_PDF_STREAM_BYTES);
                if (!is_string($decoded)) {
                    $decoded = @gzinflate($rawStream, SecurityGuard::MAX_PDF_STREAM_BYTES);
                }
                if (is_string($decoded) && $decoded !== '') {
                    $isGray = (bool) preg_match('/\/ColorSpace\s*\/DeviceGray\b/i', $dict);
                    $channels = $isGray ? 1 : 3;
                    $pngOrJpgBytes = $this->rawPixelsToPng($decoded, $width, $height, $channels);
                }
            }

            if ($pngOrJpgBytes === null || $pngOrJpgBytes === '') {
                continue;
            }

            $caption = $figureCaptions[$idx - 1] ?? null;
            $images[] = [
                'image_index' => $idx++,
                'image_id' => 'PDF_IMG_' . ($idx - 1),
                'source_format' => 'pdf',
                'source_path' => 'pdf_obj_' . $objNum,
                'rel_id' => 'obj_' . $objNum,
                'approx_paragraph_index' => $caption['paragraph_index'] ?? null,
                'caption_link' => $caption,
                'bytes' => $pngOrJpgBytes,
            ];
        }

        return $images;
    }

    private function rawPixelsToPng(string $pixels, int $w, int $h, int $channels): ?string
    {
        if (!function_exists('imagecreatetruecolor') || $w <= 0 || $h <= 0 || ($w * $h) > SecurityGuard::MAX_IMAGE_PIXELS) {
            return null;
        }
        $expected = $w * $h * $channels;
        if (strlen($pixels) < $expected) {
            return null;
        }
        $im = imagecreatetruecolor($w, $h);
        $offset = 0;
        $colorCache = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($channels === 1) {
                    $v = ord($pixels[$offset++]);
                    $rgbKey = ($v << 16) | ($v << 8) | $v;
                    $col = $colorCache[$rgbKey] ?? ($colorCache[$rgbKey] = imagecolorallocate($im, $v, $v, $v));
                } else {
                    $r = ord($pixels[$offset++]);
                    $g = ord($pixels[$offset++]);
                    $b = ord($pixels[$offset++]);
                    $rgbKey = ($r << 16) | ($g << 8) | $b;
                    $col = $colorCache[$rgbKey] ?? ($colorCache[$rgbKey] = imagecolorallocate($im, $r, $g, $b));
                }
                if (count($colorCache) > 8192) {
                    $colorCache = array_slice($colorCache, -2048, null, true);
                }
                imagesetpixel($im, $x, $y, $col);
            }
        }
        ob_start();
        imagepng($im);
        $out = (string) ob_get_clean();
        imagedestroy($im);
        return $out !== '' ? $out : null;
    }

    /**
     * @return array<string, string>
     */
    private function parseMediaRelationships(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return [];
        }

        $out = [];
        foreach ($dom->getElementsByTagName('Relationship') as $node) {
            $id = $node->getAttribute('Id');
            $type = $node->getAttribute('Type');
            $target = $node->getAttribute('Target');
            if ($id !== '' && $target !== '' && (str_contains($type, '/image') || str_contains($target, 'media/'))) {
                $out[$id] = $target;
            }
        }
        return $out;
    }

    /**
     * @return string[]
     */
    private function collectImageRelIdsInElement(DOMElement $el): array
    {
        $rids = [];
        foreach ($el->getElementsByTagName('*') as $child) {
            $local = $child->localName;
            if ($local === 'blip' || $local === 'imagedata') {
                foreach ($child->attributes as $attr) {
                    if ($attr->localName === 'embed' || $attr->localName === 'id') {
                        $val = trim((string) $attr->nodeValue);
                        if ($val !== '' && !in_array($val, $rids, true)) {
                            $rids[] = $val;
                        }
                    }
                }
            }
        }
        return $rids;
    }

    /**
     * @param array<int, array<string, mixed>> $paragraphs
     * @param array<int, bool> $usedCaptionIndices
     * @return array<string, mixed>|null
     */
    private function findNearestCaption(array $paragraphs, ?int $approxIdx, string $inlineText, array &$usedCaptionIndices): ?array
    {
        if ($inlineText !== '' && preg_match('/^(?:Figure|Fig\.?|Image|Plate|الشكل|شكل|صورة|لوحة)\s*[\(\[]?\s*(\d{1,3})/iu', $inlineText, $m)) {
            if ($approxIdx !== null) {
                $usedCaptionIndices[$approxIdx] = true;
            }
            return [
                'figure_number' => $m[1],
                'caption' => $inlineText,
                'paragraph_index' => $approxIdx,
            ];
        }
        if ($approxIdx === null || $paragraphs === []) {
            return null;
        }
        // Check paragraph immediately after image, then immediately before image
        $candidates = [$approxIdx, $approxIdx + 1, $approxIdx - 1];
        foreach ($candidates as $idx) {
            if (!isset($paragraphs[$idx]) || !empty($usedCaptionIndices[$idx])) {
                continue;
            }
            $t = TextNormalizer::normalizeDigits(trim((string) ($paragraphs[$idx]['text'] ?? '')));
            if ($t !== '' && preg_match('/^(?:Figure|Fig\.?|Image|Plate|الشكل|شكل|صورة|لوحة)\s*[\(\[]?\s*(\d{1,3})/iu', $t, $m)) {
                $usedCaptionIndices[$idx] = true;
                return [
                    'figure_number' => $m[1],
                    'caption' => $t,
                    'paragraph_index' => $idx,
                ];
            }
        }
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array<int, array<string, mixed>>
     */
    private function collectAllFigureCaptions(array $paragraphs): array
    {
        $captions = [];
        foreach ($paragraphs as $idx => $p) {
            $t = TextNormalizer::normalizeDigits(trim((string) ($p['text'] ?? '')));
            if ($t !== '' && preg_match('/^(?:Figure|Fig\.?|Image|Plate|الشكل|شكل|صورة|لوحة)\s*[\(\[]?\s*(\d{1,3})/iu', $t, $m)) {
                $captions[] = [
                    'figure_number' => $m[1],
                    'caption' => $t,
                    'paragraph_index' => (int) $idx,
                ];
            }
        }
        return $captions;
    }
}
