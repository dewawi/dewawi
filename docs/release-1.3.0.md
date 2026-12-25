# DEWAWI 1.3.0 – release notes

Status: released as the source code archives of the tag `1.3.0`, with the consolidated update
`update-1.2.2-1.3.0.sql` (SHA-256 `7413038f261aca14e7dd43185922f93c778e8dec8efa495aadcfa8570f0e908d`). No installation package is published; installation packages remain the
target of a later version. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.3.0.md](upgrade-1.3.0.md).

## System requirements

These are unchanged from [1.2.0](release-1.2.0.md#system-requirements):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2, to install the runtime libraries from the versioned `composer.lock`.

An upgrade from 1.2.2 runs in the terminal, because `1.2.2-1.3.0/001` and `002` rebuild `mailmessage`. Later single steps
without a table rebuild can run in the browser on MariaDB 10.5.29+ or 10.11.14+ (see
[upgrade-1.3.0.md](upgrade-1.3.0.md#1-voraussetzungen)).

## Scope

1.3.0 contains the fixes, security corrections, improvements and new features made since 1.2.2 (see the CHANGELOG):
the e-mail inbox (open matters, unfolding, answering, tidy-up and moving across inboxes, filters), item relations
and successors on archive pages, the stock ledger with transfers, a non-negative stock rule and stocktake, and the
product data import and export.

It adds four SQL migrations, `1.2.2-1.3.0/001`–`004`:
- `mailmessage.filecount` and `mailworker.filecursor`;
- `mailmessage.serverdeleted` and `mailfolder.deletedsync`;
- `item.archivepublic`;
- the table `itemrelation`.

They only add one table and empty or defaulted columns, without position or index. Existing data is not changed.

## Source archive

The tag sources carry the version label `1.3.0` and the snapshot reference `tools/migrations/snapshots/1.3.0.json`
(SHA-256 `6fa28f95377b91e61aa19176cafe6f13122da92643ec0dfa6b188c00b54ab114`; 183 tables, 54 migrations up to `1.2.2-1.3.0/004`).

The archives contain no `vendor/`. After unpacking, run `composer install --no-dev` in the application
directory. It installs exactly the versions in `composer.lock` and no development packages.

The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.3.0` on a disposable MariaDB
10.11.14, twice and from separate clones. Both results are byte-identical.

## New installation

Install from the source archive of the tag, then run `composer install --no-dev` and the browser installer.

The installation registers `snapshot/1.3.0`: every migration up to `1.2.2-1.3.0/004` is recorded as included and none as
executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.2.2, 1.2.1, 1.2.0 and 1.1.9

See [upgrade-1.3.0.md](upgrade-1.3.0.md).

| From | What runs |
| --- | --- |
| 1.2.2 | `1.2.2-1.3.0/001`–`004` |
| 1.2.1 | additionally `1.2.1-1.2.2/001`–`004` first |
| 1.2.0 | additionally `1.2.0-1.2.1/001` first |
| 1.1.9 | `1.1.9-1.2.0/001`–`038`, then the transitions above, in one pass in the terminal, followed by the operator designation of 1.2.0 |

Installations that already run a development state of `master` with `1.2.2-1.3.0/001` and `002` applied run only
the pending `003` and `004` through the regular update.

## Verification

All tests run on disposable local servers with synthetic data; no test is skipped or weakened. The results of
the release acceptance on the final commit are recorded here before the tag.

## Known limitations

See *Bekannte Einschränkungen* of 1.3.0 in the [CHANGELOG](../CHANGELOG.md).
