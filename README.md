# OJS 3.5 Reference, Cross-Reference & Integrity Checker (`referenceChecker` v1.2.0)

A free, open-source **Generic Plugin** for **Open Journal Systems (OJS) 3.5** (requiring **zero paid AI API keys**) that helps editors audit manuscripts before sending them to peer review:

1. **Multi-Format Extraction & Embedded Metadata**:
   - Extracts full body text, `footnotes`/`endnotes`, auto-numbered lists, superscript citations, and bibliographies from **Word (`.docx`, `.doc`, `.rtf`)**, **PDF (`.pdf`)**, **LaTeX (`.tex`)**, and **BibTeX (`.bib`)** manuscripts in **Arabic and English**.
   - Supports optional **Tesseract OCR (`ara+eng`)** for scanned image-only PDFs and optional **GROBID** server integration for complex PDF reference parsing.
   - Harvests embedded **Zotero**, **Mendeley**, and **Word `sources.xml`** metadata to enrich missing DOIs/years/authors, and synthesizes bibliography entries from scholarly footnotes when no explicit References section exists.

2. **Advanced Reference Intelligence Engine (10 Free Academic Databases + Provenance)**:
   - **Multi-Source Consensus & Reliability Weighting**: Queries **Crossref & DOI.org Handle API**, **OpenAlex**, **DataCite**, **Europe PMC / PubMed**, **DOAJ**, **Open Library**, **Google Books**, **DBLP & arXiv**, **OpenAIRE**, **Semantic Scholar**, and **External URL / OJS Highwire Meta** with source reliability weighting, polite per-host rate limiting, transient failure retries, caching, and circuit breakers.
   - **8-Field Comparison & DOI Diagnostics**: Compares **title, authors, publication year, journal name, volume, issue, pages, and DOI** with field-level confidence scoring; detects fake/404 DOIs, hijacked DOI mismatches, and duplicated DOI assignments across distinct works.
   - **Editorial Notices & Provenance**: Detects **retracted publications**, **corrections**, **errata**, and **expressions of concern**, distinguishes **verified**, **partially verified**, **conflicting**, and **unverifiable** references, never treats an unavailable API as invalid, and records full provider provenance.
   - **Metadata Recovery & Approval-Gated Suggestions**: Automatically recovers missing bibliographic metadata (DOIs, journals, volumes, issues, pages) into **before-and-after suggested corrections** while preserving original reference text and requiring explicit editorial approval before syncing to OJS.

3. **Advanced Citation Context Intelligence & Traceability**:
   - Extracts complete sentences and surrounding paragraphs for every in-text citation (**numeric**, **author-year**, **Arabic**, **English**, **superscript**, **footnote**, **endnote**, and sequential **`Ibid.` / `المصدر نفسه`**) with full citation-to-reference traceability.
   - Identifies **scientific claims** (`empirical_finding`, `causal_mechanism`, `quantitative_fact`, `literature_attribution`, `conceptual_definition`), assesses **topical relevance** vs. unrelated citations (with strict epistemic separation from empirical proof), flags **important unsupported claims**, and detects **excessive repeated citations** and **unusual concentration**.
   - Supports optional self-hosted open-source local LLMs (**Ollama** / OpenAI-compatible endpoints) for ambiguous/cross-lingual contexts without paid AI APIs.

4. **Advanced Scientific Elements Auditor (`ManuscriptElementAuditor` / `ElementAudit/`)**:
   - Editors can select any combination of **Tables**, **Figures & Charts**, **Images, Plates & Maps**, **Equations**, **Appendices** (including post-bibliography sections), and **Algorithms/Boxes**.
   - **Caption Validation & Duplicate Elements**: Flags uncaptioned Word tables/drawings, empty/placeholder captions, duplicate captions, duplicated table matrices (`duplicate_table_data`), and byte-identical embedded media files (`duplicate_visual_element`).
   - **Numbering, Equations & Appendices**: Validates sequence/decimal/letter numbering gaps, out-of-order declarations & citations, mixed numbering schemes, unnumbered display equations (`w:oMathPara`, LaTeX `\begin{equation*}`), and appendix numbering/placement.
   - **Attribution & Table/Figure-to-Text Consistency**: Verifies source attributions and table significance legends (`*`, `†`), checks numerical consistency across body text, DOCX/LaTeX/PDF tables, and extracted figure captions/charts/DrawingML labels/sub-panels, and detects vague unnumbered positional references (`"the following figure"`, `"table below"`, `"الجدول أدناه"`) with exact manuscript locations and evidence.

