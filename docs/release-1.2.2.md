# DEWAWI 1.2.2 – release notes

Status: released as the source code archives of the tag `1.2.2`. No installation package or consolidated
update is published. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.2.2.md](upgrade-1.2.2.md).

## System requirements

These are unchanged from [1.2.0](release-1.2.0.md#system-requirements):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2, to install the runtime libraries from the versioned `composer.lock`.

The update runs in the browser on MariaDB 10.5.29+ or 10.11.14+; otherwise it runs in the terminal (see
[upgrade-1.2.2.md](upgrade-1.2.2.md#1-voraussetzungen)).

## Scope

1.2.2 contains the fixes, security corrections, improvements and new features made since 1.2.1 (see the CHANGELOG).

It adds four SQL migrations, `1.2.1-1.2.2/001`–`004`:
- `shop.favicon`;
- `brand`, `itemlifecyclelog` and the item columns `brandid`, `seriesid`, `lifecycle` and `discontinuedate`;
- `task.processid`;
- `libraryversion.mailmessageid`.

They only add tables and empty or defaulted columns, without position or index. Existing data is not changed.

## Source archive

Unlike 1.2.1, the tag sources carry the version label `1.2.2` and the snapshot reference
`tools/migrations/snapshots/1.2.2.json` (SHA-256 `5df797af91851aa2e48f9a2d738471c913c856a7ead4a97f67575fc847146d6f`; 182 tables, 50 migrations up to
`1.2.1-1.2.2/004`).

The archives contain no `vendor/`. After unpacking, run `composer install --no-dev` in the application
directory. It installs exactly the versions in `composer.lock` and no development packages.

The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.2.2` on a disposable MariaDB
10.11.14, twice and from separate clones. Both results are byte-identical.

## New installation

Install from the source archive of the tag, then run `composer install --no-dev` and the browser installer.

The installation registers `snapshot/1.2.2`: every migration up to `1.2.1-1.2.2/004` is recorded as included and
none as executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.2.1, 1.2.0 and 1.1.9

See [upgrade-1.2.2.md](upgrade-1.2.2.md). The update runs the single migrations through the update page or
`tools/migrate.php`; there is no consolidated SQL file.

| From | What runs |
| --- | --- |
| 1.2.1 | `1.2.1-1.2.2/001`–`004` |
| 1.2.0 | additionally `1.2.0-1.2.1/001` |
| 1.1.9 | `1.1.9-1.2.0/001`–`038`, then the two transitions above, in one pass in the terminal, followed by the operator designation of 1.2.0 |

Databases installed from the 1.2.1 tag archive have no migration history. They are not updated automatically;
the update page requires the reconciliation in [sql-migration-reconciliation.md](sql-migration-reconciliation.md).

## Verification

All tests run on disposable local servers with synthetic data; no test is skipped or weakened. The results of
the release acceptance on the final commit are recorded here before the tag.

## Known limitations

See *Bekannte Einschränkungen* of 1.2.2 in the [CHANGELOG](../CHANGELOG.md).
