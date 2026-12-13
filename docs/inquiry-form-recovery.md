# Public inquiry forms: expired sessions and recovery

Applies to every public multi-step inquiry form (`Shops_InquiryController`: manual, `form_calc`, catalog, variant and
cooling selection forms). Contact and checkout forms keep their own handling (see limits below).

## Causes found

- All tabs and all inquiry forms of a visitor shared one session namespace `MultiStepForm`. Opening another form reset
  the CSRF token and the progress of the first one; a second tab of the same form overwrote the first tab's step data and
  shared its inquiry token, so the second inquiry was treated as a duplicate of the first.
- An expired PHP session (garbage collection, browser restart, long pause) regenerated the CSRF token. The next step was
  refused with `400` and the alert "Bitte laden Sie die Seite neu"; everything entered was lost.
- A draft whose earlier steps were no longer on the server failed with "Formularschritt nicht mehr gültig".

## Server state

- `MultiStepForm` keeps only shared data: one CSRF token per tenant/site/form context (at most
  `Shops_InquiryController::DRAFT_LIMIT` = 8 contexts), the list of open drafts (token → context, at most 8; the oldest is
  removed with its data), and the last completed result for the success page and the quote download grant.
- Each page load of a form opens a new draft with a random 128-bit inquiry token. Its step data lives in
  `MultiStepForm_<token>` and is only reachable with that token in the same session and form context. Unknown, foreign
  or manipulated tokens get no state. Completing an inquiry removes the step data; the token stays registered so that a
  repeated submission is answered from the stored inquiry (existing duplicate path) and is never stored twice.
- No new tables or columns. Server storage remains bounded by the session lifetime and the draft limit.

## Expired or unknown drafts

A step request with an invalid CSRF token or an unknown inquiry token is never processed:

| Request | Answer |
| --- | --- |
| Not an AJAX request, or malformed tokens | `400`, "Das Formular ist abgelaufen. Bitte laden Sie die Seite neu." (as before) |
| Token of an inquiry already stored for this form | `409` `{"status":"submitted"}` with "Diese Anfrage war bereits gespeichert…" (no data returned) |
| Otherwise | `409` `{"status":"expired", "final": <last step>}` with "Ihre Formularsitzung ist abgelaufen. Sie können mit Ihren bisherigen Angaben fortfahren." |

A step request of a restored draft can name the token of its earlier attempt in `resume_token`. When an inquiry of the
same form is stored under that token, the server answers `submitted`; nothing else is revealed and nothing is stored.

## Browser draft and resume

- `js/shops.js` keeps a tab-bound draft in `sessionStorage` (key: form address, version 1, at most 24 hours): the visitor's
  entries per step, including inputs of the current step that were not sent yet, checkbox states with their label text,
  the product or variant choice, the order of accepted steps and the last inquiry token. It holds no CSRF token, prices,
  results or evidence and is never put into URLs, cookies or `localStorage`. It is removed after a successful
  submission, a `submitted` answer or "Neu beginnen". `sessionStorage` ends with the tab.
- On `expired`, the page is loaded again (new server draft and tokens) and the accepted steps are replayed through the
  regular step requests. The server validates every replayed step again, as for typed input.
  - A non-final step the visitor had confirmed continues automatically.
  - The final step is only restored, with the expiry notice. Restoring never submits; the visitor sends the inquiry.
  - A confirmation (checkbox) is restored only when its wording is unchanged; changed consents are asked again.
  - A product or variant choice is kept only when the current server answer still offers it. Otherwise it is cleared
    with "Ihre frühere Auswahl wird für Ihre Angaben nicht mehr angeboten…" and the other details stay.
  - Cooling selections additionally keep the checks of the product selection (`docs/product-selection.md`): a changed
    result digest is refused with `409` and the current recommendations.
- When the page is loaded again in the same tab (reload, lost response, browser restore) and the draft holds entries, a
  notice offers "Weiter mit meinen Angaben" (replay as above, ending at the last step) and "Neu beginnen".
- Without `sessionStorage` (disabled, private mode limits) the form works as before, without recovery.

## Security limits kept

- CSRF, inquiry token, tenant/site/form binding, step order, field validation, submission size, rate limits,
  duplicate detection (`saveOnce` by inquiry token) and quote/email idempotency are unchanged. Old tokens are never
  accepted again; new ones are only issued by a page load.
- Prices, evidence, recipients, selection status and quote state are always taken from the server, never from the draft.
- Restored values are untrusted input and pass the same validation as typed input.
- Forms of other shops or tenants are not reachable (`404`); tokens of other forms or tenants never match.
- `Application_Controller_Action_Helper_Email` no longer merges unfiltered session step data into shop inquiry emails;
  the controller passes the revalidated values of all steps.

## Limits

- A draft exists only in the tab where it was entered. Another device, another browser or a closed tab cannot be
  restored; nothing is promised in that case.
- "Neu beginnen" removes the browser draft; the abandoned server draft stays bound to its old token until the session
  ends or the draft limit removes it.
- More than eight forms opened in one session: the oldest draft is removed and recovered from the browser draft.
- Contact form (`ShopsContact`, single step) still answers an expired session with "Seite neu laden"; checkout
  (`ShopsCheckout`) renews its CSRF token itself and keeps its order idempotency. Both were not changed.

## Tests

- `python3 tests/security/shop-inquiry-quote.py` runs `tests/ui/inquiry-resume.py` against the isolated HTTP router in
  Chromium at 390 and 1280 px. Expiry is simulated without waiting (`/test/expire?mode=all|csrf|drafts` clears the
  session, only CSRF tokens or only the drafts). Scenarios: normal inquiry, expired session/CSRF/inquiry token, unsent
  input, final step, repeated clicks, lost response, two tabs, two forms, kept and withdrawn catalog choice, changed
  consent wording, restart, manipulated, foreign-form and foreign-tenant tokens and plain posts. Every completed draft
  must be stored exactly once with its own values. `DEWAWI_RESUME_SHOTS=<dir>` keeps screenshots of the notice states.
- `php tests/security/shop-inquiries.php` covers token binding of open drafts.
