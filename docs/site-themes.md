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
| `--dw-site-color-text` / `--dw-site-color-text-muted` | Text / secondary text | `#212529` / `#5b6770` |
| `--dw-site-color-primary` / `-hover` | Links, primary and outline buttons, active tabs | `#0d6efd` / `#0a58ca` |
| `--dw-site-color-primary-text` | Text on primary buttons | `#fff` |
| `--dw-site-color-accent` / `-hover` / `--dw-site-color-accent-text` | Inquiry and secondary calls to action | `#117a8b` / `#0e6574` / `#fff` (5:1; Bootstrap's lighter `#17a2b8` reached only 3:1) |
| `--dw-site-color-surface-alt` | Breadcrumb and light section backgrounds | `#e9ecef` |
| `--dw-site-color-header` / `--dw-site-color-header-home` | Header on inner pages / on the start page | `#fff` / `#e9ecef` |
| `--dw-site-color-header-text` / `-hover` | Site name and navigation links | `#343a40` / `#000` |
| `--dw-site-color-footer` / `--dw-site-color-footer-text` | Footer | `#343a40` / `#fff` |
| `--dw-site-radius` | Button corners | `.25rem` |

Rules for themes:

- Keep at least 4.5:1 contrast for text colors against their background (`--dw-site-color-primary` on white, `--dw-site-color-primary-text` on `--dw-site-color-primary`, footer text on footer background) and at least 3:1 for borders of fields and focus rings.
- Use only colors, fonts and logos that the company has approved; the logo is set per website in the **Design** tab.
- Load fonts from the website itself; do not add external font or script services without a privacy review.
- Do not override layout, component or form rules in a theme. If a site needs a different structure, extend the shared templates or add a property here.