5. **Statistical Reporting & Numerical Consistency Auditor (Discipline-Configurable)**:
   - Modular rule architecture (`StatisticalReportingAuditor` + `StatRules/*`) checking **sample sizes ($N/n$)**, **descriptive statistics (mean, median, SD, SE, IQR)**, **p-value formatting & significance-claim consistency**, **confidence intervals**, **effect sizes**, **degrees of freedom**, **percentage/proportion arithmetic**, **text-vs-table-vs-figure consistency**, and **suspicious inconsistencies** (e.g., GRIM check, `SE > SD`, test-statistic vs. p-value mismatches).
   - Supports **t-tests, ANOVA, chi-square, regression, correlation, and non-parametric tests** in **Arabic and English** across DOCX and PDF manuscripts with exact locations and evidence.
   - Applies context-sensitive rules configurable by research discipline (`auto`, `general_empirical`, `medicine_clinical`, `social_education`, `engineering_cs`, `humanities_qualitative`), distinguishing mandatory deficiencies from optional recommendations without penalizing qualitative/humanities studies.

6. **Editorial Integrity & Reference Forensics**:
   - Computes **5-year and 10-year recency**, **median publication year**, **submission author self-citation rate**, **single-author and single-venue citation stacking**, **citation style consistency** (numeric vs. author-year mixing), and **external URL / DOAJ / correction statistics**.

7. **Interactive OJS 3.5 Workflow UI, Background Jobs & Exports**:
   - Native RTL/LTR slide-over report modal inside the OJS 3.5 submission workflow with filtering, integrity score, author review notes copy, **Sync to OJS Citations** (`citationsRaw`), **CSV** (UTF-8 BOM), and **Printable HTML / PDF** export.
   - Optional **OJS 3.5 Queued Jobs** background execution (`RunReferenceAuditJob`) with a live **Run Directly Now** fallback and scheduled cleanup task (`ReferenceCheckerCleanupTask`).

## Installation on OJS 3.5 (Linux / Apache / PHP 8.2–8.4 / MariaDB)

### Option 1: Upload / Upgrade via OJS Dashboard (Recommended)
1. In OJS, navigate to **Settings > Website > Plugins > Installed Plugins**.
2. Click **Upload A New Plugin** (for a fresh install) or **Upgrade** next to the existing plugin, and upload `dist/referenceChecker.tar.gz`.
3. Enable **Reference & Citation Checker** under **Generic Plugins**.

### Option 2: Manual Installation via FTP / SSH
1. Copy the `referenceChecker/` directory to:
   ```text
   {OJS_ROOT}/plugins/generic/referenceChecker/
   ```
2. Enable the plugin from the OJS dashboard. The plugin creates `reference_checker_reports` and `reference_checker_cache` automatically via `ReferenceCheckerMigration`.

### Optional Linux Server Packages for PDF & Scanned OCR
The plugin includes a built-in pure-PHP PDF parser (`FlateDecode` + `ToUnicode CMap` + reversed Arabic text repair). For highest accuracy on complex multi-column or scanned Arabic/English PDFs, install `poppler-utils` and `tesseract-ocr`:
```bash
sudo apt update && sudo apt install -y poppler-utils tesseract-ocr tesseract-ocr-ara tesseract-ocr-eng
```

## Settings
From **Settings** next to the plugin in OJS, you can configure:
- **Polite Pool Contact Email** for faster Crossref and OpenAlex responses.
- **Verified / Partial Match Thresholds** (`78%` / `52%` by default).
- Individual toggles for all **10 academic databases** and **External URL / OJS Meta checking**.
- Default **In-Text Cross-Reference Element** categories (Tables, Figures, Images, Equations, Appendices, Algorithms).
- **Tesseract OCR**, optional **GROBID server URL**, **Background Queued Jobs**, and **Recency / Self-Citation alert thresholds**.

