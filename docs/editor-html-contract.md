# HTML editor contract (phase 4B)

The central `Zend_View_Helper_TinyMCE` configures the local Community editor. `js/editor.js` mounts textarea `.editor` fields, loads the core once, handles dynamic additions/removal and uses the existing synchronous `edit()` response contract. It does not introduce another save service.

## Existing consumers and persistence

Sales quote/order/invoice/delivery/credit/reminder and purchase inquiry/order forms expose header/footer editors; processes use the same pattern. Items use formatted description fields. Admin CMS page, category, tag, shop and `DEEC_Site_Block` fields have their own HTML schemas. The email composer body is an editor and explicit send reads `getContent()` through the existing composer. Contact and campaign pages also call the helper, but their ordinary notes/description fields are not automatically converted into editors: only the actual `.editor` class opts a field in. Existing popup/Plain views use the same helper.

`DEEC_Form` escapes textarea values. The editor compares its normalized initial DOM content without submitting it. Untouched textarea values remain the original bytes, including on native form serialization. Actual editing may normalize HTML; only a positive existing `ok`/`saved` response updates the auto-save cache. Invalid, rejected, missing or ambiguous responses retain the unsaved/error state. Each editor has its own debounce timer. Native TinyMCE submit/unload hooks are disabled: actual input synchronizes the textarea without prematurely clearing editor dirty state before a server response. Readonly/disabled controls and removed fields cannot auto-save. A form or field with `data-autosave="false"` updates its textarea for explicit/native submission and never calls `edit()` automatically.

## HTML and rendering boundaries

The client allowlist remains the previous paragraphs/headings, strong/emphasis, spans/divs, lists, links and images with the previous explicit attributes and CSS properties. `styleselect` becomes `styles`; lists/link/code remain the only configured plugins. No premium plugin, image uploader, new URL scheme or embedded-content allowance is added. TinyMCE 8's DOMPurify filtering remains enabled.

Server filtering remains schema-specific. `DEEC_Filter` HTML fields pass through the existing tag/attribute/style/URL sanitization, including managed-media-only rules where configured. Other document header/footer and email fields have existing string/send contracts; the editor does not turn them into a newly generalized HTML schema. Public CMS/shop rendering has additional existing content rules. PDF and email use their existing renderers and attachment/media access checks. No server allowlist or publication/tenant gate is broadened. Historical stored HTML and archived PDFs are not rewritten.

## License and local sources

TinyMCE 8.11.1 is used under GPL-2.0-or-later, choosing GPLv3 for combination with DEWAWI GPL-3.0-or-later. DOMPurify 3.5.0 permits Apache-2.0 or MPL-2.0; the GPLv3-compatible Apache option is used. The official German Community translation accompanies this Community release; English is built into TinyMCE. No commercial/premium language package is used. Upstream copyright and license notices remain intact.

`library/TinyMCE/source.html`, linked from the editor status bar, offers the full license, exact upstream source archives, build scripts/lockfile, bundled DOMPurify source, translation source, integration JavaScript and integration source archive. `library/TinyMCE/sources.json` records origin and hashes. Sources are served locally with the runtime rather than depending on a later upstream download. The source archive is for recipients to study/rebuild; no new application build platform or runtime dependency is introduced.

GPL permits commercial operation. Serving JavaScript conveys copies and retains the corresponding-source and notice obligations. Ordinary server-only SaaS operation does not by itself add an AGPL-style network-source requirement. Redistributed copies of DEWAWI remain subject to its GPL terms. Later deployments must ship the matching local sources, licenses and integration archive alongside the runtime and must not add conflicting restrictions. No commercial license was purchased and no production deployment is part of this work.

Official references checked on 2026-12-06: [Community changelog](https://www.tiny.cloud/docs/tinymce/latest/changelog/), [support policy](https://www.tiny.cloud/docs/tinymce/latest/support/), [migration](https://www.tiny.cloud/docs/tinymce/latest/migration-from-5x-to-8x/), [GPL configuration](https://www.tiny.cloud/docs/tinymce/latest/license-key/), [Community language packs](https://www.tiny.cloud/get-tiny/language-packages/), [GPL compatibility](https://www.gnu.org/licenses/gpl-faq.html#v2v3Compatibility). Premium support end dates are not a promise of free Community maintenance; monitor the latest 8.x Community security releases.
