# DEWAWI 1.1.9 – release notes

Status: version label `1.1.9`, release planned for 2026-12-12 (confirm the actual date
before publishing). Changes: [CHANGELOG](../CHANGELOG.md).

## System requirements

- PHP 8.2 or greater, 64-bit, with ctype, curl, dom, fileinfo, filter, gd, hash, iconv,
  intl, json, libxml, mbstring, mysqli, openssl, pcre, pdo_mysql, simplexml, xml,
  xmlreader, xmlwriter, zip and zlib. Verified for this release: PHP 8.3.6 only.
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default character set collations
  (`utf8mb3_general_ci`, `utf8mb4_general_ci`). Fresh installation and the upgrade from
  1.1.8 were verified on MariaDB 10.5.27, 10.6.21, 10.11.14 and 11.4.5.
- Not supported: MariaDB 11.8 and later (default collation `uca1400_ai_ci`), MySQL, and
  servers configured with other default collations (`character_set_collations`). With
  these defaults, the tables would get a different collation, which changes how text is
  compared and sorted. The installer detects this in the database step and rejects the
  server before anything is imported.
- Upgrading from 1.1.8 requires a PHP **CLI** run on the server (SSH or the host's
  command/cron facility); see below.

## Scope

Shop shipping, shipping tax, payment and checkout integration; database-backed
product selection with revisions and public recommendations; technical data and
Excel product imports; contact geocoding; durable email suppression; internal tag
management; native PDF engine; system updates (M1/M2G); inbound email foundation
E1A (local import only, no IMAP). SQL: `install/config/migrations/1.1.8-1.1.9/001`–`007`.

## Build the installation package

Requirements on the build machine only: Git, PHP 8.2+ CLI, Composer 2, Python 3.

```sh
python3 tools/release/build-package.py <commit> /path/to/output
```

For publication the ZIP is named `dewawi-1.1.9.zip`; generate its checksum file with
`sha256sum dewawi-1.1.9.zip > dewawi-1.1.9.zip.sha256`.

The script exports exactly the tracked files of `<commit>` (`git archive`, never the
working tree), verifies that a snapshot reference matches `structure.sql`/`data.sql`,
runs `composer install --no-dev --prefer-dist --no-scripts --no-plugins
--optimize-autoloader`, and writes `dewawi-<label>-<commit>.zip` plus `.zip.sha256`.
Entries are sorted, timestamped with the commit time and normalized, so two builds of
the same commit with the same `composer.lock` are byte-identical.

Excluded: `.git`, untracked/ignored files (`configs/*.ini` except samples,
`files/*`, `media/*`, logs, sessions, caches), `tests/` except the three document
helpers required by `tools/document-*.php`, `tools/release/`, `AGENTS.md`, `.claude/`.
Included: application, libraries, `vendor/` with licenses, installer, migrations
catalog and snapshot reference, runtime tools, docs, `LICENSE.txt`, `CHANGELOG.md`.
`.htaccess` denies `vendor/`, `configs/`, `install/config/`, `tests/`, SQL/INI files.

Publish the ZIP together with its SHA-256 file; verify with `sha256sum -c`.

Always build from the final, committed release commit. The snapshot reference is
regenerated only when `structure.sql`/`data.sql` change, never for a released version.

## New installation

1. Upload and extract the complete package; no Composer or SSH is needed.
2. Create an **empty** database on a supported MariaDB server and a user with full rights on it.
3. Open `/install/`. The installer checks PHP ≥ 8.2 (64-bit), the required extensions
   and `vendor/autoload.php`, then file permissions and the database connection. It
   rejects non-empty databases and unsupported servers (see system requirements) before
   it imports `structure.sql` + `data.sql`.
4. It registers `baseline/1.1.8`, `snapshot/1.1.9` and 001–007 as „included in
   installation“ after verifying schema and initial data exactly against
   `tools/migrations/snapshots/1.1.9.json`. On any deviation it stops and reports an
   incomplete installation instead of continuing without history.
5. Log in (`admin`/`admin`), change the password, delete or protect `install/`.

## Upgrade from 1.1.8

1. Create and verify a database and file backup.
2. Upload all package files; keep your own `configs/` files, `files/` and `media/`.
   Keep `install/`: the migration catalog lives in `install/config/migrations/`; the
   installer refuses to run when `configs/database.ini` exists.
3. Administration → System → Updates: prepare, register the 1.1.8 baseline, then approve
   the complete plan 001–007 in one step.
