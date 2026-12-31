<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

/**
 * Advanced Citation Context Intelligence module.
 *
 * Performs bilingual (Arabic & English) sentence/paragraph context extraction,
 * scientific claim identification, unsupported claim detection, topical relevance
 * vs. evidential restraint analysis, and citation repetition/concentration auditing
 * using lightweight NLP techniques and optional locally hosted open-source models.
 */
class CitationContextAnalyzer
{
    /** @var string[] */
    private const EN_STOPWORDS = [
        'the', 'and', 'for', 'that', 'with', 'this', 'from', 'are', 'was', 'were', 'been', 'have',
        'has', 'had', 'not', 'but', 'they', 'their', 'which', 'when', 'where', 'who', 'what',
        'into', 'also', 'such', 'than', 'then', 'more', 'most', 'some', 'many', 'other', 'each',
        'between', 'among', 'during', 'through', 'about', 'against', 'above', 'below', 'under',
        'over', 'after', 'before', 'both', 'all', 'any', 'can', 'could', 'may', 'might', 'will',
        'would', 'should', 'must', 'being', 'using', 'used', 'based', 'study', 'studies',
        'research', 'paper', 'article', 'results', 'findings', 'analysis', 'method', 'methods',
        'approach', 'effect', 'effects', 'impact', 'role', 'case', 'cases', 'review', 'journal',
        'international', 'press', 'vol', 'pp', 'doi', 'http', 'https', 'org', 'com', 'et', 'al',
        'show', 'shows', 'showed', 'shown', 'found', 'indicate', 'indicated', 'suggest', 'however',
        'therefore', 'thus', 'moreover', 'furthermore', 'although', 'while', 'whereas', 'since',
        'because', 'due', 'one', 'two', 'three', 'first', 'second', 'third', 'new', 'high', 'low',
    ];

    /** @var string[] */
    private const AR_STOPWORDS = [
        'في', 'من', 'على', 'الى', 'إلى', 'عن', 'مع', 'هذا', 'هذه', 'ذلك', 'تلك', 'التي', 'الذي',
        'الذين', 'اللواتي', 'كما', 'حيث', 'بين', 'خلال', 'عبر', 'عند', 'منذ', 'قبل', 'بعد',
        'حول', 'ضد', 'تحت', 'فوق', 'دون', 'غير', 'سوى', 'كل', 'بعض', 'جميع', 'معظم', 'أكثر',
        'اكثر', 'اقل', 'أقل', 'كان', 'كانت', 'يكون', 'تكون', 'ليس', 'ليست', 'قد', 'لقد', 'سوف',
        'ان', 'أن', 'إن', 'او', 'أو', 'ثم', 'بل', 'لكن', 'لأن', 'لان', 'اذا', 'إذا', 'ما', 'لا',
        'لم', 'لن', 'هو', 'هي', 'هم', 'هن', 'نحن', 'انا', 'أنا', 'دراسة', 'الدراسة', 'بحث',
        'البحث', 'رسالة', 'اطروحة', 'أطروحة', 'تحليل', 'منهج', 'منهجية', 'نتائج', 'النتائج',
        'اثر', 'أثر', 'تاثير', 'تأثير', 'دور', 'علاقة', 'العلاقة', 'مجلة', 'دار', 'النشر',
        'جامعة', 'كلية', 'قسم', 'العدد', 'المجلد', 'صفحة', 'ط', 'ص', 'د', 'ع', 'م', 'وآخرون',
        'واخرون', 'بشكل', 'خلال', 'ضمن', 'وفق', 'وفقا', 'وفقاً', 'بناء', 'عليها', 'عليه', 'فيها',
        'فيه', 'منها', 'منه', 'الها', 'إليها', 'إليه', 'اليها', 'اليه', 'الى', 'حالة', 'حالات',
    ];

    /**
     * Bilingual scientific concept bridge mapping canonical concept => [English stems/phrases, Arabic stems/phrases, domain].
     *
     * @var array<string, array{en: string[], ar: string[], domain: string}>
     */
    private const BILINGUAL_CONCEPTS = [
        'deep_learning' => [
            'en' => ['deep learning', 'neural network', 'neural networks', 'cnn', 'lstm', 'transformer', 'transformers'],
            'ar' => ['التعلم العميق', 'تعلم عميق', 'الشبكات العصبية', 'شبكات عصبية', 'الشبكة العصبية'],
            'domain' => 'cs_ai',
        ],
        'machine_learning' => [
            'en' => ['machine learning', 'artificial intelligence', 'ai', 'classification', 'clustering', 'random forest', 'svm'],
            'ar' => ['تعلم الالة', 'التعلم الالي', 'الذكاء الاصطناعي', 'ذكاء اصطناعي', 'التصنيف الالي'],
            'domain' => 'cs_ai',
        ],
        'nlp' => [
            'en' => ['natural language processing', 'nlp', 'text mining', 'sentiment analysis', 'language model', 'llm'],
            'ar' => ['معالجة اللغة الطبيعية', 'معالجة اللغات', 'تحليل المشاعر', 'نماذج اللغة', 'التنقيب النصي'],
            'domain' => 'cs_ai',
        ],
        'cybersecurity' => [
            'en' => ['cybersecurity', 'information security', 'encryption', 'intrusion detection', 'malware', 'blockchain'],
            'ar' => ['الامن السيبراني', 'امن المعلومات', 'التشفير', 'كشف التسلل', 'سلاسل الكتل', 'البلوكشين'],
            'domain' => 'cs_ai',
        ],
        'medical_imaging' => [
            'en' => ['medical imaging', 'radiology', 'mri', 'ct scan', 'x-ray', 'ultrasound', 'diagnostic imaging'],
            'ar' => ['التصوير الطبي', 'الاشعة', 'الرنين المغناطيسي', 'التصوير المقطعي', 'التشخيص الطبي'],
            'domain' => 'medicine_health',
        ],
        'diabetes' => [
            'en' => ['diabetes', 'diabetic', 'glycemic', 'insulin', 'blood glucose', 'hba1c'],
            'ar' => ['السكري', 'مرض السكر', 'الانسلين', 'الانسولين', 'سكر الدم'],
            'domain' => 'medicine_health',
        ],
        'cardiovascular' => [
            'en' => ['cardiovascular', 'hypertension', 'heart failure', 'coronary', 'myocardial', 'blood pressure'],
            'ar' => ['القلب والاوعية', 'ضغط الدم', 'ارتفاع ضغط', 'امراض القلب', 'الشرايين'],
            'domain' => 'medicine_health',
        ],
        'cancer' => [
            'en' => ['cancer', 'oncology', 'tumor', 'tumour', 'carcinoma', 'chemotherapy', 'metastasis'],
            'ar' => ['السرطان', 'الاورام', 'ورم', 'العلاج الكيميائي', 'سرطان'],
            'domain' => 'medicine_health',
        ],
        'covid_19' => [
            'en' => ['covid', 'covid-19', 'sars-cov-2', 'coronavirus', 'pandemic'],
            'ar' => ['كوفيد', 'كورونا', 'جائحة كورونا', 'فيروس كورونا'],
            'domain' => 'medicine_health',
        ],
        'dentistry' => [
            'en' => ['dental', 'dentistry', 'implant', 'implants', 'orthodontic', 'periodontal', 'oral health'],
            'ar' => ['طب الاسنان', 'زراعة الاسنان', 'تقويم الاسنان', 'صحة الفم', 'اللثة'],
            'domain' => 'dentistry',
        ],
        'higher_education' => [
            'en' => ['higher education', 'university', 'universities', 'academic performance', 'student achievement', 'pedagogy', 'curriculum', 'e-learning', 'blended learning'],
            'ar' => ['التعليم الجامعي', 'التعليم العالي', 'الجامعات', 'التحصيل الدراسي', 'التحصيل العلمي', 'المناهج', 'التعليم الالكتروني', 'التدريس التفاعلي', 'الطلبة'],
            'domain' => 'education',
        ],
        'law_jurisprudence' => [
            'en' => ['law', 'legal', 'legislation', 'jurisprudence', 'constitutional', 'criminal', 'civil code', 'court', 'statute'],
            'ar' => ['القانون', 'التشريع', 'الفقه', 'الدستوري', 'الجنائي', 'المدني', 'المحكمة', 'القضاء', 'النصوص القانونية'],
            'domain' => 'law_humanities',
        ],
        'economics_finance' => [
            'en' => ['economic', 'economics', 'financial', 'gdp', 'inflation', 'monetary', 'banking', 'investment', 'stock market'],
            'ar' => ['الاقتصاد', 'الاقتصادي', 'المالي', 'الناتج المحلي', 'التضخم', 'المصارف', 'البنوك', 'الاستثمار', 'الاسواق المالية'],
            'domain' => 'economics_business',
        ],
        'climate_environment' => [
            'en' => ['climate change', 'global warming', 'carbon emissions', 'renewable energy', 'sustainability', 'pollution'],
            'ar' => ['التغير المناخي', 'تغير المناخ', 'الاحتباس الحراري', 'انبعاثات الكربون', 'الطاقة المتجددة', 'الاستدامة', 'التلوث'],
            'domain' => 'agriculture_env',
        ],
        'astrophysics_space' => [
            'en' => ['astrophysics', 'cosmology', 'galaxy', 'galaxies', 'exoplanet', 'black hole', 'quantum gravity'],
            'ar' => ['الفيزياء الفلكية', 'علم الكون', 'المجرات', 'الثقوب السوداء', 'الكواكب الخارجية'],
            'domain' => 'physics_space',
        ],
        'citation_bibliometrics' => [
            'en' => ['citation', 'citations', 'bibliometric', 'peer review', 'scholarly publishing', 'open access', 'retraction'],
            'ar' => ['الاستشهادات', 'المصادر والمراجع', 'التوثيق العلمي', 'التحكيم العلمي', 'النشر العلمي', 'الوصول المفتوح'],
            'domain' => 'library_info',
        ],
    ];

