<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class ReferenceParser
{
    /** @var string[] */
    private const BIB_HEADINGS = [
        'references',
        'bibliography',
        'works cited',
        'literature cited',
        'reference list',
        'list of references',
        'sources',
        'sources and references',
        'المصادر',
        'المراجع',
        'المصادر والمراجع',
        'المراجع والمصادر',
        'قائمة المصادر',
        'قائمة المراجع',
        'قائمة المصادر والمراجع',
        'قائمة المراجع والمصادر',
        'ثبت المصادر',
        'ثبت المراجع',
        'ثبت المصادر والمراجع',
        'المراجع العلمية',
        'فهرس المصادر',
        'فهرس المصادر والمراجع',
        'المراجع العربية والأجنبية',
        'المراجع العربية والاجنبية',
        'المصادر العربية والأجنبية',
    ];

    /** @var string[] */
    private const SUB_HEADINGS = [
        'أولاً', 'اولا', 'ثانياً', 'ثانيا', 'ثالثاً', 'ثالثا',
        'المصادر العربية', 'المراجع العربية', 'المصادر الأجنبية', 'المراجع الأجنبية',
        'المصادر الاجنبية', 'المراجع الاجنبية', 'المراجع الانجليزية', 'المراجع الإنجليزية',
        'المواقع الإلكترونية', 'المواقع الالكترونية', 'مصادر الإنترنت', 'مصادر الانترنت',
        'الكتب', 'الرسائل والأطاريح', 'الرسائل والاطاريح', 'الدوريات والمجلات',
        'القرآن الكريم', 'arabic references', 'english references', 'foreign references',
        'primary sources', 'secondary sources', 'online sources', 'websites', 'books', 'journals',
    ];

    /** @var string[] */
    private const END_HEADINGS = [
        'appendix', 'appendices', 'annex', 'annexes', 'acknowledgement', 'acknowledgements',
        'acknowledgment', 'acknowledgments', 'author biography', 'about the author',
        'tables', 'figures', 'funding', 'conflict of interest', 'conflicts of interest',
        'الملاحق', 'الملحق', 'ملاحق', 'ملحق', 'السيرة الذاتية', 'شكر وتقدير', 'الشكر والتقدير',
        'الاستبانة', 'الجداول', 'الأشكال',
    ];

    /** @var string[] */
    private const ARABIC_STOP_TITLES = ['د', 'أ', 'م', 'أ.د', 'م.د', 'ا.د', 'م.م', 'أ.م.د', 'دكتور', 'الدكتور', 'الاستاذ', 'الأستاذ'];

    /**
     * Splits document paragraphs into body vs references and parses each reference into structured fields.
     *
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array{
     *     section_found: bool,
     *     section_heading: ?string,
     *     is_numbered_style: bool,
     *     body_paragraphs: string[],
     *     body_paragraph_items: array<int, array<string, mixed>>,
     *     post_reference_items: array<int, array<string, mixed>>,
     *     references: array<int, array<string, mixed>>
     * }
     */
    public function parse(array $paragraphs): array
    {
        $split = $this->splitBodyAndReferences($paragraphs);

        $bodyTexts = [];
        foreach ($split['body'] as $p) {
            $t = trim($p['text']);
            if ($t !== '') {
                $bodyTexts[] = $t;
            }
        }

        $entries = $this->groupReferenceEntries($split['references']);
        $references = [];
        $explicitNumberCount = 0;

        foreach ($entries as $idx => $entry) {
            $parsed = $this->parseSingleReference($entry['text'], $idx + 1, $entry['explicit_number'], $entry['hyperlinks']);
            if ($parsed['explicit_number'] !== null) {
                $explicitNumberCount++;
            }
            $references[] = $parsed;
        }

        $this->flagDuplicates($references);

        $isNumberedStyle = count($references) > 0 && ($explicitNumberCount >= max(1, (int) ceil(count($references) * 0.5)));

        return [
            'section_found' => $split['section_found'],
            'section_heading' => $split['section_heading'],
            'is_numbered_style' => $isNumberedStyle,
            'body_paragraphs' => $bodyTexts,
            'body_paragraph_items' => $split['body'],
            'post_reference_items' => $split['post_references'],
            'references' => $references,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $paragraphs
     * @return array{
     *     section_found: bool,
     *     section_heading: ?string,
     *     body: array<int, array<string, mixed>>,
     *     references: array<int, array<string, mixed>>,
     *     post_references: array<int, array<string, mixed>>
     * }
     */
    private function splitBodyAndReferences(array $paragraphs): array
    {
        $total = count($paragraphs);
        $bestIdx = -1;
        $bestHeading = null;

        // Prefer the last standalone bibliography heading (handles tables of contents mentioning "References")
        for ($i = 0; $i < $total; $i++) {
            $text = trim($paragraphs[$i]['text']);
            if ($text === '' || mb_strlen($text, 'UTF-8') > 90) {
                continue;
            }
            if ($this->isBibliographyHeading($text)) {
                $bestIdx = $i;
                $bestHeading = $text;
            }
        }

        if ($bestIdx === -1) {
            // Fallback: detect trailing bibliography block by Word Bibliography style
            for ($i = (int) floor($total * 0.4); $i < $total; $i++) {
                if (stripos($paragraphs[$i]['style'], 'bibliograph') !== false) {
                    $bestIdx = $i - 1;
                    $bestHeading = '(Bibliography Style)';
                    break;
                }
            }
        }

        if ($bestIdx === -1) {
            return [
                'section_found' => false,
                'section_heading' => null,
                'body' => $paragraphs,
                'references' => [],
                'post_references' => [],
            ];
        }

        $body = array_slice($paragraphs, 0, max(0, $bestIdx));
        $refCandidates = array_slice($paragraphs, $bestIdx + 1);

        // Stop before appendices / author bio / tables / figures sections while retaining them for cross-reference auditing
        $references = [];
        $postReferences = [];
        foreach ($refCandidates as $rcIdx => $p) {
            $t = trim($p['text']);
            if ($t === '') {
                continue;
            }
            if ($this->isEndHeading($t, (bool) ($p['is_heading'] ?? false))) {
                $postReferences = array_slice($refCandidates, $rcIdx);
                break;
            }
            if ($this->isSubHeading($t)) {
                continue;
            }
            // Skip lone page numbers in PDFs (e.g., "12" or "- 12 -" or "Page 12")
            if (preg_match('/^(?:page\s+|ص\s*)?[-\x{2013}\x{2014}]?\s*\d{1,4}\s*[-\x{2013}\x{2014}]?$/iu', TextNormalizer::normalizeDigits($t))) {
                continue;
            }
            $references[] = $p;
        }

        return [
            'section_found' => true,
            'section_heading' => $bestHeading,
            'body' => $body,
            'references' => $references,
            'post_references' => $postReferences,
        ];
    }

    private function isBibliographyHeading(string $text): bool
    {
        $clean = TextNormalizer::normalizeDigits($text);
        // Strip leading section numbering like "5.", "VI.", "5 -", "سادساً:"
        $clean = (string) preg_replace('/^(?:\d+|[IVXLCM]+)[\.\)\-\:\s]+/iu', '', $clean);
        $clean = (string) preg_replace('/^[\:\-\.\•\*\s]+|[\:\-\.\•\*\s]+$/u', '', $clean);
        $norm = TextNormalizer::normalizeForComparison($clean);

        foreach (self::BIB_HEADINGS as $heading) {
            if ($norm === TextNormalizer::normalizeForComparison($heading)) {
                return true;
            }
        }

        return false;
    }

    private function isSubHeading(string $text): bool
    {
        $len = mb_strlen($text, 'UTF-8');
        if ($len > 65) {
            return false;
        }

        // Skip short ordinal subheadings like "أولاً: المصادر العربية:" or "Arabic References:"
        $cleaned = (string) preg_replace('/^(?:أولاً|أولا|ثانياً|ثانيا|ثالثاً|ثالثا|رابعاً|رابعا|خامساً|خامسا|[أابجدهوز]|[1-9]\s*[\-\.\)])\s*[:\-\.]?\s*/u', '', trim($text));
        $norm = TextNormalizer::normalizeForComparison($cleaned);

        foreach (self::SUB_HEADINGS as $sub) {
            if ($norm === TextNormalizer::normalizeForComparison($sub)) {
                return true;
            }
        }

        // Match standalone "أولاً:" with short Arabic sub-label ending in ":"
        if (str_ends_with(trim($text), ':') && $len <= 40 && !preg_match('/(19|20)\d{2}/', TextNormalizer::normalizeDigits($text))) {
            return true;
        }

        return false;
    }

    private function isEndHeading(string $text, bool $isHeading): bool
    {
        if (preg_match('/^(?:acknowledg?ements?|funding(?:\s+statement)?|conflicts?\s+of\s+interest|competing\s+interests?|data\s+availability|authors?\'?\s+contributions?|ethics(?:\s+approval)?|declarations?|الشكر\s+والتقدير|التمويل|تضارب\s+المصالح|إتاحة\s+البيانات|إسهامات\s+المؤلفين|الموافقة\s+الأخلاقية)\s*[:：]/iu', trim($text))) {
            return true;
        }
        if (mb_strlen($text, 'UTF-8') > 70) {
            return false;
        }
        $norm = TextNormalizer::normalizeForComparison($text);
        $norm = (string) preg_replace('/^(?:\d+|[a-z]|appendix\s+[a-z0-9]+)\s+/iu', '', $norm);

        foreach (self::END_HEADINGS as $end) {
            if ($norm === TextNormalizer::normalizeForComparison($end)) {
                return true;
            }
        }

        if ($isHeading && mb_strlen($text, 'UTF-8') < 40 && preg_match('/^(appendix|annex|ملحق|ملاحق)/iu', $text)) {
            return true;
        }

        return false;
    }

    /**
     * Groups paragraphs into discrete bibliography entries (merging wrapped PDF lines).
     *
     * @param array<int, array{text: string, style: string, list_index: ?int, num_id: ?string, is_heading: bool, hyperlinks: string[]}> $paragraphs
     * @return array<int, array{text: string, explicit_number: ?int, hyperlinks: string[]}>
     */
    private function groupReferenceEntries(array $paragraphs): array
    {
        $entries = [];
        $current = null;
        $hasNumberedList = false;

        foreach ($paragraphs as $p) {
            $normStart = TextNormalizer::normalizeDigits($p['text']);
            if ($p['list_index'] !== null || preg_match('/^(?:\[\s*\d{1,3}\s*\]|\(\s*\d{1,3}\s*\)|\d{1,3}\s*[\.\)\-–—])\s+\S/u', $normStart)) {
                $hasNumberedList = true;
                break;
            }
        }

        // Track Word auto-list numbering reset per num_id
        $bibNumberCounter = 0;
        $seenNumIds = [];

        foreach ($paragraphs as $p) {
            $text = trim($p['text']);
            if ($text === '') {
                continue;
            }

            $explicitNum = $this->extractLeadingNumber($text);
            $isWordListItem = $p['list_index'] !== null;

            if ($explicitNum === null && $isWordListItem) {
                $bibNumberCounter++;
                $explicitNum = $p['list_index'] ?? $bibNumberCounter;
                $seenNumIds[$p['num_id'] ?? 'auto'] = true;
            }

            $startsNew = false;
            if ($current === null) {
                $startsNew = true;
            } elseif ($explicitNum !== null || $isWordListItem) {
                $startsNew = true;
            } elseif (!$hasNumberedList && $this->looksLikeNewUnnumberedReference($text, $current['text'])) {
                $startsNew = true;
            }

            if ($startsNew) {
                if ($current !== null && mb_strlen(trim($current['text']), 'UTF-8') >= 12) {
                    $entries[] = $current;
                }
                $cleanText = $this->stripLeadingNumber($text);
                $current = [
                    'text' => $cleanText !== '' ? $cleanText : $text,
                    'explicit_number' => $explicitNum,
                    'hyperlinks' => $p['hyperlinks'],
                ];
            } else {
                // Merge wrapped continuation line — preserve DOI/URL separators without inserting spaces or stripping hyphens
                $prev = $current['text'];
                $prevTrimmed = rtrim($prev);
                $isIncompleteDoiPrefix = (bool) preg_match('/(?:https?:\/\/(?:dx\.)?doi\.org\/|doi\s*:\s*)$/iu', $prevTrimmed)
                    && str_starts_with($text, '10.');
                $isMidUrlOrDoi = (bool) preg_match('/(?:https?:\/\/\S*|doi\s*:\s*\S*|10\.\d{4,9}\/\S*)[\-\.\/_\(:]$/iu', $prevTrimmed)
                    && (bool) preg_match('/^[A-Za-z0-9_\-\.\/\(\);:]+(?:\s|$)/', $text)
                    && !preg_match('/^(?:Retrieved|Accessed|Available)\s/i', $text);

                if ($isIncompleteDoiPrefix || $isMidUrlOrDoi) {
                    $current['text'] = $prevTrimmed . $text;
                } elseif (str_ends_with($prev, '-') && preg_match('/^[a-z]/i', $text)) {
                    $current['text'] = rtrim($prev, '-') . $text;
                } elseif (str_ends_with($prev, '/') && preg_match('/^\S/', $text)) {
                    $current['text'] = $prev . $text;
                } else {
                    $current['text'] = $prev . ' ' . $text;
                }
                if ($p['hyperlinks'] !== []) {
                    $current['hyperlinks'] = array_values(array_unique(array_merge($current['hyperlinks'], $p['hyperlinks'])));
                }
            }
        }

        if ($current !== null && mb_strlen(trim($current['text']), 'UTF-8') >= 12) {
            $entries[] = $current;
        }

        return $entries;
    }

    private function extractLeadingNumber(string $text): ?int
    {
        $norm = TextNormalizer::normalizeDigits(trim($text));
        if (preg_match('/^(?:\[\s*(\d{1,3})\s*\]|\(\s*(\d{1,3})\s*\)|(\d{1,3})\s*[\.\)\-–—])\s+\S/u', $norm, $m)) {
            $num = (int) ($m[1] ?: ($m[2] ?: $m[3]));
            // Avoid mistaking a year like "2021." at the start of a line for a reference index
            if ($num >= 1 && $num <= 500) {
                return $num;
            }
        }
        return null;
    }

    private function stripLeadingNumber(string $text): string
    {
        $norm = TextNormalizer::normalizeDigits(trim($text));
        if (preg_match('/^(?:\[\s*\d{1,3}\s*\]|\(\s*\d{1,3}\s*\)|\d{1,3}\s*[\.\)\-–—])\s+(.+)$/us', $norm, $m)) {
            return trim($m[1]);
        }
        return trim($text);
    }

    private function looksLikeNewUnnumberedReference(string $line, string $previousAccumulated): bool
    {
        // Keep merging if the previous line ended mid-DOI or right after a DOI prefix
        if (preg_match('/(?:https?:\/\/(?:dx\.)?doi\.org\/?|doi\s*:\s*|10\.\d{4,9}\/\S*[\-\.\/_])$/iu', trim($previousAccumulated))) {
            return false;
        }

        // A continuation line starting with lowercase, "http", "doi", "pp.", "vol.", "ص." belongs to previous entry
        if (preg_match('/^(?:https?:\/\/|doi\s*:|10\.\d{4}|pp?\.|vol\.|no\.|issue|available at|retrieved|accessed|ص\.|مجلد|عدد|طبعة|دار\s+النشر)/iu', $line)) {
            return false;
        }
        if (preg_match('/^[a-z]/', $line)) {
            return false;
        }

        // If previous entry ends cleanly with a period, year, page range, or URL/DOI, and this line starts like an author
        $prevEndsCleanly = (bool) preg_match('/(?:[\.\)]\s*$|10\.\d{4,9}\/\S+|https?:\/\/\S+|\d+\s*[\-–—]\s*\d+\.?$|ص+\s*\d+[\-–—]?\d*\.?$)/iu', trim($previousAccumulated));

        // Starts with APA English author: "Smith, J." or "Al-Ali, M."
        if (preg_match('/^[A-Z][A-Za-z\'\-]+,\s+[A-Z]\./u', $line)) {
            return true;
        }

        // Starts with Arabic author followed by comma or (year): "الجبوري، أحمد (2021)"
        if (preg_match('/^[\x{0600}-\x{06FF}][^()\n]{2,60}\(\s*\d{4}/u', TextNormalizer::normalizeDigits($line))) {
            return true;
        }

        // If previous line looks complete and new line has its own publication year and decent length
        if ($prevEndsCleanly && mb_strlen($previousAccumulated, 'UTF-8') >= 35 && preg_match('/\b(19|20)\d{2}\b/', TextNormalizer::normalizeDigits($line))) {
            return true;
        }

        return false;
    }

    /**
     * @param string[] $hyperlinks
     * @return array<string, mixed>
     */
    private function parseSingleReference(string $rawText, int $index, ?int $explicitNumber, array $hyperlinks): array
    {
        $raw = $this->repairBrokenDoiText(TextNormalizer::cleanWhitespace($rawText));
        $normDigits = TextNormalizer::normalizeDigits($raw);
        $language = TextNormalizer::detectLanguage($raw);

        $doi = $this->extractDoi($normDigits, $hyperlinks);
        $url = $this->extractUrl($normDigits, $hyperlinks, $doi);
        $isbn = $this->extractIsbn($normDigits);
        $arxivId = $this->extractArxiv($normDigits);
        $pmid = $this->extractPmid($normDigits);
        $year = $this->extractYear($normDigits);
        $yearSuffix = $this->extractYearSuffix($normDigits, $year);
        $authors = $this->extractAuthors($raw, $year, $language);
        $title = $this->extractTitle($raw, $year, $language);
        $venue = $this->extractVenue($raw, $title, $doi, $url);
        $biblio = $this->extractBibliographicDetails($normDigits, $venue);
        $journal = $biblio['journal'];

        $flags = [];
        $currentYear = (int) date('Y');
        if ($year !== null && $year > $currentYear + 1) {
            $flags[] = 'future_year';
        }
        if ($year === null && mb_strlen($raw, 'UTF-8') > 30) {
            $flags[] = 'missing_year';
        }
        if ($title === '' || mb_strlen($title, 'UTF-8') < 5) {
            $flags[] = 'incomplete_metadata';
        }

        // Check malformed DOI syntax if "doi" appears in raw text but no valid DOI matched
        if ($doi === null && preg_match('/\bdoi\s*[:\s]\s*(?!https?:\/\/doi\.org\/10\.)\S+/i', $normDigits, $badDoi)) {
            $flags[] = 'malformed_doi';
        }

        // Build clean search query for academic databases
        $searchParts = [];
        if ($title !== '') {
            $searchParts[] = $title;
        }
        if (!empty($authors['surnames'][0])) {
            $searchParts[] = $authors['surnames'][0];
        }
        if ($year !== null && $year >= 1900 && $year <= $currentYear + 1) {
            $searchParts[] = (string) $year;
        }
        $searchQuery = trim(implode(' ', $searchParts));
        if ($searchQuery === '') {
            $searchQuery = mb_substr($raw, 0, 140, 'UTF-8');
        }

        return [
            'index' => $index,
            'explicit_number' => $explicitNumber,
            'raw_text' => $raw,
            'language' => $language,
            'doi' => $doi,
            'url' => $url,
            'isbn' => $isbn,
            'arxiv_id' => $arxivId,
            'pmid' => $pmid,
            'year' => $year,
            'year_suffix' => $yearSuffix,
            'authors' => $authors['names'],
            'author_surnames' => $authors['surnames'],
            'title' => $title,
            'venue' => $venue,
            'journal' => $journal,
            'volume' => $biblio['volume'],
            'issue' => $biblio['issue'],
            'pages' => $biblio['pages'],
            'search_query' => $searchQuery,
            'intrinsic_flags' => $flags,
            'is_duplicate' => false,
            'duplicate_of' => null,
            'duplicated_doi_with' => [],
        ];
    }

    /**
     * Repairs DOIs split or spaced by PDF wrapping/copy-paste without touching normal prose words.
     */
    private function repairBrokenDoiText(string $text): string
    {
        // Collapse spaces after https://doi.org/ or doi:
        $text = (string) preg_replace(
            '/((?:https?:\/\/(?:dx\.)?doi\.org\/|\bdoi\s*:\s*))\s+(10\.\d{4,9}\b)/iu',
            '$1$2',
            $text
        );

        // Collapse spaces around the main DOI slash: "10.1016 / j.xxx" -> "10.1016/j.xxx"
        $text = (string) preg_replace(
            '/\b(10\.\d{4,9})\s*\/\s*([A-Za-z0-9])/u',
            '$1/$2',
            $text
        );

        // Rejoin line-wrap spaces inside a DOI suffix (up to 2 passes), only when next token looks like a DOI chunk
        for ($pass = 0; $pass < 2; $pass++) {
            $updated = (string) preg_replace_callback(
                '/\b(10\.\d{4,9}\/[A-Za-z0-9_\-\.\(\);:\/]+[\-\.\/_])\s+([A-Za-z0-9][A-Za-z0-9_\-\.\/]{1,60})(?=[\s\.,;\)\]\x{060C}]|$)/u',
                static function (array $m): string {
                    $next = $m[2];
                    if (preg_match('/[\d\.\-]/', $next)) {
                        return $m[1] . $next;
                    }
                    return $m[0];
                },
                $text
            );
            if ($updated === $text) {
                break;
            }
            $text = $updated;
        }

        return $text;
    }

    /**
     * @param string[] $hyperlinks
     */
    private function extractDoi(string $text, array $hyperlinks): ?string
    {
        $sources = array_merge([$text], $hyperlinks);
        foreach ($sources as $src) {
            if (preg_match('/\b(10\.\d{4,9}\/[^\s"<>\]\}]+)/i', $src, $m)) {
                $doi = $m[1];
                $doi = $this->mbRtrimUrl($doi);
                $doi = urldecode($doi);
                return $doi;
            }
        }
        return null;
    }

    /**
     * @param string[] $hyperlinks
     */
    private function extractUrl(string $text, array $hyperlinks, ?string $doi): ?string
    {
        foreach ($hyperlinks as $hl) {
            if ($doi !== null && stripos($hl, $doi) !== false) {
                continue;
            }
            if (filter_var($hl, FILTER_VALIDATE_URL)) {
                return $hl;
            }
        }
        if (preg_match('/https?:\/\/[^\s"<>\]\)]+/i', $text, $m)) {
            return $this->mbRtrimUrl($m[0]);
        }
        return null;
    }

    private function extractIsbn(string $text): ?string
    {
        if (preg_match('/ISBN(?:-1[03])?\s*[:\s]?\s*((?:97[89][-\s]?)?\d[-\s\d]{8,15}[\dXx])/i', $text, $m)) {
            return trim((string) preg_replace('/[^\dXx]/', '', $m[1]));
        }
        return null;
    }

    private function extractArxiv(string $text): ?string
    {
        if (preg_match('/arXiv\s*[:\s]\s*(\d{4}\.\d{4,5}(?:v\d+)?)/i', $text, $m)) {
            return $m[1];
        }
        return null;
    }

    private function extractPmid(string $text): ?string
    {
        if (preg_match('/PMID\s*[:\s]\s*(\d{5,9})/i', $text, $m)) {
            return $m[1];
        }
        return null;
    }

    private function extractYear(string $text): ?int
    {
        // Priority 1: Year inside parentheses like (2021) or (2021a) or (1442هـ/2021م) or (2021، ص 12)
        if (preg_match('/\(\s*(?:[^()]{0,20}[\/\-,\s])?((?:19|20|21)\d{2})[a-zأبج]?(?:م)?\s*(?:[،,\-\/][^()]{0,25})?\)/u', $text, $m)) {
            return (int) $m[1];
        }

        // Priority 2: Year preceded by comma/period/space (ignore page ranges or DOIs)
        $noDoi = (string) preg_replace('/10\.\d{4,9}\/\S+/i', '', $text);
        $noUrl = (string) preg_replace('/https?:\/\/\S+/i', '', $noDoi);
        if (preg_match_all('/(?:^|[\s,\.،\(])((?:19|20|21)\d{2})[a-zم]?(?=[\s,\.\):;،\]\-]|$)/u', $noUrl, $matches)) {
            $years = array_map('intval', $matches[1]);
            // Prefer plausible publication years <= currentYear + 5; otherwise return the flagged future year
            foreach ($years as $y) {
                if ($y >= 1900 && $y <= 2150) {
                    return $y;
                }
            }
        }

        return null;
    }

    private function extractYearSuffix(string $text, ?int $year): ?string
    {
        if ($year === null) {
            return null;
        }
        if (preg_match('/\b' . $year . '([a-z\x{0621}-\x{064A}])(?=[\s,\.\):;،\]\-]|$)/iu', $text, $m)) {
            $suffix = mb_strtolower($m[1], 'UTF-8');
            // Avoid mistaking Arabic Gregorian marker "م" (miladi) as a disambiguation suffix
            if ($suffix !== 'م' && $suffix !== 'ه') {
                return $suffix;
            }
        }
        return null;
    }

    /**
     * @return array{names: string[], surnames: string[]}
     */
    private function extractAuthors(string $raw, ?int $year, string $language): array
    {
        $normDigits = TextNormalizer::normalizeDigits($raw);
        $authorSegment = '';

        // APA: everything before "(2021)"
        if ($year !== null && preg_match('/^(.+?)\(\s*(?:[^()]{0,18})?' . $year . '/us', $normDigits, $m)) {
            $authorSegment = $this->mbTrim($m[1]);
        } elseif (preg_match('/^([^“"«\.]{3,110}?)(?:\.|“|"|«)/u', $raw, $m)) {
            // IEEE or Arabic dot-separated
            $authorSegment = $this->mbTrim($m[1]);
        }

        if ($authorSegment === '' || mb_strlen($authorSegment, 'UTF-8') > 260) {
            return ['names' => [], 'surnames' => []];
        }

        $names = [];
        $surnames = [];

        if ($language === 'ar') {
            $cleaned = (string) preg_replace('/\b(وآخرون|واخرون|تحرير|ترجمة|إشراف|اشراف|مراجعة)\b/u', '', $authorSegment);
            $parts = preg_split('/\s*(?:[،,؛;&]|\bو\s+)\s*/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            // In "الجبوري، أحمد علي", the first part is the surname (when followed by given name without "ال" or shorter)
            if (count($parts) >= 2 && mb_strlen(trim($parts[0]), 'UTF-8') <= 25 && !str_contains($parts[0], ' ')) {
                $firstSurname = trim($parts[0]);
                $firstGiven = trim($parts[1]);
                if (!in_array($firstSurname, self::ARABIC_STOP_TITLES, true)) {
                    $names[] = $firstSurname . '، ' . $firstGiven;
                    $surnames[] = $firstSurname;
                }
            }

            foreach ($parts as $part) {
                $part = $this->mbTrim($part, true);
                if ($part === '' || mb_strlen($part, 'UTF-8') < 3) {
                    continue;
                }
                // Strip honorific titles (د., أ.د., م.د.)
                $part = (string) preg_replace('/^(?:أ\.م\.د\.|أ\.د\.|م\.د\.|ا\.د\.|د\.|أ\.|م\.|الدكتور|الأستاذ|الاستاذ)\s*/u', '', $part);
                $part = trim($part);
                if ($part === '' || in_array($part, self::ARABIC_STOP_TITLES, true)) {
                    continue;
                }
                if (count($names) === 0 || !str_contains($names[0], $part)) {
                    $names[] = $part;
                }
                $words = preg_split('/\s+/u', $part, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if ($words !== []) {
                    // Add both last word (common family name) and first word (APA Arabic surname-first)
                    $lastWord = end($words);
                    $firstWord = $words[0];
                    if (is_string($lastWord) && mb_strlen($lastWord, 'UTF-8') >= 3) {
                        $surnames[] = $lastWord;
                    }
                    if (is_string($firstWord) && mb_strlen($firstWord, 'UTF-8') >= 3 && count($words) <= 2) {
                        $surnames[] = $firstWord;
                    }
                }
            }
        } else {
            // English authors
            $cleaned = (string) preg_replace('/\b(?:et al\.?|eds?\.?|trans\.?)\b/i', '', $authorSegment);
            $cleaned = (string) preg_replace('/\s+(&|and)\s+/i', '; ', $cleaned);

            // Split APA style "Smith, J., Doe, A." vs IEEE style "J. Smith, A. Doe"
            if (preg_match('/^[A-Z][a-zA-Z\'\-]+,\s*[A-Z]\.?/', $cleaned)) {
                $chunks = preg_split('/,\s*(?=[A-Z][a-zA-Z\'\-]+\s*,)|;\s*/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($chunks as $chunk) {
                    $chunk = trim($chunk, " .,&;");
                    if ($chunk === '' || mb_strlen($chunk, 'UTF-8') < 2) {
                        continue;
                    }
                    $names[] = $chunk;
                    if (preg_match('/^([A-Z][a-zA-Z\'\-]+(?:\s+[A-Z][a-zA-Z\'\-]+)?)\s*,/', $chunk, $sm)) {
                        $surnames[] = trim($sm[1]);
                    } else {
                        $parts = preg_split('/\s+/', $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                        if ($parts !== []) {
                            $surnames[] = trim((string) end($parts));
                        }
                    }
                }
            } else {
                $chunks = preg_split('/[,;]\s*/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($chunks as $chunk) {
                    $chunk = trim($chunk, " .,&;");
                    if ($chunk === '' || strlen($chunk) < 2) {
                        continue;
                    }
                    // Skip lone initials
                    if (preg_match('/^[A-Z]\.?$/', $chunk)) {
                        continue;
                    }
                    $names[] = $chunk;
                    $parts = preg_split('/\s+/', $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $last = (string) end($parts);
                    if (strlen($last) >= 2 && !preg_match('/^[A-Z]\.$/', $last)) {
                        $surnames[] = $last;
                    }
                }
            }
        }

        // Deduplicate preserving order
        $uniqueSurnames = [];
        $seen = [];
        foreach ($surnames as $s) {
            $k = TextNormalizer::normalizeForComparison($s);
            if ($k === '' || mb_strlen($k, 'UTF-8') < 2 || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $uniqueSurnames[] = $s;
        }

        return [
            'names' => array_slice(array_values(array_unique($names)), 0, 8),
            'surnames' => array_slice($uniqueSurnames, 0, 6),
        ];
    }

    private function extractTitle(string $raw, ?int $year, string $language): string
    {
        // Strategy 1: Quoted title (common in IEEE, Chicago, and Arabic research: “Title”, "Title", «Title»)
        if (preg_match('/[“"«]([^”"»]{10,280})[”"»]/u', $raw, $m)) {
            return $this->mbTrim($m[1]);
        }

        $normDigits = TextNormalizer::normalizeDigits($raw);

        // Strategy 2: APA style — text immediately after "(YYYY)." until next sentence period
        if ($year !== null && preg_match('/\(\s*(?:[^()]{0,20})?' . $year . '[a-zم]?\s*(?:[،,\-\/][^()]{0,25})?\)\s*[\.:،,]?\s*(.+)$/us', $normDigits, $m)) {
            $afterYear = trim($m[1]);
            // Stop before ". " (avoiding abbreviations) or "، " in Arabic journal citations
            if ($language === 'ar') {
                $segments = preg_split('/\.\s+|،\s*(?:مجلة|دار|كلية|جامعة|المجلد|العدد|ص\.|الطبعة|رسالة|أطروحة|اطروحة)/u', $afterYear, 2);
            } else {
                $segments = preg_split('/(?<!\b[A-Z])(?<!\bet al)(?<!\bpp)(?<!\bno)(?<!\bvol)\.\s+/iu', $afterYear, 2);
            }
            $candidate = $this->mbTrim((string) ($segments[0] ?? $afterYear));
            if (mb_strlen($candidate, 'UTF-8') >= 6) {
                return mb_substr($candidate, 0, 260, 'UTF-8');
            }
        }

        // Strategy 3: IEEE unquoted style — second dot-delimited segment
        $parts = preg_split('/\.\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) >= 2) {
            foreach ($parts as $i => $part) {
                if ($i === 0) {
                    continue;
                }
                $cand = $this->mbTrim($part);
                if (mb_strlen($cand, 'UTF-8') >= 12 && !preg_match('/^(?:vol|pp|no|doi|https?:\/\/)/i', $cand)) {
                    return mb_substr($cand, 0, 260, 'UTF-8');
                }
            }
        }

        // Fallback: remove DOI/URL and trim
        $clean = (string) preg_replace('/https?:\/\/\S+|10\.\d{4,9}\/\S+/i', '', $raw);
        return $this->mbTrim(mb_substr($clean, 0, 220, 'UTF-8'));
    }

    private function extractVenue(string $raw, string $title, ?string $doi, ?string $url): string
    {
        $work = $raw;
        if ($title !== '') {
            $pos = mb_strpos($work, $title, 0, 'UTF-8');
            if ($pos !== false) {
                $work = mb_substr($work, $pos + mb_strlen($title, 'UTF-8'), null, 'UTF-8');
            }
        }
        if ($doi !== null) {
            $work = str_ireplace($doi, '', $work);
        }
        if ($url !== null) {
            $work = str_ireplace($url, '', $work);
        }
        $work = (string) preg_replace('/https?:\/\/doi\.org\/\S*|doi\s*:\s*/i', '', $work);
        $work = $this->mbTrim($work, true);
        return mb_substr($work, 0, 180, 'UTF-8');
    }

    /**
     * Extracts structured journal name, volume, issue, and page range from English and Arabic citations.
     *
     * @return array{journal: string, volume: ?string, issue: ?string, pages: ?string}
     */
    private function extractBibliographicDetails(string $normDigits, string $venue): array
    {
        $volume = null;
        $issue = null;
        $pages = null;

        $searchSpace = $venue !== '' ? TextNormalizer::normalizeDigits($venue) : $normDigits;
        // Strip DOIs and URLs before matching numbers
        $cleanSpace = (string) preg_replace('/https?:\/\/\S+|10\.\d{4,9}\/\S+/i', '', $searchSpace);

        // 1. Compact APA/IEEE style: "14(3), 120-135" or "14 (3): 120–135"
        if (preg_match('/(?:^|[\s,،\.])(\d{1,4})\s*\(\s*(\d{1,4}[a-z]?)\s*\)(?:\s*[,،:]\s*(?:pp?\.?\s*)?(\d{1,5}\s*[\-\x{2013}\x{2014}]\s*\d{1,5}|\d{1,5}))?/iu', $cleanSpace, $m)) {
            $volCand = (int) $m[1];
            if ($volCand >= 1 && $volCand < 1900) {
                $volume = $m[1];
                $issue = $m[2];
                if (!empty($m[3])) {
                    $pages = $this->normalizePageRange($m[3]);
                }
            }
        }

        // 2. Explicit labels (English: Vol. 14, No. 3, pp. 120-135; Arabic: المجلد 14، العدد 3، ص 120-135)
        if ($volume === null && preg_match('/(?:\bvol(?:ume)?\.?\s*[:=]?\s*|(?:المجلد|مجلد|مج\.?|الجزء|ج\.?)\s*[\(\[:\s]*)\s*(\d{1,4})\b/iu', $cleanSpace, $vm)) {
            $volume = $vm[1];
        }
        if ($issue === null && preg_match('/(?:\b(?:no|issue|num)\.?\s*[:=]?\s*|(?:العدد|عدد|ع\.?)\s*[\(\[:\s]*)\s*(\d{1,4})\b/iu', $cleanSpace, $im)) {
            $issue = $im[1];
        }
        if ($pages === null && preg_match('/(?:\bpp?\.?\s*[:=]?\s*|(?:ص\s*ص|صفحة|ص\.?)\s*[:\s]*)\s*(\d{1,5}(?:\s*[\-\x{2013}\x{2014}]\s*\d{1,5})?)/iu', $cleanSpace, $pm)) {
            $pages = $this->normalizePageRange($pm[1]);
        }
        // Fallback standalone page range after comma/colon/period at end: ", 120-135."
        if ($pages === null && preg_match('/[,،:]\s*(\d{1,5}\s*[\-\x{2013}\x{2014}]\s*\d{1,5})\s*(?:[\.\)]|$)/u', $cleanSpace, $pm2)) {
            $rangeParts = preg_split('/[\-\x{2013}\x{2014}]/u', $pm2[1]);
            $pStart = (int) trim((string) ($rangeParts[0] ?? 0));
            $pEnd = (int) trim((string) ($rangeParts[1] ?? 0));
            if ($pStart > 0 && $pEnd >= $pStart && !($pStart >= 1900 && $pEnd <= 2100 && ($pEnd - $pStart) <= 10)) {
                $pages = $this->normalizePageRange($pm2[1]);
            }
        }

        // Derive clean journal name by stripping trailing volume/issue/page segments from $venue
        $journal = $venue;
        if ($journal !== '') {
            $journalNorm = TextNormalizer::normalizeDigits($journal);
            $cut = (string) preg_replace('/[\s,،]*(?:\bvol(?:ume)?\.?\s*\d+.*|\bno\.?\s*\d+.*|\bpp?\.?\s*\d+.*|\d{1,4}\s*\(\s*\d{1,4}.*|(?:المجلد|مجلد|مج\.?|العدد|عدد|ع\.?|ص\s*ص|ص\.?)\s*[\(\[:\s]*\d+.*)$/iu', '', $journalNorm);
            $cut = $this->mbTrim($cut, true);
            if ($cut !== '') {
                $journal = mb_substr($cut, 0, 140, 'UTF-8');
            }
        }

        return [
            'journal' => $journal,
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
        ];
    }

    private function normalizePageRange(string $rawPages): string
    {
        $clean = (string) preg_replace('/\s*[\-\x{2013}\x{2014}]\s*/u', '-', trim($rawPages));
        return trim($clean);
    }

    /**
     * UTF-8 safe punctuation trimmer (avoids PHP trim() corrupting multi-byte Arabic characters starting with 0xD8).
     */
    private function mbTrim(string $str, bool $stripParensAndQuotes = false): string
    {
        if ($stripParensAndQuotes) {
            return (string) preg_replace('/^[\s\.,:;\-\(\)“”"«»\x{060C}\x{061B}]+|[\s\.,:;\-\(\)“”"«»\x{060C}\x{061B}]+$/u', '', $str);
        }
        return (string) preg_replace('/^[\s\.,:;\-\x{060C}\x{061B}]+|[\s\.,:;\-\x{060C}\x{061B}]+$/u', '', $str);
    }

    private function mbRtrimUrl(string $str): string
    {
        return (string) preg_replace('/[\.,;:\)\]\x{060C}\x{061B}]+$/u', '', $str);
    }

    /**
     * Marks duplicate references within the bibliography list AND flags distinct works
     * that were mistakenly or fraudulently assigned the exact same DOI.
     *
     * @param array<int, array<string, mixed>> $references
     */
    private function flagDuplicates(array &$references): void
    {
        $count = count($references);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $sameDoi = !empty($references[$i]['doi']) && !empty($references[$j]['doi'])
                    && strtolower((string) $references[$i]['doi']) === strtolower((string) $references[$j]['doi']);

                $titleA = (string) ($references[$i]['title'] ?? '');
                $titleB = (string) ($references[$j]['title'] ?? '');
                $titleSim = ($titleA !== '' && $titleB !== '') ? TextNormalizer::similarityScore($titleA, $titleB) : 0.0;
                $rawSim = TextNormalizer::similarityScore((string) $references[$i]['raw_text'], (string) $references[$j]['raw_text']);

                // If two entries share a DOI but have clearly different titles, flag as duplicated DOI conflict (do NOT skip verification!)
                if ($sameDoi && $titleA !== '' && $titleB !== '' && $titleSim < 0.65 && $rawSim < 0.70) {
                    $references[$i]['duplicated_doi_with'][] = (int) $references[$j]['index'];
                    $references[$j]['duplicated_doi_with'][] = (int) $references[$i]['index'];
                    if (!in_array('duplicated_doi_different_works', $references[$i]['intrinsic_flags'], true)) {
                        $references[$i]['intrinsic_flags'][] = 'duplicated_doi_different_works';
                    }
                    if (!in_array('duplicated_doi_different_works', $references[$j]['intrinsic_flags'], true)) {
                        $references[$j]['intrinsic_flags'][] = 'duplicated_doi_different_works';
                    }
                    continue;
                }

                if ($references[$j]['is_duplicate']) {
                    continue;
                }

                if ($sameDoi || ($titleSim >= 0.90 && mb_strlen($titleA, 'UTF-8') >= 15) || $rawSim >= 0.92) {
                    $references[$j]['is_duplicate'] = true;
                    $references[$j]['duplicate_of'] = $references[$i]['index'];
                    $references[$j]['intrinsic_flags'][] = 'duplicate_reference';
                }
            }
        }
    }

    /**
     * Enriches parsed references with structured metadata extracted from Zotero, Mendeley,
     * Word sources.xml, BibTeX, or GROBID (fills missing DOIs, ISBNs, URLs, years, authors, venues).
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $metadataItems
     * @return array<int, array<string, mixed>>
     */
    public function enrichReferencesWithMetadata(array $references, array $metadataItems): array
    {
        if ($references === [] || $metadataItems === []) {
            return $references;
        }

        foreach ($references as &$ref) {
            $refDoi = strtolower((string) ($ref['doi'] ?? ''));
            $refTitle = (string) ($ref['title'] ?? '');

            $bestMeta = null;
            $bestScore = 0.0;
            foreach ($metadataItems as $meta) {
                if (!is_array($meta)) {
                    continue;
                }
                $metaDoi = strtolower((string) ($meta['doi'] ?? ''));
                if ($refDoi !== '' && $metaDoi !== '' && $refDoi === $metaDoi) {
                    $bestMeta = $meta;
                    $bestScore = 1.0;
                    break;
                }
                $metaTitle = (string) ($meta['title'] ?? '');
                if ($refTitle !== '' && $metaTitle !== '') {
                    $sim = TextNormalizer::similarityScore($refTitle, $metaTitle);
                    if ($sim > $bestScore) {
                        $bestScore = $sim;
                        $bestMeta = $meta;
                    }
                }
            }

            if ($bestMeta === null || $bestScore < 0.76) {
                continue;
            }

            $enriched = false;
            if (empty($ref['doi']) && !empty($bestMeta['doi'])) {
                $ref['doi'] = (string) $bestMeta['doi'];
                $enriched = true;
            }
            if (empty($ref['isbn']) && !empty($bestMeta['isbn'])) {
                $ref['isbn'] = (string) $bestMeta['isbn'];
                $enriched = true;
            }
            if (empty($ref['url']) && !empty($bestMeta['url'])) {
                $ref['url'] = (string) $bestMeta['url'];
                $enriched = true;
            }
            if (empty($ref['year']) && !empty($bestMeta['year'])) {
                $ref['year'] = (int) $bestMeta['year'];
                $enriched = true;
            }
            if (empty($ref['venue']) && !empty($bestMeta['venue'])) {
                $ref['venue'] = (string) $bestMeta['venue'];
                $enriched = true;
            }
            if (empty($ref['journal']) && !empty($bestMeta['venue'])) {
                $ref['journal'] = (string) $bestMeta['venue'];
                $enriched = true;
            }
            foreach (['volume', 'issue', 'pages'] as $bKey) {
                if (empty($ref[$bKey]) && !empty($bestMeta[$bKey])) {
                    $ref[$bKey] = (string) $bestMeta[$bKey];
                    $enriched = true;
                }
            }
            if (empty($ref['authors']) && !empty($bestMeta['authors']) && is_array($bestMeta['authors'])) {
                $ref['authors'] = array_values($bestMeta['authors']);
                $surnames = [];
                foreach ($ref['authors'] as $name) {
                    $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if ($parts !== []) {
                        $surnames[] = (string) end($parts);
                    }
                }
                if ($surnames !== []) {
                    $ref['author_surnames'] = array_values(array_unique($surnames));
                }
                $enriched = true;
            }

            if ($enriched) {
                $ref['enriched_source'] = (string) ($bestMeta['source_tool'] ?? 'metadata');
                $searchParts = [];
                if (!empty($ref['title'])) {
                    $searchParts[] = (string) $ref['title'];
                }
                if (!empty($ref['author_surnames'][0])) {
                    $searchParts[] = (string) $ref['author_surnames'][0];
                }
                if (!empty($ref['year'])) {
                    $searchParts[] = (string) $ref['year'];
                }
                if ($searchParts !== []) {
                    $ref['search_query'] = implode(' ', $searchParts);
                }
            }
        }
        unset($ref);

        return $references;
    }

    /**
     * Synthesizes bibliography entries from embedded citation metadata (Zotero/Mendeley/Word Sources/GROBID)
     * or scholarly footnotes when no explicit References/Bibliography section heading exists.
     *
     * @param array<int, array{id: string, type: string, text: string}> $footnotes
     * @param array<int, array<string, mixed>> $embeddedCitations
     * @return array{source: ?string, references: array<int, array<string, mixed>>}
     */
    public function synthesizeReferencesFromFallback(array $footnotes, array $embeddedCitations): array
    {
        $synthesized = [];
        $seen = [];

        // Priority 1: Structured embedded metadata (Zotero / Mendeley / Word sources / GROBID)
        foreach ($embeddedCitations as $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $title = trim((string) ($meta['title'] ?? ''));
            $doi = !empty($meta['doi']) ? trim((string) $meta['doi']) : null;
            if ($title === '' && $doi === null) {
                continue;
            }
            $key = $doi !== null ? 'doi:' . strtolower($doi) : 'title:' . TextNormalizer::normalizeForComparison($title);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $authors = is_array($meta['authors'] ?? null) ? array_values($meta['authors']) : [];
            $year = isset($meta['year']) && is_numeric($meta['year']) ? (int) $meta['year'] : null;
            $venue = trim((string) ($meta['venue'] ?? ''));
            $parts = [];
            if ($authors !== []) {
                $parts[] = implode(', ', $authors);
            }
            if ($year !== null) {
                $parts[] = '(' . $year . ').';
            }
            if ($title !== '') {
                $parts[] = $title . '.';
            }
            if ($venue !== '') {
                $parts[] = $venue . '.';
            }
            if ($doi !== null) {
                $parts[] = 'https://doi.org/' . $doi;
            }
            $rawText = trim(implode(' ', $parts));
            $parsed = $this->parseSingleReference($rawText, count($synthesized) + 1, count($synthesized) + 1, $doi !== null ? ['https://doi.org/' . $doi] : []);
            $parsed['enriched_source'] = (string) ($meta['source_tool'] ?? 'embedded');
            $parsed['is_cited'] = true;
            $synthesized[] = $parsed;
        }

        if ($synthesized !== []) {
            $this->flagDuplicates($synthesized);
            return ['source' => 'embedded_citations', 'references' => $synthesized];
        }

        // Priority 2: Bibliographic footnotes (humanities/Arabic/law papers without a separate References section)
        $ibidOnly = '/^(?:المصدر\s+نفسه|المرجع\s+نفسه|نفس\s+المصدر|نفس\s+المرجع|المصدر\s+السابق|المرجع\s+السابق|\bibid\.?\b|\bop\.?\s*cit\.?\b)/iu';
        foreach ($footnotes as $fn) {
            $raw = TextNormalizer::cleanWhitespace((string) ($fn['text'] ?? ''));
            $len = mb_strlen($raw, 'UTF-8');
            if ($len < 25 || preg_match($ibidOnly, $raw)) {
                continue;
            }
            $digits = TextNormalizer::normalizeDigits($raw);
            $looksBibliographic = (bool) preg_match('/(?:19|20)\d{2}|\b(?:pp?|vol|no|press|journal|university)\b|دار\s+|مجلة\s+|جامعة\s+|مطبعة\s+|طبعة\s+|ص\.?\s*\d+|10\.\d{4,9}\//iu', $digits);
            if (!$looksBibliographic) {
                continue;
            }
            $normKey = TextNormalizer::normalizeForComparison(mb_substr($raw, 0, 100, 'UTF-8'));
            if (isset($seen[$normKey])) {
                continue;
            }
            $seen[$normKey] = true;
            $synthesized[] = $this->parseSingleReference($raw, count($synthesized) + 1, count($synthesized) + 1, []);
        }

        if ($synthesized !== []) {
            $this->flagDuplicates($synthesized);
            return ['source' => 'footnotes', 'references' => $synthesized];
        }

        return ['source' => null, 'references' => []];
    }
}