4. The plan contains foreign keys, indexes and data transfers and is therefore not
   eligible for browser execution ([criteria](../tools/updates/DATABASE.md#hosting-requirements-and-exceptional-execution)).
   Run the displayed, approved `php tools/update-hosting.php … --command=execute`
   command as the web account (SSH, or the host's CLI/cron facility with the PHP **CLI**
   binary), then reload the page. Alternatively use the M1 CLI directly:
   `php tools/migrate.php --config=… --environment=… --command=baseline|plan|apply`.
5. Interrupted or failed runs are never retried automatically; inspect
   `dewawi_schema_migration` and the database before any recovery.

Versions before 1.1.8 first follow the published historical upgrade files up to 1.1.8.

The optional consolidated `update-1.1.8-1.1.9.sql` (published with its checksum) is
generated with `php tools/migrate.php --command=bundle --transition=1.1.8-1.1.9 --output=…`.
It is only valid together with the unchanged migration catalog of the package and is
used exclusively through the M1 CLI, never imported directly into the database:
`php tools/migrate.php --config=… --environment=… --command=plan|apply --bundle=update-1.1.8-1.1.9.sql`.
A bundle that differs from the catalog by a single byte is rejected before any execution.

## Verification (2026-12-12, PHP 8.3.6, MariaDB 10.11.14, Apache 2.4 + mod_php 8.3, Chromium)

Database compatibility (isolated servers, official MariaDB binaries, synthetic data): fresh
installation with snapshot registration and no pending migrations, verification of the
frozen 1.1.8 baseline, upgrade 001–007 identical to the fresh installation, and a repeated
apply without effect passed on MariaDB 10.5.27, 10.6.21, 10.11.14 and 11.4.5. On MariaDB 11.8.2
all 1,131 deviations are collation differences (`general_ci` → `uca1400_ai_ci`). The
same applies to 11.4.5 configured with a uca1400 `character_set_collations`. The installer
rejects both servers in the database step without importing.

See the final release report for the exact commit, package name and checksum.

- Package installation without Composer under Apache through the browser installer
  (requirements incl. missing `vendor/`, non-empty database rejection, import, snapshot
  history, login, update overview, private paths denied): 23 checks.
- Package upgrade of a real tag-1.1.8 database via M1 CLI: 001–007 executed once,
  repeat without effect, data unchanged, 141 tables equal to a fresh installation: 153 checks.
- Installer/migrations: `tests/install/import-db.py` (fresh install, snapshot history,
  tamper/mismatch cases, published 1.1.7 → 1.1.8 → 001–007 equals fresh install),
  `tests/install/migrations.py` (383), `tests/install/backup-restore.py` (38).
- System updates: `tests/admin/update-worker.py` (M2B–M2F: 867, 701, 100, 33),
  `tests/admin/update-database.py` (M2G: 1193), `tests/admin/updates.py` (334),
  `tests/admin/update-shop-integration.py` (97 + shop order/shipping/tax suites),
  `tests/security/system-updates.php` (130).
- Product selection: `tests/items/technical-data.py` (all stored calculation, BERGCOLD,
  publication, envelope, legacy takeover, HTTP and Chromium suites; three concurrent public
  calculations, cross-tenant locks, 45 machines / >1001 articles, 725 queries / 237 ms).
- Shop, documents, PDF, import, tags, deletion, email/mail and site regression suites as
  listed in the release report.

## Known limitations

- No browser-only upgrade path for 1.1.8 → 1.1.9 (see above).
- MariaDB 11.8+ and MySQL are not supported (see system requirements). Existing 1.1.8
  installations whose tables were created with a different collation fail the baseline
  verification. The update stops safely before any change; such installations need a
  separate, manual reconciliation.
- PHP 8.2 is the enforced minimum but only PHP 8.3.6 was verified for this release.
- The legacy installer layout is not responsive on small screens.
- Inbox E1A: no IMAP; non-base64 or non-strict base64 attachments are listed but not
  downloadable (409); local import tool only.
- Product selection results depend on manufacturer data and source rights supplied by
  the data owner; all tests use synthetic data. Formulas, curves and limits are unchanged.
- `tools/` JSON references (baseline/snapshot schema) are readable over HTTP like the
  existing 1.1.8 baseline file; they contain only the public open-source schema.
- Two historical translation gates still fail and are deferred:
  - `tests/translations/acceptance-mail.py`: its fixture predates the tenant-scoped e-mail
    suppression check and runs without a tenant, so sending is correctly refused.
  - `tests/translations/validate.py --stage T6`: it fails on a stale file list, which still
    names the shop `Breadcrumbs.php` helper (since renamed to `ShopBreadcrumbs.php`), and on
    33 audit findings that predate this release preparation. One more finding is the
    metadata text in `tools/release/snapshot-reference.php`, which is not user-facing.

## GitHub release description

> **DEWAWI 1.1.9**
>
> DEWAWI 1.1.9 extends the open-source ERP with a complete shop checkout, a
> database-backed product selection platform and controlled database updates.
>
> **Highlights**
> - Shop: configurable shipping costs with tax allocation, payment methods including a
>   guarded invoice purchase, go-live checks, and checkout orders with immutable shipping
>   and tax snapshots that transfer to ERP sales order drafts.
> - Product selection: selection configurations and technical revisions stored in the
>   database, compressor sizing with manufacturer operating limits, model comparison and
>   public recommendations with a manual inquiry fallback.
> - Data: versioned technical data from article files, atomic Excel product imports with
>   preview, automatic contact geocoding and durable email marketing suppression.
> - Internal tag management, native PDF rendering (tc-lib-pdf), jQuery 4, updated Zend
>   Framework 1 Future and PHPMailer.
> - Security: session-bound CSRF tokens, POST-only changes, transactional deletion checks
>   with tenant validation, and verified-only mail attachment downloads.
> - Email: an inbox *foundation* for locally imported messages. It is not yet a full
>   email client; IMAP retrieval is not included.
>
> **Requirements**
> PHP 8.2+ (64-bit) with the usual extensions (verified with PHP 8.3). MariaDB 10.5, 10.6,
> 10.11 or 11.4 with default collations (all verified). MariaDB 11.8+ and MySQL are not
> supported; the installer rejects them before importing anything.
>
> **Installation and upgrade**
> `dewawi-1.1.9.zip` contains all runtime libraries; a new installation needs neither
> Composer nor SSH. Existing 1.1.8 installations are updated under Administration → System
> → Updates with one approval for migrations 001–007. Because these contain foreign keys,
> indexes and data transfers, the approved update **must be run as a PHP CLI command** (SSH
> or the host's command scheduler). Create a backup first. The optional
> `update-1.1.8-1.1.9.sql` bundle is only for the `tools/migrate.php` CLI and must not be
> imported directly.
>
> Verify the downloads with the published SHA-256 files. Details:
> `docs/release-1.1.9.md` and `CHANGELOG.md`.
