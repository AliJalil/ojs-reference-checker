# OJS 3.5 Reference, Cross-Reference & Integrity Checker (`referenceChecker` v1.2.0)

A free, open-source **Generic Plugin** for **Open Journal Systems (OJS) 3.5** (requiring **zero paid AI API keys**) that helps editors audit manuscripts before sending them to peer review:

1. **Multi-Format Extraction & Embedded Metadata**:
   - Extracts full body text, `footnotes`/`endnotes`, auto-numbered lists, superscript citations, and bibliographies from **Word (`.docx`, `.doc`, `.rtf`)**, **PDF (`.pdf`)**, **LaTeX (`.tex`)**, and **BibTeX (`.bib`)** manuscripts in **Arabic and English**.
   - Supports optional **Tesseract OCR (`ara+eng`)** for scanned image-only PDFs and optional **GROBID** server integration for complex PDF reference parsing.
   - Harvests embedded **Zotero**, **Mendeley**, and **Word `sources.xml`** metadata to enrich missing DOIs/years/authors, and synthesizes bibliography entries from scholarly footnotes when no explicit References section exists.

2. **Reference Authenticity Verification Across 10 Free Academic Databases + Link-Rot Check**:
   - **Crossref & DOI.org Handle API**: Direct DOI lookup, fake/404 DOI detection, hijacked DOI metadata-mismatch detection, retraction alerts, and official `Correction` / `Erratum` notices.
   - **OpenAlex**: Open scholarly graph lookup and metadata matching.
   - **DataCite**: Datasets, theses, and repository DOIs (Zenodo, Figshare, etc.).
   - **Europe PMC / PubMed**: Biomedical literature and `Retracted Publication` detection.
   - **DOAJ**: Open-access journals, including Arabic and regional publications.
   - **Open Library & Google Books**: Book and ISBN verification.
   - **DBLP & arXiv**: Computer science, AI, mathematics, and physics preprints and conference papers.
   - **OpenAIRE**: Institutional repositories and open theses.
   - **Semantic Scholar**: Additional scholarly paper coverage.
   - **External URL Link-Rot & OJS/Highwire Meta Verification**: Detects broken external links (`404`/`410`/unreachable) and extracts `<meta name="citation_title">` / `citation_doi` from OJS journal landing pages.

3. **In-Text Citation Cross-Check**:
   - Verifies that every bibliography entry is cited in the manuscript body or footnotes (supporting `[1]`, `[1-4]`, `[١-٣]`, `(Author, Year)`, `(المؤلف، السنة)`, superscripts, and `Ibid.` / `المصدر نفسه`), while flagging **uncited references**, **duplicate references**, and **orphan in-text citations**.

4. **Selectable In-Text Scientific Element Cross-Reference Auditor**:
   - Editors can select any combination of **Tables**, **Figures & Charts**, **Images, Plates & Maps**, **Equations**, **Appendices** (including post-bibliography sections), and **Algorithms/Boxes**.
   - Detects **uncited elements**, **mentions of missing elements**, **vague unnumbered positional references** (`table below` / `الجدول أدناه`), **numbering gaps**, **duplicate element numbers**, **out-of-sequence mentions**, and **uncaptioned Word tables/drawings**.

5. **Editorial Integrity & Reference Forensics**:
   - Computes **5-year and 10-year recency**, **median publication year**, **submission author self-citation rate**, **single-author and single-venue citation stacking**, **citation style consistency** (numeric vs. author-year mixing), and **external URL / DOAJ / correction statistics**.

6. **Interactive OJS 3.5 Workflow UI, Background Jobs & Exports**:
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
