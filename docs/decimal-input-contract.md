# Decimal input contract after phase 4A

`DEEC_Filter` parses input; `DEEC_Display` renders stored numbers. Parsing never rewrites stored rows. Precision, rounding and the existing decimal zero-to-null convention remain controlled by the field schema (`precision`, `preserveZero`).

| Input boundary | Contract |
|---|---|
| PHP integer/float, including decoded JSON numbers | Already normalized; locale never reinterprets it. Non-finite values and booleans are invalid. |
| Decimal string with `de_DE` | Comma decimal, dot thousands; `1.234,5678` → `1234.5678`, `1.234` → `1234`, `1,234` → `1.234`. |
| Decimal string with `en_US` | Dot decimal, comma thousands; `1,234.5678` → `1234.5678`, `1,234` → `1234`, `1.234` → `1.234`. |
| Decimal string without locale, or schema `locale => false` | Canonical ungrouped dot decimal; `1.234` → `1.234`. Commas, grouping and currency decorations are rejected. No lookup of the current UI language in the filter. |
| Localized text fields in `DEEC_Form` | Explicit form locale, otherwise the registered UI locale. This also covers normal entity, document, multi-entity and partial save flows whose forms previously never received their locale explicitly. |
| Native HTML `type=number` fields | Canonical in validation, filtering, full-form display and AJAX display regardless of UI locale. They cannot contain localized grouping. |

Both localized grammars accept ASCII spaces, NBSP and narrow NBSP as explicit groups of three digits, with a single consistent grouping style per number. Surrounding spaces and one boundary currency symbol are supported; embedded letters, misplaced symbols, arbitrary punctuation, malformed groups, mixed conventions and non-finite results are rejected. Signs and leading decimal fractions are supported. Strings in scientific notation are rejected, as in the prior validator. Empty/null values remain null; validation and filtering share the same parser.

A locale is authoritative for ambiguous localized strings. Machine callers must pass numeric PHP values or use the canonical string contract. In particular, a normalized database string must not be fed into a localized text-input parser. Native numeric fields select the canonical schema automatically. Persisted values are displayed through `DEEC_Display`, then parsed exactly once on a subsequent actual write.

## Callers and unaffected boundaries

Direct decimal consumers are `DEEC_Form` validation/filtering and `Admin_Form_Shop` amount validation. Indirect writers include `DEEC_Controller_Action`, `DocumentAction`, `PositionAction`, `MultiEntityAction`, `DEEC_Service_FormSaveService`, the existing edit-save services and the ledger, stock-planning, price-rule, user, task, contact and inquiry flows. The existing position flow additionally parses raw localized price/quantity/discount fields through `Zend_Locale_Format`; that business behavior is unchanged.

CSV imports use `Items_Service_CsvImport::decimal`, with their own documented decimal/precision contract. Excel builds on that import pipeline. Technical datasets, public checkout/payment/shipping services and integration model writes have their own normalized value validation; they do not acquire a UI locale through this change. Public dynamic forms use native numeric fields. Their canonical values remain independent of the active UI locale. HTML-only `DEEC_Filter` consumers are unaffected.

Potential historical exposure is limited to writes that actually passed localized English strings containing both separators to the defective decimal filter. Catalog and price-rule fields, stock/ledger values, task/process amounts and shared form writers warrant investigation when reviewing an individual reported discrepancy. The secondary position parser, separate import parsers and immutable finalized-document workflows must be distinguished before attributing an incorrect amount to this defect. No production records were searched, no affected-row count is inferred and no retrospective recalculation or data correction was performed.

## Verification

`php tests/security/decimal-parsing.php` checks both locale strings and Zend locale objects, valid and malformed input, numeric PHP values, explicit canonical schemas, four-decimal rounding, full/partial forms, JSON/save-service boundaries, stored-value display/edit round trips and rejection before persistence. `locale-compatibility.php` now uses grouped input in both languages. The pre-existing localized form fixture explicitly declares its German input locale; its input and expected amount remain unchanged.

The complete 34-case regression matrix passed on PHP 8.2.36 and 8.3.6. Additional database calculation, browser calculation, actual DE/EN PDF rendering and isolated CSV/Excel suites passed. Detailed command results are retained in the phase-4A audit evidence. No schema, application version or business calculation changes are part of this correction.
