# Native PDF migration (phase 4C.2)

Current runtime: **native tecnickcom/tc-lib-pdf 8.90.1**, PHP **8.2 / 8.3**. TCPDF **6.8.0** has been removed after consumer verification; the rejected TCPDF **7.0.29** facade is not a runtime dependency. The historical phase 4C results below remain evidence of that rejected approach, not the current runtime status.

## Architecture and compatibility

`DEEC_Pdf` retains payload acquisition, saved amount checks, document language, authorization, original/copy decisions, reconstruction, correction and archive orchestration. The bounded `DEEC_Pdf_Renderer` uses native font/page/text/HTML/image/graph/annotation APIs. `DEEC_Pdf_ItemRenderer` covers the two existing item and catalog views, including recursive categories, technical attributes and rotated option matrices. It adds no general TCPDF compatibility API or second business calculation path.

Rows are measured before placement; fixed columns share their row start, ordinary rows stay together, very long descriptions split at measured lines, and table headers repeat. Saved prices and calculation manifests are unchanged. Nullable database text fields render as empty without rewriting stored values; equal SKU/title/description strings retain each field, and long HTML headers do not produce duplicate table heads. Totals and short terms are reserved together when they fit a fresh page. Logos retain website links and fit the continuation header without covering the repeated table. Original item/catalog download names and preview URLs remain intact; the existing media rowset is resolved as a rowset, not a single image array.

The native engine returns bytes. DEWAWI validates their PDF header/end marker before opening the exact staging path, loops over short writes, checks flush failures and closes streams in `finally`. Existing same-directory staging, completeness checks, sync, non-replacing hard-link publication, concurrent-writer protection, hashes and cleanup remain. There is no engine fallback and no automatic rendering, conversion or modification of historical customer originals. Reconstruction metadata additionally records the native renderer, engine and font manifest hashes.

The six former facade comparison failures are resolved: `K-600` is retained in both German no-price variants and the four variants do not acquire the former extra empty body pages. The original 1,204-check suite and its frozen text/page/y-coordinate fixture remain unchanged in assertion strength. The legacy 30-PDF/172-page reference is retained. New native output has 181 pages: measured wrapping, repeated headers and kept-together blocks change pagination; this is not byte- or page-identical output. Financial values, occurrence counts, SKUs and payload manifests match the reference. Selected compact, cover, long-table, no-price, totals, image and catalog pages were visually reviewed.

## Reproduce the native comparison

Use new disposable directories. The legacy reference must be generated from the frozen legacy checkout, since the active checkout now renders natively:

```sh
git worktree add --detach /tmp/dewawi-pdf-legacy 774a0d13
php /tmp/dewawi-pdf-legacy/tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-recheck/baseline engine-review
php tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-recheck/after engine-review
python3 tests/documents/pdf-engine-review.py --baseline /tmp/dewawi-positionset-review-recheck/baseline --candidate /tmp/dewawi-positionset-review-recheck/after --report /tmp/dewawi-pdf-recheck/review.json
```

Run the native generator with PHP 8.2 and 8.3 in separate new directories. The reviewer preserves the original assertions; comparison with the historical facade remains separate. `baseline` mode of the current positions generator is only the existing two-document pre-grouping visual fixture, not the thirty-document engine corpus. Its CLI-only helper extracts the frozen legacy library into its private test directory; the application does not retain or load that engine.

## Dependencies, fonts and resource limits

Composer adds exactly fourteen locked native packages. All seven previous package versions remain unchanged; no facade is installed. Exact versions, source references, installed tree hashes, declared licenses, platform results and advisory results are recorded in the `phase4c2` evidence. Composer strict validation warns about the deliberately exact engine pin; the manifest is valid and both platform checks pass. Scripts and plugins are disabled for installation.

The eight original FreeSans/DejaVuSans font programs and fourteen core faces are prebuilt under `library/PdfFonts`. Their source hashes, unchanged TTF hashes, pinned official mirror origin and original notices are under `tools/pdf/font-sources`. The official importer builds offline using `tools/pdf/build-fonts.php`; PHP 8.2 and 8.3 generate byte-identical assets, manifests and copied notices. No font generation, downloads or writable runtime font cache are required. See the [font build instructions](../tools/pdf/README.md).

Native remote resource hosts are empty. Resource roots are the selected tenant media/upload directories, the selected canonical logo file and the application marker images. Markup resources have their own bounded roots. Same-host and relative editor image URLs are mapped to authorized local files without HTTP requests; foreign paths, symlink escapes, other hosts and data URLs are rejected. Native HTML image failures would otherwise be caught by the engine, so image sources are validated before rendering. Existing tenant and document authorization is retained.

