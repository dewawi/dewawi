# DEWAWI 1.2.0 – release notes

Status: **prepared for publication, not yet published.** The code version label in `configs/version.php`
is `1.2.0` (release date 20.12.2026); tag, push and publication are separate, explicitly approved steps
(see [Remaining release steps](#remaining-release-steps)). Changes:
[CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.2.0.md](upgrade-1.2.0.md).

## System requirements

- PHP 8.2 or greater, 64-bit, with the extensions listed in [release-1.1.9.md](release-1.1.9.md#system-requirements).
  Optional on the server: `pdftotext` (poppler-utils) and `prlimit` (util-linux) for reading PDF documents.
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations. MariaDB 11.8+ and MySQL are not supported;
  the installer rejects them before importing anything (check unchanged since 1.1.9).
- The upgrade from 1.1.9 requires a PHP **CLI** run on the server (SSH or the host's command/cron facility),
  and afterwards database access for one SQL statement that designates the operator.
- Mail retrieval needs a cron entry every minute; AI hints (optional) one every 5 minutes.
- The web server must refuse `files/library`, `files/mail`, `files/documents` and `files/import`
  (the shipped `.htaccess` does; other servers need the rules from
  [file storage](documents.md#file-storage-fileslibrary)).

## Scope

Email client on IMAP (personal and shared mailboxes, shared processing, assignments and history, writing
and replying, moving, follow-ups, optional AI hints and reply suggestions with the company's own Anthropic
key); a protected document library with documents on records; public media selection; website drafts,
preview, themes and Bootstrap 5 / jQuery 4 for public sites; water-glycol, frost protection, hydraulics,
equipment rules and inquiry forms in the product selection; Excel import preview that keeps stored prices
for empty cells; resumable CSV/SQL exports, also of single tables; installation operator designated
explicitly and separated from tenant administrators; two-level tenant hierarchy; login, password, session
and credential hardening; more browser-capable database update steps and bounded lock waits.
SQL: `install/config/migrations/1.1.9-1.2.0/001`–`038`.

## Build the installation package

As for 1.1.9 ([build](release-1.1.9.md#build-the-installation-package)):

```sh
python3 tools/release/build-package.py <commit> /path/to/output
```

The build requires a snapshot reference matching `structure.sql` and `data.sql`
(`tools/migrations/snapshots/1.2.0.json`, generated with `python3 tools/release/snapshot-reference.py 1.2.0`
on a disposable server). It now also stops when a view, layout or installer page names a local runtime
file (under `library/`, `js/`, `css/`, `images/`, `img/`, `fonts/`) that the package does not contain, or
when a stylesheet named there refers to a missing font, icon or picture. Names built from variables
(themes, language files) are not checked. The build writes `dewawi-1.2.0-<commit>.zip`; for publication
it is named `dewawi-1.2.0.zip` with `sha256sum dewawi-1.2.0.zip > dewawi-1.2.0.zip.sha256`.

## New installation

As for 1.1.9, with these differences: the installer asks for an own password of the `admin` account (no
default password), makes that account the designated operator, and registers `snapshot/1.2.0`: every
migration up to `1.1.9-1.2.0/038` is recorded as included in the installation, none as executed. After
the first login the operator runs the storage protection check under *Einstellungen › System ›
Dateiablage*.

## Upgrade from 1.1.9

See [upgrade-1.2.0.md](upgrade-1.2.0.md). The plan always contains every pending step and needs the
terminal; after migration 038 the installation stays in maintenance until the server operator designates
an operator. The optional consolidated `update-1.1.9-1.2.0.sql` (migrations 001–038) is generated with
`php tools/migrate.php --command=bundle --transition=1.1.9-1.2.0 --output=…`, published with its SHA-256
file and used only through `php tools/migrate.php --config=… --environment=… --command=plan|apply
--bundle=update-1.1.9-1.2.0.sql`, never imported directly. It writes the same history as the single
migrations; a file that differs from the catalog by a single byte is refused before any execution.

## Verification

Code state of the release candidate: commit `30fdb5d2` on `master`, after the commits of all development
sessions (`configs/version.php` unchanged at `1.1.9`); the candidate commit adds only this documentation.
The suites ran on `27f7de31`, which differs from `30fdb5d2` only in `tests/mail/follow.php`; the mail suite
ran on `30fdb5d2`. All tests ran on disposable local servers with synthetic data; no test was skipped or
changed for the results below.

| Area | Result |
| --- | --- |
| Snapshot | `snapshot/1.2.0` generated on MariaDB 10.11.14: 180 tables, 45 migrations (1.1.8-1.1.9/001–007, 1.1.9-1.2.0/001–038) |
| Package | built from `27f7de31`: 8,185 files, runtime file check passed, `vendor/`, `library/Bootstrap/`, `library/jQuery/`, translations, installer, migrations, both snapshots and licenses included |
| Fresh installation from the package | real browser installer via Apache without Composer: 34 checks (non-empty database refused, missing `vendor/` reported, snapshot history, operator account, login, update overview, private paths refused, assets served) |
| Upgrade 1.1.9 package → candidate | M1 terminal path on MariaDB 10.5.27, 10.6.21, 10.11.14 and 11.4.5: 211 checks each; maintenance for ERP, public website, mail cron and `tools/migrate.php` after 038, designation by the documented statement, regular operation afterwards, data kept, schema equal to a fresh installation |
| Migrations and catalog | `tests/install/migrations.py` 549, `tests/install/import-db.py` (incl. 66 UOM) |
| M2G / worker | `tests/admin/update-worker.py --database-only` 3,082 on 10.11.14 at `1bba2020`; 3,100 on 10.5.29 (update session) |
| Security | 13 PHP suites (system updates, authentication, client switching, lists, tenants, CSRF, notifications, permissions, routes, navigation, admin access, deletion coverage and refusals) and 13 HTTP suites (authentication, tenants, CSRF, sessions, library, document generation, tasks, email protection, file managers, attachments, routes, credential exposure, preview) |
| Website, shop, CMS, media | checkout, shipping, inquiry/quote, page drafts, preview, media fields, cart, guest checkout, site copy, media flow, accessibility, assets, themes, image layout, links, canonical, ALBIS, crawler |
| Items and sizing | attribute import (incl. Excel and visibility), `technical-data.py` |
| Documents | archive integrity, review, recovery, GoBD export, calculation, position sets, PDF pagination (1,140 checks) |
| Export | `export-database.py`, `export-database-http.py` |
| Translations | audit without missing keys or duplicates; acceptance mail 15 checks |
| Mail | `tests/mail/run.py` unchanged on `30fdb5d2`, run on a Sunday: 57 stages, 5,504 checks (IMAP, SMTP, AI stub, documents, Chromium flows at 390/1280 px) |

After the version change to `1.2.0` (release commit) the version-dependent suites ran again:
`tests/security/system-updates.php`, `tests/admin/updates.py`, `tests/admin/update-worker.py` (default,
`--database-only` 3,087 checks incl. released and unreleased version labels, `--hosting-only`,
`--shop-integration` 168, `--configuration-only`), `tests/install/import-db.py`, `tests/install/migrations.py`,
`tests/install/backup-restore.py`, `auth-http.py`, `configuration-http.py` and `route-canonical-http.py`.
`--shop-integration` had not yet been adapted to the operator designation after 038; the test now expects
maintenance until the designation. Fresh installation and upgrade were repeated with the final package and
with `update-1.1.9-1.2.0.sql` (refusal of a changed file, repeated run before and after the designation,
completion of a state that ran 001–010 singly, no steps on a fresh 1.2.0 installation).

Not verified: the private Danfoss and BERGCOLD manufacturer files (compressor curves, original price
lists) are not available; sizing tests use synthetic and planning data only and are no proof against
manufacturer reference data. MySQL, MariaDB 11.8 and hosting-specific web servers other than Apache and
the PHP built-in server were not tested.

## Known limitations

See *Bekannte Einschränkungen* in the [CHANGELOG](../CHANGELOG.md). In short: no OAuth2/POP3/IDLE for mail; AI
hints only through Anthropic and in German; no OCR; preliminary sizing on planning data without the
manufacturer corrections; no automatic domain verification and no favicon management; old file and media
managers remain next to the new media selection; maintenance after 038 until an operator is designated;
large exports continue only while the export page is open.

## Remaining release steps

Version change, changelog section `1.2.0 – 20.12.2026`, `update-1.1.9-1.2.0.sql` and `dewawi-1.2.0.zip` are
prepared from the release commit. Each remaining step needs explicit approval:

1. Tag `1.2.0` on the release commit and push.
2. Publish the GitHub release with `dewawi-1.2.0.zip`, `update-1.1.9-1.2.0.sql` and their SHA-256 files.
