# DEWAWI 1.3.1 – release notes

Status: released as the installation package `dewawi-1.3.1-<commit>.zip` (`<commit>`: the first eight characters of the
tagged commit; its SHA-256 is in `SHA256SUMS`) and as the source code archives of the tag `1.3.1`, with the consolidated update `update-1.3.0-1.3.1.sql`
(SHA-256 `80bfa8c2e6cb1de9bda5768f47088d7f750583b80a87bb886612edb78f81bc19`). 1.3.1 is the first release with an
installation package. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.3.1.md](upgrade-1.3.1.md).

## System requirements

These are unchanged from [1.3.0](release-1.3.0.md#system-requirements):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2 only for the source code archive; the installation package contains the runtime libraries.

An upgrade from 1.3.0 runs in the terminal, because `1.3.0-1.3.1/006`, `014`, `015` and `016` rebuild `itematr`,
`item` and `category`. The update page offers the browser only on MariaDB 10.5 from 10.5.29 and 10.11 from 10.11.14,
without Galera, and only for plans without such a rebuild (see [upgrade-1.3.1.md](upgrade-1.3.1.md#1-voraussetzungen)).

## Scope

1.3.1 contains the fixes, security corrections, improvements and new features made since 1.3.0 (see the CHANGELOG),
above all integrated product data management: product data import and export with preview and import log,
technical attributes with keys, data types, visibility, units, reference conditions, technical sources and
templates per technical product group, manufacturer price lists, item suppliers and supplier terms, special prices
with a period, purchase and sales blocks, shop texts in further languages, shop filters and product comparison,
and automatic reply drafts in the inbox (off by default).

It adds sixteen SQL migrations, `1.3.0-1.3.1/001`–`016`. They add new tables and empty or defaulted columns; existing
data is not changed. The [migration catalog](../install/config/migrations/README.md) describes each step.

## Installation package and source archive

The installation package `dewawi-1.3.1-<commit>.zip` is built with `tools/release/build-package.py` from the tagged
commit. It contains exactly the tracked files of that commit without development content (`AGENTS.md`, `tests/`
except the files runtime tools need, `tools/release`), and `vendor/` with the runtime libraries of `composer.lock`.
It installs without Composer or SSH. It was built twice in separate directories; both packages are byte-identical.

The source code archives of the tag contain no `vendor/`. After unpacking, run `composer install --no-dev` in the
application directory. It installs exactly the versions in `composer.lock` and no development packages.

Both carry the version label `1.3.1` and the snapshot reference `tools/migrations/snapshots/1.3.1.json`
(SHA-256 `94bbdc8c17eb3974ae2f980a9a02bf779536774e087c14fc015ac451fc949134`; 194 tables, 70 migrations up to
`1.3.0-1.3.1/016`). The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.3.1` on a
disposable MariaDB 10.11.14, twice and from separate clones. Both results are byte-identical.

`SHA256SUMS` lists the package and the consolidated update. Compare both files with it before installing.

## New installation

Unpack the installation package (or the source archive followed by `composer install --no-dev`) and run the browser
installer.

The installation registers `snapshot/1.3.1`: every migration up to `1.3.0-1.3.1/016` is recorded as included and none
as executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.3.0, 1.2.2, 1.2.1, 1.2.0 and 1.1.9

See [upgrade-1.3.1.md](upgrade-1.3.1.md).

| From | What runs |
| --- | --- |
| 1.3.0 | `1.3.0-1.3.1/001`–`016` |
| 1.2.2 | additionally `1.2.2-1.3.0/001`–`004` first |
| 1.2.1 | additionally `1.2.1-1.2.2/001`–`004` first |
| 1.2.0 | additionally `1.2.0-1.2.1/001` first |
| 1.1.9 | `1.1.9-1.2.0/001`–`038`, then the transitions above, in one pass in the terminal, followed by the operator designation of 1.2.0 |

Installations that already run a development state of `master` with part of `1.3.0-1.3.1` applied run only the
pending steps through the regular update.

The consolidated update `update-1.3.0-1.3.1.sql` is optional and runs only through `tools/migrate.php --bundle`; it
contains the same steps and writes the same history. Never import migrations directly into the database.

## Verification

All tests run on disposable local servers with synthetic data; no test is weakened, and a test that did not run never
counts as passed. The acceptance of the candidate `0e65a395` comprises every suite of the test list run afresh, the
security suites, the database server matrix, a fresh installation and an upgrade from 1.3.0 on MariaDB 10.5, 10.6,
10.11 and 11.4, a large product data re-import and load measurements of category pages. On this release commit
follow the release checks: version label equal to the tag, snapshot reference consistent with the catalog and
`structure.sql`, published transitions unchanged, the bundle reproduced, a fresh installation from the package
without Composer and an upgrade from 1.3.0. The results are documented with the release.
