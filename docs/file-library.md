# File and media management: inventory and replacement matrix

Working matrix for replacing the legacy file and media managers with the central documents
(*Unterlagen*, [documents.md](documents.md)) step by step. It lists every actual integration found in
the code, who owns the files, who may act, how the files are referenced and deleted, what replaces
the integration and which test covers it. Update the row when an integration is switched over; an
integration counts as replaced only when its row names the new way and a passing test.

Searched: views, partials and view helpers, forms (`DEEC_Form` definitions, `DEEC_Site_Block`),
`js/global.js`, `js/filemanager.js`, `js/editor.js` and the TinyMCE helper, CSS, the routes in
`application/Bootstrap.php` and `.htaccess`, `MediaController`, `Contacts_AttachmentController`,
`Contacts_Model_DbTable_Emailattachment`, `DEEC_Directory`, the technical item files, the document
archive, installer, backup and release tools.

## The legacy managers

Both managers are the bundled Responsive FileManager (`library/FileManager`, `library/MediaManager`,
shared assets in `library/ManagerAssets`). Their PHP files are never reached directly: `.htaccess`
and the route `file-manager` (`Bootstrap::_initFileManagerRoutes()`) send only
`library/(FileManager|MediaManager)/(dialog|upload|execute|ajax_calls|force_download).php` to
`MediaController::managerAction()`, which checks the session, the account, the owner tenant of the
module, the route permission, the edit permission for writes, CSRF for every POST and the folder
(never `files/documents`, `files/mail`, `files/library`, `files/import`).

The context (folder, record, owner, writable) is kept **once per session** in the namespaces
`FileManager` and `MediaManager`, written by the view helpers `FileManager()` and `MediaManager()`
whenever a page calls them. The page opened last decides the folder of every manager dialog that is
still open: a known weakness the replacement removes (the target travels with every request).

Operations the configuration enables when writable (`library/*/config/config.php`): upload, create,
rename and delete files and folders, duplicate, copy/cut/paste of files and folders, extract
archives, change permissions (chmod), preview, create and edit text files, image editor (TUI),
download. Without write access: list, preview and download only.

| Operation of the legacy manager | Replacement in the documents |
|---|---|
| Upload files, upload a folder | *Hochladen* in the selection dialog and on `/documents` (checked upload of task A, also whole folders) |
| Create, rename, move folders | logical folders on `/documents` (no physical paths) |
| Rename a file | title and details of a document (the original name of each version is kept) |
| Delete a file | per use *Aus diesem Vorgang entfernen*; in the library *Aus Ordner nehmen* and *Zurückziehen*; never deleting a referenced version |
| Copy/cut/paste, duplicate | placing a document in another folder (no copy of the bytes); attaching it to another record |
| Download, preview | authorized download per version (`/documents/file`, record route for attachments) |
| Extract archive | not offered: ZIP is stored as a file only (see documents.md, formats) |
| chmod files/folders | not offered: the store is private and owned by the application |
| Create/edit text files | not offered for documents; the legacy manager keeps it until its row is replaced |
| Image editor (TUI) | not offered for documents; stays with the media manager (see below) |

## Matrix of integrations

Owner: the tenant whose folder or table holds the file (`client.modules[...]` decides for shared
modules). Reference: how the record finds its files. Delete: what removes a file today.

### File manager shown as a tab or frame (`dialog.php?type=0`)

