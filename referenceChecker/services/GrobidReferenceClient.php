<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

class GrobidReferenceClient
{
    /**
     * Sends a PDF manuscript to an optional self-hosted GROBID server
     * (POST {baseUrl}/api/processReferences) and parses TEI XML <biblStruct> references.
     *
     * @param ?callable(string, string): array{status: int, body: string, error: string} $httpTransport
     * @return array<int, array<string, mixed>>
     */
    public function extractReferencesFromPdf(string $pdfPath, string $grobidBaseUrl, ?callable $httpTransport = null): array
    {
        $baseUrl = rtrim(trim($grobidBaseUrl), '/');
        if ($baseUrl === '' || !is_file($pdfPath) || !SecurityGuard::validateConfiguredServiceUrl($baseUrl)) {
            return [];
        }
        $size = @filesize($pdfPath);
        if ($size === false || $size > SecurityGuard::MAX_UPLOAD_BYTES) {
            return [];
        }

        $endpoint = $baseUrl . '/api/processReferences';
        try {
            if ($httpTransport !== null) {
                $resp = $httpTransport($endpoint, $pdfPath);
            } else {
                $resp = $this->postPdfMultipart($endpoint, $pdfPath);
            }

            if (($resp['status'] ?? 0) !== 200 || trim((string) ($resp['body'] ?? '')) === '') {
                return [];
            }

            return $this->parseTeiXml((string) $resp['body']);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Parses GROBID TEI XML <listBibl>/<biblStruct> output into normalized reference metadata structs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseTeiXml(string $teiXml): array
    {
        if (trim($teiXml) === '') {
            return [];
        }

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($teiXml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('tei', 'http://www.tei-c.org/ns/1.0');
        $nodes = $xpath->query('//tei:listBibl/tei:biblStruct');
        if ($nodes === false || $nodes->length === 0) {
            $nodes = $xpath->query('//*[local-name()="biblStruct"]');
        }
        if ($nodes === false) {
            return [];
        }

        $results = [];
        foreach ($nodes as $struct) {
            if (!$struct instanceof DOMElement) {
                continue;
            }

            $title = $this->firstNodeText($xpath, './/tei:analytic/tei:title[@level="a"]', $struct);
            if ($title === '') {
                $title = $this->firstNodeText($xpath, './/tei:monogr/tei:title', $struct);
            }
            if ($title === '') {
                $title = $this->firstNodeText($xpath, './/*[local-name()="title"]', $struct);
            }

            $venue = $this->firstNodeText($xpath, './/tei:monogr/tei:title[@level="j"]', $struct);
            if ($venue === '') {
                $venue = $this->firstNodeText($xpath, './/tei:monogr/tei:title[@level="m"]', $struct);
            }
            if ($venue === $title) {
                $venue = '';
            }

            $authors = [];
            $authorNodes = $xpath->query('.//tei:author/tei:persName', $struct);
            if ($authorNodes !== false) {
                foreach ($authorNodes as $pn) {
                    if (!$pn instanceof DOMElement) {
                        continue;
                    }
                    $forenames = [];
                    $fnNodes = $xpath->query('.//tei:forename', $pn);
                    if ($fnNodes !== false) {
                        foreach ($fnNodes as $fn) {
                            $t = trim($fn->textContent);
                            if ($t !== '') {
                                $forenames[] = $t;
                            }
                        }
                    }
                    $surname = $this->firstNodeText($xpath, './/tei:surname', $pn);
                    $full = trim(implode(' ', $forenames) . ' ' . $surname);
                    if ($full !== '') {
                        $authors[] = $full;
                    }
                }
            }

            $year = null;
            $dateNodes = $xpath->query('.//tei:imprint/tei:date/@when', $struct);
            if ($dateNodes !== false && $dateNodes->length > 0) {
                $when = (string) $dateNodes->item(0)->nodeValue;
                if (preg_match('/((?:19|20)\d{2})/', $when, $ym)) {
                    $year = (int) $ym[1];
                }
            }

            $doi = $this->firstNodeText($xpath, './/tei:idno[@type="DOI"]', $struct);
            if ($doi !== '') {
                $doi = (string) preg_replace('/^(?:https?:\/\/(?:dx\.)?doi\.org\/|doi\s*:\s*)/i', '', trim($doi));
            } else {
                $doi = null;
            }

            $url = $this->firstNodeText($xpath, './/tei:ptr/@target', $struct);
            $isbn = $this->firstNodeText($xpath, './/tei:idno[@type="ISBN"]', $struct);

            if ($title === '' && $doi === null) {
                continue;
            }

            $results[] = [
                'title' => TextNormalizer::cleanWhitespace($title),
                'authors' => $authors,
                'year' => $year,
                'venue' => TextNormalizer::cleanWhitespace($venue),
                'doi' => $doi !== '' ? $doi : null,
                'isbn' => $isbn !== '' ? (string) preg_replace('/[^\dXx]/', '', $isbn) : null,
                'url' => $url !== '' ? $url : null,
                'source_tool' => 'grobid',
            ];
        }

        return $results;
    }

    private function firstNodeText(DOMXPath $xpath, string $query, DOMElement $context): string
    {
        $nodes = $xpath->query($query, $context);
        if ($nodes === false || $nodes->length === 0) {
            return '';
        }
        return trim((string) $nodes->item(0)->nodeValue);
    }

    /**
     * @return array{status: int, body: string, error: string}
     */
    private function postPdfMultipart(string $endpoint, string $pdfPath): array
    {
        if (!function_exists('curl_init') || !class_exists(\CURLFile::class)) {
            return ['status' => 0, 'body' => '', 'error' => 'cURL unavailable'];
        }

        $ch = curl_init();
        $opts = [
            CURLOPT_URL => $endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'input' => new \CURLFile($pdfPath, 'application/pdf', basename($pdfPath)),
                'consolidateHeader' => '0',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/xml'],
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $opts);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'error' => $err,
        ];
    }
}
