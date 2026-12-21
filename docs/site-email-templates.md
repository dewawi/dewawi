# Website e-mail templates (concept, not implemented)

Status 2026-12-21. Proposal for decision; nothing below is implemented.

## Today

- A website sends three notifications: order confirmation (`checkout`), contact form (`contact`) and inquiry confirmation (`inquiry`). Each uses one row of `emailtemplate` with `module = 'shops'` and the matching `controller`. The row belongs to the tenant, not to a website, so all websites of a tenant share it, including language websites.
- Subject and body are HTML with fixed placeholders (`#HELLO_NAME#`, `#SHOP_TITLE#`, `#SHOP_URL#`, `#SHOP_EMAIL#`, `#MESSAGES_SUBJECT#`, `#MESSAGES_MESSAGE#`, `#MESSAGES_BEST_REGARDS#`, `#MESSAGES_ALL_RIGHTS_RESERVED#`, plus the order and inquiry tables). Every value is HTML-escaped by `Application_Controller_Action_Helper_Email` before it is inserted.
- No screen creates or edits these rows. The operator has to insert them into the database. The go-live check blocks a website until they exist (`ShopReadiness::checkNotifications`).

## Proposal

1. **Templates per website, with the tenant template as default.** One column `emailtemplate.shopid int(11) NOT NULL DEFAULT 0`. The value 0 means "all websites of the tenant" and is today's behaviour, so every existing template keeps working unchanged. Sending looks for the website's own template first and falls back to the one with `shopid = 0`. A language website gets its texts in its language by having its own template; no language column is needed.
2. **Editing in the website administration.** A tab "E-Mails" lists the three notifications with their state ("Standard für alle Websites", "Eigene Vorlage dieser Website", "Fehlt") and only the ones the website's mode needs. Editing a notification:
   - subject and body, the body in the existing TinyMCE editor;
   - the placeholders as a list to insert, with a plain explanation of each;
   - a preview with sample data, rendered by the same code that sends;
   - "Für diese Website anpassen" copies the default into an own template, and "Standard verwenden" deletes the own template again.
3. **Shipped default texts** (business decision). New websites get usable German and English texts from the language files when no template exists, so the go-live check no longer blocks on missing templates and nobody has to write SQL. The alternative is to keep requiring templates, now created on the new tab.

## Security and compatibility

- Body HTML goes through `DEEC_HtmlSanitizer` on save. Placeholders stay a fixed list and their values stay escaped; templates never execute code or load remote content.
- Only users with the website administration right of the tenant edit templates, with CSRF protection. Lookups are always scoped to the tenant and to a website of that tenant. A template of another tenant or website is never used.
- Sender, SMTP account and suppression list stay as they are (`shop.emailsender`, `DEEC_Mail_Smtp`, e-mail suppression).
- The other modules' document templates (`emailtemplate` rows of sales, purchases, processes, campaigns) are not affected: they keep `shopid = 0`.

## Needs

- An M1 migration with the new column and an index on `(clientid, module, controller, shopid)`, plus `structure.sql`. Its number and transition are agreed with the update session.
- A decision on shipped default texts (point 3).
- Agreement with the e-mail session, which owns `Application_Controller_Action_Helper_Email`.
