# CMS: drafts and published content (concept)

Status: concept only. Nothing in this document is implemented; it needs a separately approved task and a 1.2.0 migration.

## Current behaviour (verified 2026-12-19)

- A page (`page`) and its blocks (`pageblock`, nested through `parentid`) exist once. The public website reads the same rows the administration edits.
- `page.activated` is publication, not a draft state: an unpublished page is not public at all; on a published page every auto-saved change of the page or of an active block is public immediately.
- The administration therefore labels the field **Veröffentlicht** and the status line of a published page says that changes are public immediately. Unpublished pages are called *nicht veröffentlicht*, never *Entwurf einer veröffentlichten Seite*.
- New and copied pages start unpublished; a copied start page becomes a content page, and a start page only takes over once it is published (see `Admin_PageController::afterEditSave`).
- Safe preparation today: copy the page, edit the unpublished copy, check it in the administration, then publish the copy and unpublish (or delete) the old page. Addresses (slugs) are per page, so the copy needs the old slug after the switch.

## Goal

Editors prepare changes to a published page, preview them, and publish all changes at once, without a second page and without changing the public result before publishing. Pages without a draft behave exactly as today.

## Proposed model (backward compatible)

1. **One draft per page** in a new table `pagedraft` (`id`, `pageid`, `clientid`, `data` JSON, `basehash`, `created`, `createdby`, `modified`, `modifiedby`). `data` holds the editable page fields (title, content, header, footer, meta fields, image) and the complete block tree (type, data, ordering, activated, nesting) with the live block ids where they exist.
2. **Live rows stay authoritative.** The public site, sitemap, search, SEO metadata and menus never read `pagedraft`. Without a draft row nothing changes for existing installations.
3. **Starting a draft** copies the live page and blocks into `data` and stores `basehash` (hash of the live state). Edits in draft mode auto-save into the draft through the existing auto-save conventions (`data-*`, CSRF, JSON `{ok, values, fields, message}`); the block editor works on the draft tree.
4. **Preview** renders the draft through the normal public templates in a signed, short-lived, non-indexed preview request (no caching, `noindex`, only for authenticated users with page edit permission of the owning tenant).
5. **Publishing** runs in one transaction: verify that the live state still matches `basehash` (otherwise show the conflict and keep both), write page fields, insert/update/soft-delete blocks according to the draft tree, keep block ids where possible, delete the draft. Slug and start-page rules run as today.
6. **Discarding** deletes the draft only.
7. **Permissions:** editing a draft needs page edit permission; publishing may become a separate ACL action (`publish`) so that tenants can require approval. Tenant scoping as for `page`/`pageblock`.
8. **Status display:** "Veröffentlicht", "Veröffentlicht – unveröffentlichte Änderungen vorhanden", "Nicht veröffentlicht". The website overview counts pages with open drafts.

## Out of scope

- No version history or rollback of older states (a later step could keep published `data` snapshots).
- No drafts for products, categories or menus; they keep their existing publication flags (`shopenabled`, `activated`).
- No change to the public rendering path except the authenticated preview.

## Feasibility review (2026-12-19, not implemented)

Implementation was assessed and deliberately not started, because two decisions belong to other owners and a partial version would weaken the guarantee that drafts never become public:

1. **Preview on the website's own address.** The administration session cookie belongs to the administration host only; a website on its own domain never sees it. An authenticated preview therefore needs a signed, short-lived, page- and tenant-bound preview token that the public module accepts instead of a session (no cache, `noindex`, `Cache-Control: private, no-store`, token never logged or linked). Token format, lifetime, key handling and revocation are a security decision (security session) and must be agreed before any code.
2. **Where the block editor edits.** Blocks are edited as `pageblock` rows through the shared list, ordering, copy and deletion components (`Admin_Model_List_Pageblocks`, `DEEC_Model_DbTable_Entity` ordering/hierarchy). Two options:
   - *JSON tree in `pagedraft.data`* (this concept): live tables untouched, nothing can leak, but the block editor, child lists, ordering and copy need a second implementation working on JSON.
   - *Draft block rows* (e.g. a draft page row linked to its live page): the block editor stays as it is, but every reader must exclude draft rows. Public readers today: `shops` `IndexController`, `PageController`, `Model_DbTable_Page`, `Model_DbTable_Slug`, `Model_Search`, `PageByType`, `RenderPageBlocks`; administration readers that would also have to exclude or carry drafts: `MenuitemController` (page selection), `ShopController` (website copy), `SlugController`, `ShopReadiness`, `SitePages`. A single missed filter would publish or copy draft content.

   The JSON tree keeps the safety property by construction and is recommended; it is the larger change.

Until both decisions are made, the safe preparation path above stays the supported workflow.

## Migration and tests (when approved)

- New transition `1.1.9 → 1.2.0` migration creating `pagedraft` (M1 runner, `structure.sql` synchronized); no data migration needed.
- Tests: draft never public, preview only for authorized users of the owning tenant, publish transaction incl. nested blocks and deleted blocks, conflict on changed live page, discard, copy and start-page rules unchanged, cross-tenant negative cases.
