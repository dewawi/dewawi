# Website, CMS and shop platform: review after 1.2.0

Status 2026-12-21. Review of the editorial workflows, the public presentation, SEO and the operating modes (company website, catalogue with inquiries, full shop) after release 1.2.0. It builds on the finished 1.2.0 functions (website administration, go-live check, website copy, themes, local frontend libraries, public media picker, internal links, [drafts and preview](cms-drafts.md), product selection links, inquiries, guest checkout, [media protection](public-media.md)) and does not redo them. Checked with synthetic data through the real front controller, in German and English, at 320, 390, 768, 1280 and 1440 px.

## Fixed (1.2.x)

- **Add buttons**: since the POST-only rule of 1.1.9, the buttons that create pages, menus, menu items, sub-items and page blocks were plain links. Every click ended with "Diese Anfrage ist mit der verwendeten HTTP-Methode nicht zulässig". They are now sent as POST with the CSRF token, like the other actions that create records (`data-method="post"`).
- **Menu items**, when created or saved, accept only a menu of the user's own websites, a parent item from the same menu outside the item's own branch, and pages and categories of the same website. The menu of an item cannot be changed. Before, a forged request could attach a menu item of the own tenant to another tenant's menu, item, page or category, or below the item itself. Public menus stayed tenant-scoped, so nothing foreign was shown.
- **Help for "Veröffentlicht"** no longer says that changes go online at once. It now explains drafts: changes to published pages become public only with "Änderungen veröffentlichen".
- **Draft notice in the block editor**: the text wraps beside the button instead of squeezing it on narrow screens.
- **Product list**: the "+" expander has an accessible name ("Kurzinfo zu … ein- oder ausblenden").
- **Go-live check, e-mail templates**: names the missing templates in plain words (order confirmation, contact form, inquiry confirmation) instead of internal identifiers. It says that the templates are not yet maintained in the website administration.

## Improved (1.2.1)

- **Menu position** is a choice ("Hauptnavigation oben", "Schaltflächen oben rechts", "Fußzeile", "Nicht angezeigt") instead of free text that only worked when spelled like the layout. A stored custom position stays selectable and is labelled as such. The menu list shows the same names.
- **Page list**: the parent page is shown by name and links to it ("Hauptseite" for top-level pages), instead of a number under "Überkategorie". Pages with unpublished draft changes are marked "Unveröffentlichte Änderungen". The website column is called "Website".
- **Page form**: the language field had no choices and no effect (a website has one language; language versions are separate websites below their own path) and is gone. Meta title and description explain what is used without an entry and how much the search result shows.
- **Product page in catalogue mode**: without inquiries, a product page offers "Frage zum Produkt stellen". It leads to the first published page of the website with an active contact form. Inactive, deleted or drafted blocks, unpublished pages and other tenants' pages are never used. Without a contact form there is no button. The product selection entry is unchanged.
- **Product list**: the picture leads to the product like its name (before: to the raw image file). It is left out of the keyboard order, so each product is announced once.
- **Category title** in the browser tab and search results without its own meta title: "Category - subtitle - parent category - website" instead of the parts run together.

## Improved (1.2.2)