## Statistical Reporting Auditor (`StatisticalReportingAuditor`)
- Modular rules (`StatRules/`) checking sample sizes, descriptives, p-values, CIs, effect sizes, `df`, proportions/tables, GRIM, and text-vs-table-vs-figure consistency with configurable discipline profiles.

## Research Ethics & Publication Compliance Auditor (`ResearchEthicsComplianceAuditor`)
- Independent, non-accusatory compliance auditor (`EthicsRules/`) evaluating 10 core areas in English & Arabic manuscripts:
  1. Institutional ethics approval statements (IRB / REC / waivers)
  2. Ethics committee names and approval/protocol numbers (including placeholder ID checks)
  3. Informed consent & publication consent declarations
  4. Animal research approval statements (`IACUC` / welfare directives)
  5. Conflict of interest declarations
  6. Funding statements and grant numbers
  7. Data availability statements and repository URLs/accessions
  8. Author contribution / CRediT statements
  9. Clinical trial and protocol registration identifiers (`NCT`, `ISRCTN`, `ACTRN`, `ChiCTR`, `IRCT`, `DRKS`, `PROSPERO CRD`, etc.)
  10. Acknowledgements and relevant disclosures (AI assistance, thesis/preprint provenance)
- Detects **cross-section declaration conflicts** (e.g., "no funding" vs. grant acknowledged in Acknowledgements; "no COI" vs. commercial sponsorship/patent; conflicting IRB IDs; "not applicable" disclaimers conflicting with human/animal study methods).
- Supports configurable **journal-specific policies** (`standard_icmje`, `strict_biomedical`, `open_science`, `humanities_minimal`, plus custom mandatory declaration lists), **discipline profiles**, and **PRISMA, CONSORT, STROBE, CARE, and ARRIVE** reporting guideline checklists.
- Reports missing evidence and inconsistencies with structured **suggested author queries** for editorial verification without automatically accusing manuscripts of misconduct.

## Abstract & Manuscript Consistency Auditor (`AbstractConsistencyAuditor`)
- Compares **structured** (`Background / Objectives / Methods / Results / Conclusion`) and **unstructured** abstracts in English and Arabic against full-text manuscript sections (`AbstractAudit/`):
  - Aligns **research objectives** (Abstract vs. Introduction, checking target populations/entities rather than relying on topical similarity alone).
  - Verifies **methodology & study design** consistency (RCT vs. observational, analytical/statistical methods), **sample sizes**, and **study dates / follow-up durations**.
  - Traces Abstract results to Results/Tables, detects **numerical discrepancies** (`%`, `AUC`, `OR`, `r`, `p`-values), flags **unsupported or overstated causal conclusions**, and surfaces **omitted primary/null findings**.
  - Optionally refines ambiguous comparisons using locally hosted open-source models (`LocalLlmClient`) with factual guardrails; attaches abstract location, corresponding manuscript location, inconsistency type, confidence, and suggested editorial action to every finding.

## Research Image Integrity Auditor (`ResearchImageIntegrityAuditor`)
- Local open-source PHP GD + EXIF + Zlib forensic image screening module (`ImageForensics/`) supporting embedded DOCX images (`word/media/*`) and extracted PDF raster XObjects (`/DCTDecode`, `/FlateDecode`):
  - **Exact duplicate detection** (SHA-256), **near-duplicate detection** (recompressed/brightness-shifted/blurred copies), and **inter-figure similarity matrices**.
  - **Perceptual hashing (`pHash` 2D-DCT, `dHash`, `aHash`)** across all 8 D4 dihedral transformations (rotations & flips).
  - **Repeated internal regions & duplicated microscopy/scientific panels** (`RegionAndCropAnalyzer`) plus **cropped sub-region comparison**.
  - **EXIF / PNG / XMP metadata inspection** (software signatures, DPI/resolution, mixed provenance) and **figure-to-caption consistency checks** (uncaptioned images, multi-panel labels vs. composite separators).
  - Preserves original images untouched, generates non-destructive annotated PNG bounding-box evidence previews, avoids declaring manipulation from similarity alone, and distinguishes **exact duplication**, **potential duplication**, and **inconclusive** findings.

