<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\Modules\ProviderAdapterInterface;
use APP\plugins\generic\referenceChecker\services\Modules\ProviderAdapterRegistry;

class AcademicVerifier
{
    /** @var array<string, mixed> */
    private array $options;

    /** @var ?callable */
    private $cacheGet;

    /** @var ?callable */
    private $cacheSet;

    /** @var ?callable */
    private $httpBatchTransport;

    /** Enforces TLS peer/host certificate verification on all outbound API & URL requests. */
    private bool $verifySsl = true;

    /** Shared DNS/TLS/connect pool handle persisted across Stage A, B1, and B2. */
    private ?\CurlShareHandle $curlShare = null;

    /** @var array<string, int> Per-host 429 counts. */
    private array $hostRateLimits = [];

    /** @var array<string, int> Per-host consecutive network/5xx failure counts. */
    private array $hostFailures = [];

    /** @var array<string, bool> Per-host circuit breaker tripped state. */
    private array $hostTripped = [];

    /** @var array<string, float> Last request timestamp per host for polite rate limiting. */
    private array $hostLastRequestAt = [];

    private ReferenceIntelligenceEngine $intelligence;

    private ?ProviderAdapterRegistry $providerRegistry = null;

    /** @var array<string, float> */
    private array $customProviderWeights = [];

    /** @var string[] Hosts treated as secondary/strictly throttled. */
    private const SECONDARY_HOSTS = [
        'api.semanticscholar.org',
        'www.googleapis.com',
        'api.datacite.org',
        'www.ebi.ac.uk',
        'doaj.org',
        'openlibrary.org',
        'dblp.org',
        'export.arxiv.org',
        'api.openaire.eu',
    ];

    /**
     * @param array<string, mixed> $options
     * @param ?callable(string): ?array<string, mixed> $cacheGet
     * @param ?callable(string, array<string, mixed>, int): void $cacheSet
     * @param ?callable(array<string, string>, string): array<string, array{status: int, body: string, error: string}> $httpBatchTransport
     */
    public function __construct(
        array $options = [],
        ?callable $cacheGet = null,
        ?callable $cacheSet = null,
        ?callable $httpBatchTransport = null,
        ?ReferenceIntelligenceEngine $intelligence = null,
        ?ProviderAdapterRegistry $providerRegistry = null
    ) {
        $this->options = array_merge([
            'contact_email' => 'editor@journal.org',
            'verified_threshold' => 0.78,
            'partial_threshold' => 0.52,
            'enable_crossref' => true,
            'enable_openalex' => true,
            'enable_semantic_scholar' => true,
            'enable_google_books' => true,
            'enable_datacite' => true,
            'enable_europe_pmc' => true,
            'enable_doaj' => true,
            'enable_open_library' => true,
            'enable_dblp_arxiv' => true,
            'enable_openaire' => true,
            'enable_url_check' => true,
            'cache_ttl_seconds' => 604800,
            'concurrency' => 12,
            'connect_timeout' => 4,
            'timeout' => 7,
            'fallback_timeout' => 5,
            'max_wall_time_seconds' => 85,
            'max_retries' => 1,
            'min_host_interval_ms' => 75,
        ], $options);

        $this->cacheGet = $cacheGet;
        $this->cacheSet = $cacheSet;
        $this->httpBatchTransport = $httpBatchTransport;
        $this->intelligence = $intelligence ?? new ReferenceIntelligenceEngine();
        $this->providerRegistry = $providerRegistry;
    }

    public function setProviderRegistry(?ProviderAdapterRegistry $registry): self
    {
        $this->providerRegistry = $registry;
        return $this;
    }

    public function getProviderRegistry(): ProviderAdapterRegistry
    {
        if ($this->providerRegistry === null) {
            $this->providerRegistry = new ProviderAdapterRegistry();
        }
        return $this->providerRegistry;
    }

    public function addProviderAdapter(ProviderAdapterInterface $adapter): self
    {
        $this->getProviderRegistry()->register($adapter);
        $this->customProviderWeights[$adapter->getLabel()] = max(0.10, min(1.0, $adapter->getReliabilityWeight()));
        return $this;
    }

