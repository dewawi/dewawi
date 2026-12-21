# Language versions of websites (concept, not implemented)

Status 2026-12-21. Proposal for decision; nothing below is implemented.

## Today

- A website has one language (`shop.language`). It decides the texts of the layout, forms and e-mails.
- A language version is a separate website of the same tenant, for example below its own path (`https://example.com/en`). The address checks allow subpaths of the same tenant ([website addresses](site-domain-verification.md)).
- Pages, menus and categories belong to one website. Products too (`item.shopid`): a product appears on one website only.
- Nothing links the language versions, so search engines see unrelated websites and visitors have no language switch.

## Proposal

Language versions stay separate websites: separate pages, menus, slugs, themes and e-mail texts, as today. Translating individual fields is not proposed; it would touch every model and editor.

1. **Group the websites.** One nullable column `shop.languageof int(11) DEFAULT NULL`: the main website of the group. It is chosen in the website settings ("Sprachversion von …"), only from active websites of the same tenant with a different language.
2. **Link corresponding pages.** One nullable column `page.languageof int(11) DEFAULT NULL`: the corresponding page of the main website. In the page form, a section "Sprachversionen" shows the counterpart in each website of the group and lets the editor pick one. "Sprachversion anlegen" reuses the existing page copy into the other website (unpublished, with its blocks) and links it. Start pages are linked automatically.
3. **Output.** Each public page lists itself and its published counterparts as `<link rel="alternate" hreflang="…" href="…">`, and the main website as `x-default`. A link is written only when the other page is published, its website is active and indexable, and it belongs to the same tenant. The URL is its canonical address. The sitemap can carry the same alternates later.
4. **Language switch.** The layout shows a small switch with the languages of the group. It leads to the counterpart of the current page, otherwise to the other website's start page.
5. **Categories and products** (business decision): categories can be linked like pages (`category.languageof`). Products are bound to one website today. Showing one product on several language websites needs a decision on the catalogue model first: one item per website, or a shared catalogue with translated texts. Until then products get no `hreflang`.

## Security and compatibility

- `shop.languageof` is checked on save: same tenant, active, not deleted, another language, and the target is itself a main website (`languageof` empty). Groups have one level, without chains or cycles. `page.languageof` may only point to a page of a website of the same group and tenant.
- Only published content of active websites of the same tenant is ever linked. Output checks every link again and leaves out invalid ones, also after later changes of groups, tenants or deletions; deleted tenants and websites are treated like everywhere else on the public site. Drafts, previews and unpublished pages never appear.
- The `hreflang` value comes from the list of supported locales and is escaped; `href` is built only with the existing slug and canonical helpers. The language switch consists of ready links built on the server, not a redirect endpoint with a target parameter.
- "Sprachversion anlegen" copies unpublished within the same tenant. Media references of the blocks stay tenant media and are delivered publicly only as published files, as today.
- Existing websites are unchanged until a group is configured: both columns start empty.

## Needs

- An M1 migration with the two nullable columns (three with categories) and `structure.sql`. Its number and transition are agreed with the update session.
- A decision on categories and on the product catalogue model (point 5).
