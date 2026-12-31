<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

class CitationMatcher
{
    private const UNICODE_SUPERSCRIPT_MAP = [
        "\u{2070}" => '0', "\u{00B9}" => '1', "\u{00B2}" => '2', "\u{00B3}" => '3',
        "\u{2074}" => '4', "\u{2075}" => '5', "\u{2076}" => '6', "\u{2077}" => '7',
        "\u{2078}" => '8', "\u{2079}" => '9', "\u{207B}" => '-', "\u{02D1}" => ',',
        "\u{201A}" => ',',
    ];

    private CitationContextAnalyzer $contextAnalyzer;

    public function __construct(?CitationContextAnalyzer $contextAnalyzer = null)
    {
        $this->contextAnalyzer = $contextAnalyzer ?? new CitationContextAnalyzer();
    }

    /**
     * Cross-checks every bibliography reference against body paragraphs and Word/LaTeX
     * footnotes/endnotes, detects orphan in-text citations, and produces Advanced
     * Citation Context Intelligence (sentence/paragraph extraction, scientific claims,
     * topical relevance vs. evidence, unsupported claims, and concentration metrics).
     *
     * @param array<int, array<string, mixed>> $references
     * @param string[] $bodyParagraphs
     * @param array<int, array{id: string, type: string, text: string}> $footnotes
     * @param array<string, mixed> $options
     * @return array{
     *     references: array<int, array<string, mixed>>,
     *     orphan_citations: array<int, array{citation: string, type: string, snippet: string, occurrence_id?: string}>,
     *     context_intelligence: array<string, mixed>
     * }
     */
    public function match(
        array $references,
        array $bodyParagraphs,
        array $footnotes,
        bool $isNumberedStyle,
        array $options = []
    ): array {
        $bodyParagraphItems = is_array($options['body_paragraph_items'] ?? null) ? $options['body_paragraph_items'] : [];

        // Build structured body units with sentence segmentation & optional DOCX note/superscript metadata
        $bodyUnits = [];
        $noteAnchorLookup = [];
        foreach ($bodyParagraphs as $pIdx => $pText) {
            $item = $bodyParagraphItems[$pIdx] ?? [];
            $raw = (string) $pText;
            $sentences = $this->contextAnalyzer->splitSentences($raw);
            $noteAnchors = is_array($item['note_anchors'] ?? null) ? $item['note_anchors'] : [];
            $superCitations = is_array($item['superscript_citations'] ?? null) ? $item['superscript_citations'] : [];

            foreach ($noteAnchors as $anchor) {
                $aType = (string) ($anchor['type'] ?? 'footnote');
                $aId = (string) ($anchor['id'] ?? '');
                if ($aId === '') {
                    continue;
                }
                $aOffset = (int) ($anchor['char_offset'] ?? 0);
                $matchedSent = $this->findSentenceByCharOffset($sentences, $aOffset);
                $noteAnchorLookup[$aType . ':' . $aId] = [
                    'paragraph_index' => $pIdx,
                    'paragraph_text' => $raw,
                    'sentence_index' => $matchedSent['index'],
                    'sentence_text' => $matchedSent['text'],
                ];
            }

            $bodyUnits[] = [
                'index' => $pIdx,
                'location' => 'body',
                'raw' => $raw,
                'digits' => TextNormalizer::normalizeDigits($raw),
                'norm' => TextNormalizer::normalizeForComparison($raw),
                'sentences' => $sentences,
                'note_anchors' => $noteAnchors,
                'superscript_citations' => $superCitations,
            ];
        }

        // Build structured footnote/endnote units preserving note type ('footnote' vs 'endnote')
        $noteUnits = [];
        foreach ($footnotes as $nIdx => $fn) {
            $noteType = strtolower((string) ($fn['type'] ?? 'footnote')) === 'endnote' ? 'endnote' : 'footnote';
            $noteId = (string) ($fn['id'] ?? ($nIdx + 1));
            $raw = (string) ($fn['text'] ?? '');
            $sentences = $this->contextAnalyzer->splitSentences($raw);
            $anchor = $noteAnchorLookup[$noteType . ':' . $noteId] ?? null;

            $noteUnits[] = [
                'index' => $nIdx,
                'id' => $noteId,
                'type' => $noteType,
                'location' => $noteType,
                'raw' => $raw,
                'digits' => TextNormalizer::normalizeDigits($raw),
                'norm' => TextNormalizer::normalizeForComparison($raw),
                'sentences' => $sentences,
                'anchor' => $anchor,
            ];
        }

        // Index bibliography references by array index, explicit/effective number, and author-year
        $refIndexByNumber = [];
        $refMeta = [];
        foreach ($references as $arrIdx => $ref) {
            $idx = (int) ($ref['index'] ?? ($arrIdx + 1));
            $effNum = (int) ($ref['explicit_number'] ?? $idx);
            $refIndexByNumber[$effNum][] = $arrIdx;

            $surnames = [];
            foreach ((array) ($ref['author_surnames'] ?? []) as $s) {
                $norm = TextNormalizer::normalizeForComparison((string) $s);
                if (mb_strlen($norm, 'UTF-8') >= 3) {
                    $surnames[] = $norm;
                    $stripped = TextNormalizer::normalizeArabicSurname($norm);
                    if (mb_strlen($stripped, 'UTF-8') >= 3 && $stripped !== $norm) {
                        $surnames[] = $stripped;
                    }
                }
            }

            $titleWords = array_values(array_filter(
                explode(' ', TextNormalizer::normalizeForComparison((string) ($ref['title'] ?? ''))),
                static fn(string $w): bool => mb_strlen($w, 'UTF-8') >= 4
            ));

            $refMeta[$arrIdx] = [
                'index' => $idx,
                'number' => $effNum,
                'explicit_number' => $ref['explicit_number'] ?? null,
                'year' => isset($ref['year']) && is_numeric($ref['year']) ? (int) $ref['year'] : null,
                'surnames' => array_values(array_unique($surnames)),
                'title_sample_words' => array_slice($titleWords, 0, 5),
                'doi' => !empty($ref['doi']) ? strtolower((string) $ref['doi']) : null,
            ];
        }

        $occurrences = [];
        $occCounter = 0;
        $orphans = [];
        $orphanSeen = [];

        // Per-reference accumulation
        $refStats = [];
        foreach ($references as $arrIdx => $ref) {
            $refStats[$arrIdx] = [
                'body_hits' => 0,
                'note_hits' => 0,
                'methods' => [],
                'formats' => [],
                'snippets' => [],
                'occurrence_ids' => [],
            ];
        }

        $recordOccurrence = function (
            array $targetArrIdxs,
            string $marker,
            string $format,
            string $location,
            int $pIndex,
            int $sIndex,
            string $sentenceText,
            string $paragraphText,
            string $snippet,
            string $methodKey,
            ?array $noteMeta = null,
            bool $isOrphan = false
        ) use (&$occurrences, &$occCounter, &$refStats, $references): string {
            $occCounter++;
            $occId = 'occ_' . $occCounter;

            $targetIndices = [];
            $targetNumbers = [];
            foreach ($targetArrIdxs as $arrIdx) {
                if (!isset($references[$arrIdx])) {
                    continue;
                }
                $rIdx = (int) ($references[$arrIdx]['index'] ?? ($arrIdx + 1));
                $rNum = $references[$arrIdx]['explicit_number'] ?? $rIdx;
                $targetIndices[] = $rIdx;
                $targetNumbers[] = $rNum;

                if ($location === 'body') {
                    $refStats[$arrIdx]['body_hits']++;
                } else {
                    $refStats[$arrIdx]['note_hits']++;
                }
                $refStats[$arrIdx]['methods'][] = $methodKey;
                $refStats[$arrIdx]['formats'][] = $format;
                $refStats[$arrIdx]['occurrence_ids'][] = $occId;
                $this->appendSnippet(
                    $refStats[$arrIdx]['snippets'],
                    $snippet,
                    $location === 'body' ? 'body' : 'footnote'
                );
            }

            $occ = [
                'occurrence_id' => $occId,
                'citation_marker' => $marker,
                'citation_format' => $format,
                'location' => $location,
                'paragraph_index' => $pIndex,
                'sentence_index' => $sIndex,
                'sentence_text' => $sentenceText,
                'paragraph_text' => $paragraphText,
                'target_reference_indices' => array_values(array_unique($targetIndices)),
                'target_reference_numbers' => array_values(array_unique($targetNumbers)),
                'is_orphan' => $isOrphan,
            ];

            if ($noteMeta !== null) {
                $occ['note_id'] = $noteMeta['id'];
                $occ['note_type'] = $noteMeta['type'];
                $occ['note_text'] = $noteMeta['note_text'];
                if ($noteMeta['anchor'] !== null) {
                    $occ['anchor_paragraph_index'] = $noteMeta['anchor']['paragraph_index'];
                    $occ['anchor_sentence_index'] = $noteMeta['anchor']['sentence_index'];
                }
            }

            $occurrences[] = $occ;
            return $occId;
        };

        // 1. Scan body paragraphs for numeric, superscript, parenthetical numeric, author-year, and DOI citations
        $this->scanUnitsForCitations(
            $bodyUnits,
            $references,
            $refMeta,
            $refIndexByNumber,
            $isNumberedStyle,
            $recordOccurrence,
            $orphans,
            $orphanSeen
        );

        // 2. Scan footnotes & endnotes (numeric, author-year, author+title, and sequential Ibid./المصدر نفسه)
        $this->scanNotesForCitations(
            $noteUnits,
            $references,
            $refMeta,
            $refIndexByNumber,
            $isNumberedStyle,
            $recordOccurrence,
            $orphans,
            $orphanSeen
        );

        // 3. Finalize per-reference citation fields
        foreach ($references as $arrIdx => &$ref) {
            $st = $refStats[$arrIdx];
            $bodyHits = $st['body_hits'];
            $noteHits = $st['note_hits'];
            $totalHits = $bodyHits + $noteHits;

            $citedIn = 'none';
            if ($bodyHits > 0 && $noteHits > 0) {
                $citedIn = 'both';
            } elseif ($bodyHits > 0) {
                $citedIn = 'body';
            } elseif ($noteHits > 0) {
                $citedIn = 'footnotes';
            }

            $ref['is_cited'] = $totalHits > 0;
            $ref['citation_count'] = $totalHits;
            $ref['cited_in'] = $citedIn;
            $ref['citation_methods'] = array_values(array_unique($st['methods']));
            $ref['citation_formats'] = array_values(array_unique($st['formats']));
            $ref['citation_occurrence_ids'] = $st['occurrence_ids'];
            $ref['citation_snippets'] = array_slice($st['snippets'], 0, 3);
        }
        unset($ref);

        // 4. Run Advanced Citation Context Intelligence
        $contextIntelligence = $this->contextAnalyzer->analyze(
            $references,
            $occurrences,
            $bodyUnits,
            $noteUnits,
            $options
        );

        // 5. Attach per-reference topical relevance summary
        $refTopicSummaries = $this->contextAnalyzer->summarizeByReference(
            $references,
            $contextIntelligence['occurrences'] ?? []
        );
        foreach ($references as &$ref) {
            $rIdx = (int) ($ref['index'] ?? 0);
            $ref['topical_relevance_summary'] = $refTopicSummaries[$rIdx] ?? [
                'status' => !empty($ref['is_cited']) ? 'insufficient_metadata' : 'not_cited',
                'avg_score' => 0.0,
                'unrelated_occurrences' => 0,
            ];
        }
        unset($ref);

        return [
            'references' => $references,
            'orphan_citations' => $orphans,
            'context_intelligence' => $contextIntelligence,
        ];
    }

