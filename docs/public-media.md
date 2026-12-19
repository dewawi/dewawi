# Public media and the media selection

Website pages, shops and other public views show pictures and offer downloads. These files are
*public media*. They are kept apart from everything private:

| Kind | Where | Who sees it |
|---|---|---|
| documents of the library (*Unterlagen*) | `files/library/<tenant>/…` (or the old place before the storage check) | only users the library permits; never under a public address |
| files of a record | the library (record documents) or the legacy record folders under `files/` | with the permission of the record |
| mail attachments | `files/mail/`, `files/attachments/` | with the permission of the mailbox |
| **public media** | `media/<d1>/<d2>/<tenant>/<folder>/…` | **everyone**, on every site of the tenant |

Every file under the media folder of a tenant is public: the sites deliver it through the stored-file
route (`Contacts_AttachmentController::fileAction`) after
`Contacts_Model_DbTable_Emailattachment::getPublishedFilePath()` has accepted it. That rule did not
change: the folder of the tenant of the site only, valid names per segment, no hidden or link
entries, no server-side or active types (PHP, executables, HTML, JavaScript, XML, `.inc`, `.ini`,
`.sql`, `.log`). Existing addresses (`/media/images/…`, `/media/<d1>/<d2>/<tenant>/…`, the size
variants `300/`, `500/`, `800/`, `1000/`) stay as they are.

Publishing means: a file is put into this folder. A document of the library is never published by
choosing it; it becomes public only as a **copy**, after a deliberate confirmation (see below).

## The selection (for developers)

A form field becomes a media field with one attribute; nobody types a path or an id:

```php
// in the view of the page, once (loads js/media-picker.js and css/media-picker.css, administrators only):
<?= $this->MediaPicker() ?>
// on the field (DEEC_Form element attributes or plain HTML):
<input type="hidden" name="image" id="image" value="/media/website/hero.png" data-media-picker="image">
<textarea name="gallery" id="gallery" data-media-picker="image" data-media-multiple></textarea>
<input type="hidden" name="logo" id="logo" value="logo.png" data-media-picker="image" data-media-base="header">
<input type="hidden" name="download" id="download" value="" data-media-picker="file">
```

| Attribute | Meaning |
|---|---|
| `data-media-picker` | `image` (jpg, jpeg, png, gif, webp, svg) or `file` (every public type, pictures included) |
| `data-media-base` | optional folder the value is relative to (`header` for the shop logo: the value stays a bare file name) |
| `data-media-multiple` | several values, one per line, in the order chosen |

The field is shown as a card (preview, name, *Ändern*/*Auswählen*, *Entfernen*); choosing or removing
writes the value and triggers `change`, so the existing auto-save stores it like any other field.
Fields added later (AJAX) are set up with `window.initMediaPickerFields(container)`.

**Stored value**: `/media/<path below the tenant folder>` (for example `/media/website/hero.png`),
without the front-controller base URL and without the tenant folder; with `data-media-base` the path
below that folder (`logo.png`). Values written earlier with the tenant folder
(`/media/3/1/31/images/a.png`) or with the base URL of the installation (`/erp/media/…`) are understood
and shown; addresses with a host (`https://…`, `//…`) are not media of the tenant. The selection writes
the short form.

**Server check when saving** (required; the browser check is a convenience):

```php
$value = Application_Service_PublicMedia::admin()->reference($input, 'image');          // '' stays ''
$logo = Application_Service_PublicMedia::admin()->reference($input, 'image', 'header'); // bare file name
```

`reference()` returns the canonical value or throws `DomainException('MEDIA_UNAVAILABLE')` (translated
in `languages/*/admin/media.php`: the file is missing, not public, of another tenant, of a type the
field does not take, or the reference was manipulated). Keep the stored value in that case. `admin()`
returns `null` without an authenticated administrator of the tenant; `referenceList()` checks
several values. Auto-saved fields report it to the browser as `MESSAGES_MEDIA_UNAVAILABLE` from
`languages/*/default/messages.php`, because the browser messages are loaded in every module.

**Unavailable**: a stored value that is no longer public (deleted, withdrawn, foreign) is shown in the
card as *Nicht verfügbar* with the hint to choose another file; the public page simply finds no file
(404), as before.

## Uploading, publishing a document, withdrawing

- **Upload** in the dialog: into `media/<tenant>/website/`, checked by content (`DEEC_Directory`),
  sanitized names (umlauts transliterated, `-1`, `-2` instead of overwriting), the same bytes in the
  folder are reused. The dialog says that uploaded files are public at once.
- **Publish from documents** (*Aus Unterlagen veröffentlichen*): administrators who manage the
  library search a document, see its current version and must tick *Ich habe geprüft, dass diese
  Unterlage öffentlich gezeigt werden darf*. Only then the current version is read with the
  library's own checks (permission, withdrawal, SHA-256 and size of the stored content) and copied
  to `website/` under the document title; the library log records `published`. The original stays
  private; folders or the whole library cannot be published at once.
- **Withdraw** (*Veröffentlichung zurückziehen*): only files of `website/`, and only while no page
  block, page, footer or shop logo of the tenant refers to them, also in a page draft not published
  yet (the dialog names the uses, drafts as *Entwurf*). The file is deleted from the media folder; the
  document in the library stays, its log records `unpublished`. Other folders (item images, logos uploaded elsewhere) are managed where they belong.

## Routes and permissions

`admin/media/select`, `get`, `preview` (GET) and `upload`, `publish`, `withdraw` (POST with the
CSRF header) answer only an authenticated administrator of the tenant (`user.admin` and the admin
ACL); the tenant is the one of the session, never a parameter. Publishing additionally needs the
manager role of the library of the same tenant. `preview` delivers only public media of the tenant
(sandboxed, `nosniff`); `get` never reveals stored paths. Listing is paged (40 per page, at most
20 000 entries scanned per request) and does not read the database.

Tests: `tests/media/run.py` (isolated MariaDB, the service, HTTP, rights, delivery, the documents
before their update and Chromium in German and English at 1280 and 390 pixels).