    /**
     * Verifies an array of parsed references against free open academic databases using a
     * 2-tier cascade, rolling multiplexed HTTP/2 pool, per-host circuit breaker, and deadline guard.
     *
     * @param array<int, array<string, mixed>> $references
     * @return array<int, array<string, mixed>>
     */
    public function verifyAll(array $references): array
    {
        if ($references === []) {
            return [];
        }

        // Reset per-run circuit breaker & rate-limiter state
        $this->hostRateLimits = [];
        $this->hostFailures = [];
        $this->hostTripped = [];
        $this->hostLastRequestAt = [];

        $startTime = microtime(true);
        $configuredBudget = (float) $this->options['max_wall_time_seconds'];
        $phpMaxExec = (int) ini_get('max_execution_time');
        if ($phpMaxExec > 0) {
            $safePhpBudget = (float) max(15, $phpMaxExec - 15);
            $wallBudget = min($configuredBudget, $safePhpBudget);
        } else {
            $wallBudget = max(0.0, $configuredBudget);
        }
        $deadline = $startTime + $wallBudget;

        $this->initCurlShare();

        $userAgent = 'OJS-ReferenceCheckerPlugin/1.0 (mailto:' . $this->options['contact_email'] . ')';
        $verifiedThreshold = (float) $this->options['verified_threshold'];
        $partialThreshold = (float) $this->options['partial_threshold'];
        $primaryTimeout = max(1, (int) $this->options['timeout']);
        $fallbackTimeout = max(1, (int) $this->options['fallback_timeout']);

        // Map reference index (1-based) to array offset so duplicates can copy primary verification
        $indexToOffset = [];
        $duplicateOffsets = [];
        foreach ($references as $idx => $ref) {
            $indexToOffset[(int) ($ref['index'] ?? ($idx + 1))] = $idx;
            if (!empty($ref['is_duplicate']) && isset($ref['duplicate_of'])) {
                $duplicateOffsets[$idx] = (int) $ref['duplicate_of'];
            }
        }

        // ------------------------------------------------------------------
        // Stage A1: Direct DOI / PMID / arXiv lookups (with multi-source DOI corroboration)
        // ------------------------------------------------------------------
        $directRequests = [];
        $handleDoiRequests = [];
        $oaDirectSelect = 'id,doi,title,display_name,publication_year,authorships,primary_location,biblio,type,is_retracted';
        foreach ($references as $idx => $ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            $doi = $ref['doi'] ?? null;
            if (is_string($doi) && $doi !== '') {
                $encodedDoi = rawurlencode($doi);
                if ($this->options['enable_crossref']) {
                    $directRequests["doi_crossref:{$idx}"] = "https://api.crossref.org/works/{$encodedDoi}";
                } else {
                    $handleDoiRequests["doi_handle:{$idx}"] = "https://doi.org/api/handles/{$encodedDoi}";
                }
                if ($this->options['enable_openalex']) {
                    $directRequests["doi_oa:{$idx}"] = 'https://api.openalex.org/works/https://doi.org/' . $encodedDoi
                        . '?select=' . $oaDirectSelect
                        . '&mailto=' . rawurlencode((string) $this->options['contact_email']);
                }
                continue;
            }

            if ($this->options['enable_openalex']) {
                $pmid = $ref['pmid'] ?? null;
                $arxivId = $ref['arxiv_id'] ?? null;
                if (is_string($pmid) && $pmid !== '') {
                    $directRequests["oa_pmid:{$idx}"] = 'https://api.openalex.org/works/pmid:' . rawurlencode($pmid)
                        . '?select=' . $oaDirectSelect
                        . '&mailto=' . rawurlencode((string) $this->options['contact_email']);
                } elseif (is_string($arxivId) && $arxivId !== '') {
                    $directRequests["oa_arxiv:{$idx}"] = 'https://api.openalex.org/works/https://doi.org/10.48550/arXiv.' . rawurlencode($arxivId)
                        . '?select=' . $oaDirectSelect
                        . '&mailto=' . rawurlencode((string) $this->options['contact_email']);
                }
            }
        }

        $doiResponses = $directRequests !== []
            ? $this->fetchBatchWithCache($directRequests, $userAgent, $primaryTimeout, $deadline)
            : [];

        // Stage A2: Only query DataCite / DOI.org Handle API for DOIs where Crossref returned 404 or wasn't enabled
        // Also queue Europe PMC / arXiv direct fallbacks if OpenAlex didn't resolve a PMID / arXiv ID
        foreach ($references as $idx => $ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            $doi = $ref['doi'] ?? null;
            if (is_string($doi) && $doi !== '' && $this->options['enable_crossref']) {
                $crResp = $doiResponses["doi_crossref:{$idx}"] ?? null;
                if ($crResp === null || $crResp['status'] === 404 || $crResp['status'] === 0 || $crResp['status'] >= 500) {
                    $encodedDoi = rawurlencode($doi);
                    if ($this->options['enable_datacite']) {
                        $handleDoiRequests["doi_datacite:{$idx}"] = "https://api.datacite.org/dois/{$encodedDoi}";
                    }
                    $handleDoiRequests["doi_handle:{$idx}"] = "https://doi.org/api/handles/{$encodedDoi}";
                }
                continue;
            }
            if (is_string($doi) && $doi !== '' && !$this->options['enable_crossref'] && $this->options['enable_datacite']) {
                $handleDoiRequests["doi_datacite:{$idx}"] = 'https://api.datacite.org/dois/' . rawurlencode($doi);
                continue;
            }

            $pmid = $ref['pmid'] ?? null;
            if (is_string($pmid) && $pmid !== '' && $this->options['enable_europe_pmc']) {
                $oaResp = $doiResponses["oa_pmid:{$idx}"] ?? null;
                if ($oaResp === null || $oaResp['status'] !== 200) {
                    $handleDoiRequests["epmc_pmid:{$idx}"] = 'https://www.ebi.ac.uk/europepmc/webservices/rest/search?query='
                        . rawurlencode('EXT_ID:' . $pmid . ' AND SRC:MED') . '&format=json&pageSize=1';
                }
            }
            $arxivId = $ref['arxiv_id'] ?? null;
            if (is_string($arxivId) && $arxivId !== '' && $this->options['enable_dblp_arxiv']) {
                $oaResp = $doiResponses["oa_arxiv:{$idx}"] ?? null;
                if ($oaResp === null || $oaResp['status'] !== 200) {
                    $handleDoiRequests["arxiv_direct:{$idx}"] = 'https://export.arxiv.org/api/query?id_list='
                        . rawurlencode($arxivId) . '&max_results=1';
                }
            }
        }

        if ($handleDoiRequests !== [] && microtime(true) < $deadline) {
            $handleResponses = $this->fetchBatchWithCache($handleDoiRequests, $userAgent, $fallbackTimeout, $deadline);
            foreach ($handleResponses as $key => $resp) {
                $doiResponses[$key] = $resp;
            }
        }

        // Analyze Stage A results & queue Stage B1 (fast primary tier: OpenAlex + Crossref)
        $resultsByIdx = [];
        $handleExistsByIdx = [];
        $consensusByIdx = [];
        $provenanceByIdx = [];
        $lookupStrategyByIdx = [];
        $primaryRequests = [];
        $primaryMap = [];
        $primarySearchIdxs = [];

        foreach ($references as $idx => $ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            $doi = $ref['doi'] ?? null;
            $flags = $ref['intrinsic_flags'] ?? [];
            $queryStr = (string) ($ref['search_query'] ?? $ref['raw_text']);
            $scholarUrl = 'https://scholar.google.com/scholar?q=' . rawurlencode($queryStr);
            $crossrefSearchUrl = 'https://search.crossref.org/?from_ui=yes&q=' . rawurlencode($queryStr);
            $provenanceByIdx[$idx] = [];

            if (is_string($doi) && $doi !== '') {
                $lookupStrategyByIdx[$idx] = 'direct_doi';
                $crResp = $doiResponses["doi_crossref:{$idx}"] ?? null;
                $oaDoiResp = $doiResponses["doi_oa:{$idx}"] ?? null;
                $dcResp = $doiResponses["doi_datacite:{$idx}"] ?? null;
                $hdResp = $doiResponses["doi_handle:{$idx}"] ?? null;

                foreach ([
                    ['Crossref DOI', $crResp],
                    ['OpenAlex', $oaDoiResp],
                    ['DataCite DOI', $dcResp],
                    ['DOI.org Handle', $hdResp],
                ] as [$sLbl, $sResp]) {
                    if ($sResp !== null) {
                        $provenanceByIdx[$idx][] = $this->buildProvenanceEntry($sLbl, $sResp);
                    }
                }

                $crData = ($crResp !== null && $crResp['status'] === 200) ? json_decode($crResp['body'], true) : null;
                $oaDoiData = ($oaDoiResp !== null && $oaDoiResp['status'] === 200) ? json_decode($oaDoiResp['body'], true) : null;
                $dcData = ($dcResp !== null && $dcResp['status'] === 200) ? json_decode($dcResp['body'], true) : null;
                $hdData = ($hdResp !== null && $hdResp['status'] === 200) ? json_decode($hdResp['body'], true) : null;
                $handleExists = is_array($hdData) && ((int) ($hdData['responseCode'] ?? 0) === 1);

                $directEvalList = [];
                if (is_array($crData) && isset($crData['message']) && is_array($crData['message'])) {
                    $cand = $this->parseCrossrefItem($crData['message']);
                    $directEvalList[] = ['source' => 'Crossref DOI', 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                }
                if (is_array($oaDoiData) && (!empty($oaDoiData['title']) || !empty($oaDoiData['display_name']))) {
                    $cand = $this->parseOpenAlexItem($oaDoiData);
                    $directEvalList[] = ['source' => 'OpenAlex', 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                }
                if (is_array($dcData) && isset($dcData['data']['attributes']) && is_array($dcData['data']['attributes'])) {
                    $cand = $this->parseDataCiteItem($dcData['data']);
                    $directEvalList[] = ['source' => 'DataCite DOI', 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                }

                if ($directEvalList !== []) {
                    $consensus = $this->intelligence->synthesizeConsensus($ref, $directEvalList);
                    $consensusByIdx[$idx] = $consensus;
                    $candidate = $consensus['primary_candidate'];
                    $directDoiSource = $consensus['primary_source'];
                    $evaluation = $consensus['primary_eval'];
                    $discrepancies = $this->buildDiscrepancies($ref, $candidate, $evaluation);
                    $sourcesChecked = array_values(array_unique(array_map(static fn(array $p): string => (string) $p['source'], $provenanceByIdx[$idx])));

                    if ($evaluation['title_score'] < 0.30 && $evaluation['author_score'] < 0.30) {
                        $resultsByIdx[$idx] = [
                            'verification_status' => 'suspicious',
                            'confidence_score' => $evaluation['score'],
                            'reason_code' => 'doi_metadata_mismatch',
                            'sources_checked' => $sourcesChecked,
                            'matched_source' => $directDoiSource,
                            'matched_record' => $candidate,
                            'discrepancies' => $discrepancies,
                            'google_scholar_url' => $scholarUrl,
                            'crossref_search_url' => $crossrefSearchUrl,
                        ];
                        continue;
                    }

                    $status = 'verified';
                    $reasonCode = 'doi_verified';
                    if (!empty($candidate['is_retracted'])) {
                        $status = 'suspicious';
                        $reasonCode = 'retracted_work';
                        $discrepancies[] = 'retracted_publication';
                    } elseif (in_array('future_year', $flags, true)) {
                        $status = 'suspicious';
                        $reasonCode = 'future_year';
                    } elseif ($evaluation['year_diff'] !== null && abs($evaluation['year_diff']) > 1) {
                        $status = 'partial_match';
                        $reasonCode = 'year_mismatch';
                    } elseif ($evaluation['title_score'] < 0.55) {
                        $status = 'partial_match';
                        $reasonCode = 'doi_partial_mismatch';
                    }

                    $effScore = min(1.0, ($status === 'verified' ? max(0.85, $evaluation['score']) : $evaluation['score']) + (float) ($consensus['corroboration_bonus'] ?? 0.0));
                    $resultsByIdx[$idx] = [
                        'verification_status' => $status,
                        'confidence_score' => round($effScore, 4),
                        'reason_code' => $reasonCode,
                        'sources_checked' => $sourcesChecked,
                        'matched_source' => $directDoiSource,
                        'matched_record' => $candidate,
                        'discrepancies' => $discrepancies,
                        'google_scholar_url' => $scholarUrl,
                        'crossref_search_url' => $crossrefSearchUrl,
                    ];
                    continue;
                }

                // Distinguish confirmed 404 across DOI registries from API unavailability (timeout/429/5xx)
                $crExplicit404 = $crResp !== null && $crResp['status'] === 404;
                $dcExplicit404 = $dcResp !== null && $dcResp['status'] === 404;
                $hdExplicit404 = $hdResp !== null && ($hdResp['status'] === 404 || (is_array($hdData) && in_array((int) ($hdData['responseCode'] ?? 0), [100, 200], true)));

                $anyDoiRegistryConfirmedNotFound = ($crExplicit404 || $dcExplicit404) && ($hdExplicit404 || !$handleExists);
                $allQueriedUnavailable = $provenanceByIdx[$idx] !== [] && $this->areAllProvenanceEntriesUnavailable($provenanceByIdx[$idx]);

                if ($allQueriedUnavailable && !$anyDoiRegistryConfirmedNotFound) {
                    $resultsByIdx[$idx] = [
                        'verification_status' => 'unverified',
                        'confidence_score' => 0.0,
                        'reason_code' => 'apis_unavailable',
                        'sources_checked' => array_values(array_unique(array_map(static fn(array $p): string => (string) $p['source'], $provenanceByIdx[$idx]))),
                        'matched_source' => null,
                        'matched_record' => null,
                        'discrepancies' => [],
                        'google_scholar_url' => $scholarUrl,
                        'crossref_search_url' => $crossrefSearchUrl,
                    ];
                    continue;
                }

                if ($anyDoiRegistryConfirmedNotFound || (!$this->options['enable_crossref'] && $dcExplicit404 && $hdExplicit404)) {
                    $checkedSources = ['Crossref DOI', 'DOI.org Handle'];
                    if ($this->options['enable_datacite']) {
                        $checkedSources[] = 'DataCite DOI';
                    }
                    $resultsByIdx[$idx] = [
                        'verification_status' => 'suspicious',
                        'confidence_score' => 0.0,
                        'reason_code' => 'doi_not_found',
                        'sources_checked' => $checkedSources,
                        'matched_source' => null,
                        'matched_record' => null,
                        'discrepancies' => ['doi_invalid_404'],
                        'google_scholar_url' => $scholarUrl,
                        'crossref_search_url' => $crossrefSearchUrl,
                    ];
                    continue;
                }

                if ($handleExists) {
                    $handleExistsByIdx[$idx] = true;
                }
            }

            // Direct PMID / arXiv hit from OpenAlex, Europe PMC, or arXiv Atom API
            $directEvalList = [];
            $oaDirectKey = isset($doiResponses["oa_pmid:{$idx}"]) ? "oa_pmid:{$idx}" : (isset($doiResponses["oa_arxiv:{$idx}"]) ? "oa_arxiv:{$idx}" : null);
            $oaDirectResp = $oaDirectKey !== null ? $doiResponses[$oaDirectKey] : null;
            if ($oaDirectResp !== null) {
                $lbl = isset($doiResponses["oa_pmid:{$idx}"]) ? 'OpenAlex (PMID)' : 'OpenAlex (arXiv)';
                $provenanceByIdx[$idx][] = $this->buildProvenanceEntry($lbl, $oaDirectResp);
                if ($oaDirectResp['status'] === 200 && $oaDirectResp['body'] !== '') {
                    $oaItem = json_decode($oaDirectResp['body'], true);
                    if (is_array($oaItem) && (!empty($oaItem['title']) || !empty($oaItem['display_name']))) {
                        $cand = $this->parseOpenAlexItem($oaItem);
                        $directEvalList[] = ['source' => $lbl, 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                    }
                }
            }
            if (isset($doiResponses["epmc_pmid:{$idx}"])) {
                $provenanceByIdx[$idx][] = $this->buildProvenanceEntry('Europe PMC (PMID)', $doiResponses["epmc_pmid:{$idx}"]);
                if ($doiResponses["epmc_pmid:{$idx}"]['status'] === 200) {
                    $epmcCands = $this->parseSearchCandidates('europe_pmc', $doiResponses["epmc_pmid:{$idx}"]['body']);
                    if ($epmcCands !== []) {
                        $cand = $epmcCands[0];
                        $directEvalList[] = ['source' => 'Europe PMC (PMID)', 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                    }
                }
            }
            if (isset($doiResponses["arxiv_direct:{$idx}"])) {
                $provenanceByIdx[$idx][] = $this->buildProvenanceEntry('arXiv', $doiResponses["arxiv_direct:{$idx}"]);
                if ($doiResponses["arxiv_direct:{$idx}"]['status'] === 200) {
                    $axCands = $this->parseArxivAtomCandidates($doiResponses["arxiv_direct:{$idx}"]['body']);
                    if ($axCands !== []) {
                        $cand = $axCands[0];
                        $directEvalList[] = ['source' => 'arXiv', 'candidate' => $cand, 'eval' => $this->evaluateCandidate($ref, $cand, true)];
                    }
                }
            }

            if ($directEvalList !== []) {
                $lookupStrategyByIdx[$idx] = 'direct_identifier';
                $consensus = $this->intelligence->synthesizeConsensus($ref, $directEvalList);
                $consensusByIdx[$idx] = $consensus;
                $candidate = $consensus['primary_candidate'];
                $directLabel = $consensus['primary_source'];
                $evaluation = $consensus['primary_eval'];
                $discrepancies = $this->buildDiscrepancies($ref, $candidate, $evaluation);
                $status = 'verified';
                $reasonCode = 'metadata_verified';
                if (!empty($candidate['is_retracted'])) {
                    $status = 'suspicious';
                    $reasonCode = 'retracted_work';
                    $discrepancies[] = 'retracted_publication';
                } elseif ($evaluation['score'] < $partialThreshold) {
                    $status = 'suspicious';
                    $reasonCode = 'doi_metadata_mismatch';
                } elseif ($evaluation['year_diff'] !== null && abs($evaluation['year_diff']) > 1) {
                    $status = 'partial_match';
                    $reasonCode = 'year_mismatch';
                }
                $resultsByIdx[$idx] = [
                    'verification_status' => $status,
                    'confidence_score' => $status === 'verified' ? max(0.85, $evaluation['score']) : $evaluation['score'],
                    'reason_code' => $reasonCode,
                    'sources_checked' => array_values(array_unique(array_map(static fn(array $p): string => (string) $p['source'], $provenanceByIdx[$idx]))),
                    'matched_source' => $directLabel,
                    'matched_record' => $candidate,
                    'discrepancies' => $discrepancies,
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
                continue;
            }

            $query = trim((string) ($ref['search_query'] ?? ''));
            if ($query === '') {
                $query = mb_substr((string) $ref['raw_text'], 0, 140, 'UTF-8');
            }
            $encodedQuery = rawurlencode(mb_substr($query, 0, 180, 'UTF-8'));

            // OpenAlex matches better on clean extracted title without transliterated author mismatch
            $cleanTitle = trim((string) ($ref['title'] ?? ''));
            $oaQuery = mb_strlen($cleanTitle, 'UTF-8') >= 16 ? $cleanTitle : $query;
            $encodedOaQuery = rawurlencode(mb_substr($oaQuery, 0, 180, 'UTF-8'));
            $primarySearchIdxs[] = $idx;

            $lookupStrategyByIdx[$idx] ??= 'bibliographic_search';

            if ($this->options['enable_openalex']) {
                $k = "search_openalex:{$idx}";
                $primaryRequests[$k] = "https://api.openalex.org/works?search={$encodedOaQuery}&per-page=3"
                    . '&select=' . $oaDirectSelect
                    . '&mailto=' . rawurlencode((string) $this->options['contact_email']);
                $primaryMap[$idx][] = ['key' => $k, 'source' => 'openalex'];
            }
            if ($this->options['enable_crossref']) {
                $k = "search_crossref:{$idx}";
                $primaryRequests[$k] = "https://api.crossref.org/works?query.bibliographic={$encodedQuery}&rows=3"
                    . '&select=DOI,title,author,issued,published-print,published-online,container-title,volume,issue,page,URL,update-to,updated-by,relation';
                $primaryMap[$idx][] = ['key' => $k, 'source' => 'crossref'];
            }
        }

        // ------------------------------------------------------------------
        // Stage B1: Execute primary bibliographic tier (OpenAlex + Crossref)
        // ------------------------------------------------------------------
        $primaryResponses = ($primaryRequests !== [] && microtime(true) < $deadline)
            ? $this->fetchBatchWithCache($primaryRequests, $userAgent, $primaryTimeout, $deadline)
            : [];

        $evaluatedByIdx = [];
        $bestEvalByIdx = [];
        $bestCandidateByIdx = [];
        $bestSourceByIdx = [];
        $sourcesCheckedByIdx = [];
        $fallbackRequests = [];
        $fallbackMap = [];

        foreach ($primarySearchIdxs as $idx) {
            $ref = $references[$idx];
            $handleExists = !empty($handleExistsByIdx[$idx]);
            $sourcesChecked = $handleExists ? ['DOI.org Handle'] : [];
            $evaluatedByIdx[$idx] = [];
            $bestEval = null;
            $bestCandidate = null;
            $bestSourceLabel = null;

            foreach ($primaryMap[$idx] ?? [] as $entry) {
                $resp = $primaryResponses[$entry['key']] ?? null;
                $sourceLabel = $this->sourceDisplayName($entry['source']);
                if ($resp !== null) {
                    $sourcesChecked[] = $sourceLabel;
                    $provenanceByIdx[$idx][] = $this->buildProvenanceEntry($sourceLabel, $resp);
                }
                if ($resp === null || $resp['status'] !== 200 || $resp['body'] === '') {
                    continue;
                }
                $bestFromSource = null;
                $bestCandFromSource = null;
                foreach ($this->parseSearchCandidates($entry['source'], $resp['body']) as $candidate) {
                    $eval = $this->evaluateCandidate($ref, $candidate, false);
                    if ($bestFromSource === null || $eval['score'] > $bestFromSource['score']) {
                        $bestFromSource = $eval;
                        $bestCandFromSource = $candidate;
                    }
                    if ($bestEval === null || $eval['score'] > $bestEval['score']) {
                        $bestEval = $eval;
                        $bestCandidate = $candidate;
                        $bestSourceLabel = $sourceLabel;
                    }
                }
                if ($bestCandFromSource !== null && $bestFromSource !== null) {
                    $evaluatedByIdx[$idx][] = [
                        'source' => $sourceLabel,
                        'candidate' => $bestCandFromSource,
                        'eval' => $bestFromSource,
                    ];
                }
            }

            $bestEvalByIdx[$idx] = $bestEval;
            $bestCandidateByIdx[$idx] = $bestCandidate;
            $bestSourceByIdx[$idx] = $bestSourceLabel;
            $sourcesCheckedByIdx[$idx] = $sourcesChecked;

            $flags = $ref['intrinsic_flags'] ?? [];
            $multiSourceVerified = ($bestEval !== null && $bestEval['score'] >= $verifiedThreshold)
                && count($evaluatedByIdx[$idx]) >= 2;
            $alreadyFinal = in_array('future_year', $flags, true)
                || ($bestEval !== null && $bestEval['score'] >= 0.90)
                || $multiSourceVerified
                || ($bestEval !== null && $bestEval['score'] >= $verifiedThreshold && empty($this->options['enable_multi_source_corroboration']));

            if ($alreadyFinal) {
                continue;
            }

            // Queue Stage B2 targeted fallback only for unresolved references
            $query = trim((string) ($ref['search_query'] ?? ''));
            if ($query === '') {
                $query = mb_substr((string) $ref['raw_text'], 0, 140, 'UTF-8');
            }
            $encodedQuery = rawurlencode(mb_substr($query, 0, 180, 'UTF-8'));
            $cleanTitle = trim((string) ($ref['title'] ?? ''));
            $titleQuery = mb_strlen($cleanTitle, 'UTF-8') >= 12 ? $cleanTitle : $query;
            $encodedTitleQuery = rawurlencode(mb_substr($titleQuery, 0, 180, 'UTF-8'));
            $isbn = is_string($ref['isbn'] ?? null) ? trim((string) $ref['isbn']) : '';

            if ($this->options['enable_datacite']) {
                $k = "search_datacite:{$idx}";
                $fallbackRequests[$k] = "https://api.datacite.org/dois?query={$encodedQuery}&page[size]=3";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'datacite'];
            }
            if ($this->options['enable_europe_pmc']) {
                $k = "search_epmc:{$idx}";
                $fallbackRequests[$k] = "https://www.ebi.ac.uk/europepmc/webservices/rest/search?query={$encodedTitleQuery}&format=json&pageSize=3";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'europe_pmc'];
            }
            if ($this->options['enable_doaj']) {
                $k = "search_doaj:{$idx}";
                $fallbackRequests[$k] = "https://doaj.org/api/search/articles/{$encodedTitleQuery}?pageSize=3";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'doaj'];
            }
            if ($this->options['enable_open_library']) {
                $k = "search_openlib:{$idx}";
                $olQuery = $isbn !== '' ? 'isbn=' . rawurlencode($isbn) : 'q=' . $encodedTitleQuery;
                $fallbackRequests[$k] = "https://openlibrary.org/search.json?{$olQuery}&limit=3&fields=key,title,author_name,first_publish_year,publisher,isbn";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'open_library'];
            }
            if ($this->options['enable_dblp_arxiv']) {
                $k = "search_dblp:{$idx}";
                $fallbackRequests[$k] = "https://dblp.org/search/publ/api?q={$encodedTitleQuery}&h=3&format=json";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'dblp'];
            }
            if ($this->options['enable_openaire']) {
                $k = "search_openaire:{$idx}";
                $fallbackRequests[$k] = "https://api.openaire.eu/search/publications?format=json&size=3&title={$encodedTitleQuery}";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'openaire'];
            }
            if ($this->options['enable_google_books']) {
                $k = "search_gbooks:{$idx}";
                $gbQuery = $isbn !== '' ? 'isbn:' . rawurlencode($isbn) : $encodedQuery;
                $fallbackRequests[$k] = "https://www.googleapis.com/books/v1/volumes?q={$gbQuery}&maxResults=3";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'google_books'];
            }
            if ($this->options['enable_semantic_scholar']) {
                $k = "search_s2:{$idx}";
                $fallbackRequests[$k] = "https://api.semanticscholar.org/graph/v1/paper/search?query={$encodedQuery}&limit=3&fields=title,authors,year,venue,externalIds,url";
                $fallbackMap[$idx][] = ['key' => $k, 'source' => 'semantic_scholar'];
            }
        }

