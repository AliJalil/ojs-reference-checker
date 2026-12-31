<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class PdfTextExtractor
{
    /**
     * Extracts text from a PDF file using pdftotext (poppler-utils) if available,
     * falls back to a pure-PHP FlateDecode + ToUnicode CMap extractor, and optionally
     * falls back to Tesseract OCR (ara+eng) for scanned image-only PDFs.
     *
     * @return array{text: string, method: string, warnings: string[]}
     */
    public function extract(string $filePath, bool $enableOcr = true): array
    {
        $warnings = [];

        if (!is_file($filePath)) {
            return ['text' => '', 'method' => 'none', 'warnings' => ['PDF file is missing or unreadable.']];
        }
        $pdfSize = @filesize($filePath);
        if ($pdfSize === false || $pdfSize > SecurityGuard::MAX_UPLOAD_BYTES) {
            return ['text' => '', 'method' => 'none', 'warnings' => ['PDF file exceeds maximum allowed audit size (50 MB).']];
        }

        // Tier 1: poppler-utils pdftotext (standard on Linux servers)
        $cliText = $this->tryPdftotextCli($filePath);
        if ($cliText !== null && trim($cliText) !== '') {
            $cleaned = TextNormalizer::normalizeArabicPresentationForms($cliText);
            $cleaned = TextNormalizer::fixReversedPdfArabic($cleaned);
            return [
                'text' => $cleaned,
                'method' => 'pdftotext',
                'warnings' => $warnings,
            ];
        }

        // Tier 2: Pure-PHP PDF text extraction fallback
        $binary = @file_get_contents($filePath);
        if ($binary === false || $binary === '') {
            return ['text' => '', 'method' => 'none', 'warnings' => ['Unable to read PDF file contents.']];
        }

        $purePhpText = $this->extractPurePhp($binary);
        if (trim($purePhpText) === '' && $enableOcr) {
            // Tier 3: Optional OCR fallback for scanned PDFs (requires pdftoppm + tesseract on server)
            $ocrText = $this->tryTesseractOcrCli($filePath);
            if ($ocrText !== null && trim($ocrText) !== '') {
                $ocrText = TextNormalizer::normalizeArabicPresentationForms($ocrText);
                $ocrText = TextNormalizer::fixReversedPdfArabic($ocrText);
                $warnings[] = 'PDF appeared to be scanned/image-only; text was extracted via server OCR (Tesseract). Please review OCR accuracy carefully.';
                return [
                    'text' => $ocrText,
                    'method' => 'ocr_tesseract',
                    'warnings' => $warnings,
                ];
            }
        }

        if (trim($purePhpText) === '') {
            $warnings[] = 'No selectable text was found in this PDF. It may be scanned/image-based or use unsupported custom font encodings. Uploading the original .docx file or installing poppler-utils (pdftotext) and tesseract-ocr on the server improves extraction accuracy.';
        } else {
            $purePhpText = TextNormalizer::normalizeArabicPresentationForms($purePhpText);
            $purePhpText = TextNormalizer::fixReversedPdfArabic($purePhpText);
            if ($cliText === null) {
                $warnings[] = 'Extracted PDF using the built-in PHP parser (pdftotext is not installed on this server). For complex multi-column or Arabic PDFs, uploading .docx or installing poppler-utils is recommended.';
            }
        }

        return [
            'text' => $purePhpText,
            'method' => 'php_fallback',
            'warnings' => $warnings,
        ];
    }

    /**
     * Attempts OCR extraction for scanned PDFs using pdftoppm + tesseract (ara+eng fallback to ara/eng).
     */
    private function tryTesseractOcrCli(string $filePath): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $disabled = (string) ini_get('disable_functions');
        if (stripos($disabled, 'proc_open') !== false) {
            return null;
        }

        $pdftoppm = $this->findExecutable(['pdftoppm', '/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
        $tesseract = $this->findExecutable(['tesseract', '/usr/bin/tesseract', '/usr/local/bin/tesseract']);
        if ($pdftoppm === null || $tesseract === null) {
            return null;
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ojs_rc_ocr_' . uniqid('', true);
        if (!@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            return null;
        }

        try {
            $prefix = $tmpDir . DIRECTORY_SEPARATOR . 'page';
            $cmd = escapeshellcmd($pdftoppm) . ' -png -r 200 -l 25 ' . escapeshellarg($filePath) . ' ' . escapeshellarg($prefix);
            $renderExit = $this->runCliCommand($cmd);
            if ($renderExit['code'] !== 0) {
                return null;
            }

            $images = glob($tmpDir . DIRECTORY_SEPARATOR . 'page-*.png') ?: [];
            sort($images, SORT_NATURAL);
            if ($images === []) {
                return null;
            }

            // Detect best available Tesseract language pack
            $lang = 'eng';
            $langsRes = $this->runCliCommand(escapeshellcmd($tesseract) . ' --list-langs');
            if ($langsRes['code'] === 0) {
                $available = strtolower($langsRes['stdout'] . "\n" . $langsRes['stderr']);
                $hasAra = (bool) preg_match('/\bara\b/', $available);
                $hasEng = (bool) preg_match('/\beng\b/', $available);
                if ($hasAra && $hasEng) {
                    $lang = 'ara+eng';
                } elseif ($hasAra) {
                    $lang = 'ara';
                }
            }

            $pagesText = [];
            foreach ($images as $imgPath) {
                $ocrCmd = escapeshellcmd($tesseract) . ' ' . escapeshellarg($imgPath) . ' stdout -l ' . escapeshellarg($lang);
                $res = $this->runCliCommand($ocrCmd);
                if ($res['code'] === 0 && trim($res['stdout']) !== '') {
                    $pagesText[] = trim($res['stdout']);
                }
            }

            return $pagesText !== [] ? implode("\n\n", $pagesText) : null;
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * @param string[] $candidates
     */
    private function findExecutable(array $candidates): ?string
    {
        foreach ($candidates as $bin) {
            $res = $this->runCliCommand(escapeshellcmd($bin) . ' -v');
            if ($res['code'] === 0 || str_contains(strtolower($res['stdout'] . $res['stderr']), 'version') || str_contains(strtolower($res['stdout'] . $res['stderr']), 'tesseract') || str_contains(strtolower($res['stdout'] . $res['stderr']), 'pdftoppm')) {
                return $bin;
            }
        }
        return null;
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCliCommand(string $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['code' => -1, 'stdout' => '', 'stderr' => ''];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function tryPdftotextCli(string $filePath): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }

        $disabled = (string) ini_get('disable_functions');
        if (stripos($disabled, 'proc_open') !== false) {
            return null;
        }

        $candidates = ['pdftotext', '/usr/bin/pdftotext', '/usr/local/bin/pdftotext'];
        foreach ($candidates as $bin) {
            $cmd = escapeshellcmd($bin) . ' -enc UTF-8 -layout ' . escapeshellarg($filePath) . ' -';
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = @proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($process)) {
                continue;
            }

            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            if ($exitCode === 0 && is_string($output) && trim($output) !== '') {
                return $output;
            }
        }

        return null;
    }

    private function extractPurePhp(string $binary): string
    {
        // Step 1: Collect all decoded streams
        $streams = $this->extractDecodedStreams($binary);

        // Step 2: Build global /ToUnicode CMap tables from streams containing beginbfchar/beginbfrange
        $cmaps = [];
        foreach ($streams as $stream) {
            if (str_contains($stream, 'beginbfchar') || str_contains($stream, 'beginbfrange')) {
                $parsed = $this->parseToUnicodeCmap($stream);
                if ($parsed !== []) {
                    $cmaps[] = $parsed;
                }
            }
        }

        $mergedCmap = [];
        foreach ($cmaps as $map) {
            foreach ($map as $hex => $utf8) {
                $mergedCmap[$hex] = $utf8;
            }
        }

        // Step 3: Extract text operators from content streams containing BT ... ET blocks
        $chunks = [];
        foreach ($streams as $stream) {
            if (!str_contains($stream, 'BT') || !str_contains($stream, 'ET')) {
                continue;
            }
            if (str_contains($stream, 'beginbfchar') || str_contains($stream, 'beginbfrange')) {
                continue;
            }

            $extracted = $this->extractTextFromContentStream($stream, $mergedCmap);
            if (trim($extracted) !== '') {
                $chunks[] = $extracted;
            }
        }

        return implode("\n\n", $chunks);
    }

    /**
     * @return string[]
     */
    private function extractDecodedStreams(string $binary): array
    {
        $streams = [];
        $offset = 0;
        $length = strlen($binary);

        while (($pos = strpos($binary, 'stream', $offset)) !== false) {
            // Find the preceding object header dictionary (up to 600 bytes before "stream")
            $headerStart = max(0, $pos - 600);
            $header = substr($binary, $headerStart, $pos - $headerStart);

            // Make sure "stream" is a standalone keyword, not "endstream"
            if ($pos >= 3 && substr($binary, $pos - 3, 3) === 'end') {
                $offset = $pos + 6;
                continue;
            }

            $dataStart = $pos + 6;
            if ($dataStart < $length && $binary[$dataStart] === "\r") {
                $dataStart++;
            }
            if ($dataStart < $length && $binary[$dataStart] === "\n") {
                $dataStart++;
            }

            $endPos = strpos($binary, 'endstream', $dataStart);
            if ($endPos === false) {
                break;
            }

            $rawData = rtrim(substr($binary, $dataStart, $endPos - $dataStart), "\r\n");
            $offset = $endPos + 9;

            if ($rawData === '' || strlen($rawData) > SecurityGuard::MAX_PDF_STREAM_BYTES) {
                continue;
            }

            if (preg_match('/\/Filter\b[^\/]*\/FlateDecode/i', $header) || str_contains($header, '/FlateDecode')) {
                $decoded = @gzuncompress($rawData, SecurityGuard::MAX_PDF_STREAM_BYTES);
                if ($decoded === false) {
                    $decoded = @gzinflate($rawData, SecurityGuard::MAX_PDF_STREAM_BYTES);
                }
                if ($decoded === false && strlen($rawData) > 2) {
                    $decoded = @gzinflate(substr($rawData, 2), SecurityGuard::MAX_PDF_STREAM_BYTES);
                }
                if (is_string($decoded) && $decoded !== '' && strlen($decoded) <= SecurityGuard::MAX_PDF_STREAM_BYTES) {
                    $streams[] = $decoded;
                }
            } elseif (str_contains($rawData, 'BT') || str_contains($rawData, 'beginbfchar') || str_contains($rawData, 'beginbfrange')) {
                $streams[] = $rawData;
            }
        }

        return $streams;
    }

    /**
     * @return array<string, string>
     */
    private function parseToUnicodeCmap(string $stream): array
    {
        $map = [];

        // Parse beginbfchar ... endbfchar
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $stream, $sections)) {
            foreach ($sections[1] as $section) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $section, $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $pair) {
                        $src = strtoupper($pair[1]);
                        $dst = $this->hexToUtf8($pair[2]);
                        if ($dst !== '') {
                            $map[$src] = $dst;
                        }
                    }
                }
            }
        }

        // Parse beginbfrange ... endbfrange
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $stream, $sections)) {
            foreach ($sections[1] as $section) {
                // Pattern 1: <start> <end> <destStart>
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $section, $ranges, PREG_SET_ORDER)) {
                    foreach ($ranges as $range) {
                        $start = hexdec($range[1]);
                        $end = hexdec($range[2]);
                        $dstStart = hexdec($range[3]);
                        $srcLen = strlen($range[1]);
                        $dstLen = strlen($range[3]);
                        if ($end >= $start && ($end - $start) <= 2048) {
                            for ($code = $start; $code <= $end; $code++) {
                                $srcHex = strtoupper(str_pad(dechex((int) $code), $srcLen, '0', STR_PAD_LEFT));
                                $dstHex = str_pad(dechex((int) ($dstStart + ($code - $start))), $dstLen, '0', STR_PAD_LEFT);
                                $dst = $this->hexToUtf8($dstHex);
                                if ($dst !== '') {
                                    $map[$srcHex] = $dst;
                                }
                            }
                        }
                    }
                }

                // Pattern 2: <start> <end> [<dst1> <dst2> ...]
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[(.*?)\]/s', $section, $arrRanges, PREG_SET_ORDER)) {
                    foreach ($arrRanges as $range) {
                        $start = hexdec($range[1]);
                        $srcLen = strlen($range[1]);
                        if (preg_match_all('/<([0-9A-Fa-f]+)>/', $range[3], $dsts)) {
                            foreach ($dsts[1] as $idx => $dstHex) {
                                $srcHex = strtoupper(str_pad(dechex((int) ($start + $idx)), $srcLen, '0', STR_PAD_LEFT));
                                $dst = $this->hexToUtf8($dstHex);
                                if ($dst !== '') {
                                    $map[$srcHex] = $dst;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, string> $cmap
     */
    private function extractTextFromContentStream(string $stream, array $cmap): string
    {
        $lines = [];
        if (!preg_match_all('/BT\b(.*?)ET\b/s', $stream, $blocks)) {
            return '';
        }

        foreach ($blocks[1] as $block) {
            $blockText = '';
            $tokenPattern = '/(\[(?:[^\[\]]|\((?:\\\\.|[^\\\\()])*\))*\]\s*TJ)|(\((?:\\\\.|[^\\\\()])*\)\s*(?:Tj|\'|"))|(<[0-9A-Fa-f\s]+>\s*(?:Tj|\'|"))|(\bT\*|\bTd|\bTD|\bTm)/s';

            if (preg_match_all($tokenPattern, $block, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    if (!empty($match[1])) {
                        // Array TJ operator
                        $arrayPart = $match[1];
                        if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\))|(<[0-9A-Fa-f\s]+>)|(-?\d+(?:\.\d+)?)/s', $arrayPart, $items, PREG_SET_ORDER)) {
                            foreach ($items as $item) {
                                if (!empty($item[1])) {
                                    $blockText .= $this->decodePdfString($item[1]);
                                } elseif (!empty($item[2])) {
                                    $blockText .= $this->decodePdfHexString($item[2], $cmap);
                                } elseif (!empty($item[3]) && (float) $item[3] < -120.0) {
                                    $blockText .= ' ';
                                }
                            }
                        }
                    } elseif (!empty($match[2])) {
                        $str = $this->decodePdfString($match[2]);
                        if (preg_match('/(\'|")\s*$/', $match[2])) {
                            $blockText .= "\n";
                        }
                        $blockText .= $str;
                    } elseif (!empty($match[3])) {
                        $str = $this->decodePdfHexString($match[3], $cmap);
                        if (preg_match('/(\'|")\s*$/', $match[3])) {
                            $blockText .= "\n";
                        }
                        $blockText .= $str;
                    } elseif (!empty($match[4])) {
                        $op = trim($match[4]);
                        if ($op === 'T*' || $op === 'Td' || $op === 'TD' || $op === 'Tm') {
                            $blockText .= "\n";
                        }
                    }
                }
            }

            $blockText = trim($blockText);
            if ($blockText !== '') {
                $lines[] = $blockText;
            }
        }

        $joined = implode("\n", $lines);
        // Clean excessive blank lines while preserving paragraph breaks
        $joined = (string) preg_replace("/\n{3,}/", "\n\n", $joined);
        return $joined;
    }

    private function decodePdfString(string $raw): string
    {
        $start = strpos($raw, '(');
        $end = strrpos($raw, ')');
        if ($start === false || $end === false || $end <= $start) {
            return '';
        }

        $inner = substr($raw, $start + 1, $end - $start - 1);

        // Handle PDF octal escapes (\ddd)
        $inner = (string) preg_replace_callback(
            '/\\\\([0-7]{1,3})/',
            static fn(array $m): string => chr((int) octdec($m[1])),
            $inner
        );

        // Handle standard escapes
        $inner = strtr($inner, [
            '\\n' => "\n",
            '\\r' => "\r",
            '\\t' => "\t",
            '\\b' => '',
            '\\f' => "\n",
            '\\(' => '(',
            '\\)' => ')',
            '\\\\' => '\\',
            "\\\r\n" => '',
            "\\\n" => '',
            "\\\r" => '',
        ]);

        // Handle UTF-16BE BOM inside literal string
        if (str_starts_with($inner, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($inner, 2), 'UTF-8', 'UTF-16BE');
            return is_string($converted) ? $converted : '';
        }

        if (mb_check_encoding($inner, 'UTF-8')) {
            return $inner;
        }

        $converted = @mb_convert_encoding($inner, 'UTF-8', 'Windows-1252');
        return is_string($converted) ? $converted : $inner;
    }

    /**
     * @param array<string, string> $cmap
     */
    private function decodePdfHexString(string $raw, array $cmap): string
    {
        $start = strpos($raw, '<');
        $end = strrpos($raw, '>');
        if ($start === false || $end === false || $end <= $start) {
            return '';
        }

        $hex = strtoupper((string) preg_replace('/\s+/', '', substr($raw, $start + 1, $end - $start - 1)));
        if ($hex === '') {
            return '';
        }
        if (strlen($hex) % 2 !== 0) {
            $hex .= '0';
        }

        // UTF-16BE BOM
        if (str_starts_with($hex, 'FEFF')) {
            $bin = @hex2bin(substr($hex, 4));
            if (is_string($bin)) {
                $converted = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                if (is_string($converted)) {
                    return $converted;
                }
            }
        }

        // Try CMap decoding (2-byte CIDs first, then 1-byte)
        if ($cmap !== []) {
            $out = '';
            $mapped = 0;
            $total = 0;
            $len = strlen($hex);
            if ($len % 4 === 0) {
                for ($i = 0; $i < $len; $i += 4) {
                    $code = substr($hex, $i, 4);
                    $total++;
                    if (isset($cmap[$code])) {
                        $out .= $cmap[$code];
                        $mapped++;
                    }
                }
                if ($total > 0 && $mapped / $total >= 0.5) {
                    return $out;
                }
            }

            $out = '';
            $mapped = 0;
            $total = 0;
            for ($i = 0; $i < $len; $i += 2) {
                $code = substr($hex, $i, 2);
                $total++;
                if (isset($cmap[$code])) {
                    $out .= $cmap[$code];
                    $mapped++;
                }
            }
            if ($total > 0 && $mapped / $total >= 0.5) {
                return $out;
            }
        }

        // Direct fallback (UTF-16BE vs Latin-1)
        $bin = @hex2bin($hex);
        if (!is_string($bin)) {
            return '';
        }
        if (strlen($hex) % 4 === 0 && str_contains($bin, "\x00")) {
            $converted = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
            if (is_string($converted)) {
                return $converted;
            }
        }

        $converted = @mb_convert_encoding($bin, 'UTF-8', 'Windows-1252');
        return is_string($converted) ? $converted : '';
    }

    private function hexToUtf8(string $hex): string
    {
        $hex = preg_replace('/\s+/', '', $hex) ?? '';
        if ($hex === '') {
            return '';
        }
        if (strlen($hex) % 2 !== 0) {
            $hex = '0' . $hex;
        }
        $bin = @hex2bin($hex);
        if (!is_string($bin)) {
            return '';
        }

        if (strlen($bin) >= 2 && strlen($bin) % 2 === 0) {
            $converted = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $bin;
    }
}