- **Plain names**: the administration area and list are called "Websites" ("Websites und Inhalte" in the navigation). Block types have plain names ("Titelbereich", "Hinweis mit Schaltfläche", "Bild mit Text", "Kacheln", "Vertrauensmerkmale", …) and a short description on their add button. The go-live check names problems and next steps in everyday words instead of IDs, records and configuration states.
- **Website list**: name, address, operating mode (company website, product catalogue, catalogue with inquiries, shop) and an online/offline badge, instead of logo, footer, sender, time zone and language code.
- **Forms without dead fields**: the category, menu and menu item forms no longer show "Sprache" and "Mandant" fields that had no choices and no effect.
- **New blocks start active**: a block is only ever added to an unpublished page or to the draft of a published page, so it shows in the preview at once and goes public only with the page or its draft. Before, it had to be activated first and the preview showed nothing.
- **Empty pages**: a page without active blocks and without content (typically a parent page of the menu) shows its published subpages as tiles instead of only its title. The block editor says so when a page has no blocks.
- **Page picture**: now "Vorschaubild", chosen with the public media picker and checked like block pictures (own tenant, a picture, published). The public page offers it to link previews (`og:image`). Older values that are no published picture of the tenant are left out.
- **Search results**: product hits show their first picture and the price block of the category list (list or special price, price with tax, on request). Products, prices and pictures go through the public item rule, the list price of the website and the published media check.
- **Wide screens**: from 1700px, category, tag, search and product pages use 1560px instead of 1320px, with header and footer on the same edge; text pages keep their line length. Category cards get a fifth column instead of growing. The product list puts prices on the right edge in aligned digits, shows the inquiry column only with inquiries and stays stacked on phones.
- **Category headers** without a picture stay in the content width; their title no longer covers the navigation.
- **Picture captions** appear only when they say more than the product name.
- **Copy a block to another page**: the block editor copies a top-level block with its sub-blocks to another page of the same website and opens the copy for editing. On a published page the copy goes into its draft and becomes public only with "Änderungen veröffentlichen"; an unpublished page gets it directly. Pages of other websites or tenants are not offered and are refused.
- **Categories without public products**: the automatic category menu and the category tiles leave out a category whose branch holds no public product and that has no own text or picture. A parent stays while one of its subcategories is shown. The category page, its address, the breadcrumbs, the sitemap, tag pages and menu items set by hand stay unchanged; the go-live check still names these categories.
- **Website e-mails**: order, contact and inquiry confirmations ship with German and English default texts in the website language, so the go-live check no longer blocks on missing templates. The tab "E-Mails" edits the own texts of the tenant (for all its websites), with a preview with sample data and "Standardtext verwenden" with undo. An invalid own text is not replaced by the default: it is not sent and shown in the tab and the go-live check. See [website e-mail templates](site-email-templates.md).

## Remaining findings and follow-up phase

Each point below needs a business decision, a data model or theme change, or work in another session's area. None needs a page builder.

### Needs a migration (transition to be agreed with the update session and version planning)

- **Favicon per website**: the public layout has no icon link, so every website shows the DEWAWI icon from `/favicon.ico`.
  - Proposal: one nullable column `shop.favicon varchar(255) DEFAULT NULL` holding a public media path of the tenant, chosen with the existing public media picker and checked like other block pictures.
  - `site.phtml` writes `<link rel="icon">` only when it is set; otherwise nothing changes.
  - Planned DDL: `ALTER TABLE shop ADD COLUMN favicon varchar(255) DEFAULT NULL;`, and the same column at the end of the `shop` columns in `structure.sql`, so new and upgraded installations have the same column order. Without `AFTER`, the update session confirms it can run in the browser (M2G) on all supported MariaDB versions. Its transition and number are fixed only when it is created.
  - Not implemented: deferred until after 1.2.1; it is not part of 1.2.1 or its open transition `1.2.0-1.2.1`.
- **Domain verification** for future SaaS self-service domains: see [website addresses](site-domain-verification.md).

### Needs a business decision

- **Language versions**: one language per website. Language versions are separate websites below their own path, without `hreflang` links between them. A link between corresponding pages needs a small data model. Proposal: [language versions](site-languages.md).

### Usability and presentation (no data model)

- An empty side card appears on all administration edit pages (global layout, design session).
- **Shared blocks** that change on every page at once would need a data model and are not proposed. Copying a page serves as a page template, copying a block reuses single content.

### Other areas

- **Shop orders**: the "new contact" link in the order view is a plain link to `contacts/contact/add` and gets the same 405 as the add buttons above. It is to be fixed with the owners of the contacts and shop order views.
- **Sales quotes**: `sales/models/List/Quotes.php` builds add links in the same way; not checked here.
- The website resolver still serves websites of deleted tenants (`client.deleted = 1`); reported by the security session for a separate change.

## Tests

- `tests/site/site-admin-add-http.py` covers the add buttons:
  - POST with token, GET refused;
  - own tenant only, foreign parents refused;
  - menu item saves limited to the offered choices;
  - draft blocks for published pages;
  - without the administration right, nothing is created.
- `tests/site/product-actions-http.py` covers:
  - the contact link, the product list picture and the expander name;
  - drafts that stay out of the page, the search and the sitemap.
- `tests/site/media-fields-http.py` covers the page picture: the media picker, accepted and refused values, and `og:image` only for a published picture of the own tenant.
- `tests/site/cms-structure.php` checks that every text key of the website administration forms, controllers and lists, and every block description, is translated in both languages.