## Statistical Reporting Auditor (`StatisticalReportingAuditor`)
- Modular rules (`StatRules/`) checking sample sizes, descriptives, p-values, CIs, effect sizes, `df`, proportions/tables, GRIM, and text-vs-table-vs-figure consistency with configurable discipline profiles.

## Research Ethics & Publication Compliance Auditor (`ResearchEthicsComplianceAuditor`)
- Independent, non-accusatory compliance auditor (`EthicsRules/`) evaluating 10 core areas in English & Arabic manuscripts:
  1. Institutional ethics approval statements (IRB / REC / waivers)
  2. Ethics committee names and approval/protocol numbers (including placeholder ID checks)
  3. Informed consent & publication consent declarations
  4. Animal research approval statements (`IACUC` / welfare directives)
  5. Conflict of interest declarations
  6. Funding statements and grant numbers
  7. Data availability statements and repository URLs/accessions
  8. Author contribution / CRediT statements
  9. Clinical trial and protocol registration identifiers (`NCT`, `ISRCTN`, `ACTRN`, `ChiCTR`, `IRCT`, `DRKS`, `PROSPERO CRD`, etc.)
  10. Acknowledgements and relevant disclosures (AI assistance, thesis/preprint provenance)
- Detects **cross-section declaration conflicts** (e.g., "no funding" vs. grant acknowledged in Acknowledgements; "no COI" vs. commercial sponsorship/patent; conflicting IRB IDs; "not applicable" disclaimers conflicting with human/animal study methods).
- Supports configurable **journal-specific policies** (`standard_icmje`, `strict_biomedical`, `open_science`, `humanities_minimal`, plus custom mandatory declaration lists), **discipline profiles**, and **PRISMA, CONSORT, STROBE, CARE, and ARRIVE** reporting guideline checklists.
- Reports missing evidence and inconsistencies with structured **suggested author queries** for editorial verification without automatically accusing manuscripts of misconduct.

## Abstract & Manuscript Consistency Auditor (`AbstractConsistencyAuditor`)
- Compares **structured** (`Background / Objectives / Methods / Results / Conclusion`) and **unstructured** abstracts in English and Arabic against full-text manuscript sections (`AbstractAudit/`):
  - Aligns **research objectives** (Abstract vs. Introduction, checking target populations/entities rather than relying on topical similarity alone).
  - Verifies **methodology & study design** consistency (RCT vs. observational, analytical/statistical methods), **sample sizes**, and **study dates / follow-up durations**.
  - Traces Abstract results to Results/Tables, detects **numerical discrepancies** (`%`, `AUC`, `OR`, `r`, `p`-values), flags **unsupported or overstated causal conclusions**, and surfaces **omitted primary/null findings**.
  - Optionally refines ambiguous comparisons using locally hosted open-source models (`LocalLlmClient`) with factual guardrails; attaches abstract location, corresponding manuscript location, inconsistency type, confidence, and suggested editorial action to every finding.

## Research Image Integrity Auditor (`ResearchImageIntegrityAuditor`)
- Local open-source PHP GD + EXIF + Zlib forensic image screening module (`ImageForensics/`) supporting embedded DOCX images (`word/media/*`) and extracted PDF raster XObjects (`/DCTDecode`, `/FlateDecode`):
  - **Exact duplicate detection** (SHA-256), **near-duplicate detection** (recompressed/brightness-shifted/blurred copies), and **inter-figure similarity matrices**.
  - **Perceptual hashing (`pHash` 2D-DCT, `dHash`, `aHash`)** across all 8 D4 dihedral transformations (rotations & flips).
  - **Repeated internal regions & duplicated microscopy/scientific panels** (`RegionAndCropAnalyzer`) plus **cropped sub-region comparison**.
  - **EXIF / PNG / XMP metadata inspection** (software signatures, DPI/resolution, mixed provenance) and **figure-to-caption consistency checks** (uncaptioned images, multi-panel labels vs. composite separators).
  - Preserves original images untouched, generates non-destructive annotated PNG bounding-box evidence previews, avoids declaring manipulation from similarity alone, and distinguishes **exact duplication**, **potential duplication**, and **inconclusive** findings.

