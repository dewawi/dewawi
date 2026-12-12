# Default system updates and shop integration

Local combined source: `14a9d8c5` plus this test-only change, 2026-11-22.
The earlier M2G/C5B reports deliberately used separate compatibility trees;
their individual results did not certify this combined path.

Run `python3 -B tests/admin/update-shop-integration.py`. It extends the existing
update-worker harness, uses a private disposable MariaDB server with networking
disabled and a loopback HTTP fixture, and never reads installation credentials.
The unchanged frozen 1.1.8 structure is imported into one synthetic installation.
The real default UpdatesController verifies/registers its baseline through separate
CSRF-protected confirmation. One further approval then binds the complete registered
catalog (001–007). Because it contains foreign keys, indexes and DML, the plan is
not HTTP-eligible: HTTP executes nothing and the approved `tools/update-hosting.php`
command runs every migration in catalog order; a second run is rejected. No fresh
development schema import substitutes for this upgrade.

The same upgraded database is then passed explicitly to the existing order,
shipping and tax fixtures. Their default standalone path still creates a fresh
test installation. Reuse accepts only the update harness socket/name pattern.
The order fixture enters the real ordinary-request database gate; forked test
requests release the parent's lease before forking and acquire independent ones.
Mail is an in-memory helper fixture; no SMTP, ALBIS or payment provider is called.

Covered: GET without setup/history writes, unauthorized roles, invalid CSRF,
no stored historical claims in database mode (tools/updates/DATABASE.md), maintenance during execution, resumed
ordinary writes, exact completed history, replay rejection and repeated checks
without reexecution. Existing fixtures exercise cart state, real checkout review
and confirmation, ERP drafts, tenant/parent-child permissions, snapshot versions
1–3, final verification and complete transaction rollback including compensating
tax-group errors. Additional checkout negatives prove unknown freight/tax shows
the contact hint and rejects new binding orders without mail or cart clearing.

A separate disposable interruption case kills the approved executor after its
durable statement marker. Retry and cancellation remain blocked, maintenance
stays active, and neither history nor partially committed DDL is cleared. The
successful upgraded shop installation remains intact for the lifetime of the run.

Updated 2026-12-12 for complete-plan approvals (25481dfc) and the removed
historical baseline requirement (5e09814b): 135 order/ERP, 45 shipping, 45 tax/ERP
and 97 shared-entry checks pass. Earlier results:
the runner also reports its targeted shared-entry checks. `php
tests/security/system-updates.php` (122) and `php
tests/security/shop-shipping-tax.php` (118) pass. Changed PHP fixtures pass lint;
Python syntax and diff whitespace checks pass.

Test development exposed fixture-only assumptions (fixed database names, inherited
fork connections and exact form fields); no production defect was established.
An initial sandbox socket denial and one temporary MariaDB startup timeout were
environmental failures, not successful checks. Full unchanged suites from the
earlier reports were not repeated. Existing DE/EN responsive checkout and update
browser evidence is retained; this added integration is HTTP/controller/DB based.

Operational limits from DATABASE.md and shipping-tax.md still apply: synthetic
backup/restore/writer attestations prove no real backup or hosting acceptance;
unclear existing migration states need operator reconciliation. Unknown shipping
or tax remains inquiry/contact; international tax cases and real tariff/legal
acceptance remain manual. No new SQL, checksums, baseline, update mode, version,
business rule or production state is changed. No SQL follow-up is introduced by
this test integration. No push or deployment.
