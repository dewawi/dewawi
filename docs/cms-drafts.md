# CMS: drafts and published content

Status 2026-12-19: drafts are implemented for 1.2.0 (migration `1.1.9-1.2.0/037-page-drafts.sql`, `Admin_Service_PageDraft`); the preview below is a separate step.

## Behaviour

- **Unpublished pages** (`page.activated = 0`) are edited directly as before: they are not public, so no draft is needed.
- **Published pages** are edited in a draft. Opening the page editor creates the draft from the published page and its blocks: `pagedraft` holds the drafted page fields (`Admin_Service_PageDraft::FIELDS`: title, image, header, footer, content, meta title, description and keywords) and `basehash`, the hash of the published state it started from; `pagedraftblock` mirrors `pageblock` (`liveid` is the published block or 0 for a new one, `parentid` refers to the draft block).
- **Auto-save** writes those fields and every block change into the draft through the usual auto-save (`data-*`, CSRF, JSON `{ok, values, fields, message}`). The block editor is the same one: `Admin_PagedraftblockController` extends `Admin_PageblockController` and only switches the table. Address (slug), parent, start page, ordering and *Veröffentlicht* of the page itself are not drafted; they keep their existing checks and take effect at once.
- **Public readers never read the draft tables**: website, sitemap, search, SEO metadata, menus and the website copy keep reading `page` and `pageblock`.
- **Status** in the editor: *Nicht veröffentlicht*, *Veröffentlicht* (draft without own changes) or *Unveröffentlichte Änderungen* with **Änderungen veröffentlichen** and **Änderungen verwerfen** (with a confirmation, since it cannot be undone). A draft without own changes is taken over again from the published state each time the editor opens, so it never hides newer published content.
- **Publishing** (POST with the CSRF token) runs in one transaction under a row lock of the page: it refuses with `MESSAGES_PAGE_DRAFT_CONFLICT` when the published state no longer matches `basehash` (changed elsewhere meanwhile; the draft stays), writes the page fields, updates blocks that still exist with their ids, creates new ones parents first, marks removed ones deleted, and removes the draft. Publishing never activates a page or a website, never changes addresses, redirects or the start page, and leaves block pictures and links as checked when they were saved (public media of the tenant, internal link targets).
- **Discarding** removes the draft only; the published page stays unchanged.
- **Old links and requests**: opening a published block of a page that is edited in a draft leads to its draft block; an auto-save to a published block of such a page is refused with `MESSAGES_PAGE_DRAFT_REQUIRED` and changes nothing.
- **Tenants and rights** as for `page`/`pageblock`: every draft query is limited to the tenant; editing, publishing and discarding belong to the administrators of the tenant, like the rest of the website administration. There is no separate approval right yet.
- **Deletion**: drafts and their blocks are removed physically on publishing and discarding; the foreign keys (`RESTRICT`) keep a draft from losing its page and a draft block from losing its draft.

## Preview (security contract v1)

Implemented 2026-12-19 by the security session: `DEEC_Site_Preview` (token, checks, response headers, cookie options) and the resolution of a website that is not active yet for its preview path (`DEEC_Site_Resolver::resolvePreview()`, `Bootstrap`). The preview controller (`Shops_PreviewController`), the editor button and the texts belong to the website integration.

**Flow**

1. The page editor in the administration calls `DEEC_Site_Preview::issue($db, $userId, $pageId)` in a POST request with the CSRF token, and answers with a form that the browser submits at once to `action` (`<website address>/site-preview/<page>`) with the field `token`. One click; no second login and no confirmation.
2. The website answers the POST with `accept()`. If it succeeds, it sets the cookie `dewawi_preview` with the options of `cookie()` and redirects (303) to the same path. Every GET there reads the cookie and calls `accept()` again; reloading works until the token expires.
3. Every preview response, refusals included, gets `headers()`: `Cache-Control: private, no-store, max-age=0`, `X-Robots-Tag: noindex, nofollow, noarchive`, `Referrer-Policy: no-referrer`.
4. If `accept()` returns null, the response shows no draft and no unpublished content, only the message that the preview is no longer valid and has to be opened again in DEWAWI. A missing or invalid preview never leads to delivering unpublished content.

**Token**

- Sealed with the installation key (`DEEC_Mail_Credentials`, purpose `preview`, bound to website and page), unreadable and not stored. Claims: version, tenant, website, page, issuer, expiry; lifetime one hour (`LIFETIME`).
- Never in an address, a link, a log or an error message: it travels in the POST body and then in the cookie, which is `HttpOnly`, `Secure` on https, `SameSite=Lax` and limited to the path of this one page's preview.
- Issuers: active administrators of the page's tenant (own tenant or one of its children) and the operator (`DEEC_SystemOperator::administers()`); ordinary users, administrators of other tenants and of a child for its parent are refused (`MESSAGES_PREVIEW_UNAVAILABLE`).

**Checked again on every request:** seal and version, exact claims, expiry (also a lifetime too long), website and tenant of the requested address, page, page and website not deleted, and that the issuer still administers the page's tenant. So the preview ends at once when the issuer is deactivated, deleted or loses the administration, when the page or website is deleted, and with a new installation key.

**Websites and addresses**

- The token belongs to one website and one page: the preview path of another website or page, a changed token or one of another purpose is refused.
- A website that is not active yet is resolved for its preview path only, when exactly one inactive website matches, no active website uses the address, the operator file `configs/site.ini` names the administration's addresses (without it no inactive website is previewed) and the website's address is not one of them ([website addresses](site-domain-verification.md)). Every other path of such an address stays unknown (404) as before. An active website answering a path above the preview path (e.g. at the root of the host) takes the request, so an inactive website below it cannot be previewed.
- Passing the preview on is not supported: the address contains no token. Whoever has to see a draft needs an account that may edit the page.

**For the website integration (W5):** when drafts exist, `issue()` adds the draft and its revision to the claims (version 2) and `accept()` refuses a discarded or replaced draft; the preview renders the draft through the normal templates, never the live tables. `tests/security/site-preview-db.py` covers the cases above and must stay green.

## Tests

- `tests/site/page-drafts-http.py`: draft never public, auto-save of fields and blocks into the draft, nested, new and removed blocks, publish, discard, conflict after a change elsewhere, stale editor requests, unpublished pages edited directly, tenant isolation.
- `tests/install/migrations/catalog.py` (fresh installation equals the upgrade through 037), `tests/deletion/` (deletion route of `pagedraftblock`), `tests/ui/admin-navigation.php`.

## Out of scope

- No version history or rollback of older states.
- No drafts for products, categories, menus or website settings; they keep their own publication flags.
- Copying, sorting or deleting a published block through older list actions while a draft is open is not drafted; publishing then refuses with the conflict message because the published state changed.
