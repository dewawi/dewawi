# DEWAWI 1.1.9 – release preparation

Status: prepared locally, **not published**. The application version label stays
`1.1.8` until the version change is separately approved; no tag, push or deployment
is part of this preparation. Changes: [CHANGELOG](../CHANGELOG.md) „Unreleased“.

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

Before the final build: approve the version change (`configs/version.php` and other
current version references), regenerate the unreleased snapshot reference only if
`structure.sql`/`data.sql` change, commit, then build from that commit.

## New installation

1. Upload and extract the complete package; no Composer or SSH is needed.
2. Create an **empty** MariaDB database and a user with full rights on it.
3. Open `/install/`. The installer checks PHP ≥ 8.2 (64-bit), the required extensions
   and `vendor/autoload.php`, then file permissions, the database connection (rejects
   non-empty databases) and imports `structure.sql` + `data.sql`.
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

A consolidated `update-1.1.8-1.1.9.sql` can be generated deterministically with
`php tools/migrate.php --command=bundle --transition=1.1.8-1.1.9 --output=…`; it is only
valid together with the catalog and executed by the CLI, never imported directly.

## Verification (2026-12-12, PHP 8.3.6, MariaDB 10.11.14, Apache 2.4 + mod_php 8.3, Chromium)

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
- Verified only with PHP 8.3.6 and MariaDB 10.11.14; PHP 8.2, MariaDB 10.5 and MySQL are
  not verified for this release. The fresh-install snapshot check is exact for MariaDB
  10.11; other servers stop the installation safely.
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

## Draft GitHub release description

> **DEWAWI 1.1.9**
>
> DEWAWI 1.1.9 extends the open-source ERP with a complete shop checkout, a
> database-backed product selection platform and controlled database updates.
>
> **Highlights**
> - Shop: configurable shipping costs with tax allocation, payment methods including a
>   guarded invoice purchase, go-live checks, and checkout orders with immutable shipping
>   and tax snapshots that transfer to ERP sales order drafts.
> - Product selection: generic selection configurations and technical revisions stored in
>   the database, compressor sizing with manufacturer operating limits, model comparison
>   and public recommendations with a manual inquiry fallback; verified under concurrent use.
> - Data: versioned technical data from article files, atomic Excel product imports with
>   preview, automatic contact geocoding and durable email marketing suppression.
> - Internal tag management, native PDF rendering (tc-lib-pdf), jQuery 4 and updated
>   Zend Framework 1 Future and PHPMailer.
> - Security: session-bound CSRF tokens, POST-only changes, unified transactional deletion
>   checks with tenant and reference validation.
> - Email inbox foundation for locally imported messages (no IMAP yet).
>
> **Installation and updates**
> The release package includes all runtime libraries; installation needs neither Composer
> nor SSH. The installer checks PHP 8.2+ (64-bit), required extensions and bundled
> libraries, and records the included database changes. Existing 1.1.8 installations
> update under Administration → System → Updates with one approval for migrations
> 001–007; because they contain foreign keys, indexes and data transfers, the approved
> update runs as a PHP CLI command (SSH or the host's command scheduler). Back up first.
>
> **Verified with** PHP 8.3 and MariaDB 10.11. Verify the download with the published
> SHA-256 checksum.
