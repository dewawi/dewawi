# Language versions of websites (concept, not implemented)

Status 2026-12-22. Proposal for decision; nothing below is implemented. The [target direction](#target-direction-shared-item-master) describes where products go later.

## Today

- A website has one language (`shop.language`). It decides the texts of the layout, forms and e-mails.
- A language version is a separate website of the same tenant, for example below its own path (`https://example.com/en`). The address checks allow subpaths of the same tenant ([website addresses](site-domain-verification.md)).
- Pages, menus and categories belong to one website. Products too (`item.shopid`): a product appears on one website only.
- Nothing links the language versions, so search engines see unrelated websites and visitors have no language switch.

## Proposal

Language versions stay separate websites: separate pages, menus, slugs, themes and e-mail texts, as today. Pages and categories are not translated field by field; their language versions are linked. Products follow the [target direction](#target-direction-shared-item-master) instead of being copied per language.

1. **Group the websites.** One nullable column `shop.languageof int(11) DEFAULT NULL`: the main website of the group. It is chosen in the website settings ("Sprachversion von …"), only from active websites of the same tenant with a different language.
2. **Link corresponding pages.** One nullable column `page.languageof int(11) DEFAULT NULL`: the corresponding page of the main website. In the page form, a section "Sprachversionen" shows the counterpart in each website of the group and lets the editor pick one. "Sprachversion anlegen" reuses the existing page copy into the other website (unpublished, with its blocks) and links it. Start pages are linked automatically.
3. **Output.** Each public page lists itself and its published counterparts as `<link rel="alternate" hreflang="…" href="…">`, and the main website as `x-default`. A link is written only when the other page is published, its website is active and indexable, and it belongs to the same tenant. The URL is its canonical address. The sitemap can carry the same alternates later.
4. **Language switch.** The layout shows a small switch with the languages of the group. It leads to the counterpart of the current page, otherwise to the other website's start page.
5. **Categories and products**: categories can be linked like pages (`category.languageof`, optional). Products are bound to one website today and get no `hreflang` until the [target direction](#target-direction-shared-item-master) is implemented.

## Target direction: shared item master

Direction for later, agreed with the article/stock development; nothing is implemented. A product exists once, not once per language: one shared item master with language- and website-dependent texts. Websites, pages and categories can optionally be linked as language versions (above). Copying items per language website is not the way forward.

1. **Language-neutral in the item**: SKU, stock, the price amount and price rules, lifecycle status with phase-out date, brand (`brandid`) and series (`seriesid`), media files, and the values of technical data. Currency, tax and countries depend on the website and the country, not on the item. The sizing tools stay language-neutral; labels and units of technical data come from the language files.
2. **Language-dependent, optionally per website**: name, subtitle, short and long description, SEO fields, address (slug), the free texts of attributes and options (`itematr` title and description, `itemopt` and option sets), and alt texts and captions of media. Brand names (`brand.name`) and series names (category title) have one language today; translatable names are a later addition.
3. **Resolution**: website and language → language → master text. There are no translation fields today. The existing item texts (`title`, `subtitle`, `description` and the channel texts `shoptitle`, `shopdescription`, `shopdescriptionshort`, `shopdescriptionmini`, `ebaytitle`/`ebaydescription`, `amazontitle`/`amazondescription`) stay the master text, the last level of the resolution. They are neither moved nor duplicated when translations are introduced.
4. **Visibility per website**: comes later through an assignment item ↔ website. Until then `item.shopid` stays the home website, which binds existing slugs, shop categories (`shopcatid`) and options. `Items_Service_Publication` stays the only public rule: it then receives the website as context (`where`/`isPublic`) and checks the assignment in addition to `deleted`, `shopenabled` and the lifecycle (`active`, `phasing_out`). Callers build no own check. The product status does not replace a website release.
5. **Addresses** per website and language use the existing `slug` table (`shopid`).

Dependencies:

- The item model and the publication rule of the article/stock development; the `shopid` binding sits today also in the search (slug `EXISTS` with `s.shopid = i.shopid`), shop options (`c.shopid = i.shopid`) and shipping.
- Shop categories (`item.shopcatid` belongs to one website) and the shipping configuration per website.
- Search, feed, sitemap and JSON-LD; cart and checkout (prices are always calculated on the server); Excel import and export (columns per language).
- The archive logic of the lifecycle: `discontinued`/`archived` items leave only through a later explicit product archive.
- M1 migrations through the update session, plus `structure.sql`.

Security for the later steps:

- The save path, not only the selection field, creates item ↔ website assignments only for websites of the same tenant (or an explicitly released parent-child sharing). The same check applies to Excel import and export with language or website columns, so manipulated `shopid`, `itemid` or slug values never reach foreign rows.
- Text rows carry a `clientid` and go through the entity scoping. The resolution only knows rows of the item's tenant; a missing or foreign text is never delivered as the text of another website.
- The publication rule with website context also governs slug resolution, search, feed, sitemap, JSON-LD, cart and checkout: an item released only for its home website never resolves under another website's address. Prices and price rules stay calculated on the server, independent of the text.

Order:

1. Link websites and pages as language versions with `hreflang` (proposal above), without item changes.
2. Item texts per language (resolution in point 3).
3. Items on several websites (point 4). This needs a decision on `shopcatid` first: the category belongs to the website assignment instead of the item.

## Security and compatibility

- `shop.languageof` is checked on save: same tenant, active, not deleted, another language, and the target is itself a main website (`languageof` empty). Groups have one level, without chains or cycles. `page.languageof` may only point to a page of a website of the same group and tenant.
- Only published content of active websites of the same tenant is ever linked. Output checks every link again and leaves out invalid ones, also after later changes of groups, tenants or deletions; deleted tenants and websites are treated like everywhere else on the public site. Drafts, previews and unpublished pages never appear.
- The `hreflang` value comes from the list of supported locales and is escaped; `href` is built only with the existing slug and canonical helpers. The language switch consists of ready links built on the server, not a redirect endpoint with a target parameter.
- "Sprachversion anlegen" copies unpublished within the same tenant. Media references of the blocks stay tenant media and are delivered publicly only as published files, as today.
- Existing websites are unchanged until a group is configured: both columns start empty.

## Needs

- An M1 migration with the two nullable columns (three with categories) and `structure.sql`. Its number and transition are agreed with the update session.
- A decision on linking categories (point 5). Products follow the [target direction](#target-direction-shared-item-master) in its own steps.