## Manuscript Structure & Completeness Auditor (`ManuscriptStructureAuditor`)
- Audits manuscript structural organization, completeness, outline depth, and template compliance in Arabic and English without imposing IMRaD uniformly across unrelated fields (`StructureProfiles/StructureProfileRegistry`):
  - **Configurable Discipline Profiles**: `medical_sciences`, `engineering`, `computer_science`, `natural_sciences`, `humanities`, and `social_sciences` (plus `auto` detection from manuscript text/headings).
  - **Journal Templates & Overrides**: `auto_by_discipline`, `imrad_standard`, `ieee_cs_engineering`, `apa_social_science`, `humanities_monograph`, plus custom mandatory/ordered sections, structured abstract rules, keyword count bounds (`min_keywords` / `max_keywords`), and minimum leaf-section word counts.
  - **Alternative & Combined Section Recognition**: Maps bilingual Arabic & English variants (e.g., *Literature Review / الدراسات السابقة*, *النتائج والمناقشة / Results and Discussion*, *الخاتمة والأعمال المستقبلية / Conclusion and Future Work*).
  - **Outline & Structural Checks**: Uses DOCX `outlineLvl` / `Heading1..9` (`DocumentExtractor`) + numbering/typographic cues to validate section presence and ordering, abstract structure/length, keywords, empty/excessively short leaf sections (without penalizing parent containers whose subsections contain text), duplicate headings, heading hierarchy level skips, and hierarchical numbering integrity.

## Text Reuse & Internal Similarity Auditor (`TextReuseAuditor`)
- Inspects internal textual overlap within manuscripts (and optional author-supplied manuscript versions) across Arabic and English (`TextReuse/TextSimilarityEngine`) without labeling internal repetition as plagiarism or downloading/indexing external copyrighted works:
  - **Normalization & 5 Similarity Methods**: Normalizes Arabic (`أ/إ/آ` -> `ا`, `ة` -> `ه`, diacritics, Presentation Forms) and English text; evaluates **Exact Matching**, **N-gram Similarity**, in-memory **TF-IDF Cosine**, **Jaccard Similarity**, and optional **Local Semantic Embeddings** (`LocalLlmClient::getEmbedding()`).
  - **Detections**: Repeated paragraphs, duplicate sentences, substantial section-to-section overlap, Abstract-to-main-text verbatim duplication, repeated methodology descriptions, unusual multi-word repetition/boilerplate templates, and optional version-to-version revision similarity — each with matched text segments, document locations, percentage breakdowns, and evidence.

## Editorial Citation & Bibliographic Anomaly Detection (`EditorialAnomalyDetector`)
- Surfaces statistically unusual citation and metadata distributions with transparent metrics (**HHI**, **Top-3 Dominance**, **Normalized Shannon Entropy**, **Year Quartiles/IQR**, and configurable thresholds) without inferring manipulation or misconduct from statistical indicators alone:
  - **4 Distinct Concentration Axes**: Separately tracks **Author Self-Citation**, **Journal Self-Citation**, **Institutional Citation Concentration**, and **Overall Citation Concentration**.
  - **8 Anomaly Checks**: Single-author concentration, single-journal concentration, unusual self-citation patterns, repeated citation clusters & omnibus citation stuffing, potentially irrelevant references, unusual publication-year distributions (single-year spikes, stagnation, missing dates), cross-section repeated references lacking claim diversity, and suspicious bibliographic metadata patterns — paired with contextual explanations and constructive editorial recommendations.

## Local Testing & Packaging (XAMPP / CLI)
- **Run syntax checks and automated test suite:**
  ```bash
  php tests/run_tests.php
  ```
- **Rebuild the OJS `.tar.gz` package:**
  ```bash
  php tools/build_package.php
  ```
- **Local test bench UI (with Apache running in XAMPP):**
  ```text
  http://localhost/ojs-plugin/demo/
  ```
