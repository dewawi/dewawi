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

## Normal administration and execution

Website administration links to **Product sizing / Produktauslegung** at
`admin/shop/selection/id/{site}`. The historical `bergcold` action remains an alias.
Select the inquiry form, articles (including off-page selections) or complete categories,
method input bounds and optional outputs, then enable/disable and save once. Category
selection resolves to explicit IDs at save time: future discoveries are never activated
implicitly. Required result fields come from the method. A disabled configuration can
retain temporarily unavailable own articles and can always be disabled despite invalid
technical data; foreign-tenant article IDs remain forbidden.

New configurations use the database even if both old BERGCOLD directory variables are
absent or invalid. No directory creation, PHP-FPM adjustment or server-specific configuration
is required. Migration 006 must have been applied through the installation's existing
approved update path first. A missing schema produces a visible error; opening the page
never creates it. Read/write failures retain the previous revision and the submitted draft;
the UI does not report unsaved values as a successful save.

`SelectionMethods` is the closed server registry. `SelectionConfiguration`,
`SelectionCandidates`, `SelectionStore` and `SelectionPublication` own common management,
scoping, revisions and execution leases. `CompressorCoolingSelection` is the first method
adapter and delegates the existing cooling calculation/attributes and legacy contracts.
Extending the registry requires reviewed code implementing the same adapter operations
(definition, form mappings/defaults, candidate condition/readiness, technical preparation,
publication construction). Definitions explicitly declare numeric or enumeration parameters,
units, product type, method version and permitted output fields. Synthetic numeric/property
contracts in tests demonstrate isolation without shipping another calculation engine.
Do not store adapter classes, executable expressions or query fragments in configuration.

The form contains `storage=database`, `configuration_key`, `configuration_revision`,
`configuration_sha256` and `configuration_formid`, plus the method's compatibility references.
It contains no catalog or coefficient archive. The public lease verifies the current
configuration, exact hash/revision, form binding, tenant/site, activation and validity.
Inside the existing technical transaction it locks configuration/revision/form/site rows;
existing technical owner locks and archive/source validation protect the corresponding
component revisions. The existing public authorizer still validates permitted fields,
snapshots, source restrictions, withdrawal, envelopes and work/size/time limits. It never
returns full technical coefficient data to the public. Historical inquiry evidence and
idempotent token replay retain their previous contracts, including `bergcold` method names.

## Current article data and per-machine availability

A configuration saved through this administration records **which** machines may be offered,
the input bounds and output fields. It does not freeze their article or attribute rows. Each
public calculation resolves the explicitly selected machines again inside its read transaction,
under shared row locks, with the same rules as private preparation (`BergcoldAttributes`):
current shop visibility, opt-in and method attributes, the compressor article, its explicitly
**active** archive revision, the registered dataset, withdrawal, refrigerant, condition set,
public-use prohibition and operating envelope. Results therefore follow, without re-saving:
prices and descriptions, identical attribute re-imports (new row/group IDs, ordering, audit
fields), unrelated attributes, permitted relevant attribute changes and newly activated
curve revisions. The highest or newest revision is never chosen implicitly.

A machine that fails a check is excluded with its reason; the other machines continue.
Triggers include missing/contradictory attributes, a missing or withdrawn active curve, a
wrong compressor reference, a missing envelope, or a removed shop release. All machines
sharing the faulty compressor are affected, others are not. After correction the machine
is offered again automatically. Machines outside the saved selection are never added,
even if they carry the opt-in. Publication-level failures still abort the calculation
(invalid tenant/site, disabled or changed configuration, damaged stored revision, rate,
time, work and file budgets, database errors); public visitors can then still send an
inquiry without a model.

Administration shows the activation state, the number of selected, currently available and
unavailable machines, and the concrete reason for each unavailable machine (`partial` /
`unavailable` status). Ordinary article maintenance never produces `needs_refresh`. Saving an
enabled configuration needs at least one currently usable machine; the others stay selected.

Revisions created by a controlled legacy takeover keep their former pinned scope until an
operator saves the configuration (`needs_refresh` remains for them). Revisions that carry
earlier explicit `rights_records` keep those sources as an upper bound: a technical record
whose sources are not covered is excluded per machine (`source_not_released`). Regular
operator configurations have no explicit rights restriction beyond the records' own
public-use flags. Stored calculations, inquiries and quotes keep their own immutable
evidence (attribute rows at calculation time, archive/dataset references and hashes); later
maintenance never rewrites them. The evidence hash describes the rows used; it does not gate
later calculations.

A public model choice (database and file publications) identifies the recommended machine with the values shown to the
visitor (capacity, power, COP, deviation, compressor/circuit count, list/special price, saving and currency; see `docs/sizing-commercial-data.md`) for the same
inputs and publication key. Row IDs, evidence hashes, descriptions and configuration revisions
are not part of it. On submission the machine is recalculated under locks; a changed price or
result, or an unavailable machine, returns the selection step with the current recommendations,
clears only the stale choice and keeps all other entries. Another machine is never selected
silently; an inquiry without a model stays possible.
When the form session expired in between, the browser draft restores the choice only while it is
still offered for the same inputs (`docs/inquiry-form-recovery.md`).

### Result display and explanatory texts

Each public result card shows the decisive values first: model, estimated cooling capacity,
price (if the price output is enabled), capacity reserve and the model choice. Compressor power
input, compressor COP, compressor and circuit counts and a deviating capacity stage are in a
closed native `<details>` element per card. Below the results, one shared `<details>` element
explains the shown values once (not per machine). Explanatory texts are maintained in three places,
without product-specific texts in code or per-article copies:

| Text | Source | Maintenance |
| --- | --- | --- |
| Help for an input field | `description` of the field in the inquiry form JSON (`DEEC_Form` renders it below the field) | per form; text or translation key |
| Explanation of a calculated value | `explanations` in the method definition (`CompressorCoolingSelection::definition()`), keyed by output field, values are translation keys `SELECTION_EXPLAIN_*` | translation catalogues, de_DE/en_US |
| Form-specific wording of such an explanation | `_settings.selection.explanations` in the form JSON, e.g. `{"deviation": "…"}` | per form; text or translation key, replaces the method default |

