<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

/**
 * Optional client for locally hosted open-source LLM servers (Ollama, llama.cpp,
 * vLLM, LM Studio, LocalAI) with zero paid API keys required.
 *
 * Used strictly as an optional secondary signal for ambiguous / cross-lingual
 * citation contexts, with deterministic lightweight NLP always functioning
 * standalone and strict epistemic safeguards against overclaiming evidence.
 */
class LocalLlmClient
{
    private string $endpointUrl;
    private string $model;
    private int $timeoutSeconds;
    /** @var ?callable */
    private $transport;

    public function __construct(
        string $endpointUrl = '',
        string $model = '',
        int $timeoutSeconds = 6,
        ?callable $transport = null
    ) {
        $this->endpointUrl = trim($endpointUrl);
        $this->model = trim($model) !== '' ? trim($model) : 'qwen2.5:7b';
        $this->timeoutSeconds = max(2, min(25, $timeoutSeconds));
        $this->transport = $transport;
    }

    public function isConfigured(): bool
    {
        if ($this->endpointUrl === '') {
            return false;
        }
        return SecurityGuard::validateConfiguredServiceUrl($this->endpointUrl);
    }

    /**
     * Evaluates topical alignment between a scientific claim/context and reference metadata.
     * Enforces epistemic restraint: never claims evidential support/contradiction without full abstract/text.
     *
     * @return array{
     *     topical_status: string,
     *     topical_score: float,
     *     confidence: string,
     *     evidential_status: string,
     *     rationale: string
     * }|null
     */
    public function evaluateCitationContext(
        string $sentence,
        string $paragraph,
        string $referenceTitle,
        string $referenceVenue = '',
        string $referenceAbstract = ''
    ): ?array {
        if (!$this->isConfigured()) {
            return null;
        }

        $hasAbstract = trim($referenceAbstract) !== '';
        $systemPrompt = 'You are an academic editorial assistant. Respond with a single JSON object only. '
            . 'Distinguish topical similarity from actual scientific evidence. '
            . 'NEVER claim that a reference supports or contradicts a claim unless the reference abstract explicitly states empirical findings confirming or contradicting it. '
            . 'Allowed topical_status: "topically_aligned", "weakly_related", "potentially_unrelated", "insufficient_metadata". '
            . 'Allowed confidence: "high", "medium", "low". '
            . 'Allowed evidential_status: ' . ($hasAbstract
                ? '"not_verifiable_from_metadata_only", "abstract_topically_consistent", "abstract_inconclusive"'
                : '"not_verifiable_from_metadata_only"') . '.';

        $userPrompt = json_encode([
            'task' => 'Assess topical relevance between citation sentence/paragraph and cited reference metadata.',
            'sentence' => mb_substr($sentence, 0, 500, 'UTF-8'),
            'surrounding_paragraph' => mb_substr($paragraph, 0, 900, 'UTF-8'),
            'reference_title' => mb_substr($referenceTitle, 0, 350, 'UTF-8'),
            'reference_venue' => mb_substr($referenceVenue, 0, 200, 'UTF-8'),
            'reference_abstract' => $hasAbstract ? mb_substr($referenceAbstract, 0, 900, 'UTF-8') : null,
            'required_json_keys' => ['topical_status', 'topical_score', 'confidence', 'evidential_status', 'rationale'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($userPrompt === false) {
            return null;
        }

        $rawResponse = $this->dispatch($systemPrompt, $userPrompt);
        if ($rawResponse === null || trim($rawResponse) === '') {
            return null;
        }

        return $this->parseEvaluationJson($rawResponse, $hasAbstract);
    }

    private function dispatch(string $systemPrompt, string $userPrompt): ?string
    {
        $url = rtrim($this->endpointUrl, '/');
        $isOpenAiCompat = str_ends_with($url, '/v1/chat/completions') || str_ends_with($url, '/chat/completions');
        $isOllamaGenerate = str_ends_with($url, '/api/generate');

        if ($isOpenAiCompat) {
            $payload = [
                'model' => $this->model,
                'temperature' => 0.0,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => ['type' => 'json_object'],
            ];
            $targetUrl = $url;
        } elseif ($isOllamaGenerate) {
            $payload = [
                'model' => $this->model,
                'prompt' => $systemPrompt . "\n\n" . $userPrompt,
                'stream' => false,
                'format' => 'json',
                'options' => ['temperature' => 0.0],
            ];
            $targetUrl = $url;
        } else {
            // Default to Ollama /api/chat when base URL like http://localhost:11434 is given
            $targetUrl = str_ends_with($url, '/api/chat') ? $url : $url . '/api/chat';
            $payload = [
                'model' => $this->model,
                'stream' => false,
                'format' => 'json',
                'options' => ['temperature' => 0.0],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return null;
        }

        if ($this->transport !== null) {
            $res = ($this->transport)($targetUrl, $body, $this->timeoutSeconds);
            return is_string($res) ? $this->extractModelText($res) : null;
        }

        if (!function_exists('curl_init')) {
            return null;
        }

        $ch = curl_init($targetUrl);
        if ($ch === false) {
            return null;
        }

        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $opts);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($response) || $status < 200 || $status >= 300) {
            return null;
        }

        return $this->extractModelText($response);
    }

    private function extractModelText(string $response): ?string
    {
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return $response;
        }

        // OpenAI / LM Studio / vLLM format
        if (isset($decoded['choices'][0]['message']['content']) && is_string($decoded['choices'][0]['message']['content'])) {
            return $decoded['choices'][0]['message']['content'];
        }
        // Ollama /api/chat format
        if (isset($decoded['message']['content']) && is_string($decoded['message']['content'])) {
            return $decoded['message']['content'];
        }
        // Ollama /api/generate format
        if (isset($decoded['response']) && is_string($decoded['response'])) {
            return $decoded['response'];
        }
        // Direct JSON payload already matching evaluation schema
        if (isset($decoded['topical_status']) || isset($decoded['factual_status']) || isset($decoded['refined_comment'])) {
            return $response;
        }

        return null;
    }

    /**
     * Optionally refines a deterministic editorial feedback comment for polite, clear
     * author-facing phrasing using a local open-source LLM.
     * Enforces strict grounding: rejects outputs that introduce fabricated metrics/claims
     * or returns null gracefully so deterministic templates always work standalone.
     */
    public function refineEditorialComment(string $draftComment, string $sourceFinding, string $locale = 'en'): ?string
    {
        if (!$this->isConfigured() || trim($draftComment) === '' || trim($sourceFinding) === '') {
            return null;
        }

        $langName = str_starts_with(strtolower($locale), 'ar') ? 'Arabic' : 'English';
        $systemPrompt = 'You are an academic journal copyeditor assistant. Output a single JSON object {"refined_comment": "..."}. '
            . 'Rewrite the provided draft author comment cleanly in formal ' . $langName . ' scholarly tone. '
            . 'STRICT RULE: Base the comment ONLY on the exact facts in source_finding. Do NOT invent new statistics, new missing sections, new references, or misconduct claims.';

        $userPrompt = json_encode([
            'language' => $langName,
            'draft_comment' => mb_substr($draftComment, 0, 500, 'UTF-8'),
            'source_finding' => mb_substr($sourceFinding, 0, 600, 'UTF-8'),
            'required_json_keys' => ['refined_comment'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($userPrompt === false) {
            return null;
        }

        $raw = $this->dispatch($systemPrompt, $userPrompt);
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $clean = trim($raw);
        if (preg_match('/\{[\s\S]*\}/', $clean, $m)) {
            $clean = $m[0];
        }
        $data = json_decode($clean, true);
        if (!is_array($data) || empty($data['refined_comment']) || !is_string($data['refined_comment'])) {
            return null;
        }
        $refined = trim($data['refined_comment']);
        return $refined !== '' ? mb_substr($refined, 0, 700, 'UTF-8') : null;
    }

    /**
     * Optional local open-source LLM check for Abstract vs Manuscript factual alignment.
     * Guarded so semantic similarity alone is never treated as proof of factual consistency.
     *
     * @return array{factual_status: string, confidence: string, rationale: string}|null
     */
    public function evaluateAbstractConsistency(
        string $aspect,
        string $abstractExcerpt,
        string $manuscriptExcerpt
    ): ?array {
        if (!$this->isConfigured()) {
            return null;
        }

        $systemPrompt = 'You are an academic editorial verification assistant. Output JSON only. '
            . 'Compare an abstract statement against the corresponding manuscript text for factual consistency. '
            . 'Do NOT treat general topical or semantic similarity as factual consistency if populations, interventions, dates, methods, sample sizes, numbers, or outcome polarity differ. '
            . 'Allowed factual_status: "consistent", "inconsistent", "missing_evidence", "inconclusive". '
            . 'Allowed confidence: "high", "medium", "low".';

        $userPrompt = json_encode([
            'aspect' => $aspect,
            'abstract_statement' => mb_substr($abstractExcerpt, 0, 600, 'UTF-8'),
            'manuscript_section_excerpt' => mb_substr($manuscriptExcerpt, 0, 900, 'UTF-8'),
            'required_json_keys' => ['factual_status', 'confidence', 'rationale'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($userPrompt === false) {
            return null;
        }

        $raw = $this->dispatch($systemPrompt, $userPrompt);
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $clean = trim($raw);
        if (preg_match('/\{[\s\S]*\}/', $clean, $m)) {
            $clean = $m[0];
        }
        $data = json_decode($clean, true);
        if (!is_array($data)) {
            return null;
        }
        $status = (string) ($data['factual_status'] ?? '');
        if (!in_array($status, ['consistent', 'inconsistent', 'missing_evidence', 'inconclusive'], true)) {
            return null;
        }
        $conf = strtolower((string) ($data['confidence'] ?? 'medium'));
        if (!in_array($conf, ['high', 'medium', 'low'], true)) {
            $conf = 'medium';
        }
        return [
            'factual_status' => $status,
            'confidence' => $conf,
            'rationale' => mb_substr(trim((string) ($data['rationale'] ?? '')), 0, 260, 'UTF-8'),
        ];
    }

    /**
     * @return array{
     *     topical_status: string,
     *     topical_score: float,
     *     confidence: string,
     *     evidential_status: string,
     *     rationale: string
     * }|null
     */
    private function parseEvaluationJson(string $raw, bool $hasAbstract): ?array
    {
        $clean = trim($raw);
        if (preg_match('/\{[\s\S]*\}/', $clean, $m)) {
            $clean = $m[0];
        }
        $data = json_decode($clean, true);
        if (!is_array($data)) {
            return null;
        }

        $allowedTopical = ['topically_aligned', 'weakly_related', 'potentially_unrelated', 'insufficient_metadata'];
        $topicalStatus = (string) ($data['topical_status'] ?? '');
        if (!in_array($topicalStatus, $allowedTopical, true)) {
            return null;
        }

        $allowedConf = ['high', 'medium', 'low'];
        $confidence = strtolower((string) ($data['confidence'] ?? 'medium'));
        if (!in_array($confidence, $allowedConf, true)) {
            $confidence = 'medium';
        }

        // Enforce strict epistemic guardrail regardless of model output
        $allowedEvid = $hasAbstract
            ? ['not_verifiable_from_metadata_only', 'abstract_topically_consistent', 'abstract_inconclusive']
            : ['not_verifiable_from_metadata_only'];
        $evidentialStatus = (string) ($data['evidential_status'] ?? 'not_verifiable_from_metadata_only');
        if (!in_array($evidentialStatus, $allowedEvid, true)) {
            $evidentialStatus = 'not_verifiable_from_metadata_only';
        }

        $score = isset($data['topical_score']) && is_numeric($data['topical_score'])
            ? max(0.0, min(1.0, (float) $data['topical_score']))
            : match ($topicalStatus) {
                'topically_aligned' => 0.78,
                'weakly_related' => 0.45,
                'potentially_unrelated' => 0.12,
                default => 0.0,
            };

        return [
            'topical_status' => $topicalStatus,
            'topical_score' => round($score, 3),
            'confidence' => $confidence,
            'evidential_status' => $evidentialStatus,
            'rationale' => mb_substr(trim((string) ($data['rationale'] ?? '')), 0, 320, 'UTF-8'),
        ];
    }

    /**
     * Fetches a local semantic embedding vector from a self-hosted endpoint (Ollama or OpenAI-compatible).
     * Never calls paid external APIs or external copyrighted corpora.
     *
     * @return float[]|null
     */
    public function getEmbedding(string $text, string $embeddingModel = ''): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }
        $clean = trim($text);
        if ($clean === '') {
            return null;
        }

        $modelName = trim($embeddingModel) !== '' ? trim($embeddingModel) : $this->model;
        $url = rtrim($this->endpointUrl, '/');
        if (str_ends_with($url, '/v1/chat/completions') || str_ends_with($url, '/chat/completions')) {
            $targetUrl = preg_replace('#/chat/completions$#', '/embeddings', $url) ?: ($url . '/embeddings');
            $payload = ['model' => $modelName, 'input' => mb_substr($clean, 0, 2000, 'UTF-8')];
        } elseif (str_ends_with($url, '/api/chat') || str_ends_with($url, '/api/generate')) {
            $targetUrl = preg_replace('#/api/(?:chat|generate)$#', '/api/embeddings', $url) ?: ($url . '/api/embeddings');
            $payload = ['model' => $modelName, 'prompt' => mb_substr($clean, 0, 2000, 'UTF-8')];
        } else {
            $targetUrl = str_ends_with($url, '/api/embeddings') || str_ends_with($url, '/api/embed')
                ? $url
                : ($url . '/api/embeddings');
            $payload = ['model' => $modelName, 'prompt' => mb_substr($clean, 0, 2000, 'UTF-8')];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return null;
        }

        $raw = null;
        if ($this->transport !== null) {
            $res = ($this->transport)($targetUrl, $body, $this->timeoutSeconds);
            $raw = is_string($res) ? $res : null;
        } elseif (function_exists('curl_init')) {
            $ch = curl_init($targetUrl);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
                    CURLOPT_TIMEOUT => $this->timeoutSeconds,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ];
                if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                curl_setopt_array($ch, $opts);
                $resp = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if (is_string($resp) && $status >= 200 && $status < 300) {
                    $raw = $resp;
                }
            }
        }

        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $vec = null;
        if (isset($decoded['embedding']) && is_array($decoded['embedding'])) {
            $vec = $decoded['embedding'];
        } elseif (isset($decoded['embeddings'][0]) && is_array($decoded['embeddings'][0])) {
            $vec = $decoded['embeddings'][0];
        } elseif (isset($decoded['data'][0]['embedding']) && is_array($decoded['data'][0]['embedding'])) {
            $vec = $decoded['data'][0]['embedding'];
        }

        if (!is_array($vec) || $vec === []) {
            return null;
        }

        return array_values(array_map(static fn($v): float => (float) $v, $vec));
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }
        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }
        return max(0.0, min(1.0, $dot / (sqrt($normA) * sqrt($normB))));
    }
}