| Module, page | Helper / dialog | Files | Storage | Owner | Actions | Visibility | Reference | Delete | New integration | Regression test |
|---|---|---|---|---|---|---|---|---|---|---|
| contacts/contact edit (tab *Dateien*) | `Contacts_View_Helper_Files`, partial `contact/document-files` | any upload | `files/contacts/<getUrl(contact, contacts owner)>` | contacts owner tenant (parent/child) | edit permission of the contact | users who may view the contact; sales PDFs and mail attachments of the contact in the same folder are hidden in the manager (`hidden_files`) | folder by contact id | manager delete | **Switched (pilot)**: block *Unterlagen* first (view helper `RecordDocuments`, [documents of a record](documents.md#documents-of-a-record)): *Aus Unterlagen hinzufügen*, *Dateien hochladen* (files of the contact only), *Entfernen*/*Zurückziehen*; the legacy frame stays below as *Ältere Dateien* for the existing files until they are taken over | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py`; legacy: `tests/security/contact-file-manager.php` |
| items/item edit (tab *Dateien*, only when the folder is writable) | `Items_View_Helper_Files` | images, data sheets, technical sources | `files/items/<getUrl(item, items owner)>`; `technical/` = calculation sources | items owner tenant | edit permission of the item | users who may view the item; `technical/` read only through the stored-file route | folder by item id | manager delete (`technical/` refused for writes outside view) | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien*; `technical/` calculation sources stay in the item folder | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot); legacy: `tests/security/item-file-manager.php` |
| items/inventory edit | two frames, one with `controller=item` | as items | `files/items/<url(inventory id)>` | tenant | edit | – | the inventory id is used in the item path | manager delete | verify use before replacing; no data moved | – |
| items/itemlist edit | frame `controller=item` | as items | `files/items/<url(itemlist id)>` | tenant | edit | – | itemlist id in the item path | manager delete | verify use before replacing | – |
| sales: quote, salesorder, invoice, deliveryorder, creditnote, reminder (edit and view) | `Sales_View_Helper_Files` | files of the contact | `files/contacts/<url(contact, tenant)>`, else `uploads/…` read only | tenant (`client.id`, not the contacts owner) | edit of the document; view pages read only | as the contact | the contact of the document | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot); legacy: `tests/sales/*` (document views) |
| purchases: quoterequest, purchaseorder (edit and view) | `Purchases_View_Helper_Files` | as sales | as sales | tenant | as sales | as sales | contact | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| processes/process edit and view | `Processes_View_Helper_Files`, frame | as sales | contact folder | tenant | edit; view read only | as sales | contact | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| tasks/task view | frame | – | default `uploads/<tenant>`, refused by `MediaController` outside admin | – | – | – | – | – | dead entry: remove with the replacement of processes | – |
| campaigns/campaign edit | `Campaigns_View_Helper_Files` | attachments of a campaign | `files/campaigns/<url(campaign)>` | tenant | edit | campaign users | folder by campaign id | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| admin/tag edit | frame `controller=item` | tag image | `uploads/<tenant>/` (admin) | tenant | administrators | admin | image field holds the file name (`files/images/`) | manager delete | media selection (B6) | – |

### File manager initialized only (no frame, no picker field)

admin: category, client, country, currency, deliverytime, footer, manufacturer, menu, menuitem,
page, paymentmethod, shippingmethod, slide, taxrate, template, uom, user, warehouse; items:
ledger, pricerule; contacts: download, downloadset; users/user edit.

These pages call `$this->FileManager()` but show no dialog: no frame, and no form field with
`data-filemanager`. The call only rewrites the session context (and so changes the folder of a
manager open in another tab). Replacement: remove the call once no other integration needs the
session context. `users/user edit` is the only allowed `uploads/` folder outside admin
(`uploads/<tenant>/users/<id>`), but has no dialog either.

### Media manager