`Shops_Model_FormConfig::bergcoldSettings` accepts only explanation keys declared by the method,
with non-empty texts of at most 1,000 characters; `Items_Service_SelectionMethods::explanations()`
merges defaults and form replacements. A method without `explanations` shows none. Texts are shown
only for values present in at least one result (for example no circuit explanation when no
circuit count is published). Longer technical information belongs on the article page linked from
the card.

### Public equipment choice

A cooling selection form can show the equipment of the chosen model in a later step. It is
optional and configured per form in `_settings.selection.equipment`; forms without it are
unchanged. `Shops_Service_SelectionEquipment` reads the chosen article's maintained option groups
(`itemoptset`, in their `ordering`) and options (`itemopt`) through the shop-scoped tables. The
technical and commercial option rules are maintained once with the options themselves (see
[option data and rules](#option-data-and-rules)); the form configuration only names the step,
the hidden field, hints from earlier answers and, for older forms, explicit rules:

```json
"equipment": {
  "step": "ausstattung",
  "field": "ausstattung",
  "hints": [{"field": "pumpe", "values": ["ja"], "groups": ["Hydraulik"], "require": true}],
  "rules": [
    {"type": "one_of", "options": [{"group": "Hydraulik", "code": "P1"}, {"group": "Hydraulik", "code": "P2"}]},
    {"type": "one_of", "group": "Schallschutz"},
    {"type": "includes", "option": {"code": "WP"}, "includes": [{"code": "VH"}]}
  ]
}
```

| Key | Meaning |
| --- | --- |
| `step` | The model step itself (model and equipment in one step, see below), a dedicated later step or the contact step. Steps after it no longer show the model results. |
| `field` | A hidden, optional field of that step without default value. It carries the page's choice (`<offer digest>:<o:key>,<g:key>,…`) and is not stored as inquiry data. |
| `hints` | Highlights (and opens) groups when an earlier answer has one of the values: `groups` names visible option groups, `components` alternatives groups of the options (at least one of both). With `"require": true` the answer is an equipment requirement: until an option of these groups is chosen (or included as standard, part of a chosen package or left to the supplier) the page shows a notice, the amount stays a subtotal and the inquiry documents the open requirement. Hints never select anything. At most 50. |
| `rules` | Older form rules, still applied: `one_of`: listed options or all options of a group are alternatives. `includes`: a package option contains other options, which are then not charged again. Options are referenced by group and code (or title). At most 100. New rules belong to the option data. |
| `questions` | Optional follow-up questions per option feature (see [features](#option-features-and-follow-up-questions)): `[{"feature": "winter", "fields": ["winter_temp", "frostschutz"]}, …]`. Each registered feature at most once, 1–10 fields each. The fields are ordinary optional form fields (text, number, textarea, select, radio, checkbox or date) of a step after the equipment step; no other field may depend on them. Wording, order and section stay in the form fields and their translations. Place them before the general notes; a `section` heading groups fields in the order of its first field, so questions with a section appear behind all fields without one. |

Without rules all options are combinable and every combination is marked for technical review
(`equipment_compatibility_unverified`); nothing is preselected. Pump, tank or head sizing is not
derived. Per group the customer can leave the choice to the supplier.

#### Option features and follow-up questions

The `technicalref` of an option may list registered features beside its calculation reference,
separated by `;` (`hydraulic_pump:P3; winter`). Each kind may occur once; at most one calculation
reference (`hydraulic_pump`, `fluid_supply`) and eight entries. Features never change a calculation,
price, availability or permissibility; codes, titles and group names are never evaluated.

| Feature | Meaning | Review point for sales |
| --- | --- | --- |
| `winter` | Winter operation (low ambient control, heating) | One common winter check: lowest outdoor temperature, frost protection at standstill. The maximum design ambient stays unchanged. |
| `piping` | Piping, installation or insulation | Length, connection points and scope; open planning points stay visible. |
| `service` | Commissioning, maintenance or other on-site service | Site and requested date or scope. The billing address is never taken as the site without asking; no project address is derived. |
| `refrigerant:<R…>` | Version with another refrigerant (for example `refrigerant:R513A`) | Performance and limits of the version. |
| `water_cooled` | Water-cooled condenser | Condenser side: medium, inlet, outlet and flow of the second circuit. |
| `remote_condenser` | External condenser or separate components | Distance, height difference and connection situation. |

`refrigerant`, `water_cooled` and `remote_condenser` request another version than the calculated
base unit. The option and the summary state that the shown values apply to the base unit, for
example "The 25.15 kW and the capacity reserve apply to the base unit with R454B. We check the
performance of the requested version with R513A for your operating point." (values present in the
result only; the refrigerant comes from the calculated compressors). Nothing switches the article
and no value of the base unit is adopted for the version; the inquiry is marked
`equipment_version_review`.

A feature counts when a chosen option or a content of a chosen package carries it; it is one check
however many options bring it (for example LTA alone, in PREM, or a service in a package plus a
chosen maintenance contract). Only the questions configured for features of the verified choice are
part of the following form step: other fields are not shown, not validated and not stored, also
when posted directly. Answers already given stay while their feature stays chosen; answers of a
feature that is no longer chosen (option removed, other package or model, back navigation) are
dropped when the equipment is saved again and never reach the inquiry, mail or quote. The combined
step's review names the features asked about below; answers stay optional.

The inquiry documents `checks` with the equipment: per feature its options, the fields answered and
the labels of the questions left open (`equipment_details_open`). The summary (confirmation,
notification, internal view) shows them in "Details for the chosen equipment" with the answers and
the version hint; the internal view and the quote notes also show the review point of each
feature. The quote takeover prints the version hint and the answers in the machine text; review
points and open questions stay in the internal notes, and a version option stays its own position
under its title. A changed feature mapping changes the offer digest, so an open form returns to
review. Options without features, older evidence and forms without `questions` are unchanged.

Anonymized sample mapping (option import columns `parentsku;set;sku;title;price;technicalref`,
other columns as usual):

```
DEMO-100;Zubehör;LTA;Winterregelung;160;winter
DEMO-100;Pakete;PREM;Premium-Paket;-1;
DEMO-100;Zubehör;PIPE;Hydraulische Verrohrung;-1;piping
DEMO-100;Zubehör;WVT;Wartungsvertrag;-1;service
DEMO-100;Ausführung;R513;Kältemittel R513A;-1;refrigerant:R513A
DEMO-100;Pumpen;P3;Pumpe P3;1790;"hydraulic_pump; winter"
```

(`PREM` includes `LTA` through its `includes` column, so it brings the winter check without its
own entry.) The operator maintains the features per option in the import, in the Excel options
sheet or inline in the article ("Lieferart und Regeln bearbeiten", field technical reference), and
the questions with their fields in the form administration. The Excel import previews the result
(including removed options) before anything is stored. A file without the `technicalref` column
keeps the stored features; an empty cell clears them; an unknown, repeated or contradictory entry
rejects the import with row and field (`option_reference`). The option import still replaces the
complete option list of each article it contains, so a mapping file must contain all options of
those articles.

#### Glycol deliveries and containers

An option that delivers a heat transfer fluid carries `fluid_supply:<mixture>` (the mixture keys of
the cooling form, for example `ethylene_glycol_water`). Optional supply entries describe what is
delivered; they never change capacity, medium, hydraulics, price or availability and nothing is
derived from codes, titles, groups or suppliers:

| Entry | Meaning |
| --- | --- |
| `fluid_ready:<percent>[/mass\|/volume]` | Ready mix with the documented glycol share (0–100, up to two decimals) and its basis: `mass` (mass fraction) or `volume` (volume fraction). Without a basis the share is shown as "basis not stated". |
| `fluid_concentrate` | Concentrate that is mixed with water before filling. Excludes `fluid_ready`. |
| `pack:<amount>l\|kg` | Content per container with unit (for example `pack:20l`, `pack:25kg`). |
| `quantity` | Marks the option as orderable in a number of containers. Needs `pack`; not allowed for pumps or packages. |

`fluid_ready` and `fluid_concentrate` need `fluid_supply`; the normalized list is at most 255
characters. The price per container is the option price. Contradictions (both forms, a share
outside 0–100, an unknown basis or unit, `quantity` without `pack`) reject the import or the
editor with row and field (`option_reference`). Options with only `fluid_supply` (legacy data)
stay usable unchanged.

The delivery is compared with the design medium of the operating data (type, share and basis
separately, no mass/volume conversion):

| Case | Shown and documented |
| --- | --- |
| Same type, documented ready mix with the same share and basis | Type and concentration match; the fill quantity is clarified by sales. |
| Same type, share without basis or a basis other than the design | "The glycol type matches. We check the concentration." |
| Same type, other share | Deviation with both shares; operating data unchanged. |
| Concentrate | Mixing with water before filling; concentration is checked. |
| Other type or water design | Deviation; the delivery can still be requested. |

Only a confirmed match can be marked recommended. Every unconfirmed case adds the review point
`equipment_fluid_review`. Supply data, design share and price are part of the offer digest, so a
change between preview and sending returns to review. The quote takeover keeps the documented
container data and price; when they changed in the catalog it creates an open position
("Abweichung: Liefer- oder Gebindedaten geändert", reason `SUPPLY`) without price.

A chosen option with `quantity` shows "Number of containers" (default 1, whole numbers 1–999) with
the delivered amount and, with shown prices, the line total ("3 × 20 l = 60 l · 3 × 135.80 EUR =
407.40 EUR"). The page writes the number into the choice (`o:<key>x<n>`, never `x1`). The server
accepts a number only for a chosen, selectable option with `quantity` that is no package; a number
for another option, a repeated option or a number outside 1–999 is rejected like a changed choice.
Deselecting the option resets it to 1, back navigation keeps it, another model never takes it over.
The amount is unit price × number; base unit and packages count once and nothing is multiplied by
a number of machines. Evidence, summary, notification, internal view and quote position carry the
number (`quantity`) with the unit price; older inquiries count one container. When the option was
removed or its supply data changed before the takeover, the open position keeps the number and the
container data without price, and the internal notes name the requested amount
("Angefragt: … – 3 × 135,80 EUR = 407,40 EUR"). Without shown prices no amount appears publicly.

Anonymized sample rows for the Excel options sheet (column `technicalref`):

```
DEMO-100;Glykol;EG20;Ethylenglykol-Fertigmischung 30 %, 20 l;135.80;"fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity"
DEMO-100;Glykol;EGK;Ethylenglykol-Konzentrat, 20 l;-1;"fluid_supply:ethylene_glycol_water; fluid_concentrate; pack:20l; quantity"
```

#### Model and equipment in one step

When `equipment.step` names the step that holds `item_field`, choosing a model loads its equipment
below the chosen model in the same step (a bounded `refresh=equipment` request that checks the
choice against the stored operating data and stores nothing). Packages are listed first, nothing
paid is preselected and the single options stay collapsed behind "Configure individually". The
following step (normally the contact details) starts with a short review of model, equipment and
amount with "Change model or equipment"; the inquiry is sent only there. Older forms with a
separate equipment step keep working unchanged.

A stored form changes only when it is saved again. In *Administration → Shops → edit shop → Inquiry
forms → (form)* the button "Proposal: model and equipment in one step" (shown only for forms with
separate steps) puts an editable proposal into the field JSON without saving it: the equipment
field moves directly behind the model field, an equipment step left empty is removed (numbered
steps behind it close the gap), and `equipment.step` names the model step. Nothing else changes.
Other fields of the model step are listed for a decision; preliminary questions that are no longer
needed are removed together with their `hints`, other fields can be moved to the contact step.
Columns (`col`, 1–12) lay out fields side by side in the shop; narrow screens use one column.
"Check and save" validates the result like any other change and keeps the product selection
binding, rules and `automatic_quote`.

For a cooling form with a heat transfer medium (`_settings.selection.fluid`) the button reads
"Proposal: three steps with model and equipment" and the proposal also lays out the steps as
operating data with medium, model with equipment, contact and inquiry. All roles come from the
stored settings (`fluid`, the calculation input fields, `item_field`, `equipment`), never from
field names, labels or positions:

- Operating data: the medium (with its dependent fields) moves before the calculation inputs; the
  other fields keep their order. With one visible field before them it pairs with the medium in
  half columns (`col` 6), glycol type and share follow in half columns, the three inputs in thirds
  (`col` 4).
- Model step: a preliminary question referenced only by equipment `hints` (no dependency of its
  own, no trigger of other fields) is removed together with exactly its hints; a removed required
  question and a hint that required a choice are named as such. Hints of other fields stay.
- A single free text of the model step moves into the contact step before its closing checkboxes
  (privacy); the contact fields keep their order and columns.
- Unknown fields, questions with dependencies, several free texts and hint fields outside the
  model step stay where they are and are listed for a decision. Keys, value types, option keys,
  label-keyed dependencies and named steps are kept; an already converted form gets no proposal.

The verified path: open the form, press the proposal button, check the listed changes in the
opened field JSON (nothing is stored yet), adjust title and introduction if needed and press
"Check and save". A change saved elsewhere in between is reported as a conflict instead of being
overwritten. Title and introduction stay editable even if the stored field JSON is invalid: an
unchanged definition (also with other line breaks) keeps its stored bytes and the page shows a
warning; a changed invalid definition is refused and nothing is saved. Tests:
`tests/items/inquiry-conversion-db.php` and `tests/ui/inquiry-conversion.py` (administration,
shop with water, ethylene and propylene glycol, notification, internal view and quote draft).

The same proposal also completes a cooling form whose steps are already separate (then the button
reads "Proposal: complete fields"); a correct form gets none, and after saving the proposal none
is offered again. Every change is listed and stays editable before saving:

- Decimal input: the inputs for capacity, medium and maximum ambient temperature and the glycol
  share get `attribs.step` `any` when they have no step (20,5 kW, 7,5 °C; comma and point are
  accepted, the limits stay). An explicit step is kept.
- Glycol choice: the glycol type starts with a neutral entry ("Please choose") and loses a default,
  so no glycol is assumed without a chosen type and share; the keys `eg`, `pg`, `other` stay.
  "Other" or an unknown share leads to the manual inquiry, choosing water drops the glycol values.
- Contact columns: company/contact person, first/last name and e-mail/phone become half columns,
  postcode/city 4/8, only when each role is one adjacent, independent full-width field. Otherwise
  the current columns stay and are listed ("kept").
- Extended operating conditions: missing fields for spread, return temperature, known flow and
  external differential pressure are added with unit, limits and a short help text and mapped in
  `_settings.selection.hydraulics`. Next to existing mapped fields they inherit their visibility,
  otherwise they appear behind a new checkbox "Extended operating conditions". Mapped fields
  inside a group are kept and listed.

The hydraulics mapping is the only selection setting besides explanations, equipment step and
hints that the editor may change for a cooling method, and only to fields that pass the checks
above (numeric, optional, no format, right unit, not otherwise used). Catalog forms, the
calculation binding and `automatic_quote` stay locked; changing labels or help texts leaves the
binding unchanged. Data example and expected results: `tests/items/inquiry-conversion-db.php`
(four-step source with full-width contacts, three-step form, 20,5 kW at 7,5 °C, 10 °C with
5 K → 15 °C return, 3–8 K range, contradiction, 2 bar → P3 at about 2.5 bar, 3 bar → no P3
recommendation).

#### Option data and rules

The option import (CSV or the options sheet of the Excel import, one row per article and option,
identity group + code) carries optional columns. They are the one authoritative source for option
rules; the article, shop and form keep no copy. Empty columns keep an option's earlier behaviour,
and its offer digest stays the same. Nothing is derived from titles or codes.

| Column | Meaning |
| --- | --- |
| `deliverymode` | `factory` (factory-fitted), `accessory` (supplied loose) or `service`. Shown with the option, in the documented choice and in the summary. |
| `configgroup` | Technical alternatives group, independent of the visible group (for example `Pumpenausführung`, `Lüfterausführung`). Options of one alternatives group exclude each other; a standard option (price `0`) there is replaced by a chosen alternative and is then no longer listed as standard equipment. |
| `recommended` | `1` marks the option or package as preferred standard. It is only a marking: never preselected, never added to the price, and not shown while the option is blocked by the current choice or, for a pump, its pressure class is below the stated pressure. |
| `technicalref` | Registered technical reference: `hydraulic_pump` (variant = option code) or `hydraulic_pump:P3`. It links the option to the pump variant of the hydraulic design profile, so pressure values stay only in that profile. Options without reference keep the earlier match by code. Registered features may follow, separated by `;` (see [features](#option-features-and-follow-up-questions)). |
| `includes` | Package contents: codes of options of the same article separated by `;`. Contents are not charged again and cannot be chosen separately; the package takes over what its contents exclude. A package is an alternative to the other options of each alternatives group (or configured `one_of` set) that holds one of its contents, also across several groups: choosing it deselects them, choosing one of them deselects the package; other chosen options stay. |
| `excludes` | Codes of options that cannot be combined with this option (in both directions). A blocked option stays visible, disabled, with the reason. |
| `requires` | Codes this option needs; `P2\|P3; PS` means P2 or P3, and PS. A requirement is met by a chosen or packaged option or standard equipment; otherwise it is named, the amount is a subtotal and the inquiry documents it. A supplier choice in the group lets the inquiry be sent without a warning, but the requirement stays documented with status `supplier` ("choice left to the supplier"), unlike `open`. Nothing is added automatically. |

Columns missing in an import keep the stored option data of the matched options (new options get
none); a column with an empty cell clears that value deliberately. The rules are checked on the
resulting option list of the article (with stored values for missing columns) and the import is
rejected, nothing stored, for: unknown delivery modes and references, empty or self references, an
option in both `includes` and `excludes`, codes the option list does not contain (also after an
option was removed), codes that occur more than once (`option_code_ambiguous`), packages within
packages (`option_package_nested`, so contents have no cycles) and contradictions
(`option_rule_conflict`): options an option includes or requires without alternatives, also
transitively, must not exclude each other or share an alternatives group, and at least one
alternative of a requirement must stay choosable. Mutual requirements are allowed (met together).
An identical re-import keeps option rows and their data. Test with a generated catalog of 45
machines in three series (15 display groups each, 4,605 options; no workbook or factory data):
field comparison per client, article and code after preview, confirmation and re-read, identical
re-import, a removed option, a renamed group, a changed package and a rolled back replacement
(`tests/items/option-catalog-db.php`, run by `tests/items/attribute-import-db.py product-excel-db.php`).

The article's options tab shows the maintained data as a compact summary per option; users with
the edit permission open "Lieferart und Regeln bearbeiten" for one option and change a field inline
(saved on change through the existing position edit route, one field per request, with the same
normalization and rule check against the other options; an error is shown at the field and nothing
is stored). Prices and other option fields stay import-only.

Excel template: [`option-rules-template.xlsx`](option-rules-template.xlsx) (generated by
[`tools/option-rules-template.php`](../tools/option-rules-template.php)) has an importable sheet
"Optionen" for three placeholder machines whose group, title and option data columns are formulas
on one row per code in the sheet "Baureihenregeln", so a rule is maintained once for a series and a
new machine is a copied row block. The sheet "Hinweise" explains the columns. `MAG` is prepared as
the standard complete package (`P3; AF1P; FRS; KFA; KCF`) without prices; its final contents, titles
and prices are maintained later. Prices stay empty (on request) until maintained.

Quote draft and PDF: a chosen package becomes one sub-position at its price; its description names
the contents and the standard equipment they replace. Contents of a package taken over as a
sub-position are not listed again as optional equipment, and standard equipment of an alternatives
group with a chosen option or package content is not listed as included. Existing documents keep
their positions and values.

Quote editor: each configured main position shows its equipment at a glance (chosen package with
contents or individual configuration, accessories supplied loose, services, quantities such as
"3 × …") with the open points below; the options follow grouped by option set, packages first,
groups without a choice collapsed. Contained options show their package, a conflicting option its
reason. A conflicting option that is choosable without the conflicting choices offers "Ersetzen":
the confirmation names exactly the dropped positions (a package with its contents) and the net
price change, the server repeats the check under the document lock and changes nothing if the
draft changed meanwhile or the user may not delete positions. "Auf Einzelkonfiguration wechseln"
removes only the package position after naming it with its contents and price; other options,
manual prices and free texts stay and no content is added as a single option. An option can only be
added to the main position of its own article. Both entry paths (quote draft from an inquiry or
the internal sizing, and a manual quote) use the same option data and rules. With several
identical machines each main position is evaluated on its own; the equipment choices of the
inquiry belong to the machine created for it (its first main position), also after copying and
reordering, and pass to a remaining copy only when that machine is deleted. Tests:
`tests/items/selection-equipment-editor-db.php`, `tests/items/selection-equipment-finalize-db.php`
and `tests/ui/sales-equipment.py`.

Quote print: the design data of a sized machine is plain text with one value per line (older
texts with simple markup are printed as text). A chosen option whose price is still open prints
"auf Anfrage" instead of an amount in a draft; finalization stays blocked until it is priced.
The total block of such a draft then notes once "Die Summe enthält nur Positionen mit bekanntem
Preis."; unchosen options, package contents, free texts and free positions do not add it. The
optional equipment of a quote is listed per main position, headed with its visible position
number, and decided from that machine's own sub-positions with the maintained option rules
(`Sales_Service_PositionConfiguration::additions`): chosen or contained options, alternatives of
the same group, exclusions in both directions, unavailable options, incomplete packages and options
whose requirements are not met by the choice, package contents or standard equipment are not
offered; accessories and services on request stay listed. Free texts, items of other clients and
ambiguous codes count as no choice. Other documents keep their option lists.
Without `pdfshowprices` no amount and no price state is printed, also not in the optional
equipment list (`pdfshowoptions`); only an unavailable option keeps its state. A finalized quote is
reprinted from its stored original, unchanged by later option, group or price changes. Test:
`tests/items/selection-quote-print-db.php`.

Older inquiries after a catalogue change: the stored choice and its integrity proof stay unchanged
when a new option list is imported; an open form whose offer changed returns to review. The quote
takeover compares each documented choice with today's offer of the article (maintained options of
the item client and the current form rules): the same identity, or after a pure group change the
only option of the article with that code not bound to another article, continues at the
documented price when unit, technical reference, package contents and availability are unchanged
(a choice documented on request stays at 0, today's price is only noted as a proposal; a renamed
option shows today's title and text, the requested title is noted). Otherwise the wish stays an
open sub-position without price whose description names only the requested contents; the internal
notes name the requested version and today's version with their contents and the reason. Requested
titles, documented and current prices and deviations are internal sales information: they are
never written into a position text, which is printed also without prices (`pdfshowprices = 0`).
The finalization check (also for an
article without any options left, and for a code naming several options) blocks it until it is
deliberately priced, replaced or removed. Tests: `tests/items/inquiry-conversion-db.php` (lists 05
and 09, twin article, foreign tenant, repeat import) and `tests/ui/inquiry-conversion.py`.

Public states follow the option price: an explicit `0` is included standard equipment, a positive
price is a paid option, `-1` is "on request" and selectable, `-2` is hidden. Empty, invalid or other
negative prices, a foreign currency or an option price rule are shown as "on request" (never as
included and never as negative amount). The running total is the machine's public price from the
result (special price, else list price) plus the maintained prices of the chosen paid options, as
"total net" only when nothing is on request or left to the supplier, otherwise as "subtotal net".
With the price output disabled no option price or total is part of the page.

An option's identity is its group title and code (title without code), the same identity the
option import uses, so an identical re-import with new row IDs keeps the choice. Each offer has a
digest over machine, prices and rules. A changed price, a removed option, a conflicting or forged
value returns the equipment step with the current offer for review (HTTP 409); after a model change
still offered choices stay selected and removed ones are named. Two options that cannot be combined
(an alternatives group, an exclusion or a package with one of its contents) are named with the
correction, e.g. "Choose either Pump P2 or Pump P3; both together are not possible. Pump P3 has been
deselected", and the other choices stay. The option data keeps such pairs apart also after display
groups were renamed; an older form's own valid rule is still applied and never rewritten. The choice is checked again inside
the publication lock when the inquiry is stored and documented in
`_selection.bergcold_public.equipment` (machine, chosen options with group, code, title, status,
quantity, unit and shown price, and where maintained delivery mode, recommendation, replaced
standard equipment and technical reference; supplier groups, standard equipment, open
requirements, known total and open reviews including `equipment_requirement_open`; no
descriptions or unselected options). Draft recovery keeps the earlier digest, so a changed offer
is shown again instead of being sent silently.

Guidance: a published three-step selection form (operating data, model and equipment, contact)
shows named progress steps ("Operating data / Model & equipment / Contact & inquiry", narrow
"Needs / Selection / Contact") with ticks for done steps and `aria-current="step"`; other forms keep
the neutral "Step X of Y" and one-step forms show no bar. After a model choice the equipment area
announces "Loading the equipment for …" directly below the chosen model (`aria-busy`, one status
output, "Next" disabled, only the latest answer counts); a failed load keeps the model and offers
"Try again" and "Change model". Factory packages and "Configure yourself" form one radio group: the
own configuration releases the package and opens the single options, carries no option code and
changes neither price nor digest; before a switch one hint names what is dropped and what stays.

The success page states the storage once: with a verified model "Your inquiry for … has been saved
under inquiry number …" with the total, otherwise with the number only, followed by the next step.
A failed notification and a repeated submission keep their own wording; inquiries without a number
keep the previous texts.

The inquiry summary (confirmation, notification, internal inquiry view and quote notes) shows the
documented equipment in its own section: standard equipment, chosen options with their shown price
or state and delivery mode, groups left to the supplier, open equipment requirements and the known
total or subtotal; the quote draft takes these rows into its notes. The quote draft takes chosen
options over as sub-positions of the machine (see `docs/sizing-commercial-data.md`).

## Technically suitable recommendation

A calculable point, a valid compressor envelope, a technically suitable operating point of the whole
machine, frost requirements and a manufacturer release are distinct. The public and internal
comparison share one candidate builder (`Items_Service_BergcoldSelection::describe()`,
`bergcold_comparison_absolute_deviation_v2`) and recommend a machine only when:

- its compressor sums are calculated (inside the registered envelope data),
- for water-glycol, its assigned correction profile gives a corrected capacity,
- the operating point is frost-protected (`frost()`, see
  [Frostschutz des Betriebspunkts](sizing-fluid-conditions.md#frostschutz-des-betriebspunkts)):
  outlet above the freezing point and the method's evaporating temperature not below it,
- the (corrected) capacity covers the demand.

Every recommendation stays `review_required` / `not_released`: none of these checks is a
manufacturer release. The order is unchanged (smallest absolute reserve first). Each candidate
carries `frost_protection` and a `reserve` classification (`part_load` from the design profile's
spread range, `tight` only with the operator target `tight_reserve_below_percent`; see
[Einstufung der Leistungsreserve](sizing-hydraulics.md#einstufung-der-leistungsreserve)). The public
recommendation policy is `bergcold_adequate_top3_v2`; choices and evidence of v1 stay as saved and
are never recalculated, and a v1 choice in an open browser form is renewed like any changed result.

Without a recommendation the website names one cause the visitor can act on, in this order: the
other medium needs an individual review (`FLUID_REVIEW`), frost (`water_freezing`, `fluid_freezing`),
a glycol content outside the profiles (`fluid_concentration`), the operating limits (`operating_limits`:
at least one machine lies outside its compressor envelope at this outlet/ambient combination) or the
demand (`capacity`: every calculable machine is smaller). Other causes, such as missing data of single
machines, keep the general text; machines, values and sources are never named. The causes are only
part of the displayed result (`limits`), not of the ranking, choice or evidence, and an inquiry without
a model stays possible.

## Technical comparison with a reference product

`Items_Service_SelectionComparison::compare($reference, $itemIds, $point = null)` (`selection_comparison_v2`)
compares up to 25 own articles with a reference article through a registered method (adapter operation
`comparison()`; for cooling machines `CompressorCoolingSelection`). It is the technical check behind
successors, alternatives and similar products of the article management, which owns those relations and
stores none of these results. It calculates with the same attribute, curve, envelope, frost and medium rules
as the internal sizing (`BergcoldAttributes::compare()` limited to the given articles) and never recalculates
stored inquiries, quotes or evidence.

| Relation (article management) | Meaning | Technical statement |
| --- | --- | --- |
| similar | rule-based on category, series, brand and attributes; ranked with this comparison at the standard rating point | none |
| commercial alternative | maintained | none until compared at an operating point |
| successor | maintained, directed, optional source | none until compared at an operating point |
| compatible replacement | only with a documented source and confirmation | the documented confirmation, never derived |
| technically suitable | not stored: this comparison at a stated operating point | `suitable` for that point only |

Without `$point` the method's standard rating point is used (cooling: EN 14511 water outlet 7 °C, outdoor
air 35 °C, `basis = standard_rating_point`) and the reference capacity is the demand: the result only ranks
similar products. With `$point` (the method's validated inputs, for example the operating point of a stored
inquiry) `basis = operating_point`; a stated `required_cooling_kW` is the demand, otherwise the reference
capacity. Per article the status is one of:

- `suitable`: calculated, frost-protected, inside the operating limits, capacity covers the demand,
- `insufficient_capacity`: calculated but smaller than the demand,
- `operating_limits` / `frost`: outside the compressor envelope / frost-endangered at this point (including
  the freezing limit of a water-glycol correction),
- `not_evaluable`: other reasons (no method opt-in, missing or withdrawn curve, no correction profile, no usable
  reference without stated demand).

Entries carry capacity, power input and COP (water only), the deviation from the demand in kW and percent,
the method properties (refrigerant, compressor and circuit count) and those that differ from the reference,
and the internal reasons; never curves, coefficients or sources. Own articles also carry their status
(`lifecycle`), brand and series (names, `null` if unassigned; only the tenant's own brands and series) and
`in_range`, which is `false` for `discontinued` and `archived`: such an article is still compared and keeps its
rank, since the commercial status never decides technical suitability (v2; v1 had none of these fields).
`release` stays `not_confirmed`: a `suitable` result is no manufacturer release. The order is status, then the
smallest absolute deviation.

The item page uses it on the technical tab (*Comparison with successors and alternatives*, operation
`relation_comparison`, same rights and CSRF token as the sizing): the item is the reference, its successors,
replacements and alternatives (also unconfirmed or expired ones, named so; at most 25; accessories and spare
parts are not compared) are the articles. Without temperatures the standard rating point applies; a point needs
both temperatures, the demand is optional. Status, brand and series are read by `SelectionComparison` only,
for display; no technical method sees them (`tests/items/publication.php`).

The same tab suggests *similar items* (operation `similar_suggestions`, same rights and CSRF token; only for an
item of the method's catalog): `SelectionComparison::similar()` calculates the other items of that catalog
(`catalogIds()`, the same opted-in articles as the sizing, at most 100; of any manufacturer or brand, without the
item's relations) at the standard rating point and lists the ten whose capacity comes closest to the item's, then
those with fewer differing properties. A suggestion is no confirmed compatibility or interchangeability: nothing is
stored and no relation is created; whoever keeps one adds it as a relation (type *similar*). Items the method cannot
calculate are not suggested; an overflowing catalog gives the discovery limit of the sizing without a calculation.
Similarity by attributes of products without a calculation follows with stable attribute keys, types and units
(PD-02 P1/P2).

The service checks the technical rights itself (`items/item` view and edit, `items/technicaldataset` view
and import), takes the tenant from the technical context (including authorized parent-child sharing) and is
not available to guests or website contexts. Foreign, deleted and unknown article IDs, as reference or
compared article, give the same neutral entry (`not_evaluable`, `item_unavailable`) without SKU, title or
values; own articles name their own reason. IDs must be positive integers; duplicates and the reference are
removed, more than 25 remaining articles are refused.

### Main limit of rejected machines

The internal sizing on the article (technical data) and on the customer inquiry names one main limit per
rejected machine, derived by `Items_Service_BergcoldSelection::limit()` from the stored reasons in this order:
frost risk (outlet or evaporating temperature at or below the freezing point, including the freezing limit of
a water-glycol correction), operating point outside the compressor operating limits, no usable water-glycol
correction, otherwise incomplete, contradictory or unreleased technical data. The specific reasons of the
check stay available under "Check reasons" for the technically authorized user. The general assumptions of
the method (fixed temperature approaches, no machine release, unknown auxiliary power, mathematical
reference only) apply to every machine and are not repeated there; the notice of the sizing states the
approaches and the missing release. The comparison uses the same classification. Only the display
changes: reasons, evidence and stored results remain unchanged.

Calculated machines carry review notes (`Items_Service_BergcoldSelection::notes()`): technical data not yet
reviewed and approved (a revision without approval), and incomplete curve conditions or single quantities
outside the data range (for example refrigerant mass flow or COP). A note shared by all shown machines is
stated once above them, otherwise on the machine; the evidence lists the specific reasons without the
method's assumptions. `tests/items/bergcold-sizing-http.py` checks both through the real application (Apache,
`index.php`, German and English at 390 and 1280 px, a user without technical data rights).

## Website availability

`Shops_Service_SelectionPublication::availability(array $itemIds, array $categoryIds = []): array`
tells product and category pages of the **current site** (`SiteContext`) whether a released
product selection leads from there. It applies the release and form binding rules of the public
selection (public, enabled, valid now, active form of an active website with catalog and inquiry,
form bound to exactly the current revision, method and publication) and the article publication
rule of the configuration (`Items_Service_SelectionStore::published()`). It performs no technical
calculation and reads each public configuration of the site once and all requested articles in
one query (constant query count, at most 500 articles and 100 categories per call).

Result: `['items' => [id => entry], 'categories' => [id => entry]]`, one entry per requested
positive ID:

| Key | Meaning |
| --- | --- |
| `available` | `true` only for exactly one released selection form and a public path |
| `formid` | form to link (`null` when unavailable) |
| `method` | registered method, e.g. `compressor_polynomial_cooling` |
| `path` | public path of the form (`Shops_Model_DbTable_Slug::getPublicPath('inquiry', formid)`) |
| `reasons` | empty, or one of `site_inquiry_unavailable`, `item_not_published`, `category_not_published`, `selection_not_configured`, `form_ambiguous`, `route_unavailable` |

A category is available when its published articles that belong to a released selection all lead
to the same form (direct articles of the category, no subcategories). The website links with
`$this->SlugUrl('inquiry', $entry['formid'])` and passes no model, configuration or input
parameters: the visitor enters the operating conditions in the form, which still offers an
inquiry without a model. Unavailable entries show no selection link; the ordinary product inquiry
stays as it is. Other tenants, unpublished articles and categories, disabled, expired or rebound
configurations and sites without inquiries never report availability.

## Open manufacturer and operator data

None of the following is invented, extrapolated or shown as confirmed; until it exists the
selection stays preliminary and inquiries are reviewed manually. Private manufacturer sources are
not part of the repository.

| Topic | Current basis | Needed |
| --- | --- | --- |
| Compressor curves (45 BERGCOLD machines, 26 Danfoss models, 129 compressor instances) | Private Danfoss archives (26), not present in development checkouts; private comparisons (`compressor-polynomial-private.php`, `danfoss-private.php`) only run where they are | Archived originals for every installation that publishes the selection |
| HRH029/032/034/038/044 | Standard datasets documented for R410A, used for R454B only through the planning assignment (`planning_refrigerant_assignment`) | Danfoss R454B curves or confirmation of the assignment |
| Superheat 11.1 K of these datasets | No SH11.1K envelope edge; not extrapolated, envelope missing with review note | Envelope for 11.1 K or curves at a documented superheat |
| Water-glycol | Planning profiles derived from manufacturer references (`machine-fluid-correction-glycol-planning.json`) | BERGCOLD/R454B correction tables with reference basis and limits |
| Frost protection | Method check only (outlet and evaporating temperature against freezing point) | Minimum outlet temperature per medium and concentration, temperature reference (dew/bubble point, glide), frost protection controls, evaporator minimum flow |
| Capacity | Compressor contributions with fixed 5 K / 15 K approaches | Whole-machine capacity and power input (fans, pumps, controls), circuit layout, part-load stages |
| Reserve | Part load from the operator spread range | Operator target for tight reserves (`tight_reserve_below_percent`), if desired |
| Equipment | Option prices and states | Mandatory and compatibility rules per series, options required for glycol |

## Controlled legacy file takeover

No file is imported, deleted, moved, overwritten or activated by deployment or by opening
administration. A form bound to an existing file publication remains read-only in the new
administration pending separately authorized takeover. Existing file-based public requests
continue using their exact manifests and technical sources until that takeover. Legacy
write APIs cannot overwrite a configuration after its database authority has been established.
An unbound/orphan file cannot be discovered without its original directory inventory;
review that inventory explicitly rather than guessing directories or silently associating files.

The private CLI `tools/selection-import.php --help` and `Admin_Service_SelectionImport`
provide dry-run inspection and deliberate application. The tool takes an explicit private
DB/socket, actor, client, site and form; it never loads application credentials implicitly.
Existing protected directory variables are used **only for this legacy source operation**.
The real actor must pass the same administrator, tenant and technical import permission
checks. Production invocation requires separate authorization and a coherent backup.

1. Inventory the form bindings and original files. Preserve separate backups and source
   permissions. Resolve duplicate/orphan/mismatched bindings before attempting takeover.
2. Run the tool without `--write`; review owner/site/form/key, activation, finite expiry,
   article count and exact manifest/catalog SHA-256 values. This writes nothing.
3. After authorization, repeat with `--write=yes`, `--manifest-sha256={reviewed hash}`
   and `--catalog-sha256={reviewed hash}` (`none` only for an empty disabled v3 file).
4. Verify the form binding and the retained original files, then check public/manual
   behavior and historical inquiry replay. Keep the original file backup.

Manifest versions 1, 2 and 3 use the same schema/catalog parser as public execution.
Technical keys/revisions/hashes, exact active archives, source provenance and restrictions,
article identities and v2/v3 attribute snapshots are checked. Stale or withdrawn technical
bindings must be reconciled in a separate reviewed step; takeover never rewrites them.
The reviewed bytes remain locked and are rechecked through the SQL commit. Duplicate
DB identities/source claims and changed source hashes are rejected. Revision insertion,
legacy authority marker and form binding are atomic. There is no database-to-file fallback
on missing rows, corruption or disablement.

The import preserves original manifest revision/hash identity, rights/provenance, published
or revoked state and finite expiration, including already expired publications. It does
not extend a license or reactivate anything. Original file SHA-256 values are retained as
provenance; the DB revision has its own canonical payload hash. A later deliberate normal
save appends a revision, records the actual operator decision, preserves prior rights records,
and uses the normal indefinite activation policy. It never fabricates a third-party license.

## Upgrade and verification

Back up SQL and original technical/legacy files; inspect the actual M1 history and migration
state. Use the existing M1 plan/apply and supervised M2G technical path for migration 006
(after 005), preserving its foreign keys. Do not retry partial DDL, infer history from existing
tables, or initialize migration history from an ordinary request. Fresh installations obtain
the identical empty tables from `structure.sql`. No backfill or productive takeover is part
of the code update. Review form/file inventory separately before controlled legacy imports.

Regression suites use disposable databases and synthetic archives: selection storage
contracts/rollback/isolation; full envelope/publication integration; file/database numerical
comparison of all 45 machines / 129 compressor instances / 26 models at the six documented temperature pairs;
current-data behaviour (`selection-current-data-db.php`: prices, identical attribute re-import, relevant and
unrelated attributes, curve activation, missing/withdrawn curves, blocked/unselected machines, history);
public prices (`selection-public-price-db.php`: list/special/invalid prices and currencies, price-bound choices,
documented evidence and summaries, quote draft basis, later price changes, disabled display);
result layout, field help and validated explanation texts (`bergcold-public-db.php`, `tests/ui/inquiry-bergcold-public.py`);
concurrent visitors with a concurrent attribute import; v1/v2/v3 takeover and legacy restrictions; historical replay;
and full ERP HTTP/Chromium administration at 390/1280 px with 45 articles across pages and
three categories. Migration regressions compare fresh and upgraded schemas and preserve
historical migration/baseline bytes. These do not replace a separately approved installation
upgrade, backup verification or validation with licensed production source data.