    /**
     * Domain keyword indicators for coarse domain-mismatch detection.
     *
     * @var array<string, string[]>
     */
    private const DOMAIN_KEYWORDS = [
        'cs_ai' => ['algorithm', 'neural', 'software', 'dataset', 'transformer', 'network', 'computing', 'cloud', 'cyber', 'خوارزم', 'برمج', 'حوسب', 'شبك', 'ذكاء', 'بيانات', 'رقم'],
        'medicine_health' => ['patient', 'patients', 'clinical', 'disease', 'therapy', 'diagnosis', 'hospital', 'mortality', 'symptom', 'vaccine', 'مرض', 'مرضى', 'سرير', 'تشخيص', 'علاج', 'دواء', 'صحي', 'طبي', 'مستشف'],
        'dentistry' => ['dental', 'tooth', 'teeth', 'implant', 'periodontal', 'orthodontic', 'endodontic', 'oral', 'اسنان', 'الاسنان', 'لثة', 'ضرس'],
        'education' => ['student', 'students', 'teacher', 'curriculum', 'classroom', 'learning', 'pedagogy', 'school', 'university', 'طالب', 'طلبة', 'طلاب', 'تعليم', 'تدريس', 'منهج', 'تحصيل', 'مدرس', 'جامع'],
        'law_humanities' => ['legal', 'statute', 'court', 'judicial', 'constitutional', 'jurisdiction', 'contract', 'penalty', 'قانون', 'تشريع', 'قضائ', 'محكم', 'دستور', 'عقوب', 'فقه', 'شرع'],
        'economics_business' => ['market', 'inflation', 'fiscal', 'monetary', 'bank', 'portfolio', 'revenue', 'firm', 'gdp', 'اقتصاد', 'تضخم', 'مصرف', 'بنك', 'استثمار', 'مالي', 'سوق', 'نقد'],
        'agriculture_env' => ['soil', 'crop', 'irrigation', 'yield', 'climate', 'emission', 'watershed', 'biodiversity', 'ترب', 'محصول', 'زراع', 'ري', 'مناخ', 'بيئ', 'تلوث'],
        'physics_space' => ['quantum', 'photon', 'galaxy', 'cosmology', 'relativity', 'exoplanet', 'astrophysics', 'particle', 'كمومي', 'فلك', 'مجر', 'كوني', 'فيزياء'],
    ];

    /**
     * Splits a paragraph into complete sentences without breaking academic abbreviations,
     * decimals, URLs/DOIs, or trailing citation brackets/parentheses.
     *
     * @return array<int, array{index: int, text: string, start: int, end: int}>
     */
    public function splitSentences(string $paragraph): array
    {
        $clean = trim(TextNormalizer::cleanWhitespace($paragraph));
        if ($clean === '') {
            return [];
        }

        // Temporarily mask dots inside URLs, DOIs, decimals, and known academic abbreviations
        $masked = $clean;
        $masked = (string) preg_replace_callback('/https?:\/\/[^\s\)\]]+/iu', static fn(array $m): string => str_replace('.', "\x01", $m[0]), $masked);
        $masked = (string) preg_replace_callback('/10\.\d{4,9}\/[^\s\)\]]+/u', static fn(array $m): string => str_replace('.', "\x01", $m[0]), $masked);
        $masked = (string) preg_replace('/(\d)\.(\d)/u', "$1\x01$2", $masked);

        $abbrevs = [
            'et al.', 'e.g.', 'i.e.', 'vs.', 'cf.', 'etc.', 'fig.', 'figs.', 'tab.', 'tabs.',
            'eq.', 'eqs.', 'dr.', 'prof.', 'vol.', 'no.', 'pp.', 'p.', 'st.', 'al.', 'op. cit.',
            'ibid.', 'u.s.', 'u.k.', 'ed.', 'eds.', 'trans.', 'rev.', 'ch.', 'sec.',
            'أ.د.', 'م.د.', 'أ.م.د.', 'د.', 'ص.', 'ج.', 'ط.', 'ع.', 'هـ.', 'إلخ.', 'الخ.',
        ];
        foreach ($abbrevs as $abbr) {
            $escaped = preg_quote($abbr, '/');
            $replacement = str_replace('.', "\x01", $abbr);
            $masked = (string) preg_replace_callback(
                '/(?<![\p{L}\p{N}])' . $escaped . '/iu',
                static fn(array $m): string => str_replace('.', "\x01", $m[0]),
                $masked
            );
        }
        // Single-letter author initials like "J. Smith" or "A. B."
        $masked = (string) preg_replace('/\b([A-Z])\.(?=\s+[A-Z\p{L}])/u', "$1\x01", $masked);

        // Split after terminal punctuation (including closing quotes/brackets/parentheses after punctuation)
        // or newline boundaries.
        $pattern = '/(?<=[.?!؟۔])\s+(?=[\p{L}\p{N}\[\(\"\'«“\x{0600}-\x{06FF}])|\n+/u';
        $parts = preg_split($pattern, $masked, -1, PREG_SPLIT_OFFSET_CAPTURE);
        if (!is_array($parts)) {
            return [['index' => 0, 'text' => $clean, 'start' => 0, 'end' => mb_strlen($clean, 'UTF-8')]];
        }

        $sentences = [];
        $idx = 0;
        foreach ($parts as $part) {
            $rawSeg = str_replace("\x01", '.', (string) $part[0]);
            $trimmed = trim($rawSeg);
            if ($trimmed === '') {
                continue;
            }
            $byteOffset = (int) $part[1];
            $charStart = mb_strlen(substr($masked, 0, $byteOffset), 'UTF-8');
            $charLen = mb_strlen($trimmed, 'UTF-8');
            $sentences[] = [
                'index' => $idx++,
                'text' => $trimmed,
                'start' => $charStart,
                'end' => $charStart + $charLen,
            ];
        }

        // Merge tiny trailing citation-only fragments like "[1]." or "(Smith, 2020)." into the preceding sentence
        $merged = [];
        foreach ($sentences as $sent) {
            $isCitationOnly = (bool) preg_match('/^(?:\[[^\]]{1,30}\]|\([^)]{4,70}\)|[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079},;\-\s]+)[.?!؟۔]?$/u', $sent['text']);
            if ($isCitationOnly && $merged !== []) {
                $lastIdx = count($merged) - 1;
                $merged[$lastIdx]['text'] .= ' ' . $sent['text'];
                $merged[$lastIdx]['end'] = $sent['end'];
            } else {
                $sent['index'] = count($merged);
                $merged[] = $sent;
            }
        }

        return $merged;
    }

