<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class CitationMatcher
{
    /**
     * Cross-checks every bibliography reference against body paragraphs and Word footnotes/endnotes,
     * AND detects orphan in-text citations missing from the references list.
     *
     * @param array<int, array<string, mixed>> $references
     * @param string[] $bodyParagraphs
     * @param array<int, array{id: string, type: string, text: string}> $footnotes
     * @return array{
     *     references: array<int, array<string, mixed>>,
     *     orphan_citations: array<int, array{citation: string, type: string, snippet: string}>
     * }
     */
    public function match(
        array $references,
        array $bodyParagraphs,
        array $footnotes,
        bool $isNumberedStyle
    ): array {
        // Normalize body paragraphs and footnotes once for fast matching
        $normBody = [];
        foreach ($bodyParagraphs as $p) {
            $normBody[] = [
                'raw' => $p,
                'digits' => TextNormalizer::normalizeDigits($p),
                'norm' => TextNormalizer::normalizeForComparison($p),
            ];
        }

        $normFootnotes = [];
        foreach ($footnotes as $fn) {
            $normFootnotes[] = [
                'id' => $fn['id'],
                'raw' => $fn['text'],
                'digits' => TextNormalizer::normalizeDigits($fn['text']),
                'norm' => TextNormalizer::normalizeForComparison($fn['text']),
            ];
        }

        // Pre-extract all numeric bracket/superscript (and parenthetical when numbered) citations
        $bodyNumericMap = $this->extractNumericCitationOccurrences($normBody, $isNumberedStyle);
        $footnoteNumericMap = $this->extractNumericCitationOccurrences($normFootnotes, $isNumberedStyle);

        // Pre-compute sequential footnote matches for "المصدر نفسه" / "Ibid." / "Op. cit."
        $ibidMatchesByRefIdx = $this->resolveSequentialFootnoteReferences($references, $normFootnotes, $isNumberedStyle);

        // Build valid reference numbers set
        $validNumbers = [];
        foreach ($references as $ref) {
            $num = $ref['explicit_number'] ?? $ref['index'];
            $validNumbers[(int) $num] = true;
        }

        // Match each reference
        foreach ($references as $refArrayIdx => &$ref) {
            $targetNum = (int) ($ref['explicit_number'] ?? $ref['index']);
            $bodyHits = 0;
            $footnoteHits = 0;
            $snippets = [];
            $matchMethods = [];

            // 1. Numeric bracket/parenthetical citations (e.g., [1], [1-3], [١، ٢])
            if (isset($bodyNumericMap[$targetNum]) && ($isNumberedStyle || $ref['explicit_number'] !== null)) {
                $bodyHits += $bodyNumericMap[$targetNum]['count'];
                $matchMethods[] = 'numeric';
                foreach ($bodyNumericMap[$targetNum]['snippets'] as $snip) {
                    $this->appendSnippet($snippets, $snip, 'body');
                }
            }
            if (isset($footnoteNumericMap[$targetNum]) && ($isNumberedStyle || $ref['explicit_number'] !== null)) {
                $footnoteHits += $footnoteNumericMap[$targetNum]['count'];
                $matchMethods[] = 'numeric_footnote';
                foreach ($footnoteNumericMap[$targetNum]['snippets'] as $snip) {
                    $this->appendSnippet($snippets, $snip, 'footnote');
                }
            }

            // 2. Author-Year matching in body text (English & Arabic APA / Harvard / narrative)
            $ayBody = $this->matchAuthorYearInUnits($ref, $normBody, 'body');
            if ($ayBody['count'] > 0) {
                $bodyHits += $ayBody['count'];
                $matchMethods[] = 'author_year';
                foreach ($ayBody['snippets'] as $snip) {
                    $this->appendSnippet($snippets, $snip, 'body');
                }
            }

            // 3. Author-Year / Footnote title+author matching in Word footnotes/endnotes
            if ($normFootnotes !== []) {
                $ayFn = $this->matchAuthorYearInUnits($ref, $normFootnotes, 'footnote');
                if ($ayFn['count'] > 0) {
                    $footnoteHits += $ayFn['count'];
                    $matchMethods[] = 'author_year_footnote';
                    foreach ($ayFn['snippets'] as $snip) {
                        $this->appendSnippet($snippets, $snip, 'footnote');
                    }
                } else {
                    $fnTitleHit = $this->matchFootnoteByAuthorAndTitle($ref, $normFootnotes);
                    if ($fnTitleHit['count'] > 0) {
                        $footnoteHits += $fnTitleHit['count'];
                        $matchMethods[] = 'footnote_title';
                        foreach ($fnTitleHit['snippets'] as $snip) {
                            $this->appendSnippet($snippets, $snip, 'footnote');
                        }
                    }
                }
            }

            // 3b. Sequential footnote references (المصدر نفسه / المرجع نفسه / Ibid. / Op. cit.)
            if (!empty($ibidMatchesByRefIdx[$refArrayIdx])) {
                $footnoteHits += $ibidMatchesByRefIdx[$refArrayIdx]['count'];
                $matchMethods[] = 'footnote_ibid';
                foreach ($ibidMatchesByRefIdx[$refArrayIdx]['snippets'] as $snip) {
                    $this->appendSnippet($snippets, $snip, 'footnote');
                }
            }

            // 4. Fallback: distinctive DOI or exact long title mention in body (rare but valid)
            if ($bodyHits === 0 && $footnoteHits === 0 && !empty($ref['doi'])) {
                $doiLower = strtolower((string) $ref['doi']);
                foreach ($normBody as $u) {
                    if (stripos($u['digits'], $doiLower) !== false) {
                        $bodyHits++;
                        $matchMethods[] = 'doi_mention';
                        $this->appendSnippet($snippets, $this->makeSnippet($u['raw'], $doiLower), 'body');
                        break;
                    }
                }
            }

            $totalHits = $bodyHits + $footnoteHits;
            $citedIn = 'none';
            if ($bodyHits > 0 && $footnoteHits > 0) {
                $citedIn = 'both';
            } elseif ($bodyHits > 0) {
                $citedIn = 'body';
            } elseif ($footnoteHits > 0) {
                $citedIn = 'footnotes';
            }

            $ref['is_cited'] = $totalHits > 0;
            $ref['citation_count'] = $totalHits;
            $ref['cited_in'] = $citedIn;
            $ref['citation_methods'] = array_values(array_unique($matchMethods));
            $ref['citation_snippets'] = array_slice($snippets, 0, 3);
        }
        unset($ref);

        // Reverse audit: find orphan citations in body text not present in bibliography
        $orphans = $this->findOrphanCitations($references, $normBody, $normFootnotes, $bodyNumericMap, $validNumbers, $isNumberedStyle);

        return [
            'references' => $references,
            'orphan_citations' => $orphans,
        ];
    }

    /**
     * Extracts numeric citation indices from [1], [1, 3], [1-4], [1–4], [١-٣], [١، ٢]
     * and optionally parenthetical numeric citations (1), (1-3), (1, 2) when bibliography is numbered.
     *
     * @param array<int, array{raw: string, digits: string, norm: string}> $units
     * @return array<int, array{count: int, snippets: string[]}>
     */
    private function extractNumericCitationOccurrences(array $units, bool $allowParenthetical = false): array
    {
        $map = [];

        $recordMatch = function (string $unitDigits, string $expr, int $offset, bool $strictBounds) use (&$map): void {
            $nums = $this->expandNumericList($expr);
            if ($nums === []) {
                return;
            }
            if ($strictBounds) {
                foreach ($nums as $n) {
                    if ($n < 1 || $n > 400 || ($n >= 1900 && $n <= 2100)) {
                        return;
                    }
                }
            }

            $snip = $this->makeSnippetByOffset($unitDigits, $offset, strlen($expr));
            foreach ($nums as $n) {
                if (!isset($map[$n])) {
                    $map[$n] = ['count' => 0, 'snippets' => []];
                }
                $map[$n]['count']++;
                if (count($map[$n]['snippets']) < 3) {
                    $map[$n]['snippets'][] = $snip;
                }
            }
        };

        foreach ($units as $unit) {
            // Square bracket citations (including normalized Word superscripts)
            if (preg_match_all('/\[\s*(\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*)\s*\]/u', $unit['digits'], $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $match) {
                    $recordMatch($unit['digits'], $match[0], (int) $match[1], false);
                }
            }

            // Parenthetical numeric citations (1), (1-3), (1, 2) when bibliography is explicitly numbered
            if ($allowParenthetical && preg_match_all('/\(\s*(\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*)\s*\)/u', $unit['digits'], $pMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($pMatches[1] as $match) {
                    $recordMatch($unit['digits'], $match[0], (int) $match[1], true);
                }
            }
        }

        return $map;
    }

    /**
     * Tracks footnote order so sequential "المصدر نفسه" / "Ibid." / "Op. cit." footnotes
     * credit the preceding footnote's cited reference(s).
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array{id: string, raw: string, digits: string, norm: string}> $footnotes
     * @return array<int, array{count: int, snippets: string[]}>
     */
    private function resolveSequentialFootnoteReferences(array $references, array $footnotes, bool $isNumberedStyle): array
    {
        $credits = [];
        if ($footnotes === [] || $references === []) {
            return $credits;
        }

        $ibidPattern = '/(?:المصدر\s+نفسه|المرجع\s+نفسه|نفس\s+المصدر|نفس\s+المرجع|المصدر\s+السابق|المرجع\s+السابق|\bibid\.?\b|\bop\.?\s*cit\.?\b)/iu';
        $lastMatchedRefIdxs = [];

        foreach ($footnotes as $fn) {
            $explicitMatches = [];
            $singleFnArr = [$fn];

            foreach ($references as $refIdx => $ref) {
                $matched = false;
                $targetNum = (int) ($ref['explicit_number'] ?? $ref['index']);

                if ($isNumberedStyle || $ref['explicit_number'] !== null) {
                    if (preg_match('/[\[\(]\s*' . $targetNum . '\s*[\]\)]/u', $fn['digits'])) {
                        $matched = true;
                    }
                }
                if (!$matched && $this->matchAuthorYearInUnits($ref, $singleFnArr, 'footnote')['count'] > 0) {
                    $matched = true;
                }
                if (!$matched && $this->matchFootnoteByAuthorAndTitle($ref, $singleFnArr)['count'] > 0) {
                    $matched = true;
                }

                if ($matched) {
                    $explicitMatches[] = $refIdx;
                }
            }

            if ($explicitMatches !== []) {
                $lastMatchedRefIdxs = $explicitMatches;
                continue;
            }

            if ($lastMatchedRefIdxs !== [] && preg_match($ibidPattern, $fn['digits'])) {
                $snippet = '[FN ' . $fn['id'] . '] ' . mb_substr($fn['raw'], 0, 150, 'UTF-8');
                foreach ($lastMatchedRefIdxs as $prevIdx) {
                    if (!isset($credits[$prevIdx])) {
                        $credits[$prevIdx] = ['count' => 0, 'snippets' => []];
                    }
                    $credits[$prevIdx]['count']++;
                    if (count($credits[$prevIdx]['snippets']) < 3) {
                        $credits[$prevIdx]['snippets'][] = $snippet;
                    }
                }
            }
        }

        return $credits;
    }

    /**
     * @return int[]
     */
    private function expandNumericList(string $expr): array
    {
        $numbers = [];
        $parts = preg_split('/\s*[,;\x{060C}\x{061B}]\s*/u', trim($expr), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($parts as $part) {
            if (preg_match('/^(\d{1,3})\s*[\-\x{2013}\x{2014}]\s*(\d{1,3})$/u', trim($part), $rm)) {
                $start = (int) $rm[1];
                $end = (int) $rm[2];
                if ($start >= 1 && $end >= $start && ($end - $start) <= 40) {
                    for ($k = $start; $k <= $end; $k++) {
                        $numbers[] = $k;
                    }
                }
            } elseif (ctype_digit(trim($part))) {
                $n = (int) trim($part);
                if ($n >= 1 && $n <= 500) {
                    $numbers[] = $n;
                }
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * @param array<string, mixed> $ref
     * @param array<int, array{raw: string, digits: string, norm: string}> $units
     * @return array{count: int, snippets: string[]}
     */
    private function matchAuthorYearInUnits(array $ref, array $units, string $source): array
    {
        $year = $ref['year'] ?? null;
        $surnames = $ref['author_surnames'] ?? [];
        if ($year === null || !is_array($surnames) || $surnames === []) {
            return ['count' => 0, 'snippets' => []];
        }

        $yearStr = (string) $year;
        $normSurnames = [];
        foreach ($surnames as $surname) {
            $s = TextNormalizer::normalizeForComparison((string) $surname);
            if (mb_strlen($s, 'UTF-8') >= 3) {
                $normSurnames[] = $s;
                $stripped = TextNormalizer::normalizeArabicSurname($s);
                if (mb_strlen($stripped, 'UTF-8') >= 3 && $stripped !== $s) {
                    $normSurnames[] = $stripped;
                }
            }
        }
        $normSurnames = array_values(array_unique($normSurnames));
        if ($normSurnames === []) {
            return ['count' => 0, 'snippets' => []];
        }

        $count = 0;
        $snippets = [];

        foreach ($units as $unit) {
            if (!str_contains($unit['digits'], $yearStr)) {
                continue;
            }

            // Check if any author surname appears within 85 chars before/around the year
            foreach ($normSurnames as $surname) {
                $escaped = preg_quote($surname, '/');
                $pattern = '/(?:^|[\s\(،,;])(?:وال|بال|كال|لل|ال|و|ل|ب)?' . $escaped . '[^()\n]{0,65}\b' . $yearStr . '\b/u';
                if (preg_match_all($pattern, $unit['norm'], $matches)) {
                    $hits = count($matches[0]);
                    $count += $hits;
                    if (count($snippets) < 3) {
                        $snippets[] = $this->makeSnippet($unit['raw'], $yearStr);
                    }
                    break;
                }
            }
        }

        return ['count' => $count, 'snippets' => $snippets];
    }

    /**
     * Matches humanities/Arabic footnotes that cite Author + distinctive Title words without year parentheses.
     *
     * @param array<string, mixed> $ref
     * @param array<int, array{id: string, raw: string, digits: string, norm: string}> $footnotes
     * @return array{count: int, snippets: string[]}
     */
    private function matchFootnoteByAuthorAndTitle(array $ref, array $footnotes): array
    {
        $title = (string) ($ref['title'] ?? '');
        $surnames = $ref['author_surnames'] ?? [];
        if ($title === '' || !is_array($surnames) || $surnames === []) {
            return ['count' => 0, 'snippets' => []];
        }

        $normTitleWords = array_values(array_filter(
            explode(' ', TextNormalizer::normalizeForComparison($title)),
            static fn(string $w): bool => mb_strlen($w, 'UTF-8') >= 4
        ));
        if (count($normTitleWords) < 2) {
            return ['count' => 0, 'snippets' => []];
        }

        $sampleWords = array_slice($normTitleWords, 0, 5);
        $count = 0;
        $snippets = [];

        foreach ($footnotes as $fn) {
            $surnameMatched = false;
            foreach ($surnames as $surname) {
                $s = TextNormalizer::normalizeArabicSurname((string) $surname);
                if (mb_strlen($s, 'UTF-8') >= 3 && str_contains($fn['norm'], $s)) {
                    $surnameMatched = true;
                    break;
                }
            }

            if (!$surnameMatched) {
                continue;
            }

            $titleWordHits = 0;
            foreach ($sampleWords as $w) {
                if (str_contains($fn['norm'], $w)) {
                    $titleWordHits++;
                }
            }

            if ($titleWordHits >= 2) {
                $count++;
                if (count($snippets) < 3) {
                    $snippets[] = '[FN ' . $fn['id'] . '] ' . mb_substr($fn['raw'], 0, 150, 'UTF-8');
                }
            }
        }

        return ['count' => $count, 'snippets' => $snippets];
    }

    /**
     * Detects citations inside body text that have NO corresponding entry in the bibliography.
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array{raw: string, digits: string, norm: string}> $normBody
     * @param array<int, array{id: string, raw: string, digits: string, norm: string}> $normFootnotes
     * @param array<int, array{count: int, snippets: string[]}> $bodyNumericMap
     * @param array<int, bool> $validNumbers
     * @return array<int, array{citation: string, type: string, snippet: string}>
     */
    private function findOrphanCitations(
        array $references,
        array $normBody,
        array $normFootnotes,
        array $bodyNumericMap,
        array $validNumbers,
        bool $isNumberedStyle
    ): array {
        $orphans = [];
        $seen = [];

        // 1. Orphan numeric citations like [25] when only 15 references exist
        if ($isNumberedStyle && $references !== []) {
            foreach ($bodyNumericMap as $num => $data) {
                if (!isset($validNumbers[$num])) {
                    $key = 'num:' . $num;
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $orphans[] = [
                            'citation' => '[' . $num . ']',
                            'type' => 'numeric_missing',
                            'snippet' => $data['snippets'][0] ?? '',
                        ];
                    }
                }
            }
        }

        // 2. Orphan parenthetical Author-Year citations in body: "(UnknownAuthor, 2020)" or "(مؤلف، 2020)"
        $knownRefIndex = [];
        foreach ($references as $ref) {
            $year = $ref['year'] ?? null;
            if ($year === null) {
                continue;
            }
            foreach (($ref['author_surnames'] ?? []) as $s) {
                $norm = TextNormalizer::normalizeArabicSurname((string) $s);
                if (mb_strlen($norm, 'UTF-8') >= 3) {
                    $knownRefIndex[$year][$norm] = true;
                }
            }
        }

        $nonAuthorWords = [
            'table', 'figure', 'fig', 'see', 'appendix', 'chapter', 'section', 'version',
            'page', 'vol', 'no', 'study', 'source', 'data', 'model', 'since', 'from', 'until',
            'الجدول', 'جدول', 'الشكل', 'شكل', 'انظر', 'ملحق', 'المصدر', 'الفصل', 'المبحث',
            'الباب', 'القسم', 'الصفحة', 'سنة', 'عام', 'تقرير', 'العدد', 'المجلد',
        ];

        $allUnits = array_merge($normBody, $normFootnotes);
        foreach ($allUnits as $unit) {
            if (!preg_match_all('/\(([^()]{4,90})\)/u', $unit['digits'], $parens, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($parens[1] as $match) {
                $inside = trim($match[0]);
                // Split multi-citations inside parentheses separated by semicolons
                $parts = preg_split('/[;\x{061B}]/u', $inside, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($parts as $part) {
                    $part = trim($part);
                    if (!preg_match('/^([\p{L}][\p{L}\'\-\s\.&،,]{2,42}?)[،,\s]+((?:19|20)\d{2})[a-zم]?(?:\s*[,،]\s*(?:pp?|ص)\.?\s*\d[\d\-–]*)?$/u', $part, $cm)) {
                        continue;
                    }

                    $authorChunk = trim($cm[1]);
                    $year = (int) $cm[2];
                    $firstWord = TextNormalizer::normalizeForComparison((string) (preg_split('/[\s,،]+/u', $authorChunk)[0] ?? ''));
                    if (mb_strlen($firstWord, 'UTF-8') < 3 || in_array($firstWord, $nonAuthorWords, true)) {
                        continue;
                    }

                    // Extract main surname candidate
                    $strippedFirst = TextNormalizer::normalizeArabicSurname($firstWord);

                    $matched = false;
                    if (isset($knownRefIndex[$year])) {
                        foreach (array_keys($knownRefIndex[$year]) as $knownSurname) {
                            if ($knownSurname === $strippedFirst || $knownSurname === $firstWord || str_contains($knownSurname, $strippedFirst) || str_contains($strippedFirst, $knownSurname)) {
                                $matched = true;
                                break;
                            }
                        }
                    }

                    // Also check if authorChunk matches any reference even with ±1 year typo
                    if (!$matched) {
                        foreach ([$year - 1, $year + 1] as $nearYear) {
                            if (isset($knownRefIndex[$nearYear][$strippedFirst])) {
                                $matched = true;
                                break;
                            }
                        }
                    }

                    if (!$matched && count($orphans) < 30) {
                        $label = '(' . $authorChunk . ', ' . $year . ')';
                        $key = 'ay:' . $strippedFirst . ':' . $year;
                        if (!isset($seen[$key])) {
                            $seen[$key] = true;
                            $orphans[] = [
                                'citation' => $label,
                                'type' => 'author_year_missing',
                                'snippet' => $this->makeSnippetByOffset($unit['digits'], (int) $match[1], strlen($inside)),
                            ];
                        }
                    }
                }
            }
        }

        return $orphans;
    }

    /**
     * @param array<int, array{source: string, text: string}> $snippets
     */
    private function appendSnippet(array &$snippets, string $text, string $source): void
    {
        $clean = trim($text);
        if ($clean === '' || count($snippets) >= 3) {
            return;
        }
        foreach ($snippets as $existing) {
            if ($existing['text'] === $clean) {
                return;
            }
        }
        $snippets[] = [
            'source' => $source,
            'text' => $clean,
        ];
    }

    private function makeSnippet(string $text, string $needle): string
    {
        $pos = mb_stripos($text, $needle, 0, 'UTF-8');
        if ($pos === false) {
            return mb_substr($text, 0, 150, 'UTF-8');
        }

        $start = max(0, $pos - 60);
        $len = 150;
        $snippet = mb_substr($text, $start, $len, 'UTF-8');
        if ($start > 0) {
            $snippet = '…' . ltrim($snippet);
        }
        if ($start + $len < mb_strlen($text, 'UTF-8')) {
            $snippet = rtrim($snippet) . '…';
        }
        return $snippet;
    }

    private function makeSnippetByOffset(string $text, int $byteOffset, int $byteLength): string
    {
        $prefix = substr($text, 0, $byteOffset);
        $charPos = mb_strlen($prefix, 'UTF-8');
        $charLen = mb_strlen(substr($text, $byteOffset, $byteLength), 'UTF-8');

        $start = max(0, $charPos - 55);
        $totalLen = mb_strlen($text, 'UTF-8');
        $windowLen = min($totalLen - $start, max(120, $charLen + 110));
        $snippet = mb_substr($text, $start, $windowLen, 'UTF-8');

        if ($start > 0) {
            $snippet = '…' . ltrim($snippet);
        }
        if ($start + $windowLen < $totalLen) {
            $snippet = rtrim($snippet) . '…';
        }
        return $snippet;
    }
}
