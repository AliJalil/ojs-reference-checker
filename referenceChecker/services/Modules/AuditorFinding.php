<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Standardized cross-module finding with unified severity and confidence models.
 */
final class AuditorFinding
{
    public const SEVERITY_BLOCKING = 'blocking';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_ADVISORY = 'advisory';
    public const SEVERITY_INFO = 'info';

    /** @var string[] */
    public const VALID_SEVERITIES = [
        self::SEVERITY_BLOCKING,
        self::SEVERITY_WARNING,
        self::SEVERITY_ADVISORY,
        self::SEVERITY_INFO,
    ];

    public readonly float $confidence;

    /**
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $location
     */
    public function __construct(
        public readonly string $moduleId,
        public readonly string $code,
        public readonly string $severity,
        float|int|string $confidence,
        public readonly string $messageEn,
        public readonly string $messageAr = '',
        public readonly string $titleEn = '',
        public readonly string $titleAr = '',
        public readonly array $evidence = [],
        public readonly array $location = [],
        public readonly string $suggestedActionEn = '',
        public readonly string $suggestedActionAr = ''
    ) {
        $this->confidence = self::normalizeConfidence($confidence)['score'];
    }

    /**
     * Maps module-specific severities onto the canonical 4-tier severity model.
     */
    public static function normalizeSeverity(string $rawSeverity): string
    {
        $s = strtolower(trim($rawSeverity));
        return match ($s) {
            'blocking', 'critical', 'error', 'high_risk', 'exact_duplication', 'major_discrepancy', 'major' => self::SEVERITY_BLOCKING,
            'warning', 'warn', 'deficiency', 'verification_required', 'verification_needed', 'review_needed', 'review_recommended', 'potential_duplication' => self::SEVERITY_WARNING,
            'advisory', 'recommendation', 'recommended', 'inconclusive', 'metadata_caption_note', 'minor' => self::SEVERITY_ADVISORY,
            default => self::SEVERITY_INFO,
        };
    }

    public static function severityRank(string $severity): int
    {
        return match ($severity) {
            self::SEVERITY_BLOCKING => 4,
            self::SEVERITY_WARNING => 3,
            self::SEVERITY_ADVISORY => 2,
            default => 1,
        };
    }

    /**
     * Normalizes numeric (0..1 or 0..100) or textual confidence into [0.0..1.0] and a confidence tier.
     *
     * @return array{score: float, tier: string}
     */
    public static function normalizeConfidence(float|int|string $rawConfidence): array
    {
        if (is_string($rawConfidence)) {
            $t = strtolower(trim($rawConfidence));
            $score = match ($t) {
                'high', 'certain', 'exact' => 0.92,
                'medium', 'moderate', 'probable' => 0.68,
                'low', 'weak', 'inconclusive' => 0.38,
                default => is_numeric($rawConfidence) ? (float) $rawConfidence : 0.70,
            };
        } else {
            $score = (float) $rawConfidence;
        }

        if ($score > 1.0 && $score <= 100.0) {
            $score /= 100.0;
        }
        $score = round(max(0.0, min(1.0, $score)), 3);

        $tier = $score >= 0.80 ? 'high' : ($score >= 0.55 ? 'medium' : 'low');
        return ['score' => $score, 'tier' => $tier];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $sev = self::normalizeSeverity($this->severity);
        $conf = self::normalizeConfidence($this->confidence);

        return [
            'module_id' => $this->moduleId,
            'code' => $this->code,
            'severity' => $sev,
            'confidence' => $conf['score'],
            'confidence_tier' => $conf['tier'],
            'title_en' => $this->titleEn !== '' ? $this->titleEn : $this->code,
            'title_ar' => $this->titleAr !== '' ? $this->titleAr : $this->code,
            'message_en' => $this->messageEn,
            'message_ar' => $this->messageAr !== '' ? $this->messageAr : $this->messageEn,
            'evidence' => $this->evidence,
            'location' => $this->location,
            'suggested_action_en' => $this->suggestedActionEn,
            'suggested_action_ar' => $this->suggestedActionAr !== '' ? $this->suggestedActionAr : $this->suggestedActionEn,
        ];
    }
}
