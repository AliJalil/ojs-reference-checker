<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use Normalizer;

class TextNormalizer
{
    /** @var array<string, string> */
    private const DIGIT_MAP = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * Fallback map for Arabic Presentation Forms-B & common ligatures when intl Normalizer is unavailable.
     *
     * @var array<string, string>
     */
    private const PRESENTATION_FORMS_MAP = [
        "\u{FE80}" => 'ء', "\u{FE81}" => 'آ', "\u{FE82}" => 'آ',
        "\u{FE83}" => 'أ', "\u{FE84}" => 'أ', "\u{FE85}" => 'ؤ', "\u{FE86}" => 'ؤ',
        "\u{FE87}" => 'إ', "\u{FE88}" => 'إ', "\u{FE89}" => 'ئ', "\u{FE8A}" => 'ئ',
        "\u{FE8B}" => 'ئ', "\u{FE8C}" => 'ئ',
        "\u{FE8D}" => 'ا', "\u{FE8E}" => 'ا',
        "\u{FE8F}" => 'ب', "\u{FE90}" => 'ب', "\u{FE91}" => 'ب', "\u{FE92}" => 'ب',
        "\u{FE93}" => 'ة', "\u{FE94}" => 'ة',
        "\u{FE95}" => 'ت', "\u{FE96}" => 'ت', "\u{FE97}" => 'ت', "\u{FE98}" => 'ت',
        "\u{FE99}" => 'ث', "\u{FE9A}" => 'ث', "\u{FE9B}" => 'ث', "\u{FE9C}" => 'ث',
        "\u{FE9D}" => 'ج', "\u{FE9E}" => 'ج', "\u{FE9F}" => 'ج', "\u{FEA0}" => 'ج',
        "\u{FEA1}" => 'ح', "\u{FEA2}" => 'ح', "\u{FEA3}" => 'ح', "\u{FEA4}" => 'ح',
        "\u{FEA5}" => 'خ', "\u{FEA6}" => 'خ', "\u{FEA7}" => 'خ', "\u{FEA8}" => 'خ',
        "\u{FEA9}" => 'د', "\u{FEAA}" => 'د',
        "\u{FEAB}" => 'ذ', "\u{FEAC}" => 'ذ',
        "\u{FEAD}" => 'ر', "\u{FEAE}" => 'ر',
        "\u{FEAF}" => 'ز', "\u{FEB0}" => 'ز',
        "\u{FEB1}" => 'س', "\u{FEB2}" => 'س', "\u{FEB3}" => 'س', "\u{FEB4}" => 'س',
        "\u{FEB5}" => 'ش', "\u{FEB6}" => 'ش', "\u{FEB7}" => 'ش', "\u{FEB8}" => 'ش',
        "\u{FEB9}" => 'ص', "\u{FEBA}" => 'ص', "\u{FEBB}" => 'ص', "\u{FEBC}" => 'ص',
        "\u{FEBD}" => 'ض', "\u{FEBE}" => 'ض', "\u{FEBF}" => 'ض', "\u{FEC0}" => 'ض',
        "\u{FEC1}" => 'ط', "\u{FEC2}" => 'ط', "\u{FEC3}" => 'ط', "\u{FEC4}" => 'ط',
        "\u{FEC5}" => 'ظ', "\u{FEC6}" => 'ظ', "\u{FEC7}" => 'ظ', "\u{FEC8}" => 'ظ',
        "\u{FEC9}" => 'ع', "\u{FECA}" => 'ع', "\u{FECB}" => 'ع', "\u{FECC}" => 'ع',
        "\u{FECD}" => 'غ', "\u{FECE}" => 'غ', "\u{FECF}" => 'غ', "\u{FED0}" => 'غ',
        "\u{FED1}" => 'ف', "\u{FED2}" => 'ف', "\u{FED3}" => 'ف', "\u{FED4}" => 'ف',
        "\u{FED5}" => 'ق', "\u{FED6}" => 'ق', "\u{FED7}" => 'ق', "\u{FED8}" => 'ق',
        "\u{FED9}" => 'ك', "\u{FEDA}" => 'ك', "\u{FEDB}" => 'ك', "\u{FEDC}" => 'ك',
        "\u{FEDD}" => 'ل', "\u{FEDE}" => 'ل', "\u{FEDF}" => 'ل', "\u{FEE0}" => 'ل',
        "\u{FEE1}" => 'م', "\u{FEE2}" => 'م', "\u{FEE3}" => 'م', "\u{FEE4}" => 'م',
        "\u{FEE5}" => 'ن', "\u{FEE6}" => 'ن', "\u{FEE7}" => 'ن', "\u{FEE8}" => 'ن',
        "\u{FEE9}" => 'ه', "\u{FEEA}" => 'ه', "\u{FEEB}" => 'ه', "\u{FEEC}" => 'ه',
        "\u{FEED}" => 'و', "\u{FEEE}" => 'و',
        "\u{FEEF}" => 'ى', "\u{FEF0}" => 'ى',
        "\u{FEF1}" => 'ي', "\u{FEF2}" => 'ي', "\u{FEF3}" => 'ي', "\u{FEF4}" => 'ي',
        "\u{FEF5}" => 'لآ', "\u{FEF6}" => 'لآ',
        "\u{FEF7}" => 'لأ', "\u{FEF8}" => 'لأ',
        "\u{FEF9}" => 'لإ', "\u{FEFA}" => 'لإ',
        "\u{FEFB}" => 'لا', "\u{FEFC}" => 'لا',
        "\u{FE70}" => '', "\u{FE71}" => '', "\u{FE72}" => '', "\u{FE74}" => '',
        "\u{FE76}" => '', "\u{FE77}" => '', "\u{FE78}" => '', "\u{FE79}" => '',
        "\u{FE7A}" => '', "\u{FE7B}" => '', "\u{FE7C}" => '', "\u{FE7D}" => '',
        "\u{FE7E}" => '', "\u{FE7F}" => '',
        // Common Presentation Forms-A ligatures
        "\u{FB50}" => 'ٱ', "\u{FB51}" => 'ٱ',
        "\u{FB56}" => 'پ', "\u{FB57}" => 'پ', "\u{FB58}" => 'پ', "\u{FB59}" => 'پ',
        "\u{FB7A}" => 'چ', "\u{FB7B}" => 'چ', "\u{FB7C}" => 'چ', "\u{FB7D}" => 'چ',
        "\u{FB8A}" => 'ژ', "\u{FB8B}" => 'ژ',
        "\u{FB8E}" => 'ک', "\u{FB8F}" => 'ک', "\u{FB90}" => 'ک', "\u{FB91}" => 'ک',
        "\u{FB92}" => 'گ', "\u{FB93}" => 'گ', "\u{FB94}" => 'گ', "\u{FB95}" => 'گ',
        "\u{FBFC}" => 'ی', "\u{FBFD}" => 'ی', "\u{FBFE}" => 'ی', "\u{FBFF}" => 'ی',
        "\u{FDF2}" => 'الله',
        "\u{FDFD}" => 'بسم الله الرحمن الرحيم',
        // Invisible directional control chars & BOM
        "\u{FEFF}" => '', "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '',
        "\u{200E}" => '', "\u{200F}" => '', "\u{202A}" => '', "\u{202B}" => '',
        "\u{202C}" => '', "\u{202D}" => '', "\u{202E}" => '', "\u{2066}" => '',
        "\u{2067}" => '', "\u{2068}" => '', "\u{2069}" => '',
    ];

