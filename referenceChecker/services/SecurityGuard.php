<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

/**
 * Centralized security guardrails for SSRF prevention, URL/XSS sanitization,
 * CSV formula injection neutralization, ZIP/DOCX decompression bounds,
 * and GD pixel-flood limits.
 */
final class SecurityGuard
{
    public const MAX_UPLOAD_BYTES = 52428800; // 50 MB
    public const MAX_ZIP_ENTRIES = 1500;
    public const MAX_ZIP_ENTRY_UNCOMPRESSED_BYTES = 15728640; // 15 MB per entry
    public const MAX_ZIP_TOTAL_READ_BYTES = 125829120; // 120 MB cumulative
    public const MAX_IMAGE_PIXELS = 25000000; // 25 megapixels (e.g. 5000x5000)
    public const MAX_IMAGE_DIM = 8000;
    public const MAX_PDF_STREAM_BYTES = 15728640; // 15 MB

    /**
     * Validates an external manuscript URL before outbound HTTP fetching (SSRF defense).
     * Resolves DNS records cleanly and blocks loopback, private, link-local, metadata,
     * CGNAT, multicast, reserved, and IPv4-mapped IPv6 ranges.
     *
     * @param callable(string): string[]|null $dnsResolver Optional injectable resolver for deterministic tests
     * @return array{allowed: bool, url: string, host: string, port: int, resolved_ip: string, reason: string}
     */
    public static function validateOutboundPublicUrl(string $url, ?callable $dnsResolver = null): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return ['allowed' => false, 'url' => '', 'host' => '', 'port' => 0, 'resolved_ip' => '', 'reason' => 'invalid_url_characters'];
        }

        $parts = @parse_url($trimmed);
        if (!is_array($parts)) {
            return ['allowed' => false, 'url' => '', 'host' => '', 'port' => 0, 'resolved_ip' => '', 'reason' => 'malformed_url'];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return ['allowed' => false, 'url' => '', 'host' => '', 'port' => 0, 'resolved_ip' => '', 'reason' => 'unsupported_scheme'];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['allowed' => false, 'url' => '', 'host' => '', 'port' => 0, 'resolved_ip' => '', 'reason' => 'userinfo_forbidden'];
        }

        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($host === '') {
            return ['allowed' => false, 'url' => '', 'host' => '', 'port' => 0, 'resolved_ip' => '', 'reason' => 'missing_host'];
        }

        $lowerHost = strtolower($host);
        if (
            $lowerHost === 'localhost'
            || str_ends_with($lowerHost, '.localhost')
            || str_ends_with($lowerHost, '.local')
            || str_ends_with($lowerHost, '.internal')
            || $lowerHost === 'metadata.google.internal'
        ) {
            return ['allowed' => false, 'url' => '', 'host' => $lowerHost, 'port' => 0, 'resolved_ip' => '', 'reason' => 'internal_hostname_blocked'];
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443, 8080, 8443], true)) {
            return ['allowed' => false, 'url' => '', 'host' => $lowerHost, 'port' => $port, 'resolved_ip' => '', 'reason' => 'restricted_port_blocked'];
        }

        // Direct IP literal check
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicRoutableIp($host)) {
                return ['allowed' => false, 'url' => '', 'host' => $lowerHost, 'port' => $port, 'resolved_ip' => $host, 'reason' => 'non_public_ip_blocked'];
            }
            return ['allowed' => true, 'url' => $trimmed, 'host' => $lowerHost, 'port' => $port, 'resolved_ip' => $host, 'reason' => 'ok'];
        }

        // Resolve hostname DNS records and reject if ANY resolved IP is private/reserved
        $ips = [];
        if ($dnsResolver !== null) {
            $ips = array_values(array_filter(array_map('strval', $dnsResolver($lowerHost))));
        } else {
            if (function_exists('dns_get_record')) {
                $recs = @dns_get_record($lowerHost, DNS_A | DNS_AAAA);
                if (is_array($recs)) {
                    foreach ($recs as $r) {
                        if (!empty($r['ip'])) {
                            $ips[] = (string) $r['ip'];
                        }
                        if (!empty($r['ipv6'])) {
                            $ips[] = (string) $r['ipv6'];
                        }
                    }
                }
            }
            if ($ips === [] && function_exists('gethostbynamel')) {
                $v4 = @gethostbynamel($lowerHost);
                if (is_array($v4)) {
                    $ips = $v4;
                }
            }
        }

        if ($ips === []) {
            return ['allowed' => false, 'url' => '', 'host' => $lowerHost, 'port' => $port, 'resolved_ip' => '', 'reason' => 'dns_resolution_failed'];
        }

        $firstValidIp = '';
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false || !self::isPublicRoutableIp($ip)) {
                return ['allowed' => false, 'url' => '', 'host' => $lowerHost, 'port' => $port, 'resolved_ip' => $ip, 'reason' => 'non_public_resolved_ip_blocked'];
            }
            if ($firstValidIp === '') {
                $firstValidIp = $ip;
            }
        }

        return [
            'allowed' => true,
            'url' => $trimmed,
            'host' => $lowerHost,
            'port' => $port,
            'resolved_ip' => $firstValidIp,
            'reason' => 'ok',
        ];
    }

    /**
     * Validates an admin-configured local/self-hosted service URL (GROBID or Ollama/vLLM).
     * Allows localhost & RFC1918 LAN endpoints intentionally required by local services,
     * while strictly blocking non-HTTP(S) schemes, userinfo credentials, control chars,
     * cloud metadata endpoints (169.254.0.0/16, fd00:ec2::254), and 0.0.0.0.
     */
    public static function validateConfiguredServiceUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return true; // empty = disabled
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return false;
        }
        $parts = @parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'metadata.google.internal' || $host === '0.0.0.0') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($host);
            if ($long === false) {
                return false;
            }
            // Block link-local / cloud metadata 169.254.0.0/16 and 0.0.0.0/8
            if (($long & 0xFFFF0000) === 0xA9FE0000 || ($long & 0xFF000000) === 0x00000000) {
                return false;
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = @inet_pton($host);
            if ($bin === false) {
                return false;
            }
            // Block fe80::/10 link-local & AWS EC2 fd00:ec2::254 metadata
            $hex = bin2hex($bin);
            if (str_starts_with($hex, 'fe8') || str_starts_with($hex, 'fe9') || str_starts_with($hex, 'fea') || str_starts_with($hex, 'feb') || str_starts_with($hex, 'fd000ec2')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Checks whether an IPv4 or IPv6 address is globally routable (not private, loopback,
     * link-local, reserved, CGNAT 100.64.0.0/10, multicast, or IPv4-mapped private IPv6).
     */
    public static function isPublicRoutableIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            // Block 0.0.0.0/8, 100.64.0.0/10 (CGNAT / Shared Address Space), 192.0.0.0/24, 198.18.0.0/15, 224.0.0.0/4 (multicast)
            if (
                ($long & 0xFF000000) === 0x00000000
                || ($long & 0xFFC00000) === 0x64400000
                || ($long & 0xFFFFFF00) === 0xC0000000
                || ($long & 0xFFFE0000) === 0xC6120000
                || ($long & 0xF0000000) === 0xE0000000
            ) {
                return false;
            }
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) {
                return false;
            }
            // Unwrap IPv4-mapped ::ffff:a.b.c.d
            if (str_starts_with(bin2hex($bin), '00000000000000000000ffff')) {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return is_string($v4) && self::isPublicRoutableIp($v4);
            }
            // Block ::/128, ::1/128, fc00::/7 (ULA), fe80::/10 (link-local), ff00::/8 (multicast)
            $firstByte = ord($bin[0]);
            if (($firstByte & 0xFE) === 0xFC || $firstByte === 0xFF) {
                return false;
            }
            if ($firstByte === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) {
                return false;
            }
            return true;
        }

        return false;
    }

    /**
     * Allows strictly http:// or https:// URLs for HTML href attributes (prevents javascript:/data: XSS).
     */
    public static function sanitizeHttpUrl(?string $url): string
    {
        $u = trim((string) $url);
        if ($u === '' || preg_match('/[\x00-\x1F\x7F]/', $u)) {
            return '';
        }
        if (!preg_match('/^https?:\/\/[^\s<>"]+$/i', $u)) {
            return '';
        }
        $scheme = strtolower((string) parse_url($u, PHP_URL_SCHEME));
        return ($scheme === 'http' || $scheme === 'https') ? $u : '';
    }

    /**
     * Allows strictly base64-encoded raster PNG/JPEG/GIF data URIs (prevents SVG/HTML script data URIs).
     */
    public static function sanitizeImageDataUri(?string $uri): string
    {
        $u = trim((string) $uri);
        if ($u === '') {
            return '';
        }
        return preg_match('/^data:image\/(?:png|jpeg|jpg|gif);base64,[A-Za-z0-9+\/=]+$/', $u) ? $u : '';
    }

    /**
     * Neutralizes CSV / Spreadsheet Formula Injection (CWE-1236) while keeping numeric stats readable.
     */
    public static function sanitizeCsvCell(mixed $value): string|int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $str = (string) $value;
        if ($str === '') {
            return '';
        }
        // Preserve strictly signed decimal numbers like -5 or -12.5 as safe numbers
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $str)) {
            return $str;
        }
        if (preg_match('/^[\t\r ]*[=+\-@\x00-\x08\x0B\x0C\x0E-\x1F]/', $str)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Normalizes a DOCX internal ZIP relationship path safely, blocking `..` traversal & null bytes.
     */
    public static function normalizeSafeDocxEntryPath(string $target): ?string
    {
        $clean = str_replace('\\', '/', trim($target));
        if ($clean === '' || str_contains($clean, "\0") || str_contains($clean, '://')) {
            return null;
        }
        $clean = ltrim($clean, '/');
        if (!str_starts_with($clean, 'word/')) {
            $clean = 'word/' . $clean;
        }
        $parts = explode('/', $clean);
        $stack = [];
        foreach ($parts as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (count($stack) <= 1) {
                    // Attempts to escape word/ directory
                    return null;
                }
                array_pop($stack);
                continue;
            }
            $stack[] = $seg;
        }
        if ($stack === [] || $stack[0] !== 'word') {
            return null;
        }
        return implode('/', $stack);
    }

    /**
     * Safely reads a ZIP entry up to `$maxUncompressedBytes` while checking cumulative ZIP bomb budgets.
     */
    public static function safeReadZipEntry(\ZipArchive $zip, string $entryName, int &$cumulativeBytesRead, int $maxEntryBytes = self::MAX_ZIP_ENTRY_UNCOMPRESSED_BYTES): ?string
    {
        if (str_contains($entryName, '..') || str_contains($entryName, "\0")) {
            return null;
        }
        $stat = $zip->statName($entryName);
        if (!is_array($stat)) {
            return null;
        }
        $uncompressedSize = (int) ($stat['size'] ?? 0);
        if ($uncompressedSize < 0 || $uncompressedSize > $maxEntryBytes) {
            return null;
        }
        if (($cumulativeBytesRead + $uncompressedSize) > self::MAX_ZIP_TOTAL_READ_BYTES) {
            return null;
        }
        $data = $zip->getFromName($entryName);
        if (!is_string($data) || strlen($data) > $maxEntryBytes) {
            return null;
        }
        $cumulativeBytesRead += strlen($data);
        return $data;
    }

    /**
     * Safely reads a ZIP entry by index up to `$maxEntryBytes` while enforcing cumulative ZIP bomb limits.
     */
    public static function safeReadZipIndex(\ZipArchive $zip, int $index, int &$cumulativeBytesRead, int $maxEntryBytes = self::MAX_ZIP_ENTRY_UNCOMPRESSED_BYTES): ?string
    {
        $stat = $zip->statIndex($index);
        if (!is_array($stat)) {
            return null;
        }
        $uncompressedSize = (int) ($stat['size'] ?? 0);
        if ($uncompressedSize < 0 || $uncompressedSize > $maxEntryBytes) {
            return null;
        }
        if (($cumulativeBytesRead + $uncompressedSize) > self::MAX_ZIP_TOTAL_READ_BYTES) {
            return null;
        }
        $data = $zip->getFromIndex($index);
        if (!is_string($data) || strlen($data) > $maxEntryBytes) {
            return null;
        }
        $cumulativeBytesRead += strlen($data);
        return $data;
    }

    /**
     * Validates a strict `Y-m-d H:i:s` timestamp string before SQL usage.
     */
    public static function sanitizeUtcTimestamp(?string $ts): string
    {
        $clean = trim((string) ($ts ?? ''));
        if ($clean !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $clean)) {
            return $clean;
        }
        return gmdate('Y-m-d H:i:s');
    }
}
