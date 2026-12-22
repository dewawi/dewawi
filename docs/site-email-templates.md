# Website e-mail templates

Status 2026-12-22. Default texts and the "E-Mails" tab are implemented without a migration (stages 1 and 2). Own templates per
website (stage 3) are planned for later.

## Notifications and texts

- A website sends three notifications, each to the visitor and to the sender address of the website: order confirmation
  (`checkout`), contact form (`contact`, also used for freight inquiries from the checkout) and inquiry confirmation (`inquiry`).
  Which ones a website sends follows its mode (`Shops_Service_EmailTemplates::forSite()`).
- **Default texts** ship with DEWAWI in German and English (`SHOPS_EMAIL_*` in `languages/*/shops/shops.php`). Without an own
  text the website sends the default, translated into its language. A new installation therefore needs no templates, and the
  go-live check no longer blocks on missing ones.
- **Own texts** are rows of `emailtemplate` with `module = 'shops'` and the notification as `controller`. The table has no
  website column, so an own text belongs to the tenant and applies to all its websites, in every language. Existing rows keep
  working unchanged.
- The text in use is the oldest own row of the tenant that is not deleted (`ORDER BY id`). Sending (`Shops_Model_DbTable_Emailtemplate`),
  the tab and the go-live check (`Shops_Service_EmailTemplates::stored()`) use this same selection, so the tab always edits the row
  that is sent. Deleted rows (`deleted = 1`) are no longer used; before 1.2.2 sending also used them.
- Other shop mails (the offer mail `offer`) keep their stored template only and have no default.

## Placeholders and text markers

- Subject and body may contain text markers `t#tKEYt#t`, translated into the website language, and placeholders `#NAME#`.
  The body knows `#HELLO_NAME#`, `#SHOP_TITLE#`, `#SHOP_URL#`, `#SHOP_EMAIL#`, `#MESSAGES_SUBJECT#`, `#MESSAGES_MESSAGE#`,
  `#MESSAGES_BEST_REGARDS#`, `#MESSAGES_ALL_RIGHTS_RESERVED#` and `#USER_DETAILS#`; the order confirmation also `#ORDER_ITEMS#`, `#ORDER_NUMBER#`, `#ORDER_DATE#`, `#PAYMENT_METHOD#` and `#BILLING_*#` / `#SHIPPING_*#` (company, department,
  name, address, postcode, city, country, phone). The subject only knows `#MESSAGES_SUBJECT#`. The tab lists them with an
  explanation.
- Sending translates the markers of the template first and then fills all placeholders in one pass. Entered values are
  HTML-escaped and are never read as markers or placeholders (before 1.2.2 a value such as `#USER_DETAILS#` or `t#t…t#t` in a
  name or message was expanded).
- `#ORDER_ITEMS#` and `#USER_DETAILS#` are blocks: written as a paragraph of their own (as the editor saves them), the
  paragraph is replaced by the table. `#ORDER_ITEMS#` becomes the complete item table with headings; an older template
  that has it directly in its own table body (`<tbody>#ORDER_ITEMS#</tbody>`) keeps receiving only the rows. The editor
  cannot keep text inside a table body, so such a template, once saved in the editor, receives the complete table
  below its own (now empty) heading row; remove that heading row there.
- The order confirmation still gets the order summary (totals, taxes, payment details) appended after the template.

## Valid, invalid and notices

| Finding in an own text | Sending | Tab | Go-live check | Log |
|---|---|---|---|---|
| Empty subject (after trimming), body without visible text | **Not sent**; the stored order or inquiry stays, the visitor sees that no confirmation was sent | "Ungültig: …" and the reason | Blocked, with a link to the tab | `Shop email template "…" #id is invalid and was not sent: …` |
| Unknown placeholders, line breaks or control characters in the subject, active content (script, form, frame, `on…` attributes, `javascript:`) | Sent as written; the mailer removes line breaks from the subject | Notice | Warning | `… is sent with notices: …` |
| Elements the sanitizer removes on the next save (for example a `style` block or a full HTML document of an old template) | Sent as written | Notice | — | — |

An invalid own text is never replaced by the default silently: it has to be corrected or removed with "Standardtext verwenden".
Active content in old templates is only a notice: mail programs do not run it, DEWAWI shows stored mails sanitized, and the
editor removes it on the next save.

## Editing in the website administration

- The tab "E-Mails" of a website lists the three notifications: whether this website sends it (or why not), and its state
  ("Standardtext", "Eigener Text", "Eigener Text – Hinweis prüfen", "Ungültig: …"). A notice says that own texts apply to all
  websites of the tenant and names websites in another language.
- The editor (`/admin/shopemail/edit/shopid/<website>/notification/<notification>`) shows the own text or the default in the
  website language. Saving the unchanged default creates no own text, so later improvements of the default still arrive.
- On save the subject must be plain text (no tags, no line breaks, at most 255 characters) and the body is sanitized with
  `DEEC_HtmlSanitizer::EMAIL`; unknown placeholders and an empty subject or body are refused at the field.
- "Vorschau aktualisieren" renders the text in the editor, without saving, with made-up sample data in a sandboxed frame
  (`Content-Security-Policy: sandbox; default-src 'none'; img-src https:; style-src 'unsafe-inline'`). It never shows real
  customers or orders.
- "Standardtext verwenden" marks the own rows of the notification as deleted; "Rückgängig" restores them, unless a new own
  text was saved since.
- Only administrators reach the pages (same check as the inquiry forms), with CSRF token for every change. Only rows of
  `module = 'shops'`, the three notifications and the tenant of the website are read or written; other modules' templates
  (sales, purchases, processes, campaigns) are untouched. Sender, SMTP account and suppression list stay as they are.

## Later: own texts per website

One column `emailtemplate.shopid int(11) NOT NULL DEFAULT 0` (0 = all websites of the tenant, today's behaviour) through an
M1 migration agreed with the update session, plus `structure.sql`. Sending would look for the website's own text first and
fall back to the tenant's. This fits language versions of websites ([language versions](site-languages.md)).

## Tests

- `tests/site/site-email-templates.php`: defaults in German and English, own text, notices and log, invalid text not sent,
  entered values with `#…#` or `t#t…t#t` stay literal and escaped, order confirmation with items and summary.
- `tests/site/site-emails-http.py`: tab, editor, unchanged default, refused input, sanitized save, preview and its policy,
  invalid stored text in tab and go-live check, reset and undo, CSRF, foreign website and tenant, users without administration.