| Module, page | Integration | Files | Storage | Owner | Actions | Visibility | Reference | New integration | Test |
|---|---|---|---|---|---|---|---|---|---|
| admin/media (*Medienverwaltung*) | frame `MediaManager/dialog.php` | images, public files | `media/<tenant>/…` | tenant | administrators | public: published through `getPublishedFilePath()` | URLs in CMS blocks, shops, items, categories | **B6 available**: the media selection (`data-media-picker`, `admin/media/select`, [public-media.md](public-media.md)) with upload, explicit publishing from the documents and withdrawal while unused; the legacy page stays until every caller uses the selection (B7) | `tests/media/run.py` |
| admin/pageblock edit, admin/shop edit | formerly the picker field `image` of `DEEC_Site_Block` (`data-filemanager="media"`) and the shop logo through the file manager | block images (hero, image_text, card), website logo | `media/…` (logo: `media/…/header/`) | tenant | administrators | public (CMS) | the URL in the block's JSON; the logo file name (base `header`) | **Switched** (a190a915): `data-media-picker` fields with `MediaPicker()`, server check `PublicMedia::reference()` in `beforeEditSave`, the previous value stays when a file is unavailable; public downloads as link targets of blocks (e3f68081) | `tests/media/run.py`, `tests/site/media-fields-http.py`, `tests/site/link-targets-http.py`, `tests/site/cms-structure.php` |

### Editors and other entries

- TinyMCE (`Zend_View_Helper_TinyMCE`): plugins `lists link code`, no image or file picker,
  `paste_data_images` off. No manager integration; nothing to replace.
- Stored-file route `(files|media|cache)/…` → `Contacts_AttachmentController::fileAction()`:
  public files by `getPublishedFilePath()`, private ones by `canReadStoredFile()` (contact, item,
  item images, document caches, item previews). Thumbnails of the managers in `cache/thumbs/files|media`
  are checked like their originals. Keep until every reference uses the new routes.
- `files/attachments/…` → `downloadAction()` (attachments of sales documents and mails).

## Data areas

| Area | Decision |
|---|---|
| `files/library/<tenant>/<xx>/<sha256>` | the one private store of new general content (task A); never served directly |
| `library/` | source code only |
| `files/mail/`, `files/attachments/` | mail originals, drafts, send files and existing attachments keep their purpose and protection; an explicit take creates a library entry |
| `files/documents/` | document archive of issued documents: unchanged |
| `files/contacts/`, `files/items/`, `files/campaigns/` | legacy record folders: stay readable as they are; new uploads at switched-over records go to the library as record attachments; `files/items/…/technical/` stays with the technical files |
| `media/` | public media: existing URLs stay; the library never serves private files under a public address |

Hosting: no folder outside the installation, no object storage, daemon, Composer or SSH in daily
operation; no general move of `files/`.

## Shutdown status of the legacy entries (B7)

The legacy entries `dialog`, `upload`, `execute`, `ajax_calls` and `force_download` stay open: they
still serve the existing files of every record folder, and nothing is moved without an explicit
take-over. They can be closed per manager only when its list below is empty and the existing files
have been taken over (or are offered read-only through the stored-file route).

**File manager** (`library/FileManager`), callers left:

- *Ältere Dateien* below the documents block in the tab *Dateien* of contacts, items, sales and
  purchase documents, processes and campaigns (the existing files of the record folders);
- frames without a documents block: items/inventory edit, items/itemlist edit, processes/process
  view, tasks/task view (dead entry, see the matrix), admin/tag edit (tag image, moves with B6);
- the session context written by `$this->FileManager()` on 49 pages (most of them only
  initialize it, see *File manager initialized only*).

**Media manager** (`library/MediaManager`), callers left: the page admin/media (*Medienverwaltung*,
`media/index.phtml` through the view helper `MediaManager()`) only. The block images and the website
logo use the media selection (B6, [public-media.md](public-media.md)); no field of the application
carries `data-filemanager` any more, the handler for it in `js/global.js` is unused. The media manager,
its entries and that handler stay until the page admin/media is replaced as well (it still offers
folders, renaming and deleting outside `website/`, which the selection deliberately does not);
closing them is a separate decision (B7), not part of B6.

**Uploading whole folders at a record (B4)** is still open: *Dateien hochladen* in the documents block
of a record takes several files, not a folder; whole folders are taken by the documents page only. The
media selection does not need it.