## Verification and limitations

The exact final runtime commit, commands, per-runtime results, environment limitations and corpus hashes are recorded under `phase4c2` in [architecture-audit-evidence.json](architecture-audit-evidence.json). Tests use only synthetic data and private MariaDB/HTTP/SMTP fixtures. Apache-based fixtures use the installed PHP 8.3 module even when their surrounding CLI runner uses PHP 8.2; CLI and dynamic built-in-server tests use the selected runtime. No Apache/PHP 8.2 result is claimed.

The two former Tag failures were obsolete predicate/transaction fixtures. The separate `0d25316c` fixture commit restores their current SQL/locking contracts and adds negative checks, without changing Tag permission logic. A separate optional `tests/translations/acceptance-mail.py` run still fails before any SMTP message: that older fixture omits the email-suppression context. The same failure is reproduced with unchanged legacy test/transport/protection sources; it is not hidden or attributed to the PDF engine. The required current 19-case transport suite and document original/correction attachment tests are evaluated separately.

Repository `templates` contains no customer PHP PDF templates. External templates or extensions using TCPDF methods require a native port and staging acceptance before deployment; they are not silently adapted or certified by these default-consumer tests. Arbitrarily large custom header/footer content and all customer-specific fonts/layouts are not certified by the synthetic corpus. New output deliberately does not guarantee historical layout identity; historical originals remain authoritative.

## Manual deployment follow-up

No deployment was performed. For a separately authorized rollout:

1. Review any external PHP PDF templates/extensions and customer-specific layouts in staging; port legacy TCPDF API calls to the native renderer before enabling them.
2. Install the committed lock with `composer install --no-dev --no-scripts --no-plugins`; ship the renderer, both views, `library/PdfFonts`, source/notice files and matching dependencies together. The committed font output is sufficient; rebuilding is an explicit offline build operation.
3. Ensure the old `library/Tcpdf` files are actually removed from deployed installations, including deployments that only copy new files. Refresh PHP workers/opcache through the existing deployment process and check representative logos, long documents, catalogs and downloads.
4. Leave existing originals and archived attachment bytes untouched. No schema migration, SQL execution, data conversion, version marker change or new release is required. Fix the independent legacy translation-SMTP fixture in a separate maintenance task.

---

# Historical phase 4C compatibility review

Historical status after phase 4C on 2026-12-06: **migration withheld**. DEWAWI still uses TCPDF **6.8.0**. TCPDF **7.0.29** over **tc-lib-pdf 8.90.1** was installed and evaluated only in disposable test directories. No runtime Composer dependency, renderer, configuration, font, archive path or application version was changed. No automatic engine fallback was added.

The published release is **1.1.8, 2026-11-20**; current work belongs to the **1.1.9 development line**. The application version marker stays 1.1.8 until separate approval. This review has no SQL/M1/M2G step and is not a release or deployment.

## Existing document contract

`DEEC_Pdf` owns the existing document orchestration and rendering. Its public operations include ordinary generation, explicitly authorized originals, correction documents, viewing copies and CLI reconstruction. Document services supply snapshots, positions, groups, formatted amounts, templates, media and language. The PDF engine must not calculate different prices, quantities, discounts, tax or historical totals.

- Existing issued originals are returned without loading a current template or invoking the renderer. Original bytes, recorded hashes and publication evidence remain authoritative.
- New protected PDFs are rendered into a same-directory `.pdf-*` staging file, checked for a complete PDF header/EOF, flushed/synchronized and published by a non-replacing hard link. Concurrent writers and incomplete output must never overwrite or become a valid original. Existing draft/cache replacement is a separate established contract.
- Reconstruction checks saved values and permission context, marks the resulting copy and does not certify the current template as the historical layout. Viewing/diagnostic copies preserve missing/conflicting evidence and their explicit non-original status.
- Corrections render approved snapshot changes, original references/hashes and unchanged financial amounts. Their explicit email path retains both original and correction attachment bytes and its existing history/CSRF/permission gates.
- `application/modules/items/views/scripts/item/pdf.phtml` and `itemlist/pdf.phtml` are additional direct TCPDF consumers, including catalog rotation, HTML cells and manual page numbering. Custom template selection remains part of these established flows.