    /**
     * Scans body units for numeric, superscript, parenthetical numeric, author-year, and DOI mentions.
     *
     * @param array<int, array<string, mixed>> $units
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $refMeta
     * @param array<int, int[]> $refIndexByNumber
     * @param array<int, array{citation: string, type: string, snippet: string, occurrence_id?: string}> $orphans
     * @param array<string, bool> $orphanSeen
     */
    private function scanUnitsForCitations(
        array $units,
        array $references,
        array $refMeta,
        array $refIndexByNumber,
        bool $isNumberedStyle,
        callable $recordOccurrence,
        array &$orphans,
        array &$orphanSeen
    ): void {
        $knownRefIndex = $this->buildKnownAuthorYearIndex($references);

        foreach ($units as $unit) {
            $pIdx = (int) $unit['index'];
            $raw = (string) $unit['raw'];
            $digits = (string) $unit['digits'];
            $sentences = $unit['sentences'];
            $superPool = is_array($unit['superscript_citations'] ?? null) ? $unit['superscript_citations'] : [];
            $superRemaining = array_count_values($superPool);
            $matchedRefIndicesInUnit = [];

            // A. Square bracket citations [1], [1-3], [١، ٢] (including normalized Word superscripts)
            if (preg_match_all('/\[\s*(\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*)\s*\]/u', $digits, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $i => $fullMatch) {
                    $expr = trim((string) $matches[1][$i][0]);
                    $byteOffset = (int) $fullMatch[1];
                    $nums = $this->expandNumericList($expr);
                    if ($nums === []) {
                        continue;
                    }

                    $isSuperscript = isset($superRemaining[$expr]) && $superRemaining[$expr] > 0;
                    if ($isSuperscript) {
                        $superRemaining[$expr]--;
                    }
                    $format = $isSuperscript ? 'superscript' : 'numeric';
                    $sent = $this->findSentenceByByteOffset($digits, $sentences, $byteOffset);
                    $snip = $this->makeSnippetByOffset($digits, $byteOffset, strlen((string) $fullMatch[0]));

                    $matchedArrIdxs = [];
                    $missingNums = [];
                    foreach ($nums as $n) {
                        $hasRef = false;
                        foreach (($refIndexByNumber[$n] ?? []) as $arrIdx) {
                            if ($isNumberedStyle || $refMeta[$arrIdx]['explicit_number'] !== null) {
                                $matchedArrIdxs[] = $arrIdx;
                                $matchedRefIndicesInUnit[$arrIdx] = true;
                                $hasRef = true;
                            }
                        }
                        if (!$hasRef && $isNumberedStyle && $references !== []) {
                            $missingNums[] = $n;
                        }
                    }

                    if ($matchedArrIdxs !== []) {
                        $recordOccurrence(
                            $matchedArrIdxs,
                            trim((string) $fullMatch[0]),
                            $format,
                            'body',
                            $pIdx,
                            $sent['index'],
                            $sent['text'],
                            $raw,
                            $snip,
                            'numeric',
                            null,
                            false
                        );
                    }

                    foreach ($missingNums as $mn) {
                        $key = 'num:' . $mn;
                        if (!isset($orphanSeen[$key])) {
                            $orphanSeen[$key] = true;
                            $occId = $recordOccurrence(
                                [],
                                '[' . $mn . ']',
                                $format,
                                'body',
                                $pIdx,
                                $sent['index'],
                                $sent['text'],
                                $raw,
                                $snip,
                                'numeric',
                                null,
                                true
                            );
                            $orphans[] = [
                                'citation' => '[' . $mn . ']',
                                'type' => 'numeric_missing',
                                'snippet' => $snip,
                                'occurrence_id' => $occId,
                            ];
                        }
                    }
                }
            }

            // B. Unicode superscript citations directly in text (e.g. "method¹,²" or "study¹⁻³")
            if (preg_match_all('/([\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}]+(?:\s*[\x{207B}\-\x{02D1}\x{201A},]\s*[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}]+)*)/u', $raw, $uMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($uMatches[1] as $um) {
                    $rawMarker = (string) $um[0];
                    $byteOffset = (int) $um[1];
                    $converted = strtr($rawMarker, self::UNICODE_SUPERSCRIPT_MAP);
                    $nums = $this->expandNumericList($converted);
                    if ($nums === []) {
                        continue;
                    }
                    $matchedArrIdxs = [];
                    foreach ($nums as $n) {
                        foreach (($refIndexByNumber[$n] ?? []) as $arrIdx) {
                            if ($isNumberedStyle || $refMeta[$arrIdx]['explicit_number'] !== null) {
                                $matchedArrIdxs[] = $arrIdx;
                                $matchedRefIndicesInUnit[$arrIdx] = true;
                            }
                        }
                    }
                    if ($matchedArrIdxs !== []) {
                        $sent = $this->findSentenceByByteOffset($raw, $sentences, $byteOffset);
                        $snip = $this->makeSnippetByOffset($raw, $byteOffset, strlen($rawMarker));
                        $recordOccurrence(
                            $matchedArrIdxs,
                            $rawMarker,
                            'superscript',
                            'body',
                            $pIdx,
                            $sent['index'],
                            $sent['text'],
                            $raw,
                            $snip,
                            'numeric',
                            null,
                            false
                        );
                    }
                }
            }

            // C. Parenthetical numeric citations (1), (1-3), (1, 2) when bibliography is numbered
            if ($isNumberedStyle && preg_match_all('/\(\s*(\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*)\s*\)/u', $digits, $pMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($pMatches[0] as $i => $fullMatch) {
                    $byteOffset = (int) $fullMatch[1];
                    $prefix = mb_substr(substr($digits, 0, $byteOffset), -28, null, 'UTF-8');
                    // Skip Table (1), Figure (1), Equation (1), جدول (1), شكل (1), معادلة (1)
                    if (preg_match('/(?:Table|Tab\.|Figure|Fig\.|Equation|Eq\.|Appendix|Algorithm|الجدول|جدول|الشكل|شكل|الصورة|صورة|المعادلة|معادلة|الملحق|ملحق|الخوارزمية)\s*$/iu', $prefix)) {
                        continue;
                    }

                    $expr = trim((string) $pMatches[1][$i][0]);
                    $nums = $this->expandNumericList($expr);
                    if ($nums === []) {
                        continue;
                    }
                    $validBounds = true;
                    foreach ($nums as $n) {
                        if ($n < 1 || $n > 400 || ($n >= 1900 && $n <= 2100)) {
                            $validBounds = false;
                            break;
                        }
                    }
                    if (!$validBounds) {
                        continue;
                    }

                    $sent = $this->findSentenceByByteOffset($digits, $sentences, $byteOffset);
                    $snip = $this->makeSnippetByOffset($digits, $byteOffset, strlen((string) $fullMatch[0]));

                    $matchedArrIdxs = [];
                    $missingNums = [];
                    foreach ($nums as $n) {
                        if (!empty($refIndexByNumber[$n])) {
                            foreach ($refIndexByNumber[$n] as $arrIdx) {
                                $matchedArrIdxs[] = $arrIdx;
                                $matchedRefIndicesInUnit[$arrIdx] = true;
                            }
                        } elseif ($references !== []) {
                            $missingNums[] = $n;
                        }
                    }

                    if ($matchedArrIdxs !== []) {
                        $recordOccurrence(
                            $matchedArrIdxs,
                            trim((string) $fullMatch[0]),
                            'numeric',
                            'body',
                            $pIdx,
                            $sent['index'],
                            $sent['text'],
                            $raw,
                            $snip,
                            'numeric',
                            null,
                            false
                        );
                    }

                    foreach ($missingNums as $mn) {
                        $key = 'num:' . $mn;
                        if (!isset($orphanSeen[$key])) {
                            $orphanSeen[$key] = true;
                            $occId = $recordOccurrence(
                                [],
                                '(' . $mn . ')',
                                'numeric',
                                'body',
                                $pIdx,
                                $sent['index'],
                                $sent['text'],
                                $raw,
                                $snip,
                                'numeric',
                                null,
                                true
                            );
                            $orphans[] = [
                                'citation' => '(' . $mn . ')',
                                'type' => 'numeric_missing',
                                'snippet' => $snip,
                                'occurrence_id' => $occId,
                            ];
                        }
                    }
                }
            }

            // D. Author-Year citations in body (parenthetical & narrative) + orphan author-year detection
            $this->scanUnitAuthorYearAndOrphans(
                $unit,
                'body',
                $references,
                $refMeta,
                $knownRefIndex,
                $recordOccurrence,
                $orphans,
                $orphanSeen,
                $matchedRefIndicesInUnit,
                null
            );

            // E. Fallback DOI mention in body
            foreach ($refMeta as $arrIdx => $meta) {
                if (isset($matchedRefIndicesInUnit[$arrIdx]) || $meta['doi'] === null) {
                    continue;
                }
                $doiPos = stripos($digits, $meta['doi']);
                if ($doiPos !== false) {
                    $sent = $this->findSentenceByByteOffset($digits, $sentences, $doiPos);
                    $snip = $this->makeSnippet($raw, $meta['doi']);
                    $recordOccurrence(
                        [$arrIdx],
                        $meta['doi'],
                        'doi_mention',
                        'body',
                        $pIdx,
                        $sent['index'],
                        $sent['text'],
                        $raw,
                        $snip,
                        'doi_mention',
                        null,
                        false
                    );
                }
            }
        }
    }

    /**
     * Scans footnotes and endnotes for numeric, author-year, author+title, and sequential Ibid./المصدر نفسه citations.
     *
     * @param array<int, array<string, mixed>> $noteUnits
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $refMeta
     * @param array<int, int[]> $refIndexByNumber
     * @param array<int, array{citation: string, type: string, snippet: string, occurrence_id?: string}> $orphans
     * @param array<string, bool> $orphanSeen
     */
    private function scanNotesForCitations(
        array $noteUnits,
        array $references,
        array $refMeta,
        array $refIndexByNumber,
        bool $isNumberedStyle,
        callable $recordOccurrence,
        array &$orphans,
        array &$orphanSeen
    ): void {
        if ($noteUnits === [] || $references === []) {
            return;
        }

        $knownRefIndex = $this->buildKnownAuthorYearIndex($references);
        $ibidPattern = '/(?:المصدر\s+نفسه|المرجع\s+نفسه|نفس\s+المصدر|نفس\s+المرجع|المصدر\s+السابق|المرجع\s+السابق|\bibid\.?\b|\bop\.?\s*cit\.?\b)/iu';
        $lastMatchedRefIdxs = [];

        foreach ($noteUnits as $note) {
            $noteType = (string) $note['type']; // 'footnote' or 'endnote'
            $noteId = (string) $note['id'];
            $nIdx = (int) $note['index'];
            $raw = (string) $note['raw'];
            $digits = (string) $note['digits'];
            $norm = (string) $note['norm'];
            $anchor = $note['anchor'];
            $sentences = $note['sentences'];

            $primarySentence = $anchor !== null ? (string) $anchor['sentence_text'] : ($sentences[0]['text'] ?? $raw);
            $primaryParagraph = $anchor !== null ? (string) $anchor['paragraph_text'] : $raw;
            $noteMeta = [
                'id' => $noteId,
                'type' => $noteType,
                'note_text' => $raw,
                'anchor' => $anchor,
            ];

            $explicitMatches = [];
            $prefixTag = ($noteType === 'endnote' ? '[EN ' : '[FN ') . $noteId . '] ';
            $noteSnippet = $prefixTag . mb_substr($raw, 0, 150, 'UTF-8');

            // 1. Numeric citations inside footnote/endnote
            if (preg_match_all('/[\[\(]\s*(\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*)\s*[\]\)]/u', $digits, $nm, PREG_OFFSET_CAPTURE)) {
                foreach ($nm[0] as $i => $fm) {
                    $nums = $this->expandNumericList((string) $nm[1][$i][0]);
                    $arrIdxs = [];
                    foreach ($nums as $n) {
                        if ($n >= 1900 && $n <= 2100) {
                            continue;
                        }
                        foreach (($refIndexByNumber[$n] ?? []) as $arrIdx) {
                            if ($isNumberedStyle || $refMeta[$arrIdx]['explicit_number'] !== null) {
                                $arrIdxs[] = $arrIdx;
                                $explicitMatches[$arrIdx] = true;
                            }
                        }
                    }
                    if ($arrIdxs !== []) {
                        $recordOccurrence(
                            $arrIdxs,
                            trim((string) $fm[0]),
                            $noteType,
                            $noteType,
                            $nIdx,
                            0,
                            $primarySentence,
                            $primaryParagraph,
                            $noteSnippet,
                            'numeric_footnote',
                            $noteMeta,
                            false
                        );
                    }
                }
            }

            // 2. Author-Year inside footnote/endnote
            $matchedAy = [];
            $this->scanUnitAuthorYearAndOrphans(
                $note,
                $noteType,
                $references,
                $refMeta,
                $knownRefIndex,
                function (
                    array $targetArrIdxs,
                    string $marker,
                    string $format,
                    string $loc,
                    int $pI,
                    int $sI,
                    string $sText,
                    string $pText,
                    string $snip,
                    string $methodKey
                ) use ($recordOccurrence, $noteType, $nIdx, $primarySentence, $primaryParagraph, $noteSnippet, $noteMeta, &$explicitMatches): string {
                    foreach ($targetArrIdxs as $ai) {
                        $explicitMatches[$ai] = true;
                    }
                    return $recordOccurrence(
                        $targetArrIdxs,
                        $marker,
                        $noteType,
                        $noteType,
                        $nIdx,
                        0,
                        $primarySentence,
                        $primaryParagraph,
                        $noteSnippet,
                        'author_year_footnote',
                        $noteMeta,
                        false
                    );
                },
                $orphans,
                $orphanSeen,
                $matchedAy,
                $noteMeta
            );

            // 3. Humanities/Arabic Author + distinctive Title words inside footnote/endnote
            if ($explicitMatches === []) {
                $titleMatchedIdxs = [];
                foreach ($refMeta as $arrIdx => $meta) {
                    if ($meta['surnames'] === [] || count($meta['title_sample_words']) < 2) {
                        continue;
                    }
                    $surnameMatched = false;
                    foreach ($meta['surnames'] as $s) {
                        if (str_contains($norm, $s)) {
                            $surnameMatched = true;
                            break;
                        }
                    }
                    if (!$surnameMatched) {
                        continue;
                    }
                    $titleHits = 0;
                    foreach ($meta['title_sample_words'] as $tw) {
                        if (str_contains($norm, $tw)) {
                            $titleHits++;
                        }
                    }
                    if ($titleHits >= 2) {
                        $titleMatchedIdxs[] = $arrIdx;
                        $explicitMatches[$arrIdx] = true;
                    }
                }
                if ($titleMatchedIdxs !== []) {
                    $recordOccurrence(
                        $titleMatchedIdxs,
                        trim($prefixTag),
                        $noteType,
                        $noteType,
                        $nIdx,
                        0,
                        $primarySentence,
                        $primaryParagraph,
                        $noteSnippet,
                        'footnote_title',
                        $noteMeta,
                        false
                    );
                }
            }

            if ($explicitMatches !== []) {
                $lastMatchedRefIdxs = array_keys($explicitMatches);
                continue;
            }

            // 4. Sequential Ibid. / Op. cit. / المصدر نفسه
            if ($lastMatchedRefIdxs !== [] && preg_match($ibidPattern, $digits, $im)) {
                $recordOccurrence(
                    $lastMatchedRefIdxs,
                    trim((string) $im[0]),
                    $noteType . '_ibid',
                    $noteType,
                    $nIdx,
                    0,
                    $primarySentence,
                    $primaryParagraph,
                    $noteSnippet,
                    'footnote_ibid',
                    $noteMeta,
                    false
                );
            }
        }
    }

    /**
     * Extracts Author-Year citations (both parenthetical & narrative) and flags missing author-year orphans.
     *
     * @param array<string, mixed> $unit
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $refMeta
     * @param array<int, array<string, bool>> $knownRefIndex
     * @param array<int, array{citation: string, type: string, snippet: string, occurrence_id?: string}> $orphans
     * @param array<string, bool> $orphanSeen
     * @param array<int, bool> $matchedRefIndicesInUnit
     */
    private function scanUnitAuthorYearAndOrphans(
        array $unit,
        string $location,
        array $references,
        array $refMeta,
        array $knownRefIndex,
        callable $recordOccurrence,
        array &$orphans,
        array &$orphanSeen,
        array &$matchedRefIndicesInUnit,
        ?array $noteMeta
    ): void {
        $raw = (string) $unit['raw'];
        $digits = (string) $unit['digits'];
        $pIdx = (int) $unit['index'];
        $sentences = $unit['sentences'];
        $methodKey = $location === 'body' ? 'author_year' : 'author_year_footnote';

        $nonAuthorWords = [
            'table', 'figure', 'fig', 'see', 'appendix', 'chapter', 'section', 'version',
            'page', 'vol', 'no', 'study', 'source', 'data', 'model', 'since', 'from', 'until',
            'الجدول', 'جدول', 'الشكل', 'شكل', 'انظر', 'ملحق', 'المصدر', 'الفصل', 'المبحث',
            'الباب', 'القسم', 'الصفحة', 'سنة', 'عام', 'تقرير', 'العدد', 'المجلد',
        ];

        $handledParentheticalRanges = [];

        // 1. Parenthetical Author-Year: (Smith, 2020; Jones, 2021) or (الجبوري، 2023)
        if (preg_match_all('/\(([^()]{4,140})\)/u', $digits, $parens, PREG_OFFSET_CAPTURE)) {
            foreach ($parens[0] as $i => $fullMatch) {
                $inside = trim((string) $parens[1][$i][0]);
                $byteOffset = (int) $fullMatch[1];
                if (!preg_match('/(?:19|20)\d{2}/', $inside)) {
                    continue;
                }

                $parts = preg_split('/[;\x{061B}]/u', $inside, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $parenMatchedArrIdxs = [];
                $foundAuthorYearPart = false;

                foreach ($parts as $part) {
                    $part = trim($part);
                    if (!preg_match('/^([\p{L}][\p{L}\'\-\s\.&،,]{2,48}?)[،,\s]+((?:19|20)\d{2})[a-zم]?(?:\s*[,،]\s*(?:pp?|ص)\.?\s*\d[\d\-–]*)?$/u', $part, $cm)) {
                        continue;
                    }
                    $foundAuthorYearPart = true;
                    $authorChunk = trim($cm[1]);
                    $year = (int) $cm[2];
                    $normChunk = TextNormalizer::normalizeForComparison($authorChunk);
                    $firstWord = (string) (preg_split('/[\s,،]+/u', $normChunk)[0] ?? '');

                    if (mb_strlen($firstWord, 'UTF-8') < 3 || in_array($firstWord, $nonAuthorWords, true)) {
                        continue;
                    }

                    $partMatches = $this->findRefsMatchingAuthorYearChunk($normChunk, $year, $refMeta);
                    if ($partMatches !== []) {
                        foreach ($partMatches as $ai) {
                            $parenMatchedArrIdxs[] = $ai;
                            $matchedRefIndicesInUnit[$ai] = true;
                        }
                    } else {
                        $strippedFirst = TextNormalizer::normalizeArabicSurname($firstWord);
                        $knownNear = false;
                        foreach ([$year - 1, $year, $year + 1] as $yr) {
                            if (!isset($knownRefIndex[$yr])) {
                                continue;
                            }
                            foreach (array_keys($knownRefIndex[$yr]) as $ks) {
                                if ($ks === $strippedFirst || $ks === $firstWord || str_contains($ks, $strippedFirst) || str_contains($strippedFirst, $ks)) {
                                    $knownNear = true;
                                    break 2;
                                }
                            }
                        }

                        if (!$knownNear && count($orphans) < 30) {
                            $label = '(' . $authorChunk . ', ' . $year . ')';
                            $key = 'ay:' . $strippedFirst . ':' . $year;
                            if (!isset($orphanSeen[$key])) {
                                $orphanSeen[$key] = true;
                                $sent = $this->findSentenceByByteOffset($digits, $sentences, $byteOffset);
                                $snip = $this->makeSnippetByOffset($digits, (int) $parens[1][$i][1], strlen($inside));
                                $occId = $recordOccurrence(
                                    [],
                                    $label,
                                    $location === 'body' ? 'author_year' : $location,
                                    $location,
                                    $pIdx,
                                    $sent['index'],
                                    $sent['text'],
                                    $raw,
                                    $snip,
                                    $methodKey,
                                    $noteMeta,
                                    true
                                );
                                $orphans[] = [
                                    'citation' => $label,
                                    'type' => 'author_year_missing',
                                    'snippet' => $snip,
                                    'occurrence_id' => $occId,
                                ];
                            }
                        }
                    }
                }

                if ($foundAuthorYearPart && $parenMatchedArrIdxs !== []) {
                    $handledParentheticalRanges[] = [$byteOffset, $byteOffset + strlen((string) $fullMatch[0])];
                    $sent = $this->findSentenceByByteOffset($digits, $sentences, $byteOffset);
                    $snip = $this->makeSnippetByOffset($digits, $byteOffset, strlen((string) $fullMatch[0]));
                    $recordOccurrence(
                        array_values(array_unique($parenMatchedArrIdxs)),
                        trim((string) $fullMatch[0]),
                        $location === 'body' ? 'author_year' : $location,
                        $location,
                        $pIdx,
                        $sent['index'],
                        $sent['text'],
                        $raw,
                        $snip,
                        $methodKey,
                        $noteMeta,
                        false
                    );
                }
            }
        }

        // 2. Narrative Author-Year: e.g. "Smith (2022) showed..." or "أشار الجبوري (2023)"
        foreach ($refMeta as $arrIdx => $meta) {
            if ($meta['year'] === null || $meta['surnames'] === []) {
                continue;
            }
            $yearStr = (string) $meta['year'];
            if (!str_contains($digits, $yearStr)) {
                continue;
            }

            foreach ($meta['surnames'] as $surname) {
                $escaped = preg_quote($surname, '/');
                $pattern = '/(?:^|[\s\(،,;])((?:وال|بال|كال|لل|ال|و|ل|ب)?' . $escaped . '[^()\n]{0,45}?\(\s*' . $yearStr . '[a-zم]?(?:\s*[,،]\s*(?:pp?|ص)\.?\s*\d[\d\-–]*)?\s*\))/u';
                if (preg_match_all($pattern, (string) $unit['norm'], $nm, PREG_OFFSET_CAPTURE)) {
                    foreach ($nm[1] as $match) {
                        $markerText = trim((string) $match[0]);
                        // Find approximate offset in digits string by year
                        $yearOffset = stripos($digits, $yearStr);
                        $byteOff = $yearOffset !== false ? $yearOffset : 0;

                        // Skip if this year was already captured inside a handled parenthetical citation
                        $insideHandled = false;
                        foreach ($handledParentheticalRanges as [$start, $end]) {
                            if ($byteOff >= $start && $byteOff <= $end) {
                                $insideHandled = true;
                                break;
                            }
                        }
                        if ($insideHandled) {
                            continue;
                        }

                        $sent = $this->findSentenceByByteOffset($digits, $sentences, $byteOff);
                        $snip = $this->makeSnippet($raw, $yearStr);
                        $matchedRefIndicesInUnit[$arrIdx] = true;
                        $recordOccurrence(
                            [$arrIdx],
                            $markerText,
                            $location === 'body' ? 'author_year' : $location,
                            $location,
                            $pIdx,
                            $sent['index'],
                            $sent['text'],
                            $raw,
                            $snip,
                            $methodKey,
                            $noteMeta,
                            false
                        );
                    }
                    break;
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $refMeta
     * @return int[]
     */
    private function findRefsMatchingAuthorYearChunk(string $normChunk, int $year, array $refMeta): array
    {
        $matched = [];
        $paddedChunk = ' ' . $normChunk . ' ';
        $chunkTokens = preg_split('/\s+/u', $normChunk, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $strippedTokens = array_map(
            static fn(string $t): string => TextNormalizer::normalizeArabicSurname($t),
            $chunkTokens
        );

        foreach ($refMeta as $arrIdx => $meta) {
            if ($meta['year'] !== $year || $meta['surnames'] === []) {
                continue;
            }
            foreach ($meta['surnames'] as $surname) {
                $sNorm = TextNormalizer::normalizeArabicSurname($surname);
                if (
                    str_contains($paddedChunk, ' ' . $surname . ' ')
                    || ($sNorm !== '' && in_array($sNorm, $strippedTokens, true))
                    || ($sNorm !== '' && str_contains($normChunk, $sNorm))
                ) {
                    $matched[] = $arrIdx;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * @param array<int, array<string, mixed>> $references
     * @return array<int, array<string, bool>>
     */
    private function buildKnownAuthorYearIndex(array $references): array
    {
        $knownRefIndex = [];
        foreach ($references as $ref) {
            $year = $ref['year'] ?? null;
            if ($year === null) {
                continue;
            }
            foreach (($ref['author_surnames'] ?? []) as $s) {
                $norm = TextNormalizer::normalizeArabicSurname((string) $s);
                if (mb_strlen($norm, 'UTF-8') >= 3) {
                    $knownRefIndex[(int) $year][$norm] = true;
                }
            }
        }
        return $knownRefIndex;
    }

    /**
     * @param array<int, array{index: int, text: string, start: int, end: int}> $sentences
     * @return array{index: int, text: string}
     */
    private function findSentenceByByteOffset(string $text, array $sentences, int $byteOffset): array
    {
        if ($sentences === []) {
            return ['index' => 0, 'text' => $text];
        }
        $prefix = substr($text, 0, max(0, $byteOffset));
        $charOffset = mb_strlen($prefix, 'UTF-8');
        return $this->findSentenceByCharOffset($sentences, $charOffset);
    }

    /**
     * @param array<int, array{index: int, text: string, start: int, end: int}> $sentences
     * @return array{index: int, text: string}
     */
    private function findSentenceByCharOffset(array $sentences, int $charOffset): array
    {
        if ($sentences === []) {
            return ['index' => 0, 'text' => ''];
        }
        foreach ($sentences as $sent) {
            if ($charOffset >= $sent['start'] && $charOffset <= $sent['end'] + 4) {
                return ['index' => (int) $sent['index'], 'text' => (string) $sent['text']];
            }
        }
        // Nearest preceding sentence fallback
        $best = $sentences[0];
        foreach ($sentences as $sent) {
            if ($sent['start'] <= $charOffset) {
                $best = $sent;
            }
        }
        return ['index' => (int) $best['index'], 'text' => (string) $best['text']];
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