    /**
     * Identifies whether a sentence states a scientific claim, extracts the clean claim text,
     * classifies its claim type and strength, and detects own-study/structural exclusions.
     *
     * @return array{
     *     is_scientific_claim: bool,
     *     is_own_study_or_meta: bool,
     *     claim_text: string,
     *     claim_type: string,
     *     claim_strength: string,
     *     importance: string,
     *     language: string,
     *     key_concepts: string[],
     *     trigger_cues: string[]
     * }
     */
    public function analyzeClaim(string $sentence): array
    {
        $clean = trim(TextNormalizer::cleanWhitespace($sentence));
        $claimText = $this->stripCitationMarkers($clean);
        $lang = TextNormalizer::detectLanguage($claimText !== '' ? $claimText : $clean);
        $normDigits = TextNormalizer::normalizeDigits($claimText);
        $normLower = mb_strtolower(TextNormalizer::normalizeArabicLetters($normDigits), 'UTF-8');

        $isOwnStudy = $this->isOwnStudyOrMetaSentence($normLower);
        $cues = [];
        $claimType = 'general_statement';

        $patterns = [
            'empirical_finding' => [
                '/\b(found that|demonstrated that|showed that|revealed that|indicated that|observed that|confirmed that|proved that|results show|findings suggest|data indicate|significantly (?:increased|decreased|improved|reduced|higher|lower)|correlates? with|associated with|outperforms?|achieved\s+\d+(?:\.\d+)?%)\b/iu',
                '/(?:أظهرت النتائج|اظهرت النتائج|بينت الدراسة|كشفت النتائج|توصلت الدراسة|توصلت النتائج|أثبتت|اثبتت|تشير النتائج|دلت النتائج|فروق ذات دلالة|دلالة إحصائية|دلالة احصائية|علاقة (?:طردية|عكسية|ارتباطية)|يرتبط ب|تفوق على|حقق نسبة|بنسبة\s*\d+)/u',
            ],
            'causal_mechanism' => [
                '/\b(causes?|leads? to|results? in|drives?|induces?|inhibits?|enhances?|promotes?|triggers?|plays a (?:key|critical|major|vital) role|essential for|responsible for|contributes? to)\b/iu',
                '/(?:يسبب|تسبب|يؤدي إلى|يؤدي الى|تؤدي إلى|تؤدي الى|ينتج عنه|يسهم في|تسهم في|يعزز|تعزز|يثبط|يثبط|يفسر|تفسر|يعد عاملا|تعد عاملا|يلعب دورا|تلعب دورا)/u',
            ],
            'quantitative_fact' => [
                '/\b(globally|worldwide|prevalence of|incidence of|mortality rate|accounts? for|estimated at|approximately\s+\d+|more than\s+\d+(?:,\d+)*(?:\s+(?:million|billion|thousand|percent|%))|\d+(?:\.\d+)?%\s+of\b|leading cause of)\b/iu',
                '/(?:عالميا|على مستوى العالم|يمثل ما نسبته|معدل انتشار|نسبة انتشار|يقدر بنحو|تقدر بنحو|مليون (?:شخص|مريض|حالة|نسمة)|السبب الرئيسي|أول من|اول من|تصل نسبته|تتجاوز\s*\d+)/u',
            ],
            'literature_attribution' => [
                '/\b(previous studies|prior research|literature (?:shows|suggests|indicates)|scholars argue|widely (?:recognized|accepted|known)|established that|reported that|argued that|according to|consistent with|in contrast to|contrary to)\b/iu',
                '/(?:الدراسات السابقة|الأدبيات|الادبيات|يرى الباحثون|من المتفق عليه|أكدت البحوث|اكدت البحوث|أشارت الدراسات|اشارت الدراسات|وفقاً ل|وفقا ل|أورد|ذكر الباحثون|اتفق مع|اختلف مع|بخلاف ما)/u',
            ],
            'conceptual_definition' => [
                '/\b(defined as|refers to|known as|characterized by|classified as|consists of)\b/iu',
                '/(?:يعرف بأنه|يعرف بانه|تعرف بأنها|يقصد به|يقصد بها|يشير مصطلح|يتميز بـ|يصنف ضمن)/u',
            ],
        ];

        $priorityOrder = ['empirical_finding', 'quantitative_fact', 'causal_mechanism', 'literature_attribution', 'conceptual_definition'];
        foreach ($priorityOrder as $type) {
            foreach ($patterns[$type] as $regex) {
                if (preg_match($regex, $normLower, $m)) {
                    if ($claimType === 'general_statement') {
                        $claimType = $type;
                    }
                    $cues[] = trim((string) $m[0]);
                }
            }
        }

        // Statistical/numerical evidence markers also strengthen empirical claims
        if (preg_match('/(?:p\s*[<≤=]\s*0\.\d+|r\s*=\s*-?0\.\d+|ci\s*[:=]|\d+(?:\.\d+)?\s*[%٪])/iu', $normDigits, $sm)) {
            $cues[] = trim((string) $sm[0]);
            if ($claimType === 'general_statement') {
                $claimType = 'empirical_finding';
            }
        }

        $cues = array_values(array_unique($cues));
        $wordCount = count(preg_split('/\s+/u', $claimText, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        // Modality / hedging check for claim strength
        $hasHedging = (bool) preg_match('/\b(may|might|could|possibly|perhaps|potentially|appears to|seems to)\b|(?:ربما|قد ي|من المحتمل|يبدو أن|يحتمل)/iu', $normLower);
        $isScientificClaim = ($cues !== [] || $wordCount >= 7) && !$this->isStructuralFragment($clean, $wordCount);

        $claimStrength = 'weak';
        if ($cues !== [] && !$hasHedging) {
            $claimStrength = 'strong';
        } elseif ($cues !== [] || $wordCount >= 10) {
            $claimStrength = 'moderate';
        }

        $importance = 'low';
        if (!$isOwnStudy && $isScientificClaim && $wordCount >= 8) {
            if (in_array($claimType, ['empirical_finding', 'quantitative_fact', 'causal_mechanism'], true) && $cues !== []) {
                $importance = 'high';
            } elseif ($claimType === 'literature_attribution' && $cues !== []) {
                $importance = 'high';
            } elseif ($cues !== [] || $claimType === 'conceptual_definition') {
                $importance = 'medium';
            }
        }

        $concepts = $this->extractKeyConcepts($claimText);

        return [
            'is_scientific_claim' => $isScientificClaim,
            'is_own_study_or_meta' => $isOwnStudy,
            'claim_text' => $claimText !== '' ? $claimText : $clean,
            'claim_type' => $claimType,
            'claim_strength' => $claimStrength,
            'importance' => $importance,
            'language' => $lang,
            'key_concepts' => array_slice($concepts, 0, 10),
            'trigger_cues' => array_slice($cues, 0, 5),
        ];
    }

    /**
     * Runs the complete Citation Context Intelligence pipeline across extracted occurrences,
     * body paragraphs, footnotes/endnotes, and bibliography references.
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $occurrences
     * @param array<int, array{index: int, raw: string, sentences: array<int, array{index: int, text: string, start: int, end: int}>, note_anchors: array<int, array{type: string, id: string, char_offset: int}>}> $bodyUnits
     * @param array<int, array{id: string, type: string, raw: string}> $noteUnits
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function analyze(
        array $references,
        array $occurrences,
        array $bodyUnits,
        array $noteUnits = [],
        array $options = []
    ): array {
        $refsByIdx = [];
        foreach ($references as $ref) {
            $idx = (int) ($ref['index'] ?? 0);
            if ($idx > 0) {
                $refsByIdx[$idx] = $ref;
            }
        }

        $llmClient = $this->buildOptionalLlmClient($options);
        $llmBudget = (int) ($options['local_llm_max_calls'] ?? 12);
        $llmCallsUsed = 0;

        $analyzedOccurrences = [];
        $unrelatedCitations = [];
        $byFormat = [];

        $alignedCount = 0;
        $weakCount = 0;
        $unrelatedCount = 0;
        $insufficientCount = 0;

        foreach ($occurrences as $occ) {
            $fmt = (string) ($occ['citation_format'] ?? 'numeric');
            $byFormat[$fmt] = ($byFormat[$fmt] ?? 0) + 1;

            $sentenceText = (string) ($occ['sentence_text'] ?? '');
            $paragraphText = (string) ($occ['paragraph_text'] ?? $sentenceText);
            $claim = $this->analyzeClaim($sentenceText);

            $targetIndices = is_array($occ['target_reference_indices'] ?? null) ? $occ['target_reference_indices'] : [];
            $isOrphan = !empty($occ['is_orphan']) || $targetIndices === [];

            $refAssessments = [];
            $bestTopicalStatus = $isOrphan ? 'insufficient_metadata' : 'insufficient_metadata';
            $bestScore = 0.0;
            $hasUnrelatedTarget = false;
            $hasAlignedTarget = false;
            $hasWeakTarget = false;

            foreach ($targetIndices as $refIdx) {
                $ref = $refsByIdx[(int) $refIdx] ?? null;
                if ($ref === null) {
                    continue;
                }

                $assessment = $this->assessTopicalAndEvidentialRelevance(
                    $claim,
                    $paragraphText,
                    $ref,
                    $llmClient,
                    $llmCallsUsed,
                    $llmBudget
                );
                $refAssessments[] = $assessment;

                $st = $assessment['topical_relevance']['status'];
                $sc = (float) $assessment['topical_relevance']['score'];
                if ($sc > $bestScore) {
                    $bestScore = $sc;
                }
                if ($st === 'topically_aligned') {
                    $hasAlignedTarget = true;
                } elseif ($st === 'weakly_related') {
                    $hasWeakTarget = true;
                } elseif ($st === 'potentially_unrelated') {
                    $hasUnrelatedTarget = true;
                }
            }

            if ($isOrphan) {
                $bestTopicalStatus = 'insufficient_metadata';
            } elseif ($hasAlignedTarget) {
                $bestTopicalStatus = 'topically_aligned';
                $alignedCount++;
            } elseif ($hasWeakTarget) {
                $bestTopicalStatus = 'weakly_related';
                $weakCount++;
            } elseif ($hasUnrelatedTarget) {
                $bestTopicalStatus = 'potentially_unrelated';
                $unrelatedCount++;
            } else {
                $bestTopicalStatus = 'insufficient_metadata';
                $insufficientCount++;
            }

            // Pick primary assessment (highest-relevance or first flagged unrelated)
            $primaryAssessment = $refAssessments[0] ?? $this->buildOrphanAssessment($occ);
            foreach ($refAssessments as $ra) {
                if ($ra['topical_relevance']['status'] === $bestTopicalStatus) {
                    $primaryAssessment = $ra;
                    break;
                }
            }

            $enrichedOcc = array_merge($occ, [
                'claim' => $claim,
                'topical_relevance' => $primaryAssessment['topical_relevance'],
                'evidential_assessment' => $primaryAssessment['evidential_assessment'],
                'reference_assessments' => $refAssessments,
                'aggregate_topical_status' => $bestTopicalStatus,
            ]);

            $analyzedOccurrences[] = $enrichedOcc;

            if ($bestTopicalStatus === 'potentially_unrelated') {
                $unrelatedCitations[] = [
                    'occurrence_id' => $occ['occurrence_id'],
                    'citation_marker' => $occ['citation_marker'],
                    'citation_format' => $fmt,
                    'location' => $occ['location'],
                    'paragraph_index' => $occ['paragraph_index'],
                    'sentence_text' => $sentenceText,
                    'paragraph_text' => $paragraphText,
                    'claim_text' => $claim['claim_text'],
                    'claim_type' => $claim['claim_type'],
                    'target_reference_indices' => $targetIndices,
                    'target_reference_numbers' => $occ['target_reference_numbers'] ?? [],
                    'reference_title' => (string) ($primaryAssessment['reference_title'] ?? ''),
                    'topical_score' => $primaryAssessment['topical_relevance']['score'],
                    'confidence' => $primaryAssessment['topical_relevance']['confidence'],
                    'supporting_evidence' => $primaryAssessment['evidential_assessment']['supporting_evidence'],
                    'evidence_notes' => $primaryAssessment['topical_relevance']['evidence_notes'],
                ];
            }
        }

        // 2. Detect important scientific claims appearing without supporting references
        $unsupportedClaims = $this->detectUnsupportedClaims($bodyUnits, $analyzedOccurrences);

        // 3. Detect excessive repeated citations and unusual citation concentration
        $concentration = $this->detectRepetitionAndConcentration($references, $analyzedOccurrences, $bodyUnits);

        // 4. Compute Context Quality Score (0..100)
        $contextScore = $this->computeContextScore(
            count($analyzedOccurrences),
            $unrelatedCount,
            count($unsupportedClaims),
            count($concentration['alerts'])
        );

        return [
            'occurrences' => $analyzedOccurrences,
            'unrelated_citations' => $unrelatedCitations,
            'unsupported_claims' => $unsupportedClaims,
            'repeated_and_concentrated' => $concentration,
            'summary' => [
                'total_occurrences' => count($analyzedOccurrences),
                'by_format' => $byFormat,
                'claims_identified' => count(array_filter($analyzedOccurrences, static fn(array $o): bool => !empty($o['claim']['is_scientific_claim']))),
                'topically_aligned_count' => $alignedCount,
                'weakly_related_count' => $weakCount,
                'potentially_unrelated_count' => $unrelatedCount,
                'insufficient_metadata_count' => $insufficientCount,
                'unsupported_claims_count' => count($unsupportedClaims),
                'excessive_repetition_count' => count($concentration['excessive_references']),
                'concentration_alerts_count' => count($concentration['alerts']),
                'context_quality_score' => $contextScore,
            ],
        ];
    }

    /**
     * Re-evaluates topical relevance & evidence after AcademicVerifier enriches references
     * with official matched_record titles, venues, or subjects/abstracts.
     *
     * @param array<int, array<string, mixed>> $verifiedReferences
     * @param array<string, mixed> $existingContext
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function refineWithVerifiedReferences(
        array $verifiedReferences,
        array $existingContext,
        array $options = []
    ): array {
        $occurrences = is_array($existingContext['occurrences'] ?? null) ? $existingContext['occurrences'] : [];
        if ($occurrences === []) {
            return $existingContext;
        }

        $refsByIdx = [];
        foreach ($verifiedReferences as $ref) {
            $idx = (int) ($ref['index'] ?? 0);
            if ($idx > 0) {
                $refsByIdx[$idx] = $ref;
            }
        }

        $llmClient = $this->buildOptionalLlmClient($options);
        $llmBudget = (int) ($options['local_llm_max_calls'] ?? 12);
        $llmCallsUsed = 0;

        $alignedCount = 0;
        $weakCount = 0;
        $unrelatedCount = 0;
        $insufficientCount = 0;
        $unrelatedCitations = [];
        $updatedOccurrences = [];

        foreach ($occurrences as $occ) {
            $claim = is_array($occ['claim'] ?? null) ? $occ['claim'] : $this->analyzeClaim((string) ($occ['sentence_text'] ?? ''));
            $paragraphText = (string) ($occ['paragraph_text'] ?? $occ['sentence_text'] ?? '');
            $targetIndices = is_array($occ['target_reference_indices'] ?? null) ? $occ['target_reference_indices'] : [];
            $isOrphan = !empty($occ['is_orphan']) || $targetIndices === [];

            $refAssessments = [];
            $hasAligned = false;
            $hasWeak = false;
            $hasUnrelated = false;

            foreach ($targetIndices as $refIdx) {
                $ref = $refsByIdx[(int) $refIdx] ?? null;
                if ($ref === null) {
                    continue;
                }
                $assessment = $this->assessTopicalAndEvidentialRelevance(
                    $claim,
                    $paragraphText,
                    $ref,
                    $llmClient,
                    $llmCallsUsed,
                    $llmBudget
                );
                $refAssessments[] = $assessment;
                $st = $assessment['topical_relevance']['status'];
                if ($st === 'topically_aligned') {
                    $hasAligned = true;
                } elseif ($st === 'weakly_related') {
                    $hasWeak = true;
                } elseif ($st === 'potentially_unrelated') {
                    $hasUnrelated = true;
                }
            }

            if ($isOrphan) {
                $bestStatus = 'insufficient_metadata';
            } elseif ($hasAligned) {
                $bestStatus = 'topically_aligned';
                $alignedCount++;
            } elseif ($hasWeak) {
                $bestStatus = 'weakly_related';
                $weakCount++;
            } elseif ($hasUnrelated) {
                $bestStatus = 'potentially_unrelated';
                $unrelatedCount++;
            } else {
                $bestStatus = 'insufficient_metadata';
                $insufficientCount++;
            }

            $primaryAssessment = $refAssessments[0] ?? $this->buildOrphanAssessment($occ);
            foreach ($refAssessments as $ra) {
                if ($ra['topical_relevance']['status'] === $bestStatus) {
                    $primaryAssessment = $ra;
                    break;
                }
            }

            $occ['topical_relevance'] = $primaryAssessment['topical_relevance'];
            $occ['evidential_assessment'] = $primaryAssessment['evidential_assessment'];
            $occ['reference_assessments'] = $refAssessments;
            $occ['aggregate_topical_status'] = $bestStatus;
            $updatedOccurrences[] = $occ;

            if ($bestStatus === 'potentially_unrelated') {
                $unrelatedCitations[] = [
                    'occurrence_id' => $occ['occurrence_id'],
                    'citation_marker' => $occ['citation_marker'],
                    'citation_format' => $occ['citation_format'],
                    'location' => $occ['location'],
                    'paragraph_index' => $occ['paragraph_index'],
                    'sentence_text' => (string) ($occ['sentence_text'] ?? ''),
                    'paragraph_text' => $paragraphText,
                    'claim_text' => (string) ($claim['claim_text'] ?? ''),
                    'claim_type' => (string) ($claim['claim_type'] ?? ''),
                    'target_reference_indices' => $targetIndices,
                    'target_reference_numbers' => $occ['target_reference_numbers'] ?? [],
                    'reference_title' => (string) ($primaryAssessment['reference_title'] ?? ''),
                    'topical_score' => $primaryAssessment['topical_relevance']['score'],
                    'confidence' => $primaryAssessment['topical_relevance']['confidence'],
                    'supporting_evidence' => $primaryAssessment['evidential_assessment']['supporting_evidence'],
                    'evidence_notes' => $primaryAssessment['topical_relevance']['evidence_notes'],
                ];
            }
        }

        $unsupportedClaims = is_array($existingContext['unsupported_claims'] ?? null) ? $existingContext['unsupported_claims'] : [];
        $concentration = is_array($existingContext['repeated_and_concentrated'] ?? null)
            ? $existingContext['repeated_and_concentrated']
            : ['excessive_references' => [], 'paragraph_clusters' => [], 'alerts' => []];

        $existingContext['occurrences'] = $updatedOccurrences;
        $existingContext['unrelated_citations'] = $unrelatedCitations;
        $existingContext['summary']['topically_aligned_count'] = $alignedCount;
        $existingContext['summary']['weakly_related_count'] = $weakCount;
        $existingContext['summary']['potentially_unrelated_count'] = $unrelatedCount;
        $existingContext['summary']['insufficient_metadata_count'] = $insufficientCount;
        $existingContext['summary']['context_quality_score'] = $this->computeContextScore(
            count($updatedOccurrences),
            $unrelatedCount,
            count($unsupportedClaims),
            count($concentration['alerts'] ?? [])
        );

        return $existingContext;
    }

    /**
     * Aggregates per-reference topical relevance summaries across all occurrences.
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $occurrences
     * @return array<int, array<string, mixed>>
     */
    public function summarizeByReference(array $references, array $occurrences): array
    {
        $byRef = [];
        foreach ($occurrences as $occ) {
            $assessments = is_array($occ['reference_assessments'] ?? null) ? $occ['reference_assessments'] : [];
            foreach ($assessments as $ra) {
                $rIdx = (int) ($ra['reference_index'] ?? 0);
                if ($rIdx <= 0) {
                    continue;
                }
                $tr = $ra['topical_relevance'] ?? [];
                $status = (string) ($tr['status'] ?? 'insufficient_metadata');
                $score = (float) ($tr['score'] ?? 0.0);
                if (!isset($byRef[$rIdx])) {
                    $byRef[$rIdx] = [
                        'occurrence_count' => 0,
                        'aligned_count' => 0,
                        'weak_count' => 0,
                        'unrelated_count' => 0,
                        'insufficient_count' => 0,
                        'scores' => [],
                    ];
                }
                $byRef[$rIdx]['occurrence_count']++;
                $byRef[$rIdx]['scores'][] = $score;
                match ($status) {
                    'topically_aligned' => $byRef[$rIdx]['aligned_count']++,
                    'weakly_related' => $byRef[$rIdx]['weak_count']++,
                    'potentially_unrelated' => $byRef[$rIdx]['unrelated_count']++,
                    default => $byRef[$rIdx]['insufficient_count']++,
                };
            }
        }

        $summaries = [];
        foreach ($references as $ref) {
            $rIdx = (int) ($ref['index'] ?? 0);
            $stat = $byRef[$rIdx] ?? null;
            if ($stat === null || $stat['occurrence_count'] === 0) {
                $summaries[$rIdx] = [
                    'status' => 'not_cited',
                    'avg_score' => 0.0,
                    'unrelated_occurrences' => 0,
                ];
                continue;
            }
            $avg = round(array_sum($stat['scores']) / count($stat['scores']), 3);
            $overall = 'insufficient_metadata';
            if ($stat['unrelated_count'] > 0 && $stat['aligned_count'] === 0 && $stat['weak_count'] === 0) {
                $overall = 'potentially_unrelated';
            } elseif ($stat['unrelated_count'] > 0) {
                $overall = 'mixed_relevance';
            } elseif ($stat['aligned_count'] > 0) {
                $overall = 'topically_aligned';
            } elseif ($stat['weak_count'] > 0) {
                $overall = 'weakly_related';
            }

            $summaries[$rIdx] = [
                'status' => $overall,
                'avg_score' => $avg,
                'unrelated_occurrences' => $stat['unrelated_count'],
                'aligned_occurrences' => $stat['aligned_count'],
            ];
        }

        return $summaries;
    }

    /**
     * Evaluates topical relevance AND separately provides an honest evidential assessment
     * that never overclaims support/contradiction without full abstract/text evidence.
     *
     * @param array<string, mixed> $claim
     * @param array<string, mixed> $ref
     * @return array<string, mixed>
     */
    private function assessTopicalAndEvidentialRelevance(
        array $claim,
        string $paragraphText,
        array $ref,
        ?LocalLlmClient $llmClient,
        int &$llmCallsUsed,
        int $llmBudget
    ): array {
        $refIdx = (int) ($ref['index'] ?? 0);
        $refNum = $ref['explicit_number'] ?? $refIdx;
        $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
        $matched = is_array($ver['matched_record'] ?? null) ? $ver['matched_record'] : [];
        $reasonCode = (string) ($ver['reason_code'] ?? '');

        $parsedTitle = trim((string) ($ref['title'] ?? ''));
        $matchedTitle = trim((string) ($matched['title'] ?? ''));
        $refVenue = trim((string) ($matched['venue'] ?? ($ref['venue'] ?? '')));
        $refAbstract = trim((string) ($matched['abstract'] ?? ''));
        $refSubjects = is_array($matched['subjects'] ?? null) ? implode(' ', $matched['subjects']) : '';

        // If DOI resolved to a different paper (hijacked DOI), prefer official title for mismatch honesty
        $effectiveTitle = $matchedTitle !== '' && $reasonCode !== 'doi_metadata_mismatch'
            ? $matchedTitle
            : ($parsedTitle !== '' ? $parsedTitle : $matchedTitle);

        // Fallback to raw_text if title couldn't be split cleanly
        $refTopicText = trim($effectiveTitle . ' ' . $refSubjects . ' ' . $refAbstract);
        if ($refTopicText === '') {
            $refTopicText = trim((string) ($ref['raw_text'] ?? ''));
        }

        $claimText = (string) ($claim['claim_text'] ?? '');
        $cleanPara = $this->stripCitationMarkers($paragraphText);
        $claimLang = (string) ($claim['language'] ?? TextNormalizer::detectLanguage($claimText));
        $refLang = (string) ($ref['language'] ?? TextNormalizer::detectLanguage($effectiveTitle !== '' ? $effectiveTitle : $refTopicText));
        $isCrossLingual = $claimLang !== $refLang;

        $refTokens = $this->tokenizeAndStem($refTopicText);
        $sentTokens = $this->tokenizeAndStem($claimText);
        $paraTokens = $this->tokenizeAndStem($cleanPara);

        $evidence = [];
        $matchedTerms = [];

        if ($reasonCode === 'doi_metadata_mismatch' && $matchedTitle !== '') {
            $evidence[] = 'DOI metadata mismatch: official DOI resolves to "' . mb_substr($matchedTitle, 0, 110, 'UTF-8') . '".';
        }

        if (count($refTokens) < 2) {
            return [
                'reference_index' => $refIdx,
                'reference_number' => $refNum,
                'reference_title' => $effectiveTitle !== '' ? $effectiveTitle : mb_substr((string) ($ref['raw_text'] ?? ''), 0, 120, 'UTF-8'),
                'topical_relevance' => [
                    'status' => 'insufficient_metadata',
                    'score' => 0.0,
                    'confidence' => 'low',
                    'is_cross_lingual' => $isCrossLingual,
                    'matched_terms' => [],
                    'claim_domains' => [],
                    'reference_domains' => [],
                    'evidence_notes' => 'Reference title/metadata is too brief to assess topical relevance reliably.',
                ],
                'evidential_assessment' => [
                    'status' => 'metadata_unavailable',
                    'confidence' => 'low',
                    'epistemic_note' => 'Insufficient bibliographic metadata; cannot determine whether the reference supports or contradicts the claim.',
                    'supporting_evidence' => array_merge($evidence, ['Insufficient reference title tokens for comparison.']),
                ],
            ];
        }

        // 1. Direct stemmed token overlap (sentence + paragraph)
        $sentOverlap = array_values(array_intersect($sentTokens, $refTokens));
        $paraOverlap = array_values(array_intersect($paraTokens, $refTokens));
        $matchedTerms = array_values(array_unique(array_merge($sentOverlap, $paraOverlap)));

        $sentDenom = max(1, min(count($sentTokens), count($refTokens)));
        $paraDenom = max(1, min(count($paraTokens), count($refTokens)));
        $sentLexScore = count($sentOverlap) / $sentDenom;
        $paraLexScore = count($paraOverlap) / $paraDenom;

        // 2. Bilingual concept bridge & shared technical acronyms
        $ctxConcepts = $this->detectCanonicalConcepts($claimText . ' ' . $cleanPara);
        $refConcepts = $this->detectCanonicalConcepts($refTopicText . ' ' . $refVenue);
        $sharedConcepts = array_values(array_intersect(array_keys($ctxConcepts), array_keys($refConcepts)));

        $ctxAcronyms = $this->extractAcronyms($claimText . ' ' . $cleanPara);
        $refAcronyms = $this->extractAcronyms($refTopicText);
        $sharedAcronyms = array_values(array_intersect($ctxAcronyms, $refAcronyms));

        // 3. Domain facet extraction & mismatch check
        $ctxDomains = $this->detectDomains($claimText . ' ' . $cleanPara, $ctxConcepts);
        $refDomains = $this->detectDomains($refTopicText . ' ' . $refVenue, $refConcepts);
        $sharedDomains = array_values(array_intersect($ctxDomains, $refDomains));
        $hasDisjointDomains = $ctxDomains !== [] && $refDomains !== [] && $sharedDomains === [];

        // Combine topical signals (sentence weighted higher than broader paragraph)
        $lexicalScore = max($sentLexScore, $paraLexScore * 0.85);
        $conceptScore = 0.0;
        if ($sharedConcepts !== []) {
            $conceptScore = min(1.0, 0.48 + (0.20 * (count($sharedConcepts) - 1)));
            foreach ($sharedConcepts as $cid) {
                $matchedTerms[] = str_replace('_', ' ', $cid);
            }
        }
        if ($sharedAcronyms !== []) {
            $conceptScore = max($conceptScore, min(0.85, 0.42 + (0.15 * (count($sharedAcronyms) - 1))));
            $matchedTerms = array_merge($matchedTerms, $sharedAcronyms);
        }

        $domainBonus = $sharedDomains !== [] ? 0.14 : 0.0;
        $topicalScore = round(min(1.0, max($lexicalScore, $conceptScore) + $domainBonus), 3);
        $matchedTerms = array_values(array_unique(array_slice($matchedTerms, 0, 12)));

        // Determine topical status + confidence with epistemic humility
        $topicalStatus = 'insufficient_metadata';
        $confidence = 'low';
        $notes = '';

        if ($reasonCode === 'doi_metadata_mismatch' && $matchedTitle !== '') {
            // Check official matched record against claim/paragraph
            $officialTokens = $this->tokenizeAndStem($matchedTitle);
            $officialOverlap = array_intersect($paraTokens, $officialTokens);
            if ($officialOverlap === [] && $sharedConcepts === []) {
                $topicalStatus = 'potentially_unrelated';
                $topicalScore = 0.05;
                $confidence = 'high';
                $notes = 'Hijacked/mismatched DOI resolves to an unrelated work ("' . mb_substr($matchedTitle, 0, 90, 'UTF-8') . '").';
            }
        }

        if ($notes === '') {
            if ($topicalScore >= 0.30 || count($matchedTerms) >= 2 || $sharedConcepts !== []) {
                $topicalStatus = 'topically_aligned';
                $confidence = ($topicalScore >= 0.52 || count($matchedTerms) >= 3 || count($sharedConcepts) >= 2) ? 'high' : 'medium';
                $notes = 'Shared topical terms/concepts detected between surrounding discussion and reference title.';
            } elseif ($topicalScore >= 0.12 || count($matchedTerms) === 1 || $sharedDomains !== []) {
                $topicalStatus = 'weakly_related';
                $confidence = ($sharedDomains !== [] && count($matchedTerms) >= 1) ? 'medium' : 'low';
                $notes = 'Limited lexical or broad domain overlap detected; manual check of relevance advised.';
            } elseif ($hasDisjointDomains) {
                $topicalStatus = 'potentially_unrelated';
                $confidence = (count($paraTokens) >= 5 && count($refTokens) >= 3) ? 'high' : 'medium';
                $notes = 'Discussion domain (' . implode(', ', $ctxDomains) . ') differs from reference domain (' . implode(', ', $refDomains) . ') with zero topical overlap.';
            } elseif (!$isCrossLingual && count($paraTokens) >= 4 && count($refTokens) >= 3) {
                $topicalStatus = 'potentially_unrelated';
                $confidence = (count($paraTokens) >= 8 && count($refTokens) >= 4) ? 'high' : 'medium';
                $notes = 'Zero meaningful keyword or concept overlap found between surrounding scientific discussion and cited reference.';
            } else {
                $topicalStatus = 'insufficient_metadata';
                $confidence = 'low';
                $notes = $isCrossLingual
                    ? 'Cross-lingual citation (' . $claimLang . ' claim citing ' . $refLang . ' reference) without shared mapped concepts or abstract; topical equivalence cannot be ruled out lexically.'
                    : 'Insufficient distinctive context tokens to classify topical relevance with confidence.';
            }
        }

        // Optional local open-source LLM refinement ONLY for ambiguous/cross-lingual cases
        if (
            $llmClient !== null
            && $llmClient->isConfigured()
            && $llmCallsUsed < $llmBudget
            && in_array($topicalStatus, ['weakly_related', 'potentially_unrelated', 'insufficient_metadata'], true)
        ) {
            $llmCallsUsed++;
            $llmRes = $llmClient->evaluateCitationContext(
                (string) ($claim['claim_text'] ?? ''),
                $cleanPara,
                $effectiveTitle,
                $refVenue,
                $refAbstract
            );
            if ($llmRes !== null) {
                $topicalStatus = $llmRes['topical_status'];
                $topicalScore = $llmRes['topical_score'];
                $confidence = $llmRes['confidence'];
                if ($llmRes['rationale'] !== '') {
                    $notes = '[Local LLM] ' . $llmRes['rationale'];
                }
                $evidence[] = 'Local open-source model assessment consulted for ambiguous/cross-lingual context.';
            }
        }

        if ($matchedTerms !== []) {
            $evidence[] = 'Matched topical terms/concepts: ' . implode(', ', $matchedTerms) . '.';
        }
        if ($ctxDomains !== [] || $refDomains !== []) {
            $evidence[] = 'Detected domains — context: [' . ($ctxDomains !== [] ? implode(', ', $ctxDomains) : 'general') . '], reference: [' . ($refDomains !== [] ? implode(', ', $refDomains) : 'general') . '].';
        }
        $evidence[] = 'Claim classification: ' . $claim['claim_type'] . ' (' . $claim['claim_strength'] . ').';

        // Strict epistemic separation: topical alignment != empirical support or contradiction
        $hasAbstract = $refAbstract !== '';
        $evidentialStatus = 'not_verifiable_from_metadata_only';
        $epistemicNote = $hasAbstract
            ? 'Abstract text was compared for topical consistency; confirming empirical support or contradiction still requires full-text verification.'
            : 'Topical similarity is based on bibliographic metadata (title/venue) only; it does NOT verify whether the cited work empirically supports or contradicts the claim.';

        if ($hasAbstract && $topicalStatus === 'topically_aligned') {
            $evidentialStatus = 'abstract_topically_consistent';
            $evidence[] = 'Reference abstract inspected for topical consistency (full-text findings not verified).';
        } else {
            $evidence[] = 'Reference full text/empirical data not available; evidential stance is not inferred.';
        }

        return [
            'reference_index' => $refIdx,
            'reference_number' => $refNum,
            'reference_title' => $effectiveTitle !== '' ? $effectiveTitle : mb_substr((string) ($ref['raw_text'] ?? ''), 0, 120, 'UTF-8'),
            'topical_relevance' => [
                'status' => $topicalStatus,
                'score' => $topicalScore,
                'confidence' => $confidence,
                'is_cross_lingual' => $isCrossLingual,
                'matched_terms' => $matchedTerms,
                'claim_domains' => $ctxDomains,
                'reference_domains' => $refDomains,
                'evidence_notes' => $notes,
            ],
            'evidential_assessment' => [
                'status' => $evidentialStatus,
                'confidence' => $hasAbstract ? $confidence : 'low',
                'epistemic_note' => $epistemicNote,
                'supporting_evidence' => $evidence,
            ],
        ];
    }

    /**
     * Identifies important scientific claims in the manuscript body that lack any supporting citation.
     *
     * @param array<int, array<string, mixed>> $bodyUnits
     * @param array<int, array<string, mixed>> $occurrences
     * @return array<int, array<string, mixed>>
     */
    private function detectUnsupportedClaims(array $bodyUnits, array $occurrences): array
    {
        // Index cited sentences by paragraph_index + sentence_index (and body anchor sentences for footnotes/endnotes)
        $citedSentences = [];
        foreach ($occurrences as $occ) {
            if (($occ['location'] ?? '') === 'body') {
                $key = ((int) ($occ['paragraph_index'] ?? -1)) . ':' . ((int) ($occ['sentence_index'] ?? -1));
                $citedSentences[$key] = true;
            }
            if (isset($occ['anchor_paragraph_index'], $occ['anchor_sentence_index'])) {
                $aKey = ((int) $occ['anchor_paragraph_index']) . ':' . ((int) $occ['anchor_sentence_index']);
                $citedSentences[$aKey] = true;
            }
        }

        $unsupported = [];
        foreach ($bodyUnits as $unit) {
            $pIdx = (int) ($unit['index'] ?? 0);
            $paragraphRaw = (string) ($unit['raw'] ?? '');
            $sentences = is_array($unit['sentences'] ?? null) ? $unit['sentences'] : $this->splitSentences($paragraphRaw);

            // Also treat any sentence containing a DOCX note anchor (footnote/endnote reference) as cited
            $noteAnchoredSentences = [];
            foreach (($unit['note_anchors'] ?? []) as $anchor) {
                $offset = (int) ($anchor['char_offset'] ?? -1);
                if ($offset < 0) {
                    continue;
                }
                foreach ($sentences as $s) {
                    if ($offset >= $s['start'] && $offset <= $s['end'] + 3) {
                        $noteAnchoredSentences[(int) $s['index']] = true;
                        break;
                    }
                }
            }

            foreach ($sentences as $sent) {
                $sIdx = (int) $sent['index'];
                $sText = (string) $sent['text'];
                $key = $pIdx . ':' . $sIdx;

                if (isset($citedSentences[$key]) || isset($noteAnchoredSentences[$sIdx])) {
                    continue;
                }
                if ($this->sentenceContainsAnyCitationLikeMarker($sText)) {
                    continue;
                }

                $claim = $this->analyzeClaim($sText);
                if (!$claim['is_scientific_claim'] || $claim['is_own_study_or_meta']) {
                    continue;
                }
                if ($claim['importance'] !== 'high') {
                    continue;
                }

                $confidence = count($claim['trigger_cues']) >= 2 ? 'high' : 'medium';
                $unsupported[] = [
                    'paragraph_index' => $pIdx,
                    'sentence_index' => $sIdx,
                    'sentence_text' => $sText,
                    'paragraph_text' => $paragraphRaw,
                    'claim_text' => $claim['claim_text'],
                    'claim_type' => $claim['claim_type'],
                    'claim_strength' => $claim['claim_strength'],
                    'language' => $claim['language'],
                    'confidence' => $confidence,
                    'supporting_evidence' => [
                        'No numeric, author-year, superscript, footnote, or endnote citation found in this sentence.',
                        'Detected ' . $claim['claim_type'] . ' cues: ' . implode(', ', $claim['trigger_cues']),
                    ],
                ];

                if (count($unsupported) >= 25) {
                    return $unsupported;
                }
            }
        }

        return $unsupported;
    }

    /**
     * Detects excessive repeated citations of single references and unusual citation concentration.
     *
     * @param array<int, array<string, mixed>> $references
     * @param array<int, array<string, mixed>> $occurrences
     * @param array<int, array<string, mixed>> $bodyUnits
     * @return array<string, mixed>
     */
    private function detectRepetitionAndConcentration(array $references, array $occurrences, array $bodyUnits): array
    {
        $totalOccurrences = count($occurrences);
        $refsByIdx = [];
        foreach ($references as $r) {
            $refsByIdx[(int) ($r['index'] ?? 0)] = $r;
        }

        $refOccCounts = [];
        $refParagraphCounts = [];
        $paraOccCounts = [];
        $sentenceOccCounts = [];

        foreach ($occurrences as $occ) {
            $pLocKey = ($occ['location'] ?? 'body') . ':' . ($occ['paragraph_index'] ?? 0);
            $sLocKey = $pLocKey . ':' . ($occ['sentence_index'] ?? 0);

            if (($occ['location'] ?? 'body') === 'body') {
                $paraOccCounts[(int) ($occ['paragraph_index'] ?? 0)] = ($paraOccCounts[(int) ($occ['paragraph_index'] ?? 0)] ?? 0) + 1;
                $sentenceOccCounts[$sLocKey] = ($sentenceOccCounts[$sLocKey] ?? 0) + count((array) ($occ['target_reference_indices'] ?? []));
            }

            foreach ((array) ($occ['target_reference_indices'] ?? []) as $refIdx) {
                $rIdx = (int) $refIdx;
                $refOccCounts[$rIdx] = ($refOccCounts[$rIdx] ?? 0) + 1;
                $refParagraphCounts[$rIdx][$pLocKey] = ($refParagraphCounts[$rIdx][$pLocKey] ?? 0) + 1;
            }
        }

        $excessiveReferences = [];
        $alerts = [];

        foreach ($refOccCounts as $rIdx => $cnt) {
            $sharePct = $totalOccurrences > 0 ? (int) round(($cnt / $totalOccurrences) * 100) : 0;
            $maxInSinglePara = $refParagraphCounts[$rIdx] !== [] ? max($refParagraphCounts[$rIdx]) : 0;

            $isExcessiveGlobal = ($cnt >= 8) || ($cnt >= 5 && $totalOccurrences >= 8 && $sharePct >= 25);
            $isSameParaRepeat = $maxInSinglePara >= 3;

            if ($isExcessiveGlobal || $isSameParaRepeat) {
                $ref = $refsByIdx[$rIdx] ?? [];
                $refNum = $ref['explicit_number'] ?? $rIdx;
                $title = (string) ($ref['title'] ?? mb_substr((string) ($ref['raw_text'] ?? ''), 0, 90, 'UTF-8'));

                $excessiveReferences[] = [
                    'reference_index' => $rIdx,
                    'reference_number' => $refNum,
                    'title' => $title,
                    'occurrence_count' => $cnt,
                    'share_pct' => $sharePct,
                    'max_in_single_paragraph' => $maxInSinglePara,
                    'reason' => $isSameParaRepeat && !$isExcessiveGlobal ? 'same_paragraph_repetition' : 'excessive_overall_repetition',
                ];

                $alerts[] = [
                    'code' => $isSameParaRepeat && !$isExcessiveGlobal ? 'same_paragraph_repetition' : 'excessive_reference_repetition',
                    'severity' => ($cnt >= 8 || $sharePct >= 35) ? 'warning' : 'notice',
                    'detail' => '[' . $refNum . '] (' . $cnt . 'x / ' . $sharePct . '% of citations' . ($isSameParaRepeat ? ', ' . $maxInSinglePara . 'x in one paragraph' : '') . ')',
                    'confidence' => 'high',
                ];
            }
        }

        // Dense paragraph clusters & multi-citation sentence carpeting
        $paragraphClusters = [];
        foreach ($paraOccCounts as $pIdx => $pCnt) {
            if ($pCnt >= 8) {
                $paragraphClusters[] = [
                    'paragraph_index' => $pIdx,
                    'citation_count' => $pCnt,
                    'excerpt' => mb_substr((string) ($bodyUnits[$pIdx]['raw'] ?? ''), 0, 140, 'UTF-8'),
                ];
                $alerts[] = [
                    'code' => 'dense_paragraph_clustering',
                    'severity' => 'notice',
                    'detail' => 'Paragraph #' . ($pIdx + 1) . ' (' . $pCnt . ' citations)',
                    'confidence' => 'high',
                ];
            }
        }

        foreach ($sentenceOccCounts as $sKey => $refCountInSent) {
            if ($refCountInSent >= 5) {
                $parts = explode(':', $sKey);
                $pNum = ((int) ($parts[1] ?? 0)) + 1;
                $alerts[] = [
                    'code' => 'dense_citation_chain',
                    'severity' => 'notice',
                    'detail' => 'Paragraph #' . $pNum . ' (' . $refCountInSent . ' references stacked in one sentence)',
                    'confidence' => 'high',
                ];
            }
        }

        // Uneven manuscript spatial concentration (when body has >= 8 paragraphs and >= 8 body citations)
        $bodyTotal = array_sum($paraOccCounts);
        $totalParas = count($bodyUnits);
        if ($totalParas >= 8 && $bodyTotal >= 8) {
            $quarterSize = max(2, (int) ceil($totalParas / 4));
            $maxWindow = 0;
            for ($i = 0; $i <= $totalParas - $quarterSize; $i++) {
                $sum = 0;
                for ($j = $i; $j < $i + $quarterSize; $j++) {
                    $sum += $paraOccCounts[$j] ?? 0;
                }
                if ($sum > $maxWindow) {
                    $maxWindow = $sum;
                }
            }
            $concentrationPct = (int) round(($maxWindow / $bodyTotal) * 100);
            if ($concentrationPct >= 80) {
                $alerts[] = [
                    'code' => 'uneven_citation_distribution',
                    'severity' => 'notice',
                    'detail' => $concentrationPct . '% of body citations concentrated in ' . $quarterSize . ' of ' . $totalParas . ' paragraphs',
                    'confidence' => 'medium',
                ];
            }
        }

        return [
            'excessive_references' => $excessiveReferences,
            'paragraph_clusters' => $paragraphClusters,
            'alerts' => $alerts,
        ];
    }

    private function buildOptionalLlmClient(array $options): ?LocalLlmClient
    {
        $url = trim((string) ($options['local_llm_url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $model = trim((string) ($options['local_llm_model'] ?? ''));
        $transport = isset($options['local_llm_transport']) && is_callable($options['local_llm_transport'])
            ? $options['local_llm_transport']
            : null;
        return new LocalLlmClient($url, $model, 6, $transport);
    }

    /**
     * @param array<string, mixed> $occ
     * @return array<string, mixed>
     */
    private function buildOrphanAssessment(array $occ): array
    {
        return [
            'reference_index' => 0,
            'reference_number' => null,
            'reference_title' => '',
            'topical_relevance' => [
                'status' => 'insufficient_metadata',
                'score' => 0.0,
                'confidence' => 'low',
                'is_cross_lingual' => false,
                'matched_terms' => [],
                'claim_domains' => [],
                'reference_domains' => [],
                'evidence_notes' => 'Orphan citation has no matching bibliography entry.',
            ],
            'evidential_assessment' => [
                'status' => 'metadata_unavailable',
                'confidence' => 'low',
                'epistemic_note' => 'No bibliography entry exists for this citation marker; topical relevance and evidence cannot be assessed.',
                'supporting_evidence' => ['Citation marker ' . ($occ['citation_marker'] ?? '') . ' is missing from the bibliography.'],
            ],
        ];
    }

    private function computeContextScore(
        int $totalOccurrences,
        int $unrelatedCount,
        int $unsupportedClaimsCount,
        int $concentrationAlertsCount
    ): int {
        if ($totalOccurrences === 0 && $unsupportedClaimsCount === 0) {
            return 100;
        }
        $score = 100.0;
        $score -= min(45.0, $unrelatedCount * 14.0);
        $score -= min(30.0, $unsupportedClaimsCount * 6.0);
        $score -= min(20.0, $concentrationAlertsCount * 5.0);
        return (int) round(max(0.0, min(100.0, $score)));
    }

    private function stripCitationMarkers(string $sentence): string
    {
        $s = TextNormalizer::normalizeDigits($sentence);
        // Remove numeric brackets [1], [1-3], [1, 2]
        $s = (string) preg_replace('/\[\s*\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*\s*\]/u', ' ', $s);
        // Remove parenthetical numeric citations (1), (1-3) when not preceded by Table/Figure/Equation labels
        $s = (string) preg_replace('/(?<!Table\s)(?<!Figure\s)(?<!Equation\s)(?<!الجدول\s)(?<!جدول\s)(?<!الشكل\s)(?<!شكل\s)(?<!المعادلة\s)\(\s*\d{1,3}(?:\s*[\-\x{2013}\x{2014},;]\s*\d{1,3})*\s*\)/iu', ' ', $s);
        // Remove parenthetical author-year citations (Smith, 2020) / (الجبوري، 2023)
        $s = (string) preg_replace('/\([^()]{3,90}(?:19|20)\d{2}[a-zم]?[^()]{0,30}\)/iu', ' ', $s);
        // Remove Unicode superscript digits
        $s = (string) preg_replace('/[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}]+(?:\s*[,\-\x{2013}]\s*[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}]+)*/u', ' ', $s);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private function isOwnStudyOrMetaSentence(string $normLower): bool
    {
        return (bool) preg_match(
            '/\b(in this (?:study|paper|article|work|research)|this (?:study|paper) (?:aims|proposes|presents|examines|investigates)|we (?:propose|present|collected|distributed|used|employed|hypothesize|measured)|our (?:results|findings|sample|dataset|model|table|figure)|table \d+|figure \d+|fig\. \d+|section \d+|next, we)\b|(?:في هذ[اه] (?:الدراسة|البحث|الورقة)|تهدف الدراسة الحالية|يهدف البحث الحالي|قمنا ب|استخدمنا|تكونت عينة|أظهرت نتائج (?:دراستنا|بحثنا)|نتائج هذه الدراسة|يبين الجدول|يوضح الجدول|يوضح الشكل|كما يظهر في الشكل|تفترض الدراسة|هل يوجد أثر)/u',
            $normLower
        );
    }

    private function isStructuralFragment(string $sentence, int $wordCount): bool
    {
        if ($wordCount < 6) {
            return true;
        }
        if (str_ends_with(trim($sentence), '?') || str_ends_with(trim($sentence), '؟')) {
            return true;
        }
        return false;
    }

    private function sentenceContainsAnyCitationLikeMarker(string $sentence): bool
    {
        $digits = TextNormalizer::normalizeDigits($sentence);
        if (preg_match('/\[\s*\d{1,3}(?:\s*[\-\x{2013}\x{2014},;\x{060C}\x{061B}]\s*\d{1,3})*\s*\]/u', $digits)) {
            return true;
        }
        if (preg_match('/[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}]/u', $sentence)) {
            return true;
        }
        if (preg_match('/\([^()]{2,80}(?:19|20)\d{2}[a-zم]?(?:\s*[,،]\s*(?:pp?|ص)\.?\s*\d[\d\-–]*)?\)/u', $digits)) {
            return true;
        }
        if (preg_match('/\b(?:19|20)\d{2}\b/u', $digits) && preg_match('/\b(?:et al\.|and|و|آل)\b|\([12]\d{3}\)/iu', $digits)) {
            return true;
        }
        if (preg_match('/(?<!Table\s)(?<!Figure\s)(?<!Equation\s)(?<!الجدول\s)(?<!الشكل\s)(?<!المعادلة\s)\(\s*\d{1,3}\s*\)/iu', $digits)) {
            return true;
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function extractKeyConcepts(string $text): array
    {
        $tokens = $this->tokenizeAndStem($text);
        $counts = array_count_values($tokens);
        arsort($counts);
        return array_keys($counts);
    }

    /**
     * @return string[]
     */
    private function tokenizeAndStem(string $text): array
    {
        $norm = TextNormalizer::normalizeForComparison($text);
        if ($norm === '') {
            return [];
        }
        $rawTokens = preg_split('/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stems = [];

        foreach ($rawTokens as $tok) {
            if (is_numeric($tok) || mb_strlen($tok, 'UTF-8') < 3) {
                continue;
            }
            if (in_array($tok, self::EN_STOPWORDS, true) || in_array($tok, self::AR_STOPWORDS, true)) {
                continue;
            }

            $isArabic = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $tok);
            $stem = $isArabic ? $this->stemArabic($tok) : $this->stemEnglish($tok);

            if (mb_strlen($stem, 'UTF-8') >= 3 && !in_array($stem, self::EN_STOPWORDS, true) && !in_array($stem, self::AR_STOPWORDS, true)) {
                $stems[] = $stem;
            }
        }

        return array_values(array_unique($stems));
    }

    private function stemArabic(string $word): string
    {
        $w = (string) preg_replace('/^(وال|بال|كال|فال|لل|ال)/u', '', $word);
        if (mb_strlen($w, 'UTF-8') >= 5) {
            $w = (string) preg_replace('/(ات|ون|ين|ان|ية|ها|هم|هن|كم)$/u', '', $w);
        }
        if (mb_strlen($w, 'UTF-8') >= 4) {
            $w = (string) preg_replace('/^(و|ب|ل|ك|ف|ي|ت)/u', '', $w);
        }
        return mb_strlen($w, 'UTF-8') >= 3 ? $w : $word;
    }

    private function stemEnglish(string $word): string
    {
        $w = $word;
        if (strlen($w) > 5) {
            $w = (string) preg_replace('/(ational|ization|fulness|iveness|ousness|ement|ments|ities|ation|ition|iness|ingly|edly|ally|able|ible|ment|ness|less|ings|ers|ies|ion|ive|ful|ous|ing|ed|es|ly|al|ic)$/i', '', $w);
        } elseif (strlen($w) > 4) {
            $w = (string) preg_replace('/(ies|ing|ed|es|ly|s)$/i', '', $w);
        }
        return strlen($w) >= 3 ? $w : $word;
    }

    /**
     * @return array<string, string> conceptId => domain
     */
    private function detectCanonicalConcepts(string $text): array
    {
        $norm = TextNormalizer::normalizeForComparison($text);
        if ($norm === '') {
            return [];
        }
        $padded = ' ' . $norm . ' ';
        $found = [];

        foreach (self::BILINGUAL_CONCEPTS as $conceptId => $def) {
            foreach (array_merge($def['en'], $def['ar']) as $phrase) {
                $pNorm = TextNormalizer::normalizeForComparison($phrase);
                if ($pNorm !== '' && str_contains($padded, ' ' . $pNorm . ' ')) {
                    $found[$conceptId] = $def['domain'];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @return string[]
     */
    private function extractAcronyms(string $text): array
    {
        if (!preg_match_all('/\b([A-Z]{2,8}(?:-\d{1,3})?)\b/u', $text, $m)) {
            return [];
        }
        $ignore = ['DOI', 'URL', 'PDF', 'HTTP', 'HTTPS', 'HTML', 'XML', 'CSV', 'ISSN', 'ISBN', 'VOL', 'FIG', 'TAB'];
        $out = [];
        foreach ($m[1] as $acr) {
            if (!in_array($acr, $ignore, true)) {
                $out[] = $acr;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<string, string> $concepts
     * @return string[]
     */
    private function detectDomains(string $text, array $concepts): array
    {
        $scores = [];
        foreach ($concepts as $domain) {
            $scores[$domain] = ($scores[$domain] ?? 0) + 2;
        }

        $norm = TextNormalizer::normalizeForComparison($text);
        foreach (self::DOMAIN_KEYWORDS as $domain => $keywords) {
            foreach ($keywords as $kw) {
                $kwNorm = TextNormalizer::normalizeForComparison($kw);
                if ($kwNorm !== '' && str_contains($norm, $kwNorm)) {
                    $scores[$domain] = ($scores[$domain] ?? 0) + 1;
                }
            }
        }

        $matched = [];
        foreach ($scores as $domain => $score) {
            if ($score >= 2) {
                $matched[] = $domain;
            }
        }
        return $matched;
    }
}