    /** @var string[] */
    private const REVERSED_ARABIC_MARKERS = [
        'رداصملا', 'عجارملا', 'ثحبلا', 'ةمدقملا', 'ةمتاخلا', 'جئاتنلا',
        'ةلجملا', 'ةعبطلا', 'رادلا', 'ةعماجلا', 'ةساردلا', 'ميلعتلا',
        'ىلع', 'نم', 'يف', 'ىلا', 'نع', 'عم', 'اذه', 'هذه', 'يتلا', 'يذلا',
        'نورخاو', 'ةلجم', 'رادصا', 'ثوحب', 'مويلا', 'باتك', 'ددم',
        'ةيرصعلا', 'ةيبرعلا', 'ةيملاسلإا', 'ةيمالسالا', 'ملعلا', 'تايرظنلا',
    ];

    /** @var string[] */
    private const NORMAL_ARABIC_MARKERS = [
        'المصادر', 'المراجع', 'البحث', 'المقدمة', 'الخاتمة', 'النتائج',
        'المجلة', 'الطبعة', 'الدار', 'الجامعة', 'الدراسة', 'التعليم',
        'على', 'من', 'في', 'إلى', 'الى', 'عن', 'مع', 'هذا', 'هذه', 'التي', 'الذي',
        'وآخرون', 'واخرون', 'مجلة', 'إصدار', 'بحوث', 'اليوم', 'كتاب', 'عدد',
        'العصرية', 'العربية', 'الإسلامية', 'الاسلامية', 'العلم', 'النظريات',
    ];