        // ------------------------------------------------------------------
        // Stage B2: Execute targeted fallback tier (Google Books + Semantic Scholar)
        // ------------------------------------------------------------------
        $fallbackResponses = ($fallbackRequests !== [] && microtime(true) < ($deadline - 4.0))
            ? $this->fetchBatchWithCache($fallbackRequests, $userAgent, $fallbackTimeout, $deadline)
            : [];

        // Merge Stage B1 + B2 results into final verification records
        foreach ($references as $idx => &$ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            if (isset($resultsByIdx[$idx]['verification_status'])) {
                $ref['verification'] = $resultsByIdx[$idx];
                continue;
            }

            $handleExists = !empty($handleExistsByIdx[$idx]);
            $flags = $ref['intrinsic_flags'] ?? [];
            $queryStr = (string) ($ref['search_query'] ?? $ref['raw_text']);
            $scholarUrl = 'https://scholar.google.com/scholar?q=' . rawurlencode($queryStr);
            $crossrefSearchUrl = 'https://search.crossref.org/?from_ui=yes&q=' . rawurlencode($queryStr);

            $bestEval = $bestEvalByIdx[$idx] ?? null;
            $bestCandidate = $bestCandidateByIdx[$idx] ?? null;
            $bestSourceLabel = $bestSourceByIdx[$idx] ?? null;
            $sourcesChecked = $sourcesCheckedByIdx[$idx] ?? [];
            $evalList = $evaluatedByIdx[$idx] ?? [];

            foreach ($fallbackMap[$idx] ?? [] as $entry) {
                $resp = $fallbackResponses[$entry['key']] ?? null;
                $sourceLabel = $this->sourceDisplayName($entry['source']);
                if ($resp !== null) {
                    $sourcesChecked[] = $sourceLabel;
                    $provenanceByIdx[$idx][] = $this->buildProvenanceEntry($sourceLabel, $resp);
                }
                if ($resp === null || $resp['status'] !== 200 || $resp['body'] === '') {
                    continue;
                }
                $bestFromSource = null;
                $bestCandFromSource = null;
                foreach ($this->parseSearchCandidates($entry['source'], $resp['body']) as $candidate) {
                    $eval = $this->evaluateCandidate($ref, $candidate, false);
                    if ($bestFromSource === null || $eval['score'] > $bestFromSource['score']) {
                        $bestFromSource = $eval;
                        $bestCandFromSource = $candidate;
                    }
                    if ($bestEval === null || $eval['score'] > $bestEval['score']) {
                        $bestEval = $eval;
                        $bestCandidate = $candidate;
                        $bestSourceLabel = $sourceLabel;
                    }
                }
                if ($bestCandFromSource !== null && $bestFromSource !== null) {
                    $evalList[] = [
                        'source' => $sourceLabel,
                        'candidate' => $bestCandFromSource,
                        'eval' => $bestFromSource,
                    ];
                }
            }

            if ($evalList !== []) {
                $consensus = $this->intelligence->synthesizeConsensus($ref, $evalList);
                $consensusByIdx[$idx] = $consensus;
                $bestCandidate = $consensus['primary_candidate'];
                $bestSourceLabel = $consensus['primary_source'];
                $bestEval = $consensus['primary_eval'];
            }

            $sourcesChecked = array_values(array_unique($sourcesChecked));
            $hasFutureYear = in_array('future_year', $flags, true);
            $hasMalformedDoi = in_array('malformed_doi', $flags, true);
            $allApisUnavailable = $provenanceByIdx[$idx] !== []
                && $this->areAllProvenanceEntriesUnavailable($provenanceByIdx[$idx])
                && $bestCandidate === null;

            $isRetracted = is_array($bestCandidate) && !empty($bestCandidate['is_retracted']) && $bestEval !== null && $bestEval['score'] >= $partialThreshold;
            $corroborationBonus = (float) ($consensusByIdx[$idx]['corroboration_bonus'] ?? 0.0);

            if ($isRetracted) {
                $discrepancies = $this->buildDiscrepancies($ref, $bestCandidate, $bestEval);
                $discrepancies[] = 'retracted_publication';
                $ref['verification'] = [
                    'verification_status' => 'suspicious',
                    'confidence_score' => $bestEval['score'],
                    'reason_code' => 'retracted_work',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => $bestCandidate,
                    'discrepancies' => $discrepancies,
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($hasFutureYear) {
                $ref['verification'] = [
                    'verification_status' => 'suspicious',
                    'confidence_score' => $bestEval['score'] ?? 0.0,
                    'reason_code' => 'future_year',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => $bestCandidate,
                    'discrepancies' => ['future_publication_year'],
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($bestEval !== null && $bestEval['score'] >= $verifiedThreshold) {
                $ref['verification'] = [
                    'verification_status' => 'verified',
                    'confidence_score' => round(min(1.0, $bestEval['score'] + $corroborationBonus), 4),
                    'reason_code' => 'metadata_verified',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => $bestCandidate,
                    'discrepancies' => $this->buildDiscrepancies($ref, $bestCandidate, $bestEval),
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($bestEval !== null && $bestEval['score'] >= $partialThreshold) {
                $ref['verification'] = [
                    'verification_status' => 'partial_match',
                    'confidence_score' => round(min(1.0, $bestEval['score'] + ($corroborationBonus * 0.5)), 4),
                    'reason_code' => 'partial_metadata_match',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => $bestCandidate,
                    'discrepancies' => $this->buildDiscrepancies($ref, $bestCandidate, $bestEval),
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($handleExists) {
                $ref['verification'] = [
                    'verification_status' => 'partial_match',
                    'confidence_score' => max(0.60, $bestEval['score'] ?? 0.60),
                    'reason_code' => 'doi_handle_valid_no_metadata',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => 'DOI.org Handle',
                    'matched_record' => ['doi' => $ref['doi'], 'url' => 'https://doi.org/' . $ref['doi']],
                    'discrepancies' => [],
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($hasMalformedDoi) {
                $ref['verification'] = [
                    'verification_status' => 'suspicious',
                    'confidence_score' => $bestEval['score'] ?? 0.0,
                    'reason_code' => 'malformed_doi',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => $bestCandidate,
                    'discrepancies' => ['malformed_doi_syntax'],
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } elseif ($allApisUnavailable) {
                $ref['verification'] = [
                    'verification_status' => 'unverified',
                    'confidence_score' => 0.0,
                    'reason_code' => 'apis_unavailable',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => null,
                    'matched_record' => null,
                    'discrepancies' => [],
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            } else {
                $ref['verification'] = [
                    'verification_status' => 'unverified',
                    'confidence_score' => $bestEval['score'] ?? 0.0,
                    'reason_code' => 'not_found_in_databases',
                    'sources_checked' => $sourcesChecked,
                    'matched_source' => $bestSourceLabel,
                    'matched_record' => ($bestEval !== null && $bestEval['score'] >= 0.32) ? $bestCandidate : null,
                    'discrepancies' => [],
                    'google_scholar_url' => $scholarUrl,
                    'crossref_search_url' => $crossrefSearchUrl,
                ];
            }
        }
        unset($ref);

        // ------------------------------------------------------------------
        // Stage C: External URL Link-Rot & OJS/Highwire Meta Tag Check
        // ------------------------------------------------------------------
        if (!empty($this->options['enable_url_check']) && microtime(true) < ($deadline - 0.1)) {
            $urlRequests = [];
            $urlIdxMap = [];
            foreach ($references as $idx => $ref) {
                if (isset($duplicateOffsets[$idx])) {
                    continue;
                }
                $url = isset($ref['url']) ? trim((string) $ref['url']) : '';
                if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
                    continue;
                }
                if (preg_match('/^https?:\/\/(?:dx\.)?doi\.org\//i', $url)) {
                    continue;
                }
                $key = 'url_check:' . $idx;
                $urlRequests[$key] = $url;
                $urlIdxMap[$key] = $idx;
            }

            if ($urlRequests !== []) {
                $urlResponses = $this->fetchUrlMetaBatch($urlRequests, $userAgent, $fallbackTimeout, $deadline);
                foreach ($urlResponses as $key => $resp) {
                    $idx = $urlIdxMap[$key];
                    $status = (int) ($resp['status'] ?? 0);
                    $err = (string) ($resp['error'] ?? '');
                    if ($err === 'Verification deadline reached' || $err === 'Host circuit breaker open') {
                        continue;
                    }

                    $urlStatus = 'unknown';
                    if ($status >= 200 && $status < 400) {
                        $urlStatus = 'alive';
                    } elseif ($status === 404 || $status === 410 || ($status === 0 && $err !== '')) {
                        $urlStatus = 'broken';
                    } elseif ($status === 401 || $status === 403) {
                        $urlStatus = 'restricted';
                    }

                    $references[$idx]['verification']['url_status'] = $urlStatus;
                    $references[$idx]['verification']['url_http_code'] = $status;

                    if ($urlStatus === 'alive' && !empty($resp['body'])) {
                        $metaCand = $this->extractScholarlyHtmlMeta((string) $resp['body'], $urlRequests[$key]);
                        if ($metaCand !== null) {
                            $eval = $this->evaluateCandidate($references[$idx], $metaCand, false);
                            $curStatus = (string) ($references[$idx]['verification']['verification_status'] ?? 'unverified');
                            if (in_array($curStatus, ['unverified', 'partial_match'], true) && $eval['score'] >= $verifiedThreshold) {
                                $references[$idx]['verification']['verification_status'] = 'verified';
                                $references[$idx]['verification']['confidence_score'] = $eval['score'];
                                $references[$idx]['verification']['reason_code'] = 'url_metadata_verified';
                                $references[$idx]['verification']['matched_source'] = 'Journal / OJS Metadata';
                                $references[$idx]['verification']['matched_record'] = $metaCand;
                                $references[$idx]['verification']['sources_checked'][] = 'Journal / OJS Metadata';
                                $references[$idx]['verification']['sources_checked'] = array_values(array_unique($references[$idx]['verification']['sources_checked']));
                            } elseif ($curStatus === 'verified' && !empty($references[$idx]['doi']) && $eval['title_score'] < 0.25 && !empty($metaCand['is_scholarly_tag'])) {
                                $references[$idx]['verification']['discrepancies'][] = 'suspicious_venue_url';
                            }
                        }
                    }
                    $provenanceByIdx[$idx][] = $this->buildProvenanceEntry('External URL Check', $resp);
                }
            }
        }

        // Stage B3: Query registered third-party / custom external ProviderAdapterInterface extensions
        if ($this->providerRegistry !== null && $this->providerRegistry->count() > 0) {
            foreach ($this->providerRegistry->all() as $adapter) {
                $label = $adapter->getLabel();
                $this->customProviderWeights[$label] = max(0.10, min(1.0, $adapter->getReliabilityWeight()));

                foreach ($references as $idx => &$ref) {
                    if (isset($duplicateOffsets[$idx])) {
                        continue;
                    }
                    $curStatus = (string) ($ref['verification']['verification_status'] ?? 'unverified');
                    if ($curStatus === 'verified' && !empty($ref['verification']['matched_record'])) {
                        continue;
                    }
                    if (!$adapter->supportsReference($ref)) {
                        continue;
                    }
                    try {
                        $cand = $adapter->lookup($ref, $this->options);
                    } catch (\Throwable $e) {
                        $provenanceByIdx[$idx][] = $this->buildProvenanceEntry($label, [
                            'status' => 0,
                            'body' => '',
                            'error' => $e->getMessage(),
                        ]);
                        continue;
                    }

                    if ($cand === null) {
                        $provenanceByIdx[$idx][] = [
                            'source' => $label,
                            'outcome' => 'no_match',
                            'http_status' => 200,
                            'error' => '',
                        ];
                        continue;
                    }

                    $eval = $this->evaluateCandidate($ref, $cand, !empty($ref['doi']));
                    $ref['verification']['sources_checked'][] = $label;
                    $ref['verification']['sources_checked'] = array_values(array_unique($ref['verification']['sources_checked']));
                    $provenanceByIdx[$idx][] = [
                        'source' => $label,
                        'outcome' => $eval['score'] >= $verifiedThreshold ? 'matched' : 'candidate_found',
                        'http_status' => (int) ($cand['http_status'] ?? 200),
                        'error' => (string) ($cand['error'] ?? ''),
                    ];

                    if ($eval['score'] >= $verifiedThreshold) {
                        $ref['verification']['verification_status'] = 'verified';
                        $ref['verification']['confidence_score'] = $eval['score'];
                        $ref['verification']['reason_code'] = 'metadata_verified';
                        $ref['verification']['matched_source'] = $label;
                        $ref['verification']['matched_record'] = $cand;
                        $ref['verification']['discrepancies'] = $this->buildDiscrepancies($ref, $cand, $eval);
                    } elseif ($curStatus === 'unverified' && $eval['score'] >= $partialThreshold) {
                        $ref['verification']['verification_status'] = 'partial_match';
                        $ref['verification']['confidence_score'] = $eval['score'];
                        $ref['verification']['reason_code'] = 'partial_metadata_match';
                        $ref['verification']['matched_source'] = $label;
                        $ref['verification']['matched_record'] = $cand;
                        $ref['verification']['discrepancies'] = $this->buildDiscrepancies($ref, $cand, $eval);
                    }
                }
                unset($ref);
            }
        }

        // Check cross-reference duplicated DOI assignments (including discovered DOIs on distinct works)
        $doiUsageMap = [];
        foreach ($references as $idx => $ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            $effDoi = $this->normalizeCleanDoi(
                !empty($ref['doi']) ? (string) $ref['doi'] : (isset($ref['verification']['matched_record']['doi']) ? (string) $ref['verification']['matched_record']['doi'] : null)
            );
            if ($effDoi !== null) {
                $doiUsageMap[strtolower($effDoi)][] = $idx;
            }
        }
        foreach ($doiUsageMap as $usedIdxs) {
            if (count($usedIdxs) < 2) {
                continue;
            }
            foreach ($usedIdxs as $idxA) {
                $titleA = (string) ($references[$idxA]['title'] ?? '');
                foreach ($usedIdxs as $idxB) {
                    if ($idxA === $idxB) {
                        continue;
                    }
                    $titleB = (string) ($references[$idxB]['title'] ?? '');
                    if ($titleA !== '' && $titleB !== '' && TextNormalizer::similarityScore($titleA, $titleB) < 0.65) {
                        $references[$idxA]['duplicated_doi_with'][] = (int) ($references[$idxB]['index'] ?? ($idxB + 1));
                    }
                }
                if (!empty($references[$idxA]['duplicated_doi_with'])) {
                    $references[$idxA]['duplicated_doi_with'] = array_values(array_unique($references[$idxA]['duplicated_doi_with']));
                }
            }
        }

        // Attach Reference Intelligence (field comparison, provenance, DOI diagnostics,
        // editorial notices, recovery, and before/after suggested corrections)
        $checkedAtIso = gmdate('Y-m-d\TH:i:s\Z');
        foreach ($references as $idx => &$ref) {
            if (isset($duplicateOffsets[$idx])) {
                continue;
            }
            $ver = $ref['verification'] ?? [];
            $matchedSource = isset($ver['matched_source']) ? (string) $ver['matched_source'] : null;
            $matchedRecord = is_array($ver['matched_record'] ?? null) ? $ver['matched_record'] : null;
            $consensus = $consensusByIdx[$idx] ?? null;

            $sourceWeight = $matchedSource !== null
                ? ($this->customProviderWeights[$matchedSource] ?? $this->intelligence->getSourceWeight($matchedSource))
                : 0.0;
            $corroborating = is_array($consensus['corroborating_sources'] ?? null)
                ? $consensus['corroborating_sources']
                : ($matchedSource !== null ? [$matchedSource] : []);
            $interSourceConflicts = is_array($consensus['conflicting_sources'] ?? null) ? $consensus['conflicting_sources'] : [];
            $editorialNotices = is_array($consensus['editorial_notices'] ?? null)
                ? $consensus['editorial_notices']
                : [
                    'is_retracted' => !empty($matchedRecord['is_retracted']),
                    'has_correction' => !empty($matchedRecord['has_correction']),
                    'has_erratum' => !empty($matchedRecord['has_erratum']),
                    'has_expression_of_concern' => !empty($matchedRecord['has_expression_of_concern']),
                    'notices' => is_array($matchedRecord['notices'] ?? null) ? $matchedRecord['notices'] : [],
                ];

            $evalForCompare = ($consensus !== null && is_array($consensus['primary_eval'] ?? null))
                ? $consensus['primary_eval']
                : ($matchedRecord !== null ? $this->evaluateCandidate($ref, $matchedRecord, !empty($ref['doi'])) : null);

            $fieldComparison = $this->intelligence->compareFields(
                $ref,
                $matchedRecord,
                $evalForCompare,
                $sourceWeight,
                count($corroborating)
            );

            $provEntries = $provenanceByIdx[$idx] ?? [];
            $allUnavailable = $provEntries !== [] && $this->areAllProvenanceEntriesUnavailable($provEntries) && $matchedRecord === null;

            $resolutionStatus = 'not_applicable';
            if (!empty($ref['doi'])) {
                $rc = (string) ($ver['reason_code'] ?? '');
                if ($rc === 'doi_not_found') {
                    $resolutionStatus = 'invalid_404';
                } elseif ($rc === 'doi_metadata_mismatch') {
                    $resolutionStatus = 'mismatched_work';
                } elseif ($rc === 'apis_unavailable') {
                    $resolutionStatus = 'unavailable';
                } elseif ($rc === 'doi_handle_valid_no_metadata') {
                    $resolutionStatus = 'handle_only';
                } elseif ($matchedRecord !== null) {
                    $resolutionStatus = 'resolved';
                } else {
                    $resolutionStatus = 'unresolved';
                }
            }

            $duplicatedWith = is_array($ref['duplicated_doi_with'] ?? null) ? $ref['duplicated_doi_with'] : [];
            $doiDiagnostics = $this->intelligence->buildDoiDiagnostics(
                $ref,
                $resolutionStatus,
                (string) ($ver['reason_code'] ?? ''),
                $fieldComparison,
                $evalForCompare,
                $duplicatedWith
            );

            if (!empty($doiDiagnostics['is_duplicated_doi']) && !in_array('duplicated_doi', $ver['discrepancies'] ?? [], true)) {
                $ver['discrepancies'][] = 'duplicated_doi';
            }
            if ($interSourceConflicts !== [] && !in_array('inter_source_conflict', $ver['discrepancies'] ?? [], true)) {
                $ver['discrepancies'][] = 'inter_source_conflict';
            }
            if (!empty($editorialNotices['has_expression_of_concern']) && !in_array('expression_of_concern', $ver['discrepancies'] ?? [], true)) {
                $ver['discrepancies'][] = 'expression_of_concern';
            }

            $recovery = $this->intelligence->buildRecoveryAndSuggestion(
                $ref,
                $matchedRecord,
                $fieldComparison,
                (string) ($ver['verification_status'] ?? 'unverified'),
                $matchedSource,
                $doiDiagnostics,
                $editorialNotices
            );

            $intelligenceStatus = $this->intelligence->determineIntelligenceStatus(
                (string) ($ver['verification_status'] ?? 'unverified'),
                (string) ($ver['reason_code'] ?? ''),
                $doiDiagnostics,
                $editorialNotices,
                $interSourceConflicts,
                is_array($ver['discrepancies'] ?? null) ? $ver['discrepancies'] : [],
                $allUnavailable
            );

            $ver['intelligence_status'] = $intelligenceStatus;
            $ver['source_reliability_weight'] = $sourceWeight;
            $ver['corroborating_sources'] = $corroborating;
            $ver['inter_source_conflicts'] = $interSourceConflicts;
            $ver['editorial_notices'] = $editorialNotices;
            $ver['field_comparison'] = $fieldComparison;
            $ver['doi_diagnostics'] = $doiDiagnostics;
            $ver['recovered_metadata'] = $recovery['recovered_metadata'];
            $ver['suggested_correction'] = $recovery['suggested_correction'];
            $ver['verification_provenance'] = [
                'lookup_strategy' => $lookupStrategyByIdx[$idx] ?? 'bibliographic_search',
                'checked_at' => $checkedAtIso,
                'source_reliability_weight' => $sourceWeight,
                'corroborating_sources' => $corroborating,
                'inter_source_conflicts' => $interSourceConflicts,
                'all_apis_unavailable' => $allUnavailable,
                'providers_queried' => $provEntries,
            ];

            $ref['verification'] = $ver;
        }
        unset($ref);

        // Copy verification result from primary reference to duplicate entries (zero redundant API calls)
        foreach ($duplicateOffsets as $dupIdx => $primaryRefNumber) {
            $primaryOffset = $indexToOffset[$primaryRefNumber] ?? null;
            if ($primaryOffset !== null && isset($references[$primaryOffset]['verification'])) {
                $references[$dupIdx]['verification'] = $references[$primaryOffset]['verification'];
            } else {
                $queryStr = (string) ($references[$dupIdx]['search_query'] ?? $references[$dupIdx]['raw_text']);
                $references[$dupIdx]['verification'] = [
                    'verification_status' => 'unverified',
                    'confidence_score' => 0.0,
                    'reason_code' => 'not_found_in_databases',
                    'sources_checked' => [],
                    'matched_source' => null,
                    'matched_record' => null,
                    'discrepancies' => [],
                    'google_scholar_url' => 'https://scholar.google.com/scholar?q=' . rawurlencode($queryStr),
                    'crossref_search_url' => 'https://search.crossref.org/?from_ui=yes&q=' . rawurlencode($queryStr),
                ];
            }
        }

        if ($this->curlShare !== null && function_exists('curl_share_close')) {
            curl_share_close($this->curlShare);
            $this->curlShare = null;
        }

        // Enrich every reference with discovered official DOI (for verified refs where author omitted DOI)
        foreach ($references as &$ref) {
            $ver = $ref['verification'] ?? [];
            $matchedDoi = $this->normalizeCleanDoi(isset($ver['matched_record']['doi']) ? (string) $ver['matched_record']['doi'] : null);
            $discoveredDoi = (empty($ref['doi']) && ($ver['verification_status'] ?? '') === 'verified' && $matchedDoi !== null)
                ? $matchedDoi
                : null;

            $ref['verification']['discovered_doi'] = $discoveredDoi;

            $base = trim((string) ($ref['raw_text'] ?? ''));
            if ($discoveredDoi !== null) {
                if ($base !== '' && !preg_match('/[\.\)\؟\?]$/u', $base)) {
                    $base .= '.';
                }
                $ref['enriched_text'] = trim($base . ' https://doi.org/' . $discoveredDoi);
            } else {
                $ref['enriched_text'] = $base;
            }
        }
        unset($ref);

        return $references;
    }

    private function normalizeCleanDoi(?string $doi): ?string
    {
        if ($doi === null) {
            return null;
        }
        $clean = trim($doi);
        if ($clean === '') {
            return null;
        }
        $clean = (string) preg_replace('/^(?:https?:\/\/(?:dx\.)?doi\.org\/|doi\s*:\s*)/i', '', $clean);
        $clean = rtrim($clean, '.,;:)');
        if (str_contains($clean, '%')) {
            $decoded = rawurldecode($clean);
            if ($decoded !== '' && preg_match('/^10\.\d{4,9}\/\S+$/i', $decoded)) {
                $clean = $decoded;
            }
        }
        if (!preg_match('/^10\.\d{4,9}\/\S+$/i', $clean)) {
            return null;
        }
        return $clean;
    }

    private function initCurlShare(): void
    {
        if (!function_exists('curl_share_init') || !function_exists('curl_share_setopt')) {
            $this->curlShare = null;
            return;
        }
        $sh = curl_share_init();
        if (defined('CURL_LOCK_DATA_DNS')) {
            @curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
        }
        if (defined('CURL_LOCK_DATA_SSL_SESSION')) {
            @curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
        }
        if (defined('CURL_LOCK_DATA_CONNECT')) {
            @curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
        }
        $this->curlShare = $sh;
    }

    /**
     * @param array<string, mixed> $ref
     * @param array<string, mixed> $candidate
     * @return array{score: float, title_score: float, author_score: float, year_score: float, year_diff: ?int}
     */
    private function evaluateCandidate(array $ref, array $candidate, bool $isDirectDoi): array
    {
        $refTitle = (string) ($ref['title'] ?? '');
        $candTitle = (string) ($candidate['title'] ?? '');

        $titleScore = ($refTitle !== '' && $candTitle !== '')
            ? TextNormalizer::similarityScore($refTitle, $candTitle)
            : TextNormalizer::similarityScore((string) ($ref['raw_text'] ?? ''), $candTitle);

        $refSurnames = $ref['author_surnames'] ?? [];
        $candAuthors = $candidate['authors'] ?? [];
        $authorScore = 0.0;

        if (is_array($refSurnames) && $refSurnames !== [] && is_array($candAuthors) && $candAuthors !== []) {
            $candNormText = TextNormalizer::normalizeForComparison(implode(' ', $candAuthors));
            $hits = 0;
            $checked = 0;
            foreach (array_slice($refSurnames, 0, 3) as $surname) {
                $norm = TextNormalizer::normalizeArabicSurname((string) $surname);
                if (mb_strlen($norm, 'UTF-8') < 2) {
                    continue;
                }
                $checked++;
                if (str_contains($candNormText, $norm)) {
                    $hits++;
                }
            }
            $authorScore = $checked > 0 ? $hits / $checked : 0.0;
        } elseif (!$isDirectDoi && $refSurnames === []) {
            $authorScore = 0.5;
        }

        $refYear = isset($ref['year']) && is_numeric($ref['year']) ? (int) $ref['year'] : null;
        $candYear = isset($candidate['year']) && is_numeric($candidate['year']) ? (int) $candidate['year'] : null;
        $yearDiff = null;
        $yearScore = 0.5;

        if ($refYear !== null && $candYear !== null) {
            $yearDiff = $refYear - $candYear;
            $absDiff = abs($yearDiff);
            if ($absDiff === 0) {
                $yearScore = 1.0;
            } elseif ($absDiff === 1) {
                $yearScore = 0.75;
            } elseif ($absDiff === 2) {
                $yearScore = 0.40;
            } else {
                $yearScore = 0.0;
            }
        }

        $score = (0.55 * $titleScore) + (0.25 * $authorScore) + (0.20 * $yearScore);
        return [
            'score' => round(min(1.0, max(0.0, $score)), 4),
            'title_score' => round($titleScore, 4),
            'author_score' => round($authorScore, 4),
            'year_score' => round($yearScore, 4),
            'year_diff' => $yearDiff,
        ];
    }

    /**
     * @param array<string, mixed> $ref
     * @param array<string, mixed> $candidate
     * @param array{score: float, title_score: float, author_score: float, year_score: float, year_diff: ?int} $eval
     * @return string[]
     */
    private function buildDiscrepancies(array $ref, array $candidate, array $eval): array
    {
        $issues = [];
        if ($eval['title_score'] < 0.45 && !empty($candidate['title'])) {
            $issues[] = 'title_mismatch';
        }
        if ($eval['author_score'] < 0.35 && !empty($ref['author_surnames']) && !empty($candidate['authors'])) {
            $issues[] = 'author_mismatch';
        }
        if ($eval['year_diff'] !== null && abs($eval['year_diff']) >= 2) {
            $issues[] = 'year_mismatch:' . ($ref['year'] ?? '?') . '!=' . ($candidate['year'] ?? '?');
        }
        return $issues;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseSearchCandidates(string $source, string $body): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }

        $candidates = [];
        if ($source === 'crossref') {
            foreach ($decoded['message']['items'] ?? [] as $item) {
                if (is_array($item)) {
                    $candidates[] = $this->parseCrossrefItem($item);
                }
            }
        } elseif ($source === 'openalex') {
            foreach ($decoded['results'] ?? [] as $item) {
                if (is_array($item)) {
                    $candidates[] = $this->parseOpenAlexItem($item);
                }
            }
        } elseif ($source === 'semantic_scholar') {
            foreach ($decoded['data'] ?? [] as $item) {
                if (is_array($item)) {
                    $candidates[] = $this->parseSemanticScholarItem($item);
                }
            }
        } elseif ($source === 'google_books') {
            foreach ($decoded['items'] ?? [] as $item) {
                if (is_array($item['volumeInfo'] ?? null)) {
                    $candidates[] = $this->parseGoogleBooksItem($item['volumeInfo']);
                }
            }
        } elseif ($source === 'datacite') {
            foreach ($decoded['data'] ?? [] as $item) {
                if (is_array($item) && is_array($item['attributes'] ?? null)) {
                    $candidates[] = $this->parseDataCiteItem($item);
                }
            }
        } elseif ($source === 'europe_pmc') {
            foreach ($decoded['resultList']['result'] ?? [] as $item) {
                if (is_array($item)) {
                    $candidates[] = $this->parseEuropePmcItem($item);
                }
            }
        } elseif ($source === 'doaj') {
            foreach ($decoded['results'] ?? [] as $item) {
                if (is_array($item['bibjson'] ?? null)) {
                    $candidates[] = $this->parseDoajItem($item);
                }
            }
        } elseif ($source === 'open_library') {
            foreach ($decoded['docs'] ?? [] as $item) {
                if (is_array($item)) {
                    $candidates[] = $this->parseOpenLibraryItem($item);
                }
            }
        } elseif ($source === 'dblp') {
            foreach ($decoded['result']['hits']['hit'] ?? [] as $hit) {
                if (is_array($hit['info'] ?? null)) {
                    $candidates[] = $this->parseDblpItem($hit['info']);
                }
            }
        } elseif ($source === 'openaire') {
            $resultsList = $decoded['response']['results']['result'] ?? [];
            if (is_array($resultsList)) {
                foreach ($resultsList as $item) {
                    if (is_array($item)) {
                        $cand = $this->parseOpenAireItem($item);
                        if ($cand !== null) {
                            $candidates[] = $cand;
                        }
                    }
                }
            }
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseCrossrefItem(array $item): array
    {
        $title = is_array($item['title'] ?? null) ? (string) ($item['title'][0] ?? '') : (string) ($item['title'] ?? '');
        $titleClean = strip_tags($title);
        $authors = [];
        foreach ($item['author'] ?? [] as $a) {
            if (is_array($a)) {
                $name = trim(((string) ($a['given'] ?? '')) . ' ' . ((string) ($a['family'] ?? '')));
                if ($name !== '') {
                    $authors[] = $name;
                }
            }
        }

        $year = null;
        foreach (['published-print', 'published-online', 'issued', 'created'] as $dateKey) {
            $part = $item[$dateKey]['date-parts'][0][0] ?? null;
            if (is_numeric($part)) {
                $year = (int) $part;
                break;
            }
        }

        $doi = $this->normalizeCleanDoi(isset($item['DOI']) ? (string) $item['DOI'] : null);
        $venue = is_array($item['container-title'] ?? null) ? (string) ($item['container-title'][0] ?? '') : '';
        $volume = isset($item['volume']) ? trim((string) $item['volume']) : null;
        $issue = isset($item['issue']) ? trim((string) $item['issue']) : null;
        $pages = isset($item['page']) ? trim((string) $item['page']) : null;

        $isRetracted = false;
        $hasCorrection = false;
        $hasErratum = false;
        $hasEoc = false;
        $updateType = null;
        $notices = [];

        foreach (['update-to', 'updated-by'] as $updKey) {
            if (!isset($item[$updKey]) || !is_array($item[$updKey])) {
                continue;
            }
            foreach ($item[$updKey] as $upd) {
                if (!is_array($upd)) {
                    continue;
                }
                $uType = strtolower((string) ($upd['type'] ?? ''));
                $uLabel = trim((string) ($upd['label'] ?? $uType));
                $uDoi = $this->normalizeCleanDoi(isset($upd['DOI']) ? (string) $upd['DOI'] : null);
                if (str_contains($uType, 'retract')) {
                    $isRetracted = true;
                    $updateType = 'retraction';
                    $notices[] = ['type' => 'retraction', 'source' => 'Crossref', 'detail' => $uLabel, 'notice_doi' => $uDoi];
                } elseif (str_contains($uType, 'expression') || str_contains($uType, 'concern')) {
                    $hasEoc = true;
                    $updateType ??= 'expression_of_concern';
                    $notices[] = ['type' => 'expression_of_concern', 'source' => 'Crossref', 'detail' => $uLabel, 'notice_doi' => $uDoi];
                } elseif (in_array($uType, ['erratum', 'corrigendum'], true)) {
                    $hasErratum = true;
                    $hasCorrection = true;
                    $updateType ??= $uType;
                    $notices[] = ['type' => 'erratum', 'source' => 'Crossref', 'detail' => $uLabel, 'notice_doi' => $uDoi];
                } elseif (str_contains($uType, 'correction')) {
                    $hasCorrection = true;
                    $updateType ??= 'correction';
                    $notices[] = ['type' => 'correction', 'source' => 'Crossref', 'detail' => $uLabel, 'notice_doi' => $uDoi];
                }
            }
        }

        if (isset($item['relation']['is-retracted-by']) && is_array($item['relation']['is-retracted-by']) && $item['relation']['is-retracted-by'] !== []) {
            $isRetracted = true;
            $updateType = 'retraction';
            $notices[] = ['type' => 'retraction', 'source' => 'Crossref Relation', 'detail' => 'is-retracted-by', 'notice_doi' => null];
        }

        $this->detectTitleEditorialNotices($titleClean, 'Crossref', $isRetracted, $hasCorrection, $hasErratum, $hasEoc, $notices);

        return [
            'title' => $titleClean,
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'volume' => $volume !== '' ? $volume : null,
            'issue' => $issue !== '' ? $issue : null,
            'pages' => $pages !== '' ? $pages : null,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : (string) ($item['URL'] ?? ''),
            'is_retracted' => $isRetracted,
            'has_correction' => $hasCorrection,
            'has_erratum' => $hasErratum,
            'has_expression_of_concern' => $hasEoc,
            'update_type' => $updateType,
            'notices' => $notices,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseOpenAlexItem(array $item): array
    {
        $authors = [];
        foreach ($item['authorships'] ?? [] as $ship) {
            $name = (string) ($ship['author']['display_name'] ?? '');
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        $doiRaw = (string) ($item['doi'] ?? '');
        $doi = $this->normalizeCleanDoi($doiRaw !== '' ? $doiRaw : null);
        $venue = (string) ($item['primary_location']['source']['display_name'] ?? '');
        $biblio = is_array($item['biblio'] ?? null) ? $item['biblio'] : [];
        $volume = isset($biblio['volume']) && trim((string) $biblio['volume']) !== '' ? trim((string) $biblio['volume']) : null;
        $issue = isset($biblio['issue']) && trim((string) $biblio['issue']) !== '' ? trim((string) $biblio['issue']) : null;
        $firstPage = trim((string) ($biblio['first_page'] ?? ''));
        $lastPage = trim((string) ($biblio['last_page'] ?? ''));
        $pages = $firstPage !== '' ? ($lastPage !== '' && $lastPage !== $firstPage ? $firstPage . '-' . $lastPage : $firstPage) : null;

        $title = (string) ($item['title'] ?? $item['display_name'] ?? '');
        $isRetracted = !empty($item['is_retracted']);
        $hasCorrection = false;
        $hasErratum = false;
        $hasEoc = false;
        $notices = [];
        if ($isRetracted) {
            $notices[] = ['type' => 'retraction', 'source' => 'OpenAlex', 'detail' => 'is_retracted=true', 'notice_doi' => null];
        }
        if (strtolower((string) ($item['type'] ?? '')) === 'erratum') {
            $hasErratum = true;
            $hasCorrection = true;
            $notices[] = ['type' => 'erratum', 'source' => 'OpenAlex', 'detail' => 'type=erratum', 'notice_doi' => null];
        }
        $this->detectTitleEditorialNotices($title, 'OpenAlex', $isRetracted, $hasCorrection, $hasErratum, $hasEoc, $notices);

        return [
            'title' => $title,
            'authors' => $authors,
            'year' => isset($item['publication_year']) && is_numeric($item['publication_year']) ? (int) $item['publication_year'] : null,
            'venue' => $venue,
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $doiRaw !== '' ? $doiRaw : (string) ($item['id'] ?? ''),
            'is_retracted' => $isRetracted,
            'has_correction' => $hasCorrection,
            'has_erratum' => $hasErratum,
            'has_expression_of_concern' => $hasEoc,
            'notices' => $notices,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseSemanticScholarItem(array $item): array
    {
        $authors = [];
        foreach ($item['authors'] ?? [] as $a) {
            $name = (string) ($a['name'] ?? '');
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        $doi = $this->normalizeCleanDoi(isset($item['externalIds']['DOI']) ? (string) $item['externalIds']['DOI'] : null);
        $journalObj = is_array($item['journal'] ?? null) ? $item['journal'] : [];
        $venue = trim((string) ($item['venue'] ?? ($journalObj['name'] ?? '')));
        $volume = isset($journalObj['volume']) && trim((string) $journalObj['volume']) !== '' ? trim((string) $journalObj['volume']) : null;
        $pages = isset($journalObj['pages']) && trim((string) $journalObj['pages']) !== '' ? trim((string) $journalObj['pages']) : null;

        return [
            'title' => (string) ($item['title'] ?? ''),
            'authors' => $authors,
            'year' => isset($item['year']) && is_numeric($item['year']) ? (int) $item['year'] : null,
            'venue' => $venue,
            'volume' => $volume,
            'issue' => null,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : (string) ($item['url'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private function parseGoogleBooksItem(array $info): array
    {
        $year = null;
        $pubDate = (string) ($info['publishedDate'] ?? '');
        if (preg_match('/((?:19|20)\d{2})/', $pubDate, $m)) {
            $year = (int) $m[1];
        }

        return [
            'title' => trim(((string) ($info['title'] ?? '')) . (!empty($info['subtitle']) ? ': ' . $info['subtitle'] : '')),
            'authors' => is_array($info['authors'] ?? null) ? array_values($info['authors']) : [],
            'year' => $year,
            'venue' => (string) ($info['publisher'] ?? ''),
            'doi' => null,
            'url' => (string) ($info['infoLink'] ?? ($info['previewLink'] ?? '')),
        ];
    }

    private function sourceDisplayName(string $source): string
    {
        return match ($source) {
            'crossref' => 'Crossref',
            'openalex' => 'OpenAlex',
            'semantic_scholar' => 'Semantic Scholar',
            'google_books' => 'Google Books',
            'datacite' => 'DataCite',
            'europe_pmc' => 'Europe PMC',
            'doaj' => 'DOAJ',
            'open_library' => 'Open Library',
            'dblp' => 'DBLP',
            'arxiv' => 'arXiv',
            'openaire' => 'OpenAIRE',
            default => $source,
        };
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseDataCiteItem(array $item): array
    {
        $attr = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        $title = '';
        if (isset($attr['titles'][0]['title'])) {
            $title = (string) $attr['titles'][0]['title'];
        }
        $authors = [];
        foreach (($attr['creators'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $name = trim((string) ($c['name'] ?? trim(((string) ($c['givenName'] ?? '')) . ' ' . ((string) ($c['familyName'] ?? '')))));
            if ($name !== '') {
                $authors[] = $name;
            }
        }
        $year = isset($attr['publicationYear']) && is_numeric($attr['publicationYear']) ? (int) $attr['publicationYear'] : null;
        $doi = $this->normalizeCleanDoi(isset($attr['doi']) ? (string) $attr['doi'] : (isset($item['id']) ? (string) $item['id'] : null));
        $venue = (string) ($attr['publisher'] ?? '');
        $titleClean = strip_tags($title);

        $isRetracted = false;
        $hasCorrection = false;
        $hasErratum = false;
        $hasEoc = false;
        $notices = [];
        foreach (($attr['relatedIdentifiers'] ?? []) as $rel) {
            if (!is_array($rel)) {
                continue;
            }
            $relType = strtolower((string) ($rel['relationType'] ?? ''));
            $relId = isset($rel['relatedIdentifier']) ? (string) $rel['relatedIdentifier'] : null;
            if ($relType === 'isobsoletedby') {
                $hasCorrection = true;
                $notices[] = ['type' => 'correction', 'source' => 'DataCite', 'detail' => 'IsObsoletedBy', 'notice_doi' => $relId];
            }
        }
        $this->detectTitleEditorialNotices($titleClean, 'DataCite', $isRetracted, $hasCorrection, $hasErratum, $hasEoc, $notices);

        return [
            'title' => $titleClean,
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'volume' => null,
            'issue' => null,
            'pages' => null,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : (string) ($attr['url'] ?? ''),
            'is_retracted' => $isRetracted,
            'has_correction' => $hasCorrection,
            'has_erratum' => $hasErratum,
            'has_expression_of_concern' => $hasEoc,
            'notices' => $notices,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseEuropePmcItem(array $item): array
    {
        $authors = [];
        if (isset($item['authorString']) && is_string($item['authorString'])) {
            $authors = array_values(array_filter(array_map('trim', explode(',', $item['authorString']))));
        }
        $doi = $this->normalizeCleanDoi(isset($item['doi']) ? (string) $item['doi'] : null);
        $year = isset($item['pubYear']) && is_numeric($item['pubYear']) ? (int) $item['pubYear'] : null;
        $venue = (string) ($item['journalTitle'] ?? '');
        $volume = isset($item['journalVolume']) && trim((string) $item['journalVolume']) !== '' ? trim((string) $item['journalVolume']) : null;
        $issue = isset($item['issue']) && trim((string) $item['issue']) !== '' ? trim((string) $item['issue']) : null;
        $pages = isset($item['pageInfo']) && trim((string) $item['pageInfo']) !== '' ? trim((string) $item['pageInfo']) : null;
        $pubTypes = $item['pubTypeList']['pubType'] ?? [];
        $isRetracted = false;
        $hasCorrection = false;
        $hasErratum = false;
        $hasEoc = false;
        $notices = [];
        if (is_array($pubTypes)) {
            foreach ($pubTypes as $pt) {
                if (!is_string($pt)) {
                    continue;
                }
                if (stripos($pt, 'retracted publication') !== false || stripos($pt, 'retraction of publication') !== false || stripos($pt, 'retraction notice') !== false) {
                    $isRetracted = true;
                    $notices[] = ['type' => 'retraction', 'source' => 'Europe PMC', 'detail' => $pt, 'notice_doi' => null];
                } elseif (stripos($pt, 'expression of concern') !== false) {
                    $hasEoc = true;
                    $notices[] = ['type' => 'expression_of_concern', 'source' => 'Europe PMC', 'detail' => $pt, 'notice_doi' => null];
                } elseif (stripos($pt, 'erratum') !== false) {
                    $hasErratum = true;
                    $hasCorrection = true;
                    $notices[] = ['type' => 'erratum', 'source' => 'Europe PMC', 'detail' => $pt, 'notice_doi' => null];
                } elseif (stripos($pt, 'corrected and republished') !== false) {
                    $hasCorrection = true;
                    $notices[] = ['type' => 'correction', 'source' => 'Europe PMC', 'detail' => $pt, 'notice_doi' => null];
                }
            }
        }
        $titleClean = strip_tags((string) ($item['title'] ?? ''));
        $this->detectTitleEditorialNotices($titleClean, 'Europe PMC', $isRetracted, $hasCorrection, $hasErratum, $hasEoc, $notices);

        $pmid = isset($item['pmid']) ? (string) $item['pmid'] : '';
        $url = $doi !== null
            ? 'https://doi.org/' . $doi
            : ($pmid !== '' ? 'https://europepmc.org/article/MED/' . $pmid : '');

        return [
            'title' => $titleClean,
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $url,
            'is_retracted' => $isRetracted,
            'has_correction' => $hasCorrection,
            'has_erratum' => $hasErratum,
            'has_expression_of_concern' => $hasEoc,
            'notices' => $notices,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseDoajItem(array $item): array
    {
        $bib = is_array($item['bibjson'] ?? null) ? $item['bibjson'] : [];
        $authors = [];
        foreach (($bib['author'] ?? []) as $a) {
            if (is_array($a) && !empty($a['name'])) {
                $authors[] = (string) $a['name'];
            }
        }
        $doi = null;
        foreach (($bib['identifier'] ?? []) as $idObj) {
            if (is_array($idObj) && strtolower((string) ($idObj['type'] ?? '')) === 'doi' && !empty($idObj['id'])) {
                $doi = $this->normalizeCleanDoi((string) $idObj['id']);
                break;
            }
        }
        $url = '';
        foreach (($bib['link'] ?? []) as $lnk) {
            if (is_array($lnk) && !empty($lnk['url'])) {
                $url = (string) $lnk['url'];
                break;
            }
        }
        $year = isset($bib['year']) && is_numeric($bib['year']) ? (int) $bib['year'] : null;
        $jObj = is_array($bib['journal'] ?? null) ? $bib['journal'] : [];
        $volume = isset($jObj['volume']) && trim((string) $jObj['volume']) !== '' ? trim((string) $jObj['volume']) : null;
        $issue = isset($jObj['number']) && trim((string) $jObj['number']) !== '' ? trim((string) $jObj['number']) : null;
        $startP = trim((string) ($bib['start_page'] ?? ''));
        $endP = trim((string) ($bib['end_page'] ?? ''));
        $pages = $startP !== '' ? ($endP !== '' && $endP !== $startP ? $startP . '-' . $endP : $startP) : null;

        return [
            'title' => strip_tags((string) ($bib['title'] ?? '')),
            'authors' => $authors,
            'year' => $year,
            'venue' => (string) ($jObj['title'] ?? ''),
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : $url,
            'is_doaj' => true,
        ];
    }

    /**
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private function parseOpenLibraryItem(array $doc): array
    {
        $authors = is_array($doc['author_name'] ?? null) ? array_values($doc['author_name']) : [];
        $year = isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year']) ? (int) $doc['first_publish_year'] : null;
        $venue = is_array($doc['publisher'] ?? null) ? (string) ($doc['publisher'][0] ?? '') : '';
        $key = (string) ($doc['key'] ?? '');

        return [
            'title' => (string) ($doc['title'] ?? ''),
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'doi' => null,
            'url' => $key !== '' ? 'https://openlibrary.org' . $key : '',
        ];
    }

    /**
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private function parseDblpItem(array $info): array
    {
        $authors = [];
        $rawAuthors = $info['authors']['author'] ?? [];
        if (isset($rawAuthors['text'])) {
            $authors[] = (string) $rawAuthors['text'];
        } elseif (is_array($rawAuthors)) {
            foreach ($rawAuthors as $a) {
                if (is_array($a) && !empty($a['text'])) {
                    $authors[] = (string) $a['text'];
                } elseif (is_string($a) && $a !== '') {
                    $authors[] = $a;
                }
            }
        }
        $doi = $this->normalizeCleanDoi(isset($info['doi']) ? (string) $info['doi'] : null);
        $year = isset($info['year']) && is_numeric($info['year']) ? (int) $info['year'] : null;
        $venue = is_array($info['venue'] ?? null) ? (string) ($info['venue'][0] ?? '') : (string) ($info['venue'] ?? '');
        $volume = isset($info['volume']) && trim((string) $info['volume']) !== '' ? trim((string) $info['volume']) : null;
        $issue = isset($info['number']) && trim((string) $info['number']) !== '' ? trim((string) $info['number']) : null;
        $pages = isset($info['pages']) && trim((string) $info['pages']) !== '' ? trim((string) $info['pages']) : null;

        return [
            'title' => rtrim(strip_tags((string) ($info['title'] ?? '')), '.'),
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : (string) ($info['ee'] ?? ($info['url'] ?? '')),
        ];
    }

    /**
     * Parses arXiv Atom XML responses.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseArxivAtomCandidates(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$loaded) {
            return [];
        }

        $entries = $dom->getElementsByTagName('entry');
        $out = [];
        foreach ($entries as $entry) {
            $titleNodes = $entry->getElementsByTagName('title');
            $title = $titleNodes->length > 0 ? TextNormalizer::cleanWhitespace((string) $titleNodes->item(0)->textContent) : '';
            if ($title === '') {
                continue;
            }
            $authors = [];
            foreach ($entry->getElementsByTagName('name') as $nameNode) {
                $n = trim((string) $nameNode->textContent);
                if ($n !== '') {
                    $authors[] = $n;
                }
            }
            $year = null;
            $pubNodes = $entry->getElementsByTagName('published');
            if ($pubNodes->length > 0 && preg_match('/((?:19|20)\d{2})/', (string) $pubNodes->item(0)->textContent, $ym)) {
                $year = (int) $ym[1];
            }
            $idNodes = $entry->getElementsByTagName('id');
            $url = $idNodes->length > 0 ? trim((string) $idNodes->item(0)->textContent) : '';
            $doi = null;
            foreach ($entry->getElementsByTagName('doi') as $dNode) {
                $doi = $this->normalizeCleanDoi(trim((string) $dNode->textContent));
                break;
            }
            $out[] = [
                'title' => $title,
                'authors' => $authors,
                'year' => $year,
                'venue' => 'arXiv',
                'doi' => $doi,
                'url' => $doi !== null ? 'https://doi.org/' . $doi : $url,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private function parseOpenAireItem(array $item): ?array
    {
        $res = $item['metadata']['oaf:entity']['oaf:result'] ?? null;
        if (!is_array($res)) {
            return null;
        }
        $extractVal = static function (mixed $node): string {
            if (is_string($node)) {
                return $node;
            }
            if (is_array($node)) {
                if (isset($node['$']) && is_string($node['$'])) {
                    return $node['$'];
                }
                if (isset($node[0])) {
                    return is_array($node[0]) ? (string) ($node[0]['$'] ?? '') : (string) $node[0];
                }
            }
            return '';
        };

        $title = TextNormalizer::cleanWhitespace(strip_tags($extractVal($res['title'] ?? '')));
        if ($title === '') {
            return null;
        }
        $authors = [];
        $creators = $res['creator'] ?? [];
        if (isset($creators['$'])) {
            $authors[] = (string) $creators['$'];
        } elseif (is_array($creators)) {
            foreach ($creators as $c) {
                $n = $extractVal($c);
                if ($n !== '') {
                    $authors[] = $n;
                }
            }
        }
        $year = null;
        $dateStr = $extractVal($res['dateofacceptance'] ?? '');
        if (preg_match('/((?:19|20)\d{2})/', $dateStr, $ym)) {
            $year = (int) $ym[1];
        }
        $doi = null;
        $pids = $res['pid'] ?? [];
        if (isset($pids['$'])) {
            $pids = [$pids];
        }
        if (is_array($pids)) {
            foreach ($pids as $pid) {
                if (is_array($pid) && strtolower((string) ($pid['@classid'] ?? '')) === 'doi') {
                    $doi = $this->normalizeCleanDoi((string) ($pid['$'] ?? ''));
                    if ($doi !== null) {
                        break;
                    }
                }
            }
        }
        $venue = $extractVal($res['journal'] ?? ($res['publisher'] ?? ''));

        return [
            'title' => $title,
            'authors' => $authors,
            'year' => $year,
            'venue' => $venue,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : '',
        ];
    }

    /**
     * Extracts Highwire/Google Scholar/OJS Dublin Core HTML meta tags from a landing page.
     *
     * @return array<string, mixed>|null
     */
    private function extractScholarlyHtmlMeta(string $html, string $url): ?array
    {
        if (!preg_match_all('/<meta\s+[^>]*>/is', substr($html, 0, 49152), $tags)) {
            return null;
        }

        $title = '';
        $authors = [];
        $year = null;
        $doi = null;
        $venue = '';
        $volume = null;
        $issue = null;
        $firstPage = '';
        $lastPage = '';
        $isScholarlyTag = false;

        foreach ($tags[0] as $tag) {
            if (!preg_match('/(?:name|property)\s*=\s*["\']([^"\']+)["\']/i', $tag, $nm)) {
                continue;
            }
            if (!preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $tag, $cm)) {
                continue;
            }
            $name = strtolower(trim($nm[1]));
            $val = html_entity_decode(trim($cm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($val === '') {
                continue;
            }

            if ($name === 'citation_title' || $name === 'dc.title') {
                $isScholarlyTag = true;
                if ($title === '' || $name === 'citation_title') {
                    $title = $val;
                }
            } elseif ($name === 'og:title' && $title === '') {
                $title = $val;
            } elseif ($name === 'citation_author' || $name === 'dc.creator') {
                $isScholarlyTag = true;
                $authors[] = $val;
            } elseif (in_array($name, ['citation_publication_date', 'citation_date', 'dc.date'], true) && $year === null) {
                $isScholarlyTag = true;
                if (preg_match('/((?:19|20)\d{2})/', $val, $ym)) {
                    $year = (int) $ym[1];
                }
            } elseif (($name === 'citation_doi' || $name === 'dc.identifier.doi') && $doi === null) {
                $isScholarlyTag = true;
                $doi = $this->normalizeCleanDoi($val);
            } elseif ($name === 'citation_journal_title' && $venue === '') {
                $isScholarlyTag = true;
                $venue = $val;
            } elseif ($name === 'citation_volume' && $volume === null) {
                $volume = $val;
            } elseif ($name === 'citation_issue' && $issue === null) {
                $issue = $val;
            } elseif ($name === 'citation_firstpage' && $firstPage === '') {
                $firstPage = $val;
            } elseif ($name === 'citation_lastpage' && $lastPage === '') {
                $lastPage = $val;
            }
        }

        if ($title === '' || !$isScholarlyTag) {
            return null;
        }

        $pages = $firstPage !== '' ? ($lastPage !== '' && $lastPage !== $firstPage ? $firstPage . '-' . $lastPage : $firstPage) : null;

        return [
            'title' => TextNormalizer::cleanWhitespace($title),
            'authors' => array_values(array_unique($authors)),
            'year' => $year,
            'venue' => $venue,
            'volume' => $volume,
            'issue' => $issue,
            'pages' => $pages,
            'doi' => $doi,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : SecurityGuard::sanitizeHttpUrl($url),
            'is_scholarly_tag' => $isScholarlyTag,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $notices
     */
    private function detectTitleEditorialNotices(
        string $title,
        string $source,
        bool &$isRetracted,
        bool &$hasCorrection,
        bool &$hasErratum,
        bool &$hasEoc,
        array &$notices
    ): void {
        if ($title === '') {
            return;
        }
        if (preg_match('/^(?:RETRACTED\s*[:\-]|Retraction(?:\s+Notice|\s+of)?\s*[:\-])/i', $title)) {
            $isRetracted = true;
            $notices[] = ['type' => 'retraction', 'source' => $source, 'detail' => 'Title retraction prefix', 'notice_doi' => null];
        } elseif (preg_match('/^(?:Expression\s+of\s+Concern\s*[:\-]|Editorial\s+Expression\s+of\s+Concern)/i', $title)) {
            $hasEoc = true;
            $notices[] = ['type' => 'expression_of_concern', 'source' => $source, 'detail' => 'Title expression of concern prefix', 'notice_doi' => null];
        } elseif (preg_match('/^(?:Erratum\s*[:\-]|Corrigendum\s*[:\-])/i', $title)) {
            $hasErratum = true;
            $hasCorrection = true;
            $notices[] = ['type' => 'erratum', 'source' => $source, 'detail' => 'Title erratum/corrigendum prefix', 'notice_doi' => null];
        } elseif (preg_match('/^(?:Correction\s*[:\-]|Author\s+Correction\s*[:\-]|Publisher\s+Correction\s*[:\-])/i', $title)) {
            $hasCorrection = true;
            $notices[] = ['type' => 'correction', 'source' => $source, 'detail' => 'Title correction prefix', 'notice_doi' => null];
        }
    }

    /**
     * Fetches external URL headers/head HTML (bounded to 48 KB or </head>) for Link-Rot and OJS meta verification.
     *
     * @param array<string, string> $requests
     * @return array<string, array{status: int, body: string, error: string}>
     */
    private function fetchUrlMetaBatch(array $requests, string $userAgent, int $timeoutSeconds, float $deadline): array
    {
        if ($this->httpBatchTransport !== null) {
            return $this->fetchBatchWithCache($requests, $userAgent, $timeoutSeconds, $deadline);
        }

        $ctxScope = (int) ($this->options['context_id'] ?? 0);
        $cachePrefix = 'rc_url:' . $ctxScope . ':';
        $results = [];
        $pending = [];
        foreach ($requests as $key => $url) {
            $check = SecurityGuard::validateOutboundPublicUrl($url);
            if (!$check['allowed']) {
                $results[$key] = ['status' => 0, 'body' => '', 'error' => 'SSRF protection blocked unsafe URL: ' . $check['reason']];
                continue;
            }
            if ($this->cacheGet !== null) {
                $cached = ($this->cacheGet)($cachePrefix . $url);
                if (is_array($cached) && isset($cached['status'], $cached['body'])) {
                    $results[$key] = ['status' => (int) $cached['status'], 'body' => (string) $cached['body'], 'error' => ''];
                    continue;
                }
            }
            if (microtime(true) >= $deadline) {
                $results[$key] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                continue;
            }
            $pending[$key] = ['url' => $url, 'check' => $check, 'hops' => 0];
        }

        if ($pending === []) {
            return $results;
        }

        $multi = curl_multi_init();
        $concurrency = min(8, max(1, (int) $this->options['concurrency']));
        $queue = $pending;
        $active = [];

        $enqueue = function () use (&$queue, &$active, &$results, $multi, $userAgent, $timeoutSeconds, $deadline): bool {
            while ($queue !== []) {
                if (microtime(true) >= $deadline) {
                    foreach ($queue as $k => $entry) {
                        $results[$k] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                    }
                    $queue = [];
                    return false;
                }
                $key = array_key_first($queue);
                $entry = $queue[$key];
                unset($queue[$key]);

                $url = (string) $entry['url'];
                $check = $entry['check'];
                $buffer = '';
                $redirLocation = '';
                $ch = curl_init();
                $opts = [
                    CURLOPT_URL => $url,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                    CURLOPT_CONNECTTIMEOUT => min(3, $timeoutSeconds),
                    CURLOPT_TIMEOUT => min(5, $timeoutSeconds),
                    CURLOPT_USERAGENT => $userAgent,
                    CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*'],
                    CURLOPT_ENCODING => '',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_RESOLVE => ["{$check['host']}:{$check['port']}:{$check['resolved_ip']}"],
                    CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$redirLocation): int {
                        if (stripos($headerLine, 'location:') === 0) {
                            $redirLocation = trim(substr($headerLine, 9));
                        }
                        return strlen($headerLine);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer): int {
                        $buffer .= $chunk;
                        if (strlen($buffer) >= 49152 || stripos($buffer, '</head>') !== false) {
                            return 0; // Abort cleanly once <head> or 48KB is read
                        }
                        return strlen($chunk);
                    },
                ];
                if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                curl_setopt_array($ch, $opts);
                curl_multi_add_handle($multi, $ch);
                $active[spl_object_id($ch)] = [
                    'handle' => $ch,
                    'key' => $key,
                    'url' => $url,
                    'hops' => (int) $entry['hops'],
                    'orig_url' => (string) ($entry['orig_url'] ?? $url),
                    'buf' => &$buffer,
                    'redir' => &$redirLocation,
                ];
                unset($buffer, $redirLocation);
                return true;
            }
            return false;
        };

        for ($i = 0; $i < $concurrency; $i++) {
            if (!$enqueue()) {
                break;
            }
        }

        $running = 0;
        while ($active !== []) {
            $status = curl_multi_exec($multi, $running);
            while (($info = curl_multi_info_read($multi)) !== false) {
                $ch = $info['handle'];
                $id = spl_object_id($ch);
                if (!isset($active[$id])) {
                    continue;
                }
                $meta = $active[$id];
                unset($active[$id]);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                $body = substr((string) $meta['buf'], 0, 49152);
                $redirTarget = trim((string) $meta['redir']);

                curl_multi_remove_handle($multi, $ch);
                curl_close($ch);

                // Manually validate HTTP redirects through SSRF guard (up to 3 hops)
                if (in_array($code, [301, 302, 303, 307, 308], true) && $redirTarget !== '' && $meta['hops'] < 3 && microtime(true) < $deadline) {
                    $resolvedTarget = $this->resolveRedirectTarget($meta['url'], $redirTarget);
                    $redirCheck = $resolvedTarget !== '' ? SecurityGuard::validateOutboundPublicUrl($resolvedTarget) : ['allowed' => false, 'reason' => 'invalid_redirect'];
                    if ($redirCheck['allowed']) {
                        $queue[$meta['key']] = [
                            'url' => $redirCheck['url'],
                            'orig_url' => $meta['orig_url'],
                            'check' => $redirCheck,
                            'hops' => $meta['hops'] + 1,
                        ];
                        if (count($active) < $concurrency) {
                            $enqueue();
                        }
                        continue;
                    }
                    $results[$meta['key']] = ['status' => 0, 'body' => '', 'error' => 'SSRF protection blocked unsafe redirect: ' . ($redirCheck['reason'] ?? 'blocked')];
                    if (count($active) < $concurrency) {
                        $enqueue();
                    }
                    continue;
                }

                if ($code >= 200 && $code < 400 && ($body !== '' && (stripos($body, '</head>') !== false || strlen($body) >= 49152))) {
                    $err = '';
                }
                $results[$meta['key']] = ['status' => $code, 'body' => $body, 'error' => $err];
                if ($this->cacheSet !== null && in_array($code, [200, 404, 410], true)) {
                    ($this->cacheSet)($cachePrefix . $meta['orig_url'], ['status' => $code, 'body' => $body], (int) $this->options['cache_ttl_seconds']);
                }
                if (count($active) < $concurrency) {
                    $enqueue();
                }
            }
            if ($active === []) {
                break;
            }
            if (microtime(true) >= $deadline) {
                foreach ($active as $meta) {
                    $results[$meta['key']] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                    curl_multi_remove_handle($multi, $meta['handle']);
                    curl_close($meta['handle']);
                }
                $active = [];
                break;
            }
            if ($running > 0 && $status === CURLM_OK) {
                $sel = curl_multi_select($multi, 0.15);
                if ($sel === -1) {
                    usleep(10000);
                }
            }
        }
        curl_multi_close($multi);
        return $results;
    }

    private function resolveRedirectTarget(string $baseUrl, string $location): string
    {
        if (preg_match('/^https?:\/\//i', $location)) {
            return $location;
        }
        $parts = @parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $basePath = isset($parts['path']) ? dirname((string) $parts['path']) : '';
        return $origin . rtrim($basePath, '/') . '/' . $location;
    }

    private function extractHost(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    private function isHostTripped(string $url): bool
    {
        $host = $this->extractHost($url);
        return $host !== '' && !empty($this->hostTripped[$host]);
    }

    private function recordHostOutcome(string $url, int $status): void
    {
        $host = $this->extractHost($url);
        if ($host === '') {
            return;
        }

        $isSecondary = in_array($host, self::SECONDARY_HOSTS, true);

        if ($status === 429) {
            $this->hostRateLimits[$host] = ($this->hostRateLimits[$host] ?? 0) + 1;
            $limit = $isSecondary ? 1 : 2;
            if ($this->hostRateLimits[$host] >= $limit) {
                $this->hostTripped[$host] = true;
            }
            return;
        }

        if ($status === 0 || $status >= 500) {
            $this->hostFailures[$host] = ($this->hostFailures[$host] ?? 0) + 1;
            $limit = $isSecondary ? 2 : 4;
            if ($this->hostFailures[$host] >= $limit) {
                $this->hostTripped[$host] = true;
            }
            return;
        }

        // Healthy response resets consecutive failure counter
        $this->hostFailures[$host] = 0;
    }

    /**
     * @param array<string, string> $requests key => url
     * @return array<string, array{status: int, body: string, error: string}>
     */
    private function fetchBatchWithCache(array $requests, string $userAgent, int $timeoutSeconds, float $deadline): array
    {
        $ctxScope = (int) ($this->options['context_id'] ?? 0);
        $cachePrefix = 'rc_http:' . $ctxScope . ':';
        $results = [];
        $pending = [];

        foreach ($requests as $key => $url) {
            if ($this->cacheGet !== null) {
                $cached = ($this->cacheGet)($cachePrefix . $url);
                if (is_array($cached) && isset($cached['status'], $cached['body'])) {
                    $results[$key] = [
                        'status' => (int) $cached['status'],
                        'body' => (string) $cached['body'],
                        'error' => '',
                        'cached' => true,
                        'attempts' => 0,
                    ];
                    continue;
                }
            }

            if ($this->isHostTripped($url)) {
                $results[$key] = ['status' => 0, 'body' => '', 'error' => 'Host circuit breaker open'];
                continue;
            }

            if (microtime(true) >= $deadline) {
                $results[$key] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                continue;
            }

            $pending[$key] = $url;
        }

        if ($pending === []) {
            return $results;
        }

        if ($this->httpBatchTransport !== null) {
            // Respect per-host circuit breaker and deadline even when using a mock transport
            $concurrency = max(1, min(20, (int) $this->options['concurrency']));
            $chunks = array_chunk($pending, $concurrency, true);

            foreach ($chunks as $chunk) {
                if (microtime(true) >= $deadline) {
                    foreach ($chunk as $key => $url) {
                        $results[$key] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                    }
                    continue;
                }

                $activeChunk = [];
                foreach ($chunk as $key => $url) {
                    if ($this->isHostTripped($url)) {
                        $results[$key] = ['status' => 0, 'body' => '', 'error' => 'Host circuit breaker open'];
                    } else {
                        $activeChunk[$key] = $url;
                    }
                }

                if ($activeChunk === []) {
                    continue;
                }

                $batchResult = ($this->httpBatchTransport)($activeChunk, $userAgent);
                $retryQueue = [];
                foreach ($batchResult as $key => $resp) {
                    $url = $activeChunk[$key] ?? '';
                    $st = (int) ($resp['status'] ?? 0);
                    $isTransient = ($st === 0 || $st >= 500) && ($resp['error'] ?? '') !== 'Host circuit breaker open';
                    if ($isTransient && $url !== '' && (int) $this->options['max_retries'] > 0 && microtime(true) < $deadline) {
                        $retryQueue[$key] = $url;
                        continue;
                    }
                    $resp['cached'] = false;
                    $resp['attempts'] = 1;
                    $results[$key] = $resp;
                    if ($url !== '') {
                        $this->recordHostOutcome($url, $st);
                        if ($this->cacheSet !== null && in_array($st, [200, 404], true)) {
                            ($this->cacheSet)(
                                $cachePrefix . $url,
                                ['status' => $st, 'body' => (string) $resp['body']],
                                (int) $this->options['cache_ttl_seconds']
                            );
                        }
                    }
                }

                if ($retryQueue !== [] && microtime(true) < $deadline) {
                    $retryBatch = ($this->httpBatchTransport)($retryQueue, $userAgent);
                    foreach ($retryBatch as $key => $resp) {
                        $url = $retryQueue[$key] ?? '';
                        $st = (int) ($resp['status'] ?? 0);
                        $resp['cached'] = false;
                        $resp['attempts'] = 2;
                        $results[$key] = $resp;
                        if ($url !== '') {
                            $this->recordHostOutcome($url, $st);
                            if ($this->cacheSet !== null && in_array($st, [200, 404], true)) {
                                ($this->cacheSet)(
                                    $cachePrefix . $url,
                                    ['status' => $st, 'body' => (string) $resp['body']],
                                    (int) $this->options['cache_ttl_seconds']
                                );
                            }
                        }
                    }
                }
            }

            return $results;
        }

        // Production rolling-window multiplexed curl_multi pool
        $batchResult = $this->executeRollingCurlPool($pending, $userAgent, $timeoutSeconds, $deadline, $this->verifySsl);

        // Retry transient 5xx/network errors once (when max_retries > 0); fail closed on TLS cert errors
        $transientRetry = [];
        foreach ($batchResult as $key => $resp) {
            if (
                ($resp['status'] === 0 || $resp['status'] >= 500)
                && $resp['error'] !== 'Host circuit breaker open'
                && $resp['error'] !== 'Verification deadline reached'
                && !str_contains($resp['error'], 'SSL certificate')
                && !str_contains($resp['error'], 'CA cert')
                && !$this->isHostTripped($pending[$key])
                && (int) $this->options['max_retries'] > 0
            ) {
                $transientRetry[$key] = $pending[$key];
            }
        }

        if ($transientRetry !== [] && microtime(true) < ($deadline - 1.0)) {
            $retried = $this->executeRollingCurlPool($transientRetry, $userAgent, $timeoutSeconds, $deadline, $this->verifySsl);
            foreach ($retried as $key => $resp) {
                $resp['attempts'] = 2;
                $batchResult[$key] = $resp;
            }
        }

        foreach ($batchResult as $key => $resp) {
            $resp['cached'] = false;
            $resp['attempts'] = (int) ($resp['attempts'] ?? 1);
            $results[$key] = $resp;
            $url = $pending[$key] ?? '';
            if ($url !== '' && $this->cacheSet !== null && in_array($resp['status'], [200, 404], true)) {
                ($this->cacheSet)(
                    $cachePrefix . $url,
                    ['status' => $resp['status'], 'body' => $resp['body']],
                    (int) $this->options['cache_ttl_seconds']
                );
            }
        }

        return $results;
    }

    /**
     * Executes requests with a single persistent curl_multi handle and a rolling concurrency window
     * so fast HTTP/2 responses never stall behind slow sibling requests.
     *
     * @param array<string, string> $urls key => url
     * @return array<string, array{status: int, body: string, error: string}>
     */
    private function executeRollingCurlPool(
        array $urls,
        string $userAgent,
        int $timeoutSeconds,
        float $deadline,
        bool $verifySsl
    ): array {
        $multi = curl_multi_init();
        if (defined('CURLMOPT_PIPELINING') && defined('CURLPIPE_MULTIPLEX')) {
            @curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        }

        $concurrency = max(1, min(20, (int) $this->options['concurrency']));
        $connectTimeout = max(1, (int) $this->options['connect_timeout']);
        $queue = [];
        foreach ($urls as $k => $u) {
            $queue[$k] = ['url' => $u, 'hops' => 0, 'check' => null];
        }
        $activeHandles = []; // spl_object_id(CurlHandle) => ['handle' => CurlHandle, 'key' => string, 'url' => string, 'hops' => int, 'redir' => string]
        $out = [];

        $enqueueNext = function () use (&$queue, &$activeHandles, &$out, $multi, $userAgent, $timeoutSeconds, $connectTimeout, $deadline): bool {
            while ($queue !== []) {
                if (microtime(true) >= $deadline) {
                    foreach ($queue as $k => $entry) {
                        $out[$k] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                    }
                    $queue = [];
                    return false;
                }

                $key = array_key_first($queue);
                $entry = $queue[$key];
                unset($queue[$key]);
                $url = (string) $entry['url'];

                if ($this->isHostTripped($url)) {
                    $out[$key] = ['status' => 0, 'body' => '', 'error' => 'Host circuit breaker open'];
                    continue;
                }

                $this->throttleHostIfNeeded($url, $deadline);

                $remaining = max(1, (int) ceil($deadline - microtime(true)));
                $effTimeout = min($timeoutSeconds, $remaining);

                $redirLocation = '';
                $ch = curl_init();
                $opts = [
                    CURLOPT_URL => $url,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                    CURLOPT_CONNECTTIMEOUT => min($connectTimeout, $effTimeout),
                    CURLOPT_TIMEOUT => $effTimeout,
                    CURLOPT_USERAGENT => $userAgent,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                    CURLOPT_ENCODING => '',
                    CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$redirLocation): int {
                        if (stripos($headerLine, 'location:') === 0) {
                            $redirLocation = trim(substr($headerLine, 9));
                        }
                        return strlen($headerLine);
                    },
                ];
                if (!empty($entry['check']['resolved_ip'])) {
                    $opts[CURLOPT_RESOLVE] = ["{$entry['check']['host']}:{$entry['check']['port']}:{$entry['check']['resolved_ip']}"];
                }
                if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                if (defined('CURL_HTTP_VERSION_2TLS')) {
                    $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
                }
                if ($this->curlShare !== null && defined('CURLOPT_SHARE')) {
                    $opts[CURLOPT_SHARE] = $this->curlShare;
                }

                curl_setopt_array($ch, $opts);
                curl_multi_add_handle($multi, $ch);
                $activeHandles[spl_object_id($ch)] = [
                    'handle' => $ch,
                    'key' => $key,
                    'url' => $url,
                    'hops' => (int) $entry['hops'],
                    'redir' => &$redirLocation,
                ];
                unset($redirLocation);
                return true;
            }
            return false;
        };

        // Prime rolling window
        for ($i = 0; $i < $concurrency; $i++) {
            if (!$enqueueNext()) {
                break;
            }
        }

        $running = 0;
        while ($activeHandles !== []) {
            $status = curl_multi_exec($multi, $running);

            while (($info = curl_multi_info_read($multi)) !== false) {
                $ch = $info['handle'];
                $id = spl_object_id($ch);
                if (!isset($activeHandles[$id])) {
                    continue;
                }
                $meta = $activeHandles[$id];
                unset($activeHandles[$id]);

                $body = curl_multi_getcontent($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                $redirTarget = trim((string) $meta['redir']);

                curl_multi_remove_handle($multi, $ch);
                curl_close($ch);

                // Validate HTTP redirects through SSRF guard (up to 3 hops)
                if (in_array($httpCode, [301, 302, 303, 307, 308], true) && $redirTarget !== '' && $meta['hops'] < 3 && microtime(true) < $deadline) {
                    $resolvedTarget = $this->resolveRedirectTarget($meta['url'], $redirTarget);
                    $redirCheck = $resolvedTarget !== '' ? SecurityGuard::validateOutboundPublicUrl($resolvedTarget) : ['allowed' => false, 'reason' => 'invalid_redirect'];
                    if ($redirCheck['allowed']) {
                        $queue[$meta['key']] = [
                            'url' => $redirCheck['url'],
                            'hops' => $meta['hops'] + 1,
                            'check' => $redirCheck,
                        ];
                        if (count($activeHandles) < $concurrency) {
                            $enqueueNext();
                        }
                        continue;
                    }
                    $out[$meta['key']] = [
                        'status' => 0,
                        'body' => '',
                        'error' => 'SSRF protection blocked unsafe API redirect: ' . ($redirCheck['reason'] ?? 'blocked'),
                    ];
                    if (count($activeHandles) < $concurrency) {
                        $enqueueNext();
                    }
                    continue;
                }

                $out[$meta['key']] = [
                    'status' => $httpCode,
                    'body' => is_string($body) ? $body : '',
                    'error' => $err,
                ];

                $this->recordHostOutcome($meta['url'], $httpCode);

                // Keep the window filled as soon as a slot frees up
                if (count($activeHandles) < $concurrency) {
                    $enqueueNext();
                }
            }

            if ($activeHandles === []) {
                break;
            }

            if (microtime(true) >= $deadline) {
                // Abort any remaining in-flight handles cleanly so PHP never hits fatal timeout
                foreach ($activeHandles as $meta) {
                    $ch = $meta['handle'];
                    $out[$meta['key']] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                    curl_multi_remove_handle($multi, $ch);
                    curl_close($ch);
                }
                $activeHandles = [];
                foreach ($queue as $k => $u) {
                    $out[$k] = ['status' => 0, 'body' => '', 'error' => 'Verification deadline reached'];
                }
                $queue = [];
                break;
            }

            if ($running > 0 && $status === CURLM_OK) {
                $selected = curl_multi_select($multi, 0.15);
                if ($selected === -1) {
                    usleep(10000);
                }
            }
        }

        curl_multi_close($multi);
        return $out;
    }

    private function throttleHostIfNeeded(string $url, float $deadline): void
    {
        $minIntervalMs = (int) ($this->options['min_host_interval_ms'] ?? 0);
        if ($minIntervalMs <= 0) {
            return;
        }
        $host = $this->extractHost($url);
        if ($host === '') {
            return;
        }
        $now = microtime(true);
        $minIntervalSec = $minIntervalMs / 1000.0;
        if (isset($this->hostLastRequestAt[$host])) {
            $elapsed = $now - $this->hostLastRequestAt[$host];
            if ($elapsed < $minIntervalSec && ($now + ($minIntervalSec - $elapsed)) < $deadline) {
                usleep((int) round(($minIntervalSec - $elapsed) * 1000000));
            }
        }
        $this->hostLastRequestAt[$host] = microtime(true);
    }

    /**
     * @param array<string, mixed> $resp
     * @return array<string, mixed>
     */
    private function buildProvenanceEntry(string $sourceLabel, array $resp): array
    {
        $status = (int) ($resp['status'] ?? 0);
        $err = (string) ($resp['error'] ?? '');
        $outcome = 'error';
        if ($status === 200) {
            $outcome = 'ok';
        } elseif ($status === 404) {
            $outcome = 'not_found';
        } elseif ($status === 429) {
            $outcome = 'rate_limited';
        } elseif ($err === 'Host circuit breaker open') {
            $outcome = 'circuit_breaker_open';
        } elseif ($err === 'Verification deadline reached') {
            $outcome = 'deadline_reached';
        } elseif ($status >= 500 || $status === 0) {
            $outcome = 'unavailable';
        }

        return [
            'source' => $sourceLabel,
            'http_status' => $status,
            'outcome' => $outcome,
            'cached' => !empty($resp['cached']),
            'attempts' => (int) ($resp['attempts'] ?? 1),
            'error' => $err !== '' ? mb_substr($err, 0, 120, 'UTF-8') : null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $provenanceEntries
     */
    private function areAllProvenanceEntriesUnavailable(array $provenanceEntries): bool
    {
        if ($provenanceEntries === []) {
            return false;
        }
        foreach ($provenanceEntries as $entry) {
            $outcome = (string) ($entry['outcome'] ?? '');
            if ($outcome === 'ok' || $outcome === 'not_found') {
                return false;
            }
        }
        return true;
    }
}
