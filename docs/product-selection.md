# Product selection and sizing

## Responsibilities and method contracts

The shared platform owns tenant/site/form identities, configuration, publication state,
immutable revisions and transactional form bindings. A reviewed server-side method
registry defines parameter types, units, bounds, product type, result fields and the
method version. Configuration never contains executable formulas, class names or SQL.
Unknown methods and fields are rejected. Numeric bounds retain the existing exact
`TechnicalJson`/`TechnicalSchema` normalization; registered enumeration filters support
future property-based selection without adding a production calculation engine.

`compressor_polynomial_cooling` identifies the existing compressor cooling calculation.
`bergcold` remains a supported historical alias. Existing calculation version strings,
assignment formats, source hashes and inquiry evidence retain their identities. The
current method continues using `Bergcold`, `BergcoldAttributes`, `BergcoldSelection`,
`CompressorPolynomial`, `MachineStage`, `TechnicalDataset` and `TechnicalFiles`; there
is no second polynomial implementation. Other existing technical component, fluid,
hydraulic and thermal methods retain their current APIs and are not automatically
registered as public selection engines.

## Database contract

Migration `1.1.8-1.1.9/006-product-selection.sql` follows unchanged migrations 001–005.
It creates empty tables and changes no existing configuration or article. The application
release label remains 1.1.8. Installation/upgrade uses the existing M1/M2G gates;
foreign-key DDL requires the existing supervised technical execution path. No ordinary
administration, shop or cron request runs DDL or initializes migration history.

- `selectionconfiguration` stores the stable key, owner, site, inquiry form, canonical
  method, product type, internal/public visibility, current revision and optional legacy
  source authority. Keys are unique within the tenant. A legacy publication can have
  only one database authority within its tenant/site.
- `selectionrevision` appends immutable snapshots with method version, activation,
  validity, actor/time and a bounded canonical payload/hash. The payload binds the
  identity, explicit article IDs, parameters, output fields, catalog, publication evidence,
  original provenance and operator decision. Validity and decision metadata are checked
  against their hashed representation. Indefinite activation uses a NULL expiration;
  it never uses an artificial future date.

Foreign keys bind owners and existing site/form rows; composite owner/configuration/
revision constraints prevent cross-tenant revision pointers. Services also validate the
actual tenant/site/form relationship and article references under row locks. Current
pointer changes, revision insertion and form binding share one transaction. Failure
rolls all three back. A loaded revision hash prevents stale saves; bounded named locks
also serialize first creation. The existing technical/archive locks remain applicable
when preparing or reading technical source data.

The catalog is a method-specific, validated part of the immutable revision, not an
unrelated JSON field on an article or inquiry form. `shopinquiryform.fields` remains a
form contract and carries only the small binding to the authoritative configuration.
Separate relational identity columns support tenant/site/form queries and uniqueness;
the bounded revision payload preserves heterogeneous method contracts and exact
historical snapshots without an article-by-parameter relational schema.

`technicaldataset` remains the immutable source for actual component data, and
`itemtechnicalprofile` remains an article-to-dataset technical binding. Neither table
models website activation or a complete multi-article publication. Their existing
1 MiB/per-dataset and structural budgets are not loosened to fit an aggregate catalog.
Selection snapshots bind existing dataset/archive keys, exact revisions and checksums;
they do not copy full compressor archives or coefficients per configuration. The complete
selection revision is bounded to 3 MiB and retains `TechnicalJson` duplicate-key and
nesting checks.

## Backup and recovery

A complete backup includes both selection tables in the same consistent database
snapshot as technical datasets, profiles, forms and inquiry history. Preserve the existing
`files/` technical archives and original manufacturer files, including their permissions,
with the corresponding database backup. Database configuration persistence removes no
existing archive or source-file backup requirement.

Restore the full related state together. Validate revision payload hashes, exact technical
references, source/archive hashes and form bindings before making the restored site
available. Restoring a newer configuration with older technical files must fail closed;
never rewrite hashes, select a newer curve automatically or recreate missing evidence.
Keep separately retained legacy publication/catalog files until their controlled takeover
and independent backup have been verified. Production upgrades, takeovers and recovery
remain separately authorized operations.
