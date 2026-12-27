# Website themes

All websites (company website, product and inquiry platform, online shop) use the same templates, `css/shop.css` and the locally hosted Bootstrap 5.3.9 and jQuery 4.1.0.
A theme only changes the look through CSS custom properties, so a site keeps every fix and feature of the shared templates.

## Choosing a theme

In the administration, open the website, tab **Design**, field **Theme**. The list shows `Standard` and every stylesheet in
`css/themes/`. The public layout loads `css/shop.css` and then the chosen theme file; the body carries `dw-theme-<name>`.
A stored theme whose file is missing stays selected and the website falls back to the standard look.

## Creating a theme

Create `css/themes/<name>.css` (lowercase letters, digits, `-` and `_`). Set only the properties that differ from the standard:

```css
:root {
	--dw-site-color-primary: #1a4f7a;
	--dw-site-color-primary-hover: #133a5a;
	--dw-site-color-footer: #1a2b3c;
}
```

| Property | Used for | Standard |
| --- | --- | --- |
| `--dw-site-font-family` | Body text | System font stack |
| `--dw-site-font-family-heading` | Headings and the site name | `--dw-site-font-family` |
| `--dw-site-font-size-base` / `--dw-site-line-height` | Body text size and line height | `1rem` / `1.5` |
| `--dw-site-color-text` / `--dw-site-color-text-muted` | Text / secondary text | `#212529` / `#5b6770` |
| `--dw-site-color-text-secondary` | Explanations and labels in inquiries and menus | `#3c4650` |
| `--dw-site-color-primary` / `-hover` | Links, primary and outline buttons, active tabs, checked boxes | `#0b5ed7` / `#0950b8` |
| `--dw-site-color-primary-text` | Text on primary buttons | `#fff` |
| `--dw-site-color-accent` / `-hover` / `--dw-site-color-accent-text` | Inquiry and secondary calls to action | `#117a8b` / `#0e6574` / `#fff` (5:1; Bootstrap's lighter `#17a2b8` reached only 3:1) |
| `--dw-site-color-surface` | Page, cards, menus and panels | `#fff` |
| `--dw-site-color-surface-alt` | Breadcrumb, light sections and the start page hero | `#e9ecef` |
| `--dw-site-color-surface-subtle` / `--dw-site-color-image-bg` | Cart area / areas behind product and category pictures | `#f8f9fa` / `--dw-site-color-surface-subtle` |
| `--dw-site-color-border` | Borders of tables, lists, cart and menus | `#dee2e6` |
| `--dw-site-color-info-bg` / `--dw-site-color-info-border` | Inquiry summaries, totals and hints | `#f7fbff` / `#e3edf5` |
| `--dw-site-color-success` / `--dw-site-color-success-text` | Confirmed states; text on success badges | `#1b7030` / `#fff` |
| `--dw-site-color-warning` / `--dw-site-color-warning-bg` | Warnings as text / notice background | `#9a5b00` / `#fff8e6` |
| `--dw-site-color-danger` | Form errors and invalid fields | `#b02a37` |
| `--dw-site-color-focus` / `--dw-site-color-focus-on-dark` | Focus rings on light / on dark areas (footer, slider) | `#005fcc` / `#ffbf47` |
| `--dw-site-color-header` / `--dw-site-color-header-home` | Header on inner pages / on the start page | `#fff` / `#e9ecef` |
| `--dw-site-color-header-text` / `-hover` | Site name and navigation links | `#343a40` / `#000` |
| `--dw-site-color-footer` / `--dw-site-color-footer-text` | Footer | `#343a40` / `#fff` |
| `--dw-site-radius` | Buttons, fields and other Bootstrap corners | `.25rem` |
| `--dw-site-card-radius` | Cards | `--dw-site-radius` |
| `--dw-site-logo-max-height` | Height limit of the logo in the header | `75px` |
| `--dw-site-container-width` | Content width from 1400px window width | `1320px` |
| `--dw-site-catalog-width` | Content width of category, tag, search and product pages from 1700px window width, header and footer included; `var(--dw-site-container-width)` keeps them at the content width | `--dw-site-container-width` + `240px` (`1560px`) |

The standard colors reach 4.5:1 on the surface, the alternate surface and the information background. In 1.2.0 the standard
primary, error and success colors became slightly darker (`#0d6efd`, `#dc3545`, `#1e7b34` before), because links in the
breadcrumb and on grey sections reached only 3.8:1.

## Dark themes

A theme that sets dark surfaces declares it in a comment within its first 1024 bytes:

```css
/* dw-site-mode: dark */
:root {
	--dw-site-color-surface: #16191d;
	--dw-site-color-text: #e9ecef;
	/* … every color property, see tests/site/fixtures/themes/dark.css */
}
```

The layout then sets `data-bs-theme="dark"` on `<html>`, so Bootstrap draws arrows of selection fields, close buttons and
other built-in icons for a dark background. A dark theme must set every color property above; the complete example in
`tests/site/fixtures/themes/dark.css` is checked by `tests/site/site-themes-http.py` together with the standard theme
(contrast of all visible text, focus rings, hover states, fields, check boxes and the color mode).

## Upgrading own themes and templates from Bootstrap 4

Since 1.2.0 the public websites load Bootstrap 5.3.9 and jQuery 4.1.0 from `library/Bootstrap/` and `library/jQuery/`
(no CDN; the web server must serve both folders, as the source code archive and `.htaccess` do). A theme that only sets the
`--dw-site-*` properties above needs no change. Own CSS in a theme or own template files that use Bootstrap 4 class names
or attributes must be updated, otherwise menus, dialogs and spacing stop working:

| Bootstrap 4 | Bootstrap 5 |
| --- | --- |
| `data-toggle`, `data-target`, `data-dismiss`, `data-ride`, `data-slide` | `data-bs-toggle`, `data-bs-target`, `data-bs-dismiss`, `data-bs-ride`, `data-bs-slide` |
| `sr-only`, `sr-only-focusable` | `visually-hidden`, `visually-hidden-focusable` |
| `ml-*`, `mr-*`, `pl-*`, `pr-*`, `float-left/right`, `text-left/right` | `ms-*`, `me-*`, `ps-*`, `pe-*`, `float-start/end`, `text-start/end` |
| `form-group`, `custom-select`, `custom-control custom-checkbox`, `input-group-append/prepend` | `mb-3`, `form-select`, `form-check`, the button directly in `input-group` |
| `btn-block`, `badge-primary`, `font-weight-bold`, `no-gutters`, `embed-responsive` | `w-100`, `text-bg-primary`, `fw-bold`, `g-0`, `ratio ratio-16x9` |
| `close` button, `jumbotron`, `card-deck`, `media` | `btn-close`, a section with own spacing (`p-5 rounded-3`), a `row`/`col` grid, `d-flex` |

Scripts: the Bootstrap 5 bundle opens dialogs, menus and carousels from the `data-bs-*` attributes without own code;
`bootstrap.Modal.getOrCreateInstance(element).show()` replaces `$('#id').modal('show')`. jQuery 4 no longer offers
`$.trim`, `$.isArray`, `$.parseJSON`, `$.type`, `$.isFunction` and `$.now`; use `String.prototype.trim`, `Array.isArray`,
`JSON.parse`, `typeof` and `Date.now`. The shared templates, `js/shops.js` and the CMS blocks are already converted;
`tests/site/frontend-assets-http.py` and `tests/site/accessibility-http.py` check them.

## Website favicon

Each website can have its own icon ("Website-Symbol (Favicon)" in the design settings): a published PNG, GIF, WebP or
JPEG picture of the tenant from the public media picker; SVG is refused. Public pages link it with `<link rel="icon">`.
Without one, the browser keeps the installation's `favicon.ico`. It is never derived from the logo.

## Open points

- Company themes for DEEC, BERGCOLD and RENOCOLD: the repository holds no approved brand colors, fonts or logos for them.
  Create these themes only from values the companies have approved.

Rules for themes:

- Keep at least 4.5:1 contrast for text colors against every background they appear on (`--dw-site-color-primary` on the surface, the alternate surface and the information background, `--dw-site-color-primary-text` on `--dw-site-color-primary`, footer text on footer background) and at least 3:1 for borders of fields and focus rings. Check a new dark theme with `python3 tests/site/site-themes-http.py css/themes/<name>.css`.
- Use only colors, fonts and logos that the company has approved; the logo is set per website in the **Design** tab.
- Load fonts from the website itself; do not add external font or script services without a privacy review.
- Do not override layout, component or form rules in a theme. If a site needs a different structure, extend the shared templates or add a property here.