The measured inventory contains **49 method spellings** across these three consumers, including capitalization variants. The official facade mapping covers all of them. Mapping coverage does not prove identical cursor, filename or layout behavior.

## Version and architecture decision

The publisher package metadata confirmed 7.0.29 and 8.90.1 as the latest stable versions on the review date; both were published on 2026-12-05. Source tag references and checksums are preserved in `phase4c` of the architecture evidence. GitHub's latest-release API became rate-limited; current versions were independently checked through the official Composer package metadata.

Upstream marks TCPDF 6 as unmaintained. TCPDF 7 is a deprecated compatibility facade receiving security/critical compatibility maintenance; active development is in tc-lib-pdf. The official [security policy](https://github.com/tecnickcom/TCPDF/security), [7.0.29 release](https://github.com/tecnickcom/TCPDF/releases/tag/7.0.29), [8.90.1 release](https://github.com/tecnickcom/tc-lib-pdf/releases/tag/8.90.1) and [mapping](https://github.com/tecnickcom/TCPDF/blob/7.0.29/MAPPING.md) were inspected.

**A — facade:** preferred first compatibility trial because it retains existing TCPDF signatures and keeps the document/archive architecture intact. The actual trial failed the required document contracts below. No general compatibility layer or vendor patch was shipped to hide these differences.

**B — native tc-lib-pdf:** a real native PDF was generated under PHP 8.2 and 8.3 with the imported FreeSans font. The native API uses page/font/graph objects and different text/output operations. Ten of eleven representative legacy operations in the minimal probe are absent as direct native methods. It cannot be substituted into the existing typed renderer and the two item views by changing an autoloader. A reliable native port needs an explicit rendering change with the full corpus, including tables, corrections and copies; that larger port is not claimed or delivered by this compatibility trial.

The maintained native engine remains the long-term destination. For the next bounded step, first resolve or obtain an upstream fix for the demonstrated facade page/cursor behavior and rerun the supplied minimal probes and corpus. If that route remains unsuitable, commission a native positions/table rendering pilot with concrete acceptance criteria before porting the remaining renderer and item views. Neither an incomplete facade nor an unverified native rewrite is enabled here.

## Confirmed incompatibilities

1. **Exact staging filename:** `Output('/tmp/.../.pdf-staging-123', 'F')` leaves the requested file at zero bytes and writes `_pdf-staging-123` instead. The existing completeness check correctly rejects it before publication. The isolated trial used string output and an explicitly checked staging write to test the rest of the pipeline; the application writer was not changed.
2. **Column/page flow:** the minimal three-column `MultiCell(..., ln=0)` probe creates **four pages** with the facade versus **two** with TCPDF 6. The recorded cursor/page sequence differs. Ordinary application rows use this contract for number, quantity, unit, price and total next to a flowing description.
3. **Residual content/layout loss:** a limited trial normalized redundant bold-family selection and added a row-start page preflight. Despite that trial, the 30-document comparison still has **six failed checks**: missing `K-600` in two German documents without prices, and additional empty body pages in four document variants. English ungrouped offers grow **9 → 11 pages** even after the trial; the unadapted facade produced **16**. All six are retained as failures, not accepted visual differences.
4. **Original layout assertion:** the unchanged 1,204-check positions suite reaches the final legacy coordinate assertion after the limited trial and fails there. Its recorded text/page entries remain present, but line/cell heights drift (for example y 45.969 → 45.731 mm). The old fixture/assertion was not replaced or relaxed.

The legacy corpus itself contains sparse/empty body areas in two German no-price variants. The comparison records those baseline pages and only flags additional candidate empty bodies. These pre-existing layout characteristics are not attributed to the new engine.

The candidate PDFs are syntactically readable and pass Ghostscript parsing; that does not establish complete or usable documents. Content/visual failures are the blocking criteria. Rendered amounts and their occurrence counts match, and the complete calculation/payload manifests remain equal. There is no introduced business calculation change.

## Dependencies, licensing and fonts

The isolated, locked candidate adds **15 packages**; all seven existing application package versions remain unchanged:

| Package | Tested version |
|---|---|
| tecnickcom/tcpdf | 7.0.29 |
| tecnickcom/tc-lib-pdf | 8.90.1 |
| tc-lib-barcode / color / file | 2.17.8 / 3.2.2 / 3.9.15 |
| tc-lib-pdf-encrypt / filter / font | 2.12.6 / 2.11.14 / 4.10.2 |
| tc-lib-pdf-graph / image / page | 2.19.1 / 3.15.7 / 4.19.2 |
| tc-lib-pdf-parser / sign | 3.16.12 / 2.0.15 |
| tc-lib-unicode / unicode-data | 3.3.3 / 3.1.7 |

The production `composer.json`, `composer.lock` and installed application packages remain unchanged. The candidate manifest and lock under `tests/documents/fixtures/` are reproducibility fixtures, not an alternative runtime architecture. Composer scripts/plugins were disabled. Locked advisory audit reported no advisories or abandoned-package markers; the explicit upstream TCPDF deprecation still applies.

The candidate libraries use LGPL-3.0-or-later, compatible with the GPLv3 application; see the [GNU compatibility guidance](https://www.gnu.org/licenses/license-compatibility.html). Distribution must retain the libraries' notices, licences and applicable corresponding-source/relinking rights. FreeSans retains its GNU font licence and embedding exception; DejaVu retains its existing notices/licence. No proprietary font or commercial licence was introduced.

PHP 8.2/8.3 platform checks pass. The graph requires the declared ctype/filter/hash/json/mbstring/openssl/pcre/xml/zlib/curl capabilities, with feature-specific GD/intl support as documented upstream. Actual requirements and licences for every locked package are recorded in the evidence, rather than inferred only from the top-level README.

Legacy `.php` font descriptors are incompatible with the new loader. The trial decompressed the **existing eight FreeSans/DejaVuSans regular/bold/italic/bold-italic TTF programs** and imported them with the official `tc-lib-pdf-font` importer. Their original TTF hashes are recorded: no switch to a newer or substitute font family. Four Helvetica core faces were imported from the pinned official `tc-font-mirror 2.5.0` core AFMs. English/German text, symbols, embedded font names and images were inspected. Redundant legacy descriptors such as `FreeSansBold,Bold` refer to the same original face; raw descriptor names remain in the report.

`util/build_fonts.php` would download sources and invoke Composer, so it was deliberately not run as an implicit installation step. A future accepted integration must package the exact font sources/notices and explicitly build and verify all required font assets while retaining `--no-scripts`. The trial font directory is local; rendering performs no font downloads. Full certification of every optional/custom font is not claimed.

## Resource and archive boundaries

The modern file helper defaults to no trusted remote hosts. The facade's default local roots nevertheless include the working/script directories and system temporary directory; these are too broad to treat as a tenant policy. `K_ALLOWED_PATHS` only extends facade defaults. Before adoption, local reads must be explicitly confined to authorized tenant/shared media, selected template logos, required font/fallback assets and private temporary resources. Adding the application or filesystem root is not a solution. The controlled legacy image fallbacks remain in place.

No resource allowlist, HTML filter, CSRF rule, tenant gate, archive filename or filesystem permission was loosened. The modern engine's secure remote default does not retroactively harden the still-active legacy engine. That remains a risk until a verified migration is accepted. No original PDFs, customer data or production services were accessed or rewritten.

## Reproducing the evidence safely

Use disposable local directories and synthetic data only. Keep all candidate work outside the application checkout. Tools used: PHP 8.2.36/8.3.6, Composer 2.11.3 with verified official SHA256, Poppler (`pdfinfo`, `pdftotext`, `pdffonts`, `pdfimages`, `pdftoppm`), Ghostscript and Python/Pillow. No system package installation is part of this work.

Historical reproduction: generate the legacy corpus from the detached `774a0d13` checkout in a new directory:

```sh
php tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-local/baseline engine-review
```

It creates 30 PDFs from nine document types, DE/EN, EUR/USD/CHF, two synthetic tenants/logos, compact/multipage layouts, long descriptions, HTML, technical data/options/images, discounts, mixed tax, grouped/ungrouped positions, price suppression and copy marks. The frozen reference is `tests/documents/fixtures/pdf-engine-baseline.json`.

Install only the isolated candidate with the supplied manifest and lock:

```sh
mkdir -p /tmp/dewawi-phase4c/candidate
cp tests/documents/fixtures/pdf-engine-candidate.json /tmp/dewawi-phase4c/candidate/composer.json
cp tests/documents/fixtures/pdf-engine-candidate.lock /tmp/dewawi-phase4c/candidate/composer.lock
php /path/to/verified/composer.phar install --working-dir=/tmp/dewawi-phase4c/candidate --no-dev --no-scripts --no-plugins --prefer-dist
```

Prepare local TTFs by `zlib.decompress` of the recorded existing `.z` files, and extract the four Helvetica AFMs from the pinned mirror archive. Import explicitly with the official utility:

```sh
php /tmp/dewawi-phase4c/candidate/vendor/tecnickcom/tc-lib-pdf-font/util/convert.php --outpath=/tmp/dewawi-phase4c/fonts --fonts=/absolute/local/font.ttf
php tests/documents/pdf-engine-probe.php facade /tmp/dewawi-phase4c/candidate/vendor /tmp/dewawi-phase4c/fonts /tmp/dewawi-pdf-engine-probe-local
```

The probe's `legacy` mode takes an application root instead of a vendor root; `native` tests the maintained native API. Always choose a new output directory. The measured output JSON intentionally reports incompatibilities instead of labelling their measurement as a successful migration.

For the rejected whole-renderer experiment, use a separate detached worktree at the baseline commit. Its temporary `library/Tcpdf/tcpdf.php` loader sets `K_TCPDF_EXTERNAL_CONFIG=true`, points `K_PATH_FONTS` at the imported local fonts, loads the candidate Composer autoloader and explicitly requires the canonical `TCPDF` class (the existing `new Tcpdf` spelling does not trigger a case-sensitive Composer classmap). The test-only [rejected trial patch](../tests/documents/fixtures/pdf-engine-rejected-trial.patch) records the other limited changes; apply it **only to that disposable worktree**, using `git apply --unidiff-zero`. It is not a deployment patch. Generate its corpus under a matching new `/tmp/dewawi-positionset-review-.../after` directory.

```sh
python3 tests/documents/pdf-engine-review.py --baseline /tmp/dewawi-positionset-review-local/baseline --candidate /tmp/dewawi-positionset-review-candidate/after --report /tmp/dewawi-phase4c/review.json
```

The reviewer checks complete output, Ghostscript readability, A4 geometry, text bounds, SKUs, stored totals, every extracted monetary occurrence, original font faces, images, unchanged input bytes and calculation/payload equality. It renders all pages at 72 dpi, records body ink and per-page pixel differences, and retains raw text/font/image listings. Pixel/page-count differences require human review; the tool does not declare an arbitrary visual threshold acceptable. The actual old 8.2/8.3 comparison passes **1,188 checks**, all **172 page images** being identical. The limited new-engine trial has **six failures** and is rejected.

## Overall regression and next action

The documented whole-application regression commit is **`774a0d13`**, based on **`33903c24`**. It contains the already committed tag-assignment work from phase 4B's end; later uncommitted tag-management work is excluded. This differs from phase 4B's earlier isolated editor component verification.

Two tag-related baseline suites fail on both PHP versions: `tenant-access.php` does not understand the new internal-tag exclusion predicate in its adapter, and `tenant-access-http.py` returns HTTP 500 for the tag-deletion fixture. Both were reproduced against the untouched `33903c24` archive. Their fixes belong to the separate tag task; no mock or access assertion was weakened here. Browser timeout retries and every successful/failed command are recorded separately in the architecture evidence. Do not present this whole-application state as 34/34 green.

The final result is **32/34 baseline runs per CLI runtime**, after successful sequential browser retries. All requested retained-engine PDF/HTML/CSRF/decimal/SMTP/archive baselines pass, including 1,204 positions checks, 266 archive completeness checks, 356 decimals, 19 SMTP cases, 298/134 CSRF checks and 78/104 HTML/editor-to-PDF checks on each runtime. Fresh Chromium performs 528 real editor checks. Additional archive integrity, reconstruction, review, correction/attachment and language-rendering checks pass too.

The extra PHP-8.2 recovery fixture initially returned HTTP 200 with a displayed fatal database error after a deliberately failed insert. A diagnostic replay of the initial code confirms **9 archive records before and 9 after**, so this failure does not demonstrate a committed archive. Repeating both archive suites with a private, production-like `display_errors=0, log_errors=1` configuration passes all unchanged assertions; diagnostics remain logged. A preceding `display_errors=stderr` trial fixes worker JSON but does not normalize the builtin server's fatal-error HTTP response. All attempts are retained. Existing Apache fixtures explicitly load PHP 8.3 even inside the PHP-8.2 CLI matrix; PHP-8.2 Apache coverage is not claimed.

No production upgrade, new root Composer install, font deployment, SQL step or historical document conversion is required from this review. The remaining work is a separately approved PDF compatibility/native-renderer implementation and the independent tag test repair, followed by the complete document/archive/regression acceptance. Do not remove TCPDF 6 or enable a candidate before those criteria pass. No next modernization phase was started.
