# DEWAWI 1.3.3 – release notes

Status: released on 2026-12-31 as the source code archives of the tag `1.3.3`; install the runtime libraries with
`composer install --no-dev` after unpacking. No installation package and no further files are published. The
consolidated update `update-1.3.1-1.3.3.sql` (SHA-256 `3ff11e8eaadbbffdbdd5f3146a65db68f52e3b58e125e234bfd05b205066fb62`)
is reproducible from the tag but not published. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.3.3.md](upgrade-1.3.3.md).

## System requirements

These are unchanged from [1.3.2](release-1.3.2.md):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2, for `composer install --no-dev` after unpacking the source code archive.

An upgrade from 1.3.2 or 1.3.1 runs in the terminal, because `1.3.1-1.3.3/002` rebuilds `itematr`, `003` rebuilds
`mailmessage` and `006` adds an index to `itematr`. The update page offers the browser only on MariaDB 10.5 from
10.5.29 and 10.11 from 10.11.14, without Galera, and only for plans without such a step (see
[upgrade-1.3.3.md](upgrade-1.3.3.md#1-voraussetzungen)).

## Scope

1.3.3 contains the fixes, security corrections and improvements made since 1.3.2 (see the CHANGELOG), above all the
processing of manufacturer documents with a checked take-over into items, spare parts and accessories, reference
conditions that appear publicly only after their release, wording of conditions and attribute titles in further
languages, and the inbox as an operating unit: what to work on first, real deadlines, the kind of reply needed,
delivery reports, reply suggestions and AI statistics on request.

It adds nine SQL migrations, `1.3.1-1.3.3/001`–`009`. They add new tables, empty or defaulted columns and an index;
existing data is not changed. The [migration catalog](../install/config/migrations/README.md) describes each step.
1.3.2 had no migration, so installations of 1.3.2 and 1.3.1 run the same steps.

## Source archive

The source code archives of the tag contain no `vendor/`. After unpacking, run `composer install --no-dev` in the
application directory. It installs exactly the versions in `composer.lock` and no development packages; without
`vendor/` DEWAWI does not start. The archives also contain `tests/` and development documents. The `.htaccess` of the
tag blocks web access to `tests/`, `configs/` and every PHP file except the front controller and the installer;
development documents such as `docs/` and `AGENTS.md` stay readable as public text, as on GitHub. A server that does
not read `.htaccess` (for example nginx, or Apache with `AllowOverride None`) needs equivalent rules for the whole
`.htaccess`.

The tag carries the version label `1.3.3` and the snapshot reference `tools/migrations/snapshots/1.3.3.json`
(SHA-256 `4ecc08eb05f6645a14896bbe1c94747be946a35600bd3ebede7db87d62e7bc14`; 201 tables, 79 migrations up to
`1.3.1-1.3.3/009`). The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.3.3` on a
disposable MariaDB 10.11.14, twice and from separate clones. Both results are byte-identical.

## New installation

Unpack the source archive, run `composer install --no-dev` and then the browser installer.

The installation registers `snapshot/1.3.3`: every migration up to `1.3.1-1.3.3/009` is recorded as included and none
as executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.3.2, 1.3.1 and earlier

See [upgrade-1.3.3.md](upgrade-1.3.3.md).

| From | What runs |
| --- | --- |
| 1.3.2 or 1.3.1 | `1.3.1-1.3.3/001`–`009` |
| 1.3.0 | additionally `1.3.0-1.3.1/001`–`016` first ([upgrade-1.3.1.md](upgrade-1.3.1.md)) |
| 1.2.2 and earlier | the earlier transitions first, as in [release-1.3.1.md](release-1.3.1.md#upgrade-from-130-122-121-120-and-119) |

Installations that already run a development state of `master` with part of `1.3.1-1.3.3` applied run only the
pending steps through the regular update.

The update page and `tools/migrate.php` run the steps from the migration catalog of the archive; no separate SQL file
is needed. Never import migrations directly into the database.

## Verification

All tests run on disposable local servers with synthetic data; no test is weakened, and a test that did not run never
counts as passed. On this release commit follow the release checks: every suite of the test list run afresh, the
security suites and the database server matrix; version label equal to the tag, snapshot reference consistent with
the catalog and `structure.sql`, published transitions unchanged, the bundles reproduced, a fresh installation from
the source archive with `composer install --no-dev` and an upgrade from 1.3.2. The results are documented with the
release.
