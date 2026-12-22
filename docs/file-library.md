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
`FileManager` and `MediaManager`, written by the view helpers `FileManager()` and `MediaManager()`.
Only pages that show the manager call them (`tests/library/legacy.php`), and the folders of items
and contacts are opened only from the item or contact mask: other pages of these modules are refused,
so the record, its tenant and the rights are checked on every request.

Known limitation until the frames are replaced: with two manager windows open, uploads land in the
folder of the record opened last. Both records are ones the user may change; the documents block
does not have this weakness (every request names its record).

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
| items/item edit (tab *Dateien*; the frame only when the folder is writable) | `Items_View_Helper_Files` | images, data sheets, technical sources | `files/items/<getUrl(item, items owner)>`; `technical/` = calculation sources | items owner tenant | edit permission of the item | users who may view the item; `technical/` read only through the stored-file route | folder by item id | manager delete (`technical/` refused for writes outside view) | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien*; `technical/` calculation sources stay in the item folder | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot); legacy: `tests/security/item-file-manager.php` |
| items/inventory edit, items/itemlist edit | none (formerly frames commented out or never shown) | – | – | – | – | – | – | – | **Removed** (b37c9730): the pages set the folder of the item with their own id; `MediaController` refuses such contexts | `tests/library/legacy.php`, `tests/security/item-file-manager.php` |
| sales: quote, salesorder, invoice, deliveryorder, creditnote, reminder (edit and view) | `Sales_View_Helper_Files` | files of the contact | `files/contacts/<url(contact, tenant)>`; without a contact no frame (`MediaController` refuses `uploads/…` for records) | tenant (`client.id`, not the contacts owner) | edit of the document; view pages read only | as the contact | the contact of the document | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot); legacy: `tests/sales/*` (document views) |
| purchases: quoterequest, purchaseorder (edit and view) | `Purchases_View_Helper_Files` | as sales | as sales | tenant | as sales | as sales | contact | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| processes/process edit and view | `Processes_View_Helper_Files`, frame | as sales | contact folder | tenant | edit; view read only | as sales | contact | manager delete | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| tasks/task edit and view | none (formerly a frame in the view only) | own files of the task | library (record attachments) | tenant | every user of the tenant (tasks have no rights of their own) | users of the tenant | record id | whoever added the document and the tenant's administrators, separate from deleting the task, which nobody may (see `tests/deletion/status.md`); nothing is deleted | **Switched**: block *Unterlagen* (`RecordDocuments`) below the form of the edit page and in the tab *Dateien* of the view; the dead frame (it opened no folder) and its `FileManager()` call removed; no *Ältere Dateien*, as tasks never had a folder | `tests/library/flow.py` (block, upload, folder, rights); the page itself: `tests/mail/erp_app_http.py` |
| items/inventory edit (stock booking), items/itemlist edit, contacts/contactperson | – | – | – | – | – | – | – | – | **No block, by decision**: a stock booking is documented on its delivery note or order (a block would widen the record contexts the mail and the documents share); an item list has no files tab; a contact person has no mask of its own (edited in the contact). Item lists and contact persons stay record types for attachments taken from messages | – |
| campaigns/campaign edit and view | `Campaigns_View_Helper_Files` | attachments of a campaign | `files/campaigns/<url(campaign)>` | tenant | edit | campaign users | folder by campaign id | legacy files: manager delete; documents: whoever added them and the tenant's administrators, also on a completed or cancelled campaign; nothing is deleted | **Switched**: block *Unterlagen* (`RecordDocuments`) first, legacy frame below as *Ältere Dateien* | `tests/mail/record_documents.php`, `tests/mail/record_documents_flow.py` (block and rights; the mask itself: contact pilot) |
| admin/tag edit | none (the image tab is commented out) | tag image (`tag.image`, not shown on the website or in shops) | – | tenant | – | – | – | – | **Removed** (b37c9730): no selection needed while the field is unused | `tests/library/legacy.php` |

### File manager initialized only (no frame, no picker field)

None left. The admin edit pages (category, client, country, currency, deliverytime, footer,
manufacturer, menu, menuitem, page, paymentmethod, shippingmethod, slide, taxrate, template, uom, user,
warehouse), items ledger and pricerule, contacts download and downloadset and users/user edit called
`$this->FileManager()` without showing a dialog; the call only rewrote the folder of a manager open in
another tab. Removed in 99fae377; `tests/library/legacy.php` keeps it so.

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
  purchase documents, processes and campaigns (the existing files of the record folders), only
  where the record's folder holds a file the manager lists
  (`Zend_View_Helper_FileManager::older()`: not dotfiles, `config.php` or a contact's issued originals,
  never the tenant's general `uploads/`); items always (images and technical sources need the manager
  until the media selection and the technical files take them over);
- none without a documents block any more: the view of a process shows the same tab *Dateien* as its
  edit page, the dead frame of the task view is replaced by the documents block.

**Media manager** (`library/MediaManager`), callers left: the page admin/media (*Medienverwaltung*,
`media/index.phtml` through the view helper `MediaManager()`) only. The block images and the website
logo use the media selection (B6, [public-media.md](public-media.md)); no field of the application
carries `data-filemanager` any more, the handler for it in `js/global.js` is unused. The media manager,
its entries and that handler stay until the page admin/media is replaced as well (it still offers
folders, renaming and deleting outside `website/`, which the selection deliberately does not);
closing them is a separate decision (B7), not part of B6.

**Uploading whole folders at a record (B4)** is available: *Ordner hochladen* in the documents block of
a record takes a folder with its subfolders through the same checked import as the documents page
([documents.md](documents.md#documents-of-a-record)). The media selection does not need it.