    public static function normalizeDigits(string $text): string
    {
        return strtr($text, self::DIGIT_MAP);
    }

    public static function normalizeArabicPresentationForms(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // First apply explicit map for directional chars & ligatures
        $text = strtr($text, self::PRESENTATION_FORMS_MAP);

        // Apply Unicode NFKC when ext-intl is available (handles remaining compatibility chars)
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        // Normalize non-breaking spaces and soft hyphens
        $text = str_replace(["\u{00A0}", "\u{00AD}", "\u{202F}", "\u{2007}"], [' ', '', ' ', ' '], $text);

        return $text;
    }

    /**
     * Detects and fixes visual-order reversed Arabic text commonly produced by PDF extractors.
     */
    public static function fixReversedPdfArabic(string $text): string
    {
        if ($text === '' || !preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
            return $text;
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [$text];
        $fixedLines = [];

        foreach ($lines as $line) {
            if (!preg_match('/[\x{0600}-\x{06FF}]/u', $line)) {
                $fixedLines[] = $line;
                continue;
            }

            if (self::isLineArabicReversed($line)) {
                $fixedLines[] = self::reverseArabicRunsInLine($line);
            } else {
                $fixedLines[] = $line;
            }
        }

        return implode("\n", $fixedLines);
    }

    public static function isLineArabicReversed(string $line): bool
    {
        $reversedHits = 0;
        $normalHits = 0;

        $normalized = self::stripDiacritics($line);
        $tokens = preg_split('/[^\x{0600}-\x{06FF}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($tokens as $token) {
            if (in_array($token, self::REVERSED_ARABIC_MARKERS, true)) {
                $reversedHits++;
            }
            if (in_array($token, self::NORMAL_ARABIC_MARKERS, true)) {
                $normalHits++;
            }
        }

        if ($reversedHits > $normalHits && $reversedHits >= 1) {
            return true;
        }

        // Secondary heuristic: Arabic definite article "لا" at end of words instead of start "ال"
        if ($normalHits === 0 && count($tokens) >= 2) {
            $endsWithLa = 0;
            $startsWithAl = 0;
            foreach ($tokens as $token) {
                $len = mb_strlen($token, 'UTF-8');
                if ($len < 4) {
                    continue;
                }
                if (str_starts_with($token, 'ال')) {
                    $startsWithAl++;
                }
                if (str_ends_with($token, 'لا') || str_ends_with($token, 'ةم') || str_starts_with($token, 'ة')) {
                    $endsWithLa++;
                }
            }
            if ($endsWithLa >= 2 && $endsWithLa > $startsWithAl) {
                return true;
            }
        }

        return false;
    }

    private static function reverseArabicRunsInLine(string $line): string
    {
        // Reverse contiguous Arabic runs (including Arabic punctuation/spaces between Arabic words)
        // while keeping embedded LTR English words, DOIs, URLs, and digits intact.
        return (string) preg_replace_callback(
            '/([\x{0600}-\x{06FF}\x{064B}-\x{065F}\x{0670}]+(?:\s+[\x{0600}-\x{06FF}\x{064B}-\x{065F}\x{0670}]+)*)/u',
            static function (array $matches): string {
                $segment = $matches[1];
                $chars = preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY);
                if (!is_array($chars)) {
                    return $segment;
                }
                return implode('', array_reverse($chars));
            },
            $line
        );
    }

