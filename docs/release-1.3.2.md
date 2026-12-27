# DEWAWI 1.3.2 – release notes

Status: security release, published on 2026-12-28 as the source code archives of the tag `1.3.2`; install the
runtime libraries with `composer install --no-dev` after unpacking. No installation package and no further files are
published. 1.3.2 contains no SQL migration, so there is no consolidated update. Changes: [CHANGELOG](../CHANGELOG.md).
Upgrade guide: [upgrade-1.3.2.md](upgrade-1.3.2.md).

## Security correction

From 1.2.0 to 1.3.1 the check that keeps access data away from the AI provider recognized one-time codes and
passwords in running text only in a few spellings. With the mail AI switched on for a mailbox, such values could reach
the AI provider that the tenant set up itself: subject and text for the classification, attachments, company documents
and history for reply suggestions. No other tenant or user gained access through this. 1.3.2 recognizes these values
in German, English and Turkish running text, keeps such a message out of every transfer and leaves out attachments,
company documents, earlier messages and suggestions that contain such a value; the message stays in the inbox for a
manual check.

Until the update, switch the mail AI off: as operator with `enabled = 0` in section `[ai]` of `configs/mail.ini`, as
administrator of a company under *Künstliche Intelligenz* (clear *KI-Hinweise für dieses Unternehmen einschalten*), or
with AI mode *Aus* per mailbox. Change passwords and regenerate recovery codes that are still valid and arrived by
e-mail, attachments included, in a mailbox with the mail AI switched on, or that are part of the company documents of
the mail AI, for example for portals or Wi-Fi; one-time codes usually expire on their own.

Limits of the detection: it recognizes one-time codes and passwords by German, English and Turkish words such as
password, code, PIN or TAN near them, and keys and tokens in known forms. Not recognized, and still sent to the AI
provider, are values without such a word nearby, words for password or code in other languages, codes without a digit
(except the form ABCD-EFGH-IJKL), values shorter than four characters and passwords without a digit that do not
directly follow "lautet", "ist", "is", "was", ":" or "=".
Bank codes, order, invoice, job and shipment numbers and voucher codes deliberately do not count as access data. Keep
the mail AI off in a mailbox that expects such messages.

## System requirements

Unchanged from [1.3.1](release-1.3.1.md#system-requirements): PHP 8.2 or greater (64-bit); MariaDB 10.5, 10.6,
10.11 or 11.4 with the default collations; Composer 2 for `composer install --no-dev`.

## Scope

Besides the security correction, 1.3.2 contains the fixes and improvements completed since 1.3.1 (see the CHANGELOG):
manufacturer price lists read the usual column names and never take net or discount columns as the list price, Excel
files are no longer refused as too large because of formatted empty cells, the AI export of product data has the
read-only sheets *Lücken* and *Hinweise*, values from a returned AI export are stored as AI and unchecked, new kinds
of reference conditions, unit suggestions for numbers without a unit, technical product groups in the bulk edit and the
list filter, and several layout corrections for phones.

Known limitations: a price list that names one manufacturer number twice is refused as a whole, as in 1.3.1; missing
attributes can be added only through the Excel file of the AI export, not through the CSV archive.

## Source archive

As for [1.3.1](release-1.3.1.md#source-archive): the archives contain no `vendor/`; run `composer install --no-dev` in
the application directory. The `.htaccess` blocks web access to `tests/`, `configs/` and every PHP file except the
front controller and the installer; a server that does not read `.htaccess` needs equivalent rules.

The tag carries the version label `1.3.2` and the snapshot reference `tools/migrations/snapshots/1.3.2.json`
(SHA-256 `44980cf78aa4b5a9cbddcc5888a1eacfbd341e67ad4854703c17edb2b0a9f71e`; 194 tables, 70 migrations up to
`1.3.0-1.3.1/016`). It covers the same migrations and installation sources as `1.3.1.json`. It was generated with
`python3 tools/release/snapshot-reference.py 1.3.2` on a disposable MariaDB 10.11.14, twice and from separate clones;
both results are byte-identical.

## New installation

Unpack the source archive, run `composer install --no-dev` and then the browser installer. The installation
registers `snapshot/1.3.2`: every migration up to `1.3.0-1.3.1/016` is recorded as included and none as executed.

## Upgrade

| From | What runs |
| --- | --- |
| 1.3.1 | no database step; replace the program files and run `composer install --no-dev` |
| 1.3.0 and earlier | the steps of [upgrade-1.3.1.md](upgrade-1.3.1.md) up to `1.3.0-1.3.1/016`, with the 1.3.2 files |

Installations of 1.3.1 find nothing pending, show the database as current and enter no maintenance. Details:
[upgrade-1.3.2.md](upgrade-1.3.2.md).

## Verification

All tests run on disposable local servers with synthetic data; no test is weakened, and a test that did not run never
counts as passed. The acceptance on the release commit comprises every suite of the test list, the security suites
including the complete mail AI flows against a local test provider, a fresh installation from the source archive with
`composer install --no-dev`, real upgrades from 1.3.1 and 1.3.0, and the release checks: version label equal to the
tag, snapshot reference consistent with the catalog and `structure.sql`, published transitions unchanged. The results
are documented with the release.