    public static function stripDiacritics(string $text): string
    {
        // Remove Arabic Tashkeel (harakat) and tatweel/kashida
        return (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
    }

    public static function normalizeArabicLetters(string $text): string
    {
        $text = self::stripDiacritics($text);
        $text = str_replace(
            ['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ؤ', 'ئ', 'ک', 'ی'],
            ['ا', 'ا', 'ا', 'ا', 'ي', 'ه', 'و', 'ي', 'ك', 'ي'],
            $text
        );
        return $text;
    }

    public static function normalizeForComparison(string $text): string
    {
        $text = self::normalizeArabicPresentationForms($text);
        $text = self::normalizeDigits($text);
        $text = self::normalizeArabicLetters($text);
        $text = mb_strtolower($text, 'UTF-8');

        // Keep only Unicode letters, numbers, and spaces
        $text = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    public static function cleanWhitespace(string $text): string
    {
        $text = self::normalizeArabicPresentationForms($text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        $text = (string) preg_replace('/\r\n|\r/u', "\n", $text);
        return trim($text);
    }

    public static function detectLanguage(string $text): string
    {
        $normalized = self::normalizeArabicPresentationForms($text);
        $arabicCount = preg_match_all('/[\x{0600}-\x{06FF}]/u', $normalized) ?: 0;
        $latinCount = preg_match_all('/[A-Za-z]/', $normalized) ?: 0;

        if ($arabicCount === 0 && $latinCount === 0) {
            return 'en';
        }

        return $arabicCount >= $latinCount * 0.35 ? 'ar' : 'en';
    }

    /**
     * UTF-8 safe similarity combining token Jaccard (60%) and character bigram Dice (40%).
     */
    public static function similarityScore(string $a, string $b): float
    {
        $normA = self::normalizeForComparison($a);
        $normB = self::normalizeForComparison($b);

        if ($normA === '' || $normB === '') {
            return 0.0;
        }
        if ($normA === $normB) {
            return 1.0;
        }

        // Token Jaccard similarity (drop very short 1-char stopwords unless string is tiny)
        $tokensA = array_values(array_unique(array_filter(
            explode(' ', $normA),
            static fn(string $t): bool => mb_strlen($t, 'UTF-8') > 1
        )));
        $tokensB = array_values(array_unique(array_filter(
            explode(' ', $normB),
            static fn(string $t): bool => mb_strlen($t, 'UTF-8') > 1
        )));

        if ($tokensA === []) {
            $tokensA = explode(' ', $normA);
        }
        if ($tokensB === []) {
            $tokensB = explode(' ', $normB);
        }

        $intersection = count(array_intersect($tokensA, $tokensB));
        $union = count(array_unique(array_merge($tokensA, $tokensB)));
        $jaccard = $union > 0 ? $intersection / $union : 0.0;

        // Character bigram Dice coefficient
        $bigramsA = self::charBigrams(str_replace(' ', '', $normA));
        $bigramsB = self::charBigrams(str_replace(' ', '', $normB));

        $dice = 0.0;
        $totalBigrams = count($bigramsA) + count($bigramsB);
        if ($totalBigrams > 0) {
            $countsA = array_count_values($bigramsA);
            $countsB = array_count_values($bigramsB);
            $overlap = 0;
            foreach ($countsA as $bg => $cntA) {
                if (isset($countsB[$bg])) {
                    $overlap += min($cntA, $countsB[$bg]);
                }
            }
            $dice = (2.0 * $overlap) / $totalBigrams;
        }

        // Containment bonus when a shorter title is an exact substring of a longer title (e.g., subtitle omitted)
        $shorter = mb_strlen($normA, 'UTF-8') <= mb_strlen($normB, 'UTF-8') ? $normA : $normB;
        $longer = $shorter === $normA ? $normB : $normA;
        $containmentBonus = 0.0;
        if (mb_strlen($shorter, 'UTF-8') >= 12 && str_contains($longer, $shorter)) {
            $ratio = mb_strlen($shorter, 'UTF-8') / max(1, mb_strlen($longer, 'UTF-8'));
            $containmentBonus = min(0.18, $ratio * 0.22);
        }

        $score = (0.60 * $jaccard) + (0.40 * $dice) + $containmentBonus;
        return round(min(1.0, max(0.0, $score)), 4);
    }

    /**
     * @return string[]
     */
    private static function charBigrams(string $text): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars) || count($chars) < 2) {
            return $chars ?: [];
        }

        $bigrams = [];
        $limit = count($chars) - 1;
        for ($i = 0; $i < $limit; $i++) {
            $bigrams[] = $chars[$i] . $chars[$i + 1];
        }

        return $bigrams;
    }

    /**
     * Removes Arabic prefixes (ال، وال، بال، لل، كال، فال، و، ب، ل) for fuzzy surname matching.
     */
    public static function normalizeArabicSurname(string $surname): string
    {
        $norm = self::normalizeForComparison($surname);
        $norm = (string) preg_replace('/^(وال|بال|كال|فال|لل|ال)/u', '', $norm);
        return trim($norm);
    }
}
