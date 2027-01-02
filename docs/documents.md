# Documents (Unterlagen)

*Unterlagen* in the main menu is the tenant's central, private store of documents: data sheets,
manuals, certificates, price lists, drawings and other files. It is a function of the tenant of its
own, reachable at `/documents` without a mailbox and without access to the AI, so that purchasing,
sales, stock, engineering, item management and other modules can use the same stock later. Email
(suggestions, AI excerpts, search on a message) is one of its users.

One check (`Application_Service_Documents`, `application/services/Documents.php`) decides for every
use: the documents page, the search on a message, suggestions, the AI excerpts and downloads. Files
are stored once per tenant, content-addressed by their SHA-256, in the protected library
`files/library/<tenant>/<xx>/<sha256>` (see [File storage](#file-storage-fileslibrary)); a document in
several folders and the same file uploaded twice are never copied.
The tables are named for every module since migration 035 (see [Data and update](#data-and-update)):
`librarydocument` (a document), `libraryversion` (its versions), `librarycontent` (each stored content
of a tenant once), `libraryfolder`, `libraryplace`, `librarypassage`, `librarylog`, `librarypackage`,
`librarypackageitem` and `libraryuse` (documents a record uses). Some columns keep their historical
names (`knowledgeid` for the document, `fileid` for the version).

## Permission and existing company knowledge

Reading and managing documents is a permission of its own in the existing permission matrix
(*Einstellungen > Benutzer > Benutzer bearbeiten > Berechtigungen*, module `DEFAULT`, row
`documents`), stored like every permission in `permission.default`:

| Role | Who | May |
|---|---|---|
| Manager | active administrators of the tenant, and users with `documents` *Bearbeiten* (edit) | read everything, upload, file, decide, correct, withdraw |
| Reader | users with `documents` *Ansehen* (view) | read what is released for readers (*Sehen dürfen: alle mit Leserecht für Unterlagen*) |
| – | everybody else | no documents page and no menu entry |

- The menu entry and the page depend only on this permission (or being an administrator), never on a
  mailbox or the AI. *Hinzufügen* and *Löschen* in that row grant nothing.
- No permission is granted automatically: neither the update nor new users get it. Administrators
  grant it per user.
- Roles exist in the user's home tenant only; a parent or child tenant and tenant switching give none.
- **Existing company knowledge** (uploaded before folders, migration 031) keeps exactly the reach it
  had: everyone with access to email reads it, on the message page and in suggestions, as before
  (`readers = 'email'`, set by migration 032). That value is only kept, never set anew. It does not
  reach readers who never had email access, and a mailbox alone gives no documents page and no other
  document. Managers see it marked *bisherige Freigabe: alle mit E-Mail-Zugang* and can restrict it
  together (choose documents, *Freigaben ändern*, *Sehen dürfen: nur Verwalter*) or file it into a
  folder; filing that lets readers see more is confirmed first. A folder that forbids reading also
  ends the earlier release.
- New documents for the message page: users who should see them in suggestions need the permission
  *Ansehen* (or are administrators); without it they keep only the existing company knowledge.

## The page

A folder tree beside the folder shown, its path, a search and per file what holds for it
(*Kundenantwort*, *KI-Auszug*, *Versand*). Readers see there what is released to them; managers also
manage it.

- **Folders.** *Neuer Ordner*, *Ordner verwalten* (rename, move; at most 12 levels, names unique per
  level). *Hochladen* stores files into the folder shown; before the upload the page says who will see
  them (new files without folder: managers only). A file with the same name as the newest version of a
  document in the folder becomes its next version and keeps that version's stricter decisions; a file
  the tenant already has is not stored again (put into the folder as well, unless that would let
  readers do more).
- **Decide once at the folder** (*Ordnerfreigaben*): *Sehen dürfen* (everyone allowed to read
  documents, or managers only), *Für Kundenantworten*, *Auszüge an externe KI*, *Ganze Datei
  versenden*, each *Ja*, *Nein* or *Wie darüber*. The panel shows what holds for new files, where an
  inherited decision comes from and what the decision reaches (files, subfolders, new files and the
  stricter exceptions that stay). A decision applies to everything below; a *Nein* anywhere (folder,
  subfolder, document, version) wins; a document in several folders gets the strictest of all; without
  any decision it is *Nein* and *managers only*. External AI requires customer answers.
- **Many files at once.** Choose files with the check boxes; the bar below the list offers
  *Verschieben* / *In Ordner legen* (also *Zusätzlich dort ablegen*), *Freigaben ändern* (per decision
  *unverändert lassen*, *Wie darüber*, *Ja*, *Nein*) and *Angaben korrigieren* (manufacturer, model,
  item number, kind; only filled fields change).
- **Asked first.** Moving, filing, taking out of a folder, moving a folder or assigning a version to
  another document that would let readers see or use more says how many documents gain what and
  changes nothing until confirmed. A stricter change applies at once.
- **Details.** Kind (data sheet, manual, certificate, declaration of conformity, energy label, spare
  parts list, price list, drawing, other)
  from the file name or the folder, manufacturer from a folder named like exactly one manufacturer of
  the master data (the folder below it as model), item number when exactly one item is named in the
  file name or on the first pages; master data only for managers who may see items. What is ambiguous
  stays empty and is marked *Angaben prüfen*.
- **The document page** shows where it lies, its details, what holds for the version shown,
  *Herunterladen* and *Im Browser ansehen* (PDF, text, PNG, JPEG in a sandbox), the text read page by
  page (links of the search open the page) and all versions. Managers also file, decide, correct,
  withdraw a version or keep it as a version of another document (by its number), and see the log.
- **Revocation.** Every change of a decision or place counts up the revisions of the affected
  versions: a suggestion, draft or excerpt made before is refused or marked for review, also when the
  same right is given back at once. Readers never see names or counts of documents hidden from them;
  sources of an earlier suggestion that the user may no longer see are shown without name.
- **Tenants.** Only the account's own tenant, never a parent or child tenant.

## Uploading files and whole folders

*Hochladen* takes single files or, where the browser offers it, a whole folder with its subfolders
(*oder einen ganzen Ordner mit Unterordnern*): the browser hands over only the files of the folder the
user chose, with their paths below it. Nothing else of the drive is read, and no path the browser
sends becomes a storage location: files are stored content-addressed as always, the paths only name
folders below the folder shown.

1. **Checked first.** The page computes the SHA-256 of each file in the browser and asks the server
   what would happen (nothing is stored yet): *Neu*, *Neue Fassung* (same name as the newest version
   of a document in that folder), *Unverändert* (the same content is already there), *Unklar* (the
   same content lies in another folder: stored once and also filed here unless that lets readers do
   more; or two files of the choice have the same content: taken once) or
   *Übersprungen* with the reason (invalid path or deeper than 12 folder levels, system file such as
   `Thumbs.db`, `desktop.ini`, `~$…` or dotfiles, unknown format, empty, too large). Paths with `..`,
   absolute paths, drive letters and control characters are refused.
2. **Sent in parts.** *N Dateien übernehmen* sends the files one part after the other below the
   server's limits (at most 10 files and the smaller of `post_max_size`, `upload_max_filesize` and
   `max_file_uploads` per part) with a progress bar. *Anhalten* stops after the part on its way;
   *Fortsetzen* sends what is left. Leaving the page while parts are sent asks first. Each answer
   must hold exactly one result per file sent, in order; a lost or incomplete answer marks the part
   *Ergebnis unklar*.
3. **Each file has its result** (*Jede Datei einzeln*, with *Nur Probleme*): stored, new version,
   already there, skipped or not taken with the reason, *nicht gespeichert* with what to do and a
   short reference (*Ref. 1a2b3c4d*), or *nicht versucht*. The summary counts every file once, for
   example *0 gespeichert · 37 fehlgeschlagen · 1 inhaltsgleich, Original fehlgeschlagen · 1 Format
   übersprungen*; a file with the same content as another one of the choice follows that one.
4. **Errors.** An error of all files – the storage cannot be written (*Speicher nicht verfügbar.
   Bitte Verwaltung informieren.*), the database is unavailable, the right was revoked or the target
   folder is gone – stops the import at that file: the rest of the part is *nicht versucht* and no
   further part is sent. An error of one file only (its details are refused, the storage holds a
   different file under its content address, an unexpected error) is shown for it and the others
   continue. *Fehlgeschlagene erneut versuchen (N)* first asks the server again what is stored by now
   (so an answer lost after the server stored the files never leads to a second version), then sends
   what is still missing. When something was stored, the folder tree and the list of the page are
   shown anew in the same view (folder or search) without leaving the upload.

Choosing the same folder again skips everything already there (found by content), so an interrupted
import can simply be repeated. An unchanged file never becomes a second version; a file missing
locally is never deleted in DEWAWI. Missing folders are created below the folder shown, together with
their first file in the same transaction: a file that cannot be stored or recorded never leaves an empty
folder behind (folders created by hand stay). Folders and files keep the rights of where they land
(new files without released folder: managers only). Without script, the chosen files are posted at once
as before; an error of all files stops there and the notice names how many were stored, not stored and
not tried, with the reference. Only managers import, in their own tenant, with the CSRF token.

**Storing one file.** Its text, details and bytes are prepared before the tenant's folder changes are
held up: the bytes are written to a temporary file next to their place, checked against their SHA-256
and linked into place without ever replacing a file (`link()`), and only then is the version recorded,
in one transaction with its folders and places. A version therefore never points to missing bytes. When
recording fails after the bytes were stored, they stay as unreferenced content (the same content stored
again later reuses them); nothing is deleted automatically.

**For the operator.** Each failed file writes one line to the PHP error log, without file names,
paths, content, SQL or messages: `Documents import of a file failed: ref=<8 hex> step=<store|record|process>
class=<storage|conflict|database|data|internal> [cause=<path|directory|write|link>] [sqlstate=<SQLSTATE>]
type=<exception class>`. The reference is the one the user sees. `class=storage cause=directory` means
the web server may not create a folder below the tenant's storage (`files/library/<tenant>/` or, before the
protection check, `files/mail/<tenant>/`, for example made by the mail worker under another user or
umask); `cause=link` means the file system refuses hard links; `cause=path` means a symbolic link below
the storage (never followed). Read-only checks on the server: `namei -l "$PWD/files/library/<tenant path>"`
(or `namei -l "$PWD/files/mail/<tenant path>/knowledge"`) in the installation directory shows owner and
mode of each level; the web server's user must be able to write the tenant's folder. Change the rights of
that folder only, never of the whole installation.

## Formats: storing, reading and sending

Storing, reading (search, suggestions, AI excerpts) and sending are separate. What may be stored
says nothing about what is read or sent; sending whole files is decided per folder and version
(*Ganze Datei versenden*) and checked again when a message is sent.

| Format | Stored | Read | Sent as email attachment | Checked on upload |
|---|---|---|---|---|
| PDF (`.pdf`) | yes | text layer page by page (`pdftotext`), no OCR | yes, when released | `%PDF-` header; a `.pdf` without it is *beschädigt* |
| Text (`.txt`) | yes | yes, one page | no | UTF-8 or Windows-1252 text |
| PNG, JPEG (`.png`, `.jpg`, `.jpeg`) | yes | no (*nur abgelegt*) | yes, when released | signature and image header must match the name |
| Word, Excel, PowerPoint (`.docx`, `.xlsx`, `.pptx`) | yes | no (*nur abgelegt*) | no | archive listed (at most 5000 parts), main part of that kind; macros, VBA, ActiveX or `macroEnabled` types are refused |
| OpenDocument spreadsheet (`.ods`) | yes | no (*nur abgelegt*) | no | `mimetype` part and `content.xml`; macros and scripts are refused |
| anything else (`.exe`, `.zip`, `.doc`, `.xls`, `.docm`, …) | no | – | – | *Format nicht unterstützt* |

The content must agree with the file name; nothing is unpacked, converted or executed, and archives
are never extracted. Each file is at most 10 MiB. The import result and the document page say *nur abgelegt* or
the concrete reason (e.g. *Kein Text gefunden* for a scanned PDF). Sending follows the unchanged rules for
email attachments (`DEEC_Emailattachment`: PDF, JPG, PNG, GIF, CSV, ZIP, at most 10,240,000 bytes each,
name, type and content must agree); a stored Word file stays on the page and is not offered for sending.

### Tables of PDF documents

For product data from manufacturer documents, `DEEC_Pdf_Tables` reads the tables of a text PDF from the
positions of its words (`pdftotext -bbox-layout`): words become lines, cells and columns by their
position, the lines above the first data line are the header (kept as levels, e.g.
*Kälteleistung* / *kW (A35/W7)*). A data line has a number in another column than the first or a
digit in its first cell (an article or model number), so a row whose price reads *auf Anfrage* stays
a row. A table that goes on with the same columns on the next page
continues, with or without its header repeated. A line right below the header with only a text in
the first column, such as *Heizen* or *Zubehör*, is the title of a section and stays a row like the
section titles further down; it never becomes part of a head. The second line of a description,
standing closer to its row than half a line and only below texts of that row (aligned on the left or
centred), goes on those cells; a text centred over several lines on the row of its number, a note
such as *\*=nur Ausführung R* and a heading stay rows of their own. Notes after the data lines of a table end it, so
several tables of one page in different columns are read apart; a table in which no line fills every
column takes its columns from all of its cells. Nothing is assigned by the order of the text in the
file; a cell that is not clearly in one column, and one whose words stand above each other (two
values in one place, such as the value of a variant above the normal one), is marked unclear and
never used. A name in the first column that wraps over two lines is unclear as well. Lines that look like a table without
clear columns make their page *unclear* and the document *partial*, never silently empty. Every cell
keeps its page and position (points from the top left of the page) and an id (`t1.r2.c0`) as its
source. Pages without text need OCR, which DEWAWI does not do: they are named and not read. It uses
the same reader and process limits as the text above (`DEEC_Pdf_Reader`), so
`[documents] pdftotext = off` in `configs/mail.ini` switches it off as well; it reads at most 200
pages, five per run of the reader, and stops with *limit* when a document gives too much output, too
many words or table cells, or takes too long. No request reads PDF tables; the background reader for
manufacturer documents (below) does, and their take-over turns the tables into product data.

### Large manufacturer documents

Catalogues and price lists beyond these limits are read in the background, never during a request.
A processing case of the items names versions of the documents of its creator's own company (not the
documents of a record); the creator needs the right to edit items and must read the version, which
must not be withdrawn. The background reader `application/cli/source-worker.php` (once per
installation, every minute from cron, as the user of the web server) reads each file in parts of five
pages with the same reader and rules as above and stores every part once with its checksum. A file
gives up its turn after two minutes or twenty parts, so the documents of other companies are not held
up, and goes on where it stopped, also after a restart. Before reading it checks the rights again and
opens the stored file only with its size and checksum. A file is complete only when the reader
confirmed its last page and every part from page 1 on is read; the page count the file names is shown
as progress only. Up to 160 MiB and 400 pages are read when the reader runs with process limits
(`prlimit`), otherwise 10 MiB; a longer document stays *partial*, and over all parts of a file the
reader time (15 minutes), words, table cells and stored results are limited as well. Results are
shown only to users of the company of the case who read the source document; errors are short codes
without content of the document.

In the browser, *Items › Import › Herstellerunterlagen* (`items/item/import?format=source`) takes
several PDF files of one manufacturer at once. Choosing the manufacturer shows its newest open case;
the first file opens a new one if there is none. Each file is sent in parts of 4 MiB, and a part lost
to a broken connection is sent once more. The server checks the length, the order and the checksum of
every part and keeps the parts in `files/library/upload/<company id>/`, so only after the document
storage is confirmed as protected, and never when less than 1 GiB would stay free. Uploading needs the
right to edit items and to manage the documents of the company; a person can have two uploads open, a
company four, and an unfinished upload is discarded after 24 hours. The background reader checks the
rights and every part again, stores the complete file as a private upload of its user in the
documents of the company, adds it to the case and then reads it as above; it removes the parts a day
later. The page lists per file its state and how many pages are read, refreshes itself while files
wait or are read, and shows a file that the person may not read without its name.

A file read opens its take-over from that list. For each area (*Technische Merkmale aus der
Unterlage*, *Listenpreise*, *Artikelfelder aus der Unterlage*, *Zubehör und Ersatzteile*) a format
rule of the manufacturer says what the heads of its tables mean; a manufacturer without a rule is
offered one, built on the page from the columns read, and a rule keeps every change as a revision.
The preview shows per area what would be new, changed or held back and why; nothing is stored until
*Gewählte Bereiche übernehmen*, which takes the chosen areas at once. With the models as columns,
the rule says where the model numbers stand (*Wo stehen die Werte?*), also in a row without a label,
and whether they are item or manufacturer numbers. A value that a document names twice, such as in
the Italian and the English block of a data sheet, is taken once and the second place is named
(*Gleicher Wert auch*); values that disagree are held back at every place.
When a price list names exactly one date from which it is valid (such as *gültig ab 01.04.2026*,
*valido dal 1° luglio 2026* or *valid from July 1, 2026*), that date is entered as its *Preisstand*
and marked as the one the document names; check it before taking the prices over. A list naming
several such dates, or none, gets no proposal, nor do files read before this was added.

Operators can also bring such files in from the shell. Copy the
PDF files into `files/import/source/<company id>/` of the installation (the folder is refused to the
web like the rest of `files/import`) and run, as the user of the web server:

```
php application/cli/source-import.php --client=ID --user=ID [--folder=ID] [--case=ID | --title=TEXT [--manufacturer=ID]] NAME.pdf ...
```

Each file is stored in the documents of the company as an upload of that user would be: private, the
same content stored once, a folder only if given. The user must manage the documents there, and for a
case also edit items; otherwise nothing is stored. Only plain names of regular PDF files directly in
the folder are taken (no links, also no hard links, nothing outside it), up to the limit above; the
originals stay where they are. The folder and the folders above it must not be links either: where
`files/` or `files/import` is a link to shared storage, every file is refused. With `--title` a new
case (with its manufacturer) is created once the first file is stored, with `--case` the files go
into an open case; the background reader then reads them.
`--case=ID --status` shows per file how far it is read: state, pages, ranges read and missing,
whether it is complete and how many tables it holds, never content. The output is JSON with result
codes, ids and checksums only.

### Finding the items of a document

Rows find their items by the item number, else by the manufacturer number of the rule's
manufacturer. A number written otherwise, with spaces instead of hyphens, in lower case, without
leading zeros, with footnote stars or with the *.0* of a spreadsheet, finds its item when exactly
one item of the manufacturer fits, and is held back as ambiguous when several do.

A column that names a device only by its size or model name (such as *0121*) finds its item through
the aliases of type *Modellbezeichnung* (item page, *Frühere und weitere Nummern*), or, for many
items at once, through the column `modelnames` of the product import
([Produktdaten](product-data/README.md)). A format rule with a series (*Baureihe der Modellnamen*)
counts only the items of that series. A name that several items share, such as the standard and BT
variant of one size, is held back as ambiguous. For a model row without label that holds only such
names, choose *Modellnamen/Baugrößen* for its numbers: its cells then find their items through these
aliases only, never as item or manufacturer numbers. A model row with a label, such as the series
name over the sizes of a data sheet, offers the same choice for its label.

A manufacturer may use several layouts, such as data sheets with the models in row 1 and
catalogues with the models in row 3. A format rule of the area *Merkmale* holds up to five rows of
the model numbers (*Wo stehen die Werte?*). Each table is read by the row that fits it; when two
rows fit and name other models, the table is held back and the preview names both rows. Saving the
rule again from a document puts that document's row first and keeps the others; the rule editor
lists them under *Weitere Modellzeilen dieser Regel*, each with *Entfernen*.

Models that such a table names but that have no item yet are proposed under *Neue Artikel*,
next to the rows of an item rule of the same document: by their item number, or by their
manufacturer number once *Herstellernummer als Artikelnummer verwenden* is chosen. Each proposal
names its place in the document (page, table, column). A new item is titled with the series of the
rule and its number and assigned to that series (without a series in the rule, by its number
alone); otherwise it gets the same defaults as an item from a row. A number that a row of the item
rule also names is proposed by that row only.

A device the document names only by its size or model name gets an item number when
*Artikelnummer aus Serie und Modell vorschlagen* is chosen and the rule names a series: the series,
a hyphen and the model name, such as *Nord-25* for the series *Nord* and the model *25*. The model
name stays the model name of the new item, so the next document finds the item by it. A number
another item or a former number already carries is held back, never made unique.

Under a rule without series such a device is proposed with an empty item number field and the hint
that the document names only the model name. Its box can be ticked once a number is entered; the
new item is titled with the model name and keeps it as its model name, like a device of a series.
No number is made up for it.

Every proposed item number can be changed in its row before *Gewählte Artikel anlegen*. When a number
entered is already in use, appears twice, is missing or is not usable, nothing is created: the rows concerned
are marked with their reason and keep what was entered. Existing items and their numbers never
change here.

Models the manufacturer's items already name, by number or by model name within the series, are
not proposed. Item numbers for new devices come from the document's own tables (or from series and
model name), never from a price list.

### Limits of the take-over

What the take-over of a manufacturer document does not do yet, and what to do by hand instead:

- **Title of devices named only by size, without series.** A device proposed for a number to enter
  is titled with its model name alone, such as *25*; change the title on the item page afterwards.
- **Spare parts and accessories of several devices.** A format rule of the area *Zubehör und
  Ersatzteile* reads parts as spare parts or as accessories, for devices named in one of four ways
  (*Geräte der Teile*): one device per file, entered once on the page and proposed only when the
  file name names exactly one item of the manufacturer; a column with the meaning *Passend für
  (Geräte)* naming one or more devices per part (separated by comma, semicolon, line break or a
  slash between spaces); a column with the meaning *Beschreibung, die das Gerät nennt*, such as the
  description of the part; or *Jedes Gerät eine Spalte*, where every column head that names exactly
  one item of the manufacturer is a device and a mark (*x*, *ja*, ✓) or a quantity in its cell lets
  the part fit it; the other heads are named as not read. A row inside the table that repeats a column
  head of the rule in its column starts a second head, such as another series with its own sizes
  below the first: its columns may name other devices, so that row and every row below it in the
  table are held back (*unter einer zweiten Kopfzeile derselben Tabelle*), never given to the devices
  of the first head; a table continued on the next page under the same head is read on.
  A device text naming no or several items,
  and a cell that is neither empty, a mark, a *no* nor a number, hold back that part for that device;
  a text joining several devices by dashes, as a list or a range such as *0140-0147*, is held back as
  such and assigned to none of them, unless the rule reads it (below).
  Parts are found by their numbers like the rows of a price list; a row without a unique item is held
  back. The take-over only adds relations, never changes or removes one, and they apply at once;
  quantity and *empfohlen* go into the note of the relation. Items created from a spare-part list
  have no prices until a price list names them.
- **Other ways of the column *Passend für*.** A rule with that column may read two more ways of
  writing, each switched on by itself under *Weitere Schreibweisen in „Passend für (Geräte)“* and off
  by default, so rules saved before read as they did:
  - *Bindestrich trennt Geräte*: *0140-0147* are the devices 0140 and 0147, never a range. It is read
    only when each piece between the hyphens (spaces around a hyphen do not count) is part of the
    number of an existing device of the rule's manufacturer and the pieces read so in exactly one way;
    *FH-12-FH-15* are FH-12 and FH-15. A dash (*0140–0147*), a piece naming no device or two readings
    hold the part back. A text of more than twelve words is not taken apart.
  - *Leere Zelle bedeutet: gilt für alle Geräte der Liste*: a part whose cell is empty fits every
    device the list names in that column. This is a meaning the rule assumes, never one read from the
    document: switch it on only where the document says so. This holds only when every entry of the
    column in the whole file names existing devices and the file is read in full; otherwise the part
    is held back (*die Liste nennt ihre Geräte nicht eindeutig*). While it is ticked, *Beleg in der
    Unterlage* takes, optionally, where the document says so (one line of up to 160 characters, such
    as *Legende Seite 2: leer = alle Baugrößen*). The preview states the assumed meaning above the
    parts, with that place or, without one, that the meaning rests on the confirmation; the note of
    each relation read so says the same.
  A part fitting a device read one of these ways names it in the preview (*aus der Liste „0140-0147“*,
  *leere Zelle bedeutet: gilt für alle Geräte der Liste*) and in the note of the relation. Nothing is added before the
  confirmation of the take-over, and no device is invented.
- **Devices named in section titles.** With *Überschrift nennt die Geräte* (a choice of
  *Geräte der Teile*, off by default, for a list without a column naming the devices) each row takes
  its devices from the numbered section title above it in its table (such as *1.1.1 Ventilatori D.800
  (Mod. 0140-0147-0260)*), also across a page break, until the next title. The title is read like a
  description (below, without series, only items of the rule's manufacturer), and a word joining
  devices by hyphens names them as a list under the rules of *Bindestrich trennt Geräte*. The preview
  and the note name the title each device comes from (*aus Abschnittsüberschrift „…“*). A row under
  no title, or under one naming no existing device, is held back (*unter keiner
  Abschnittsüberschrift, die ein vorhandenes Gerät nennt*); one whose title names an item only as a
  range (*0140–0147*), as part of a word or with an entry meaning several items is held back as not
  clear. Nothing is added before the confirmation of the take-over.
- **Devices named in the description.** With *Beschreibung, die das Gerät nennt* each group of up to
  three words of the text (as in *Dichtung für i-HWAK 0121*) is looked up as an item number, a
  manufacturer number (also written otherwise) and a model name of the rule's manufacturer, and names
  only items of that manufacturer; the rule can limit the model names to one series (*Baureihe der
  Geräte in der Beschreibung*, shown once a column has that meaning). Without a series a model name
  made of digits only (such as *25*) names no device. A measure is never a model
  name, also with a series, and names an item or manufacturer number only exactly as written: a
  number with a unit after, before or joined to it (*25 mm*, *DN 25*, *Ø25*, *2,5 mm²*, *230 V*), a
  unit before a number only if it is DN, NW, PN or Ø or follows no number itself (in *230 V 0126*
  the size *0126* is no measure), a dimension (*25x2*), a fraction of an inch (*3/4"*, *1 1/4"*), a decimal number (*2,5*) and a range
  with a unit (*25–32 mm*). Units are the symbols of the units of technical attributes and a fixed
  list of further signs (cm, mm², ml, mbar, psi, kV, mA, Nm, inch signs and *Zoll*, DN, NW, PN, Ø),
  the same for every manufacturer; *K* alone does not count, as it may also be part of a name. So
  *Dichtung für 25* names size 25 of the series, *Dichtung 25 mm* names none. The part fits a device
  only when the text names exactly one item, never the part itself. A text naming several devices, a
  range or a list within one word (such as *0121–0161* or *0121/0161*), no item or a name of several
  items holds the part back with that reason; enter such parts for each device on the item page or
  with the sheet *Beziehungen* of the product import
  ([Produktdaten](product-data/README.md#beziehungen-im-import)). Nothing is guessed from other
  words of the text.

## Attaching to an email

In the email editor *Aus Unterlagen* attaches documents by reference, without download and upload
(see [Writing, replying and forwarding](mail-inbox.md#writing-replying-and-forwarding-e3)). The
choice shows only what the author reads; folders and packages need the read permission, the earlier
company knowledge is found by search. The version and the revision of its decisions are bound to the
draft and checked again right before sending: a revoked, expired, withdrawn, replaced or changed
version stops the send and is renewed or removed by the author, never replaced silently. Removing it
from the draft leaves the document as it is, and a version referenced by a draft is not deleted
(foreign key `maildraftfile_knowledgefile`).

A reply suggestion (*Antwort vorschlagen*) proposes the documents of the items the customer asked
about, chosen by their details (item number, manufacturer and model, kind) and never by the AI, and
puts them into the draft together with the text (see
[Antwort vorschlagen](mail-inbox.md#antwort-vorschlagen)). Other modules can use the same matching:
`Application_Service_Documents::related()` for item numbers and products, `kinds()` for the kinds of
documents a text asks for.

## Publishing on the website

Documents are private; using one at a record or in an email publishes nothing. A document reaches a
website only as a **copy** in the public media, made on purpose in the media selection of the
administration (*Aus Unterlagen veröffentlichen*, [public media](public-media.md)): by an administrator
who manages the documents, for the current version, after confirming that it may be shown publicly.
The version is read with all checks of the documents (withdrawal, SHA-256 and size) first. The log of
the document records *auf der Website veröffentlicht* and, when the copy is withdrawn,
*Veröffentlichung auf der Website zurückgezogen*. Changing or withdrawing the document later does not
change the published copy; withdraw it in the media selection.

## File packages

A file package (*Dateipaket*) is a named choice of documents, e.g. *K40 B · Angebotsunterlagen*,
never a copy and never a ZIP file. Managers create one from the bulk bar (*Zu Paket*, choose
an existing package or *Neues Paket …* with a name; up to 50 documents) and rename, take out
or dissolve it on its page; taking a document out or dissolving the package leaves the documents
unchanged. Packages are listed under the folders (*Dateipakete*).

The package page proposes per document the version to use for a language (*DE*, *EN*): the newest
valid, live version of that language, else one without language. It marks what is not usable:
*Nur auf DE vorhanden* (only another language), *Keine Fassung in dieser Sprache, mehrere andere – bitte
selbst wählen* (several other languages, no preselection), *Nicht zum Versand freigegeben* and *Keine gültige Fassung vorhanden*. Readers see a
package only when they may read one of its documents, and only those; a note says the package is
not complete for them, without names or counts of the others.

## Documents of a record

A record (contact, contact person, item, item list, process, task, campaign, sales and purchase
documents) shows its documents in one block (`Application_Service_RecordDocuments`, view helper
`RecordDocuments`, actions `record`, `pick`, `use`, `usefile` of `DocumentsController`). The block is
loaded in the page; every request names its record (`record=module/controller`, `recordid`), so
several records open in tabs never mix (the legacy managers kept one folder per session).

- **Aus Unterlagen hinzufügen** (users with documents rights and the add right of the record): a
  dialog with search, folders, *Passend zum Datensatz* (documents whose item number or model fits
  the item, or the positions of a sales or purchase document) and packages; documents are chosen
  together and added in one step, documents used already are marked. A use refers to the document
  and shows its newest version; with *Diese Version festhalten* it keeps the version chosen and
  says when a newer one exists. Using a document releases nothing: who sees it on the record is
  decided by the documents' rights as everywhere (*n weitere Unterlagen sind für Sie nicht
  freigegeben* counts the rest, without names), and a later restriction applies at once.
- **Dateien hochladen** and **Ordner hochladen** (the add right of the record, no documents rights
  needed): files that belong to the record only (*Nur hier*). They are documents of the record's
  tenant marked with the record (`librarydocument.record`, `recordid`), never part of the library, its
  search or its counts. Accepted are the formats of the documents (see above); stored once per content
  in the protected storage (no copy for a second file or record with the same content).
  Files and whole folders go through the same check, parts, progress and result per file as on the
  documents page ([above](#uploading-files-and-whole-folders), `js/document-import.js`), starting
  right after the check: *Neu*, *Neue Fassung*, *Unverändert* (not sent again), the same content twice
  in the choice taken once, system files, unknown formats, empty, too large files and invalid paths
  (`..`, absolute, drive letters, control characters, deeper than 12 levels) skipped with the reason;
  *Fehlgeschlagene erneut versuchen* first asks what is stored by now. The record has no folders: the
  path below the chosen folder becomes part of the title (`Pläne / Ansicht A`, file `Ansicht A.pdf`),
  and a file with the same title and file name becomes its next version. Files uploaded before keep
  their title (the name without extension), so they get versions as before. The plain post of the
  files (op `upload`, at most 20) stays for browsers without the check.
- **Entfernen** (the delete right of the record) takes a library document off the record; it stays
  in the library unchanged. **Zurückziehen** withdraws a file of the record: it is no longer shown,
  served or sent, but stays stored with its record (nothing is deleted).
- **From other modules** (for example an attachment of a received email, agreed with the mail module):
  the module checks its own rights and the source (the message may be read, still exists, its bytes
  match their recorded checksum), then stores through the same path as an upload:
  `Application_Service_RecordDocuments::open($module, $controller, $id)` (null: the record is
  unknown or not visible, 404), `may('upload')` (else 403; the same right as the record's *Dateien*
  tab, so a record that only takes files, such as a finished document, still takes them) and
  `upload($name, $contenttype, $bytes, $message)`
  with the same results (*added*, *version*, *unchanged* or *skipped* with its reason) and errors
  (`DOCSTORE_DENIED`, `DOCSTORE_STORAGE`, `DOCSTORE_DATABASE`). Into the library only
  `Application_Service_Documents::add()`, for library managers. Taking a file makes nothing public and
  grants no right in either direction: it becomes an own file of the record, seen by those who see the
  record; the same file taken again is *unchanged*.
- **Source of a filed email attachment**: a new version keeps the ID of the message it was taken from
  (`libraryversion.mailmessageid`, migration `1.2.1-1.2.2/004`), only when the message belongs to the
  record's tenant and the user may read it now (`Mail_Service_Links::sources()`), never its subject,
  sender or other content. `all()` and `latest()` give it as `mail`: `null` without a source; its ID and
  receipt time only to a user who may read the message now (one question per page), shown as
  *Aus E-Mail vom …* linked to the message, which checks the access again; else an empty array, shown as
  *Aus einer E-Mail übernommen*, the same for a message the user may not read, one removed later or one
  without mail access. The file stays when the message is removed; there is no foreign key. Files and
  versions without a source (uploads, earlier filings) stay as they were.
- A child tenant sharing the contacts of its parent sees the record's own files; library documents
  are always those of the user's own tenant.
- **For other views** (for example the overview of a contact): `latest($limit)` gives the newest uses
  as `all()` shows them (`items`, newest added or linked first) under the same rights, and `more` when
  the user sees further ones. It checks uses only until it knows, so it stays cheap on every page of a
  record with many documents, and it counts nothing the user may not see.

The tab *Dateien* of contacts (edit and view), items, sales and purchase documents, processes (edit and
view) and campaigns (edit and view) shows the block first; the legacy file manager stays below as *Ältere Dateien* for
the existing files until they are taken over (see [file-library.md](file-library.md)), only where the
record's folder (a sales or purchase document or process: its contact's) holds a file the manager
lists: new files go to the documents. Items always keep it for their images and technical sources.
The view pages of contacts and campaigns show the tab without the legacy manager (it can change files;
`Files(false)`): users who may only view a contact, and completed or cancelled campaigns, which open
only there, reach the documents with the rights of the block. `tests/library/legacy.php` requires
every record whose edit page shows its documents to show them in its view page as well.
Below the block, the tab of a contact lists the files of its **issued documents** (quotes, orders,
invoices, delivery notes, credit notes, reminders, quote requests, purchase orders) with the state of
their original. They load when the tab is shown, 25 per page and newest first
(`contacts/contact/documentfiles`, `Contacts_Model_DbTable_Emailattachment::getContactDocumentPage()`):
only document types the user may view, of the owner tenant and not deleted, and each document of the
page checked once more on its own, so a contact with thousands of documents opens without reading
them all.
Tasks show the block below the form of their edit page and in the tab *Dateien* of their view; they
never had a folder of the legacy manager. Tasks have no rights of their own: every user of the tenant
adds documents there. Taking a document off a task is separate from deleting the task, which nobody
may: whoever added the document and the administrators of the task's tenant take it off (*Entfernen*
or *Zurückziehen*, per document; `RecordDocuments::remove()`), as a document added by mistake.
Campaigns, which have no rights of their own either, follow the same rule; a completed or cancelled
campaign still takes documents (subsequent documentation) and is corrected the same way, and neither
changes its state. Nothing is deleted: a library document stays in the library, an own file is
withdrawn and stays stored with its record and its log. On every other record the record's delete
right decides, as before. Contact persons
and item lists have no mask of their own for it (see the matrix).

## File storage (`files/library`)

The documents' files lie in `files/library/<tenant>/<xx>/<sha256>` inside the installation (the data
folder `files/library`, not the source folder `library/`), one file per content and tenant, mode `0640`
in folders `0770`. Every module writes and reads private files through one path, `DEEC_Storage`
(`library/DEEC/Storage.php`): written once to a temporary file, checked against the SHA-256 and linked
into place, never over an existing file, never through a symbolic link or outside the installation; read
only while size and SHA-256 match. The mail originals, drafts and sent messages keep their place below
`files/mail/` and use the same path.

**Protection.** The library is refused by the web server (`.htaccess`: `RewriteRule ^files/library(?:/|$)
- [F,NC]`, next to `files/mail`, `files/documents` and `files/import`), by the application's stored-file
check (`canReadStoredFile`) and by the file managers, in any spelling. Whether this works on a given
server is checked, not assumed: *Einstellungen › System › Dateiablage* (system operator only) writes a
harmless probe below `files/library/probe/`, requests it through the web server in several spellings,
with a query, as thumbnail and as folder listing, and records the result in `files/library/protection.json`
(*geschützt* or *nicht geschützt*). The result holds only for the installation folder and the library
folder it was made for: after moving or restoring the installation, or after changing the web server
or domain, check again. **Until the check is passed, new files go to the older place
`files/mail/<tenant>/knowledge/`, nothing private is stored in the library.** The check needs JavaScript
in the browser; it runs no repair and changes nothing else.

Servers that ignore `.htaccess` (nginx, Apache with `AllowOverride None`, others) need the equivalent
rules in their configuration, for every private area:

```nginx
location ~* ^/+(?:files/+(?:library|mail|documents|import)|cache/+thumbs/+files/+(?:library|mail|documents|import))(?:/|$) { return 403; }
```

```apache
<LocationMatch "(?i)^/+(?:files/+(?:library|mail|documents|import)|cache/+thumbs/+files/+(?:library|mail|documents|import))(?:/|$)">
    Require all denied
</LocationMatch>
```

and must not execute scripts or list folders below `files/`. `tests/security/library-http.py` proves both
variants with a real Apache (and the exposure without them); run the check on the page afterwards.

**Reading.** A content is read from the library; from the older place only while the library has
nothing under its name. A damaged or different file in the library is an error (*nicht verfügbar*),
never silently answered from the older place.

**Moving existing files.** The same page shows per tenant how many contents are in the library, only in
the older place, missing (intact nowhere) or different in the library, and files no version refers to.
*In die Ablage übernehmen* copies a tenant's contents in bounded steps (100 contents or 20 seconds each;
the page goes on by itself and can be stopped and started again at any time): size and SHA-256 are
checked before and after; an intact file already in the library is kept, a different one is reported
and never replaced; missing originals are reported by version id. The older files stay where they are;
deleting them is not part of this version. Without a browser the operator tool does the same:

```sh
DEWAWI_DB_PASSWORD=… php tools/documents-storage.php status --socket=/run/mysqld/mysqld.sock --database=dewawi --db-user=dewawi [--client=ID] [--verify]
DEWAWI_DB_PASSWORD=… php tools/documents-storage.php copy   --socket=… --database=… --db-user=… [--client=ID]
DEWAWI_DB_PASSWORD=… php tools/documents-storage.php back   --socket=… --database=… --db-user=… [--client=ID]
```

It prints counts and version ids as JSON (exit code 2 while anything is missing or different) and runs
as the user that owns `files/`. `copy` refuses until the protection check passed.

**Way back.** Before returning to an earlier version of DEWAWI (which reads only `files/mail/…/knowledge/`),
run *Rückweg* on the page or `tools/documents-storage.php back`: it copies contents that are only in the
library (uploaded after the move) to the older place, checked the same way, and deletes nothing. Then
restore the earlier version as usual; the library stays and is used again after a later update.

**Backup and restore.** `files/library/` belongs to the file backup together with `files/mail/` and the
database (it is part of `files/`, already in the file archive of the update backup). Keep owner and
modes. A restored installation in another folder reports *nicht geprüft* until the check is repeated
and meanwhile stores new files in the older place, so nothing is lost either way.

**Installation and release.** The source code archive of a release contains the empty `files/library/`
(with `.gitkeep`); the installer checks that it is writable and asks for the protection check after the
first login. Its content and `protection.json` are excluded from Git. No SQL change is needed.

## Data and update

Migration `1.1.9-1.2.0/032-mail-documents.sql` adds `mailknowledgefolder` and `mailknowledgeplace`,
the details (`manufacturer`, `model`, `itemnumber`, `doctype`, `unclear`) and own decisions
(`readers`, `answers`, `external`, `send`) of `mailknowledge`, makes the release of a version open
(`mailknowledgefile.audience`/`external` NULL: as the folder) and adds `mailknowledgefile.send` and
the document and folder of `mailknowledgelog`. Existing documents get `readers = 'email'`; releases,
revisions and the log stay; no folder is created and no permission granted. It creates tables with
foreign keys and changes data, so a plan containing it runs on the terminal route (see
[Operation of the AI hints](mail-inbox.md#operation-of-the-ai-hints)).

Migration `1.1.9-1.2.0/033-mail-document-packages.sql` adds `mailknowledgepackage` and
`mailknowledgepackageitem` (packages and their documents, tenant-bound foreign keys). It only creates
two empty tables and changes no data, so it runs on the browser route of the update.

Migration `1.1.9-1.2.0/034-mail-draft-documents.sql` adds `maildraftfile.knowledgefileid` and
`knowledgerevision` (a document version attached to a draft by reference, with the revision of its
decisions the author saw) with a foreign key to `mailknowledgefile`. Existing draft files stay as they
are. It alters an existing table and adds a foreign key, so a plan containing it runs on the terminal
route.

Migration `1.1.9-1.2.0/035-document-library.sql` gives the tables of 031–033 neutral names
(`mailknowledge` → `librarydocument`, `mailknowledgefile` → `libraryversion`, `mailknowledgefolder` →
`libraryfolder`, `mailknowledgeplace` → `libraryplace`, `mailknowledgepassage` → `librarypassage`,
`mailknowledgelog` → `librarylog`, `mailknowledgepackage` → `librarypackage`,
`mailknowledgepackageitem` → `librarypackageitem`) and renames their foreign keys; rows, ids, columns,
releases, revisions, withdrawals, languages, dates and the log stay, and `maildraftfile.knowledgefileid`
refers to `libraryversion` (a draft keeps the version it was bound to). It adds:

- `librarycontent`: each content of a tenant once (SHA-256, size, checked type), filled from the
  versions. The uniqueness per tenant and SHA-256 moves from the version to the content: a version
  refers to its content by `(clientid, sha256)`. Importing the same files again still finds the
  document of the library that has them (nothing is added twice); a record's own file with the same
  bytes becomes a document of its own with its own rights and history, stored once. Tenants never share
  a content, also for identical bytes.
- `librarydocument.record`, `recordid`: a document kept with one record only (for example
  `contacts/contact` 17). It is not part of the library: not in folders, search, packages, suggestions
  or the knowledge page, and read with the permission of its record.
- `libraryuse`: a document of the library used by a record, optionally bound to one version. A use
  grants nothing: who opens the record sees the document only when the library lets them read it.

It renames tables, adds keys and foreign keys to existing tables and copies rows, so a plan containing it
runs on the terminal route. The physical files (`files/library`, task A) are not touched.

**Before 035 has run** (new code, database not updated yet) the tables `library*` do not exist. The
documents page, the documents block of a record and the other documents requests then answer
`503 Service Unavailable` (`Retry-After: 60`, `Cache-Control: no-store`) with *Die Unterlagen stehen nach
dem ausstehenden Datenbank-Update zur Verfügung*: the full page in the layout, the block within the
record, and for the operator of the installation a link to *Update jetzt prüfen* (`admin/updates`).
`Application_Service_Documents::pending()` decides this only when a database error reports a missing
`library*` table *and* the migration history (`dewawi_schema_migration`) has neither 035 nor a snapshot
from 1.2.0 on completed (no history table: nothing has run). Nothing is migrated or created by the
request, and every other failure, also a missing table after 035, stays an error (500, logged).

After the update, administrators decide who reads or manages documents: *Benutzer bearbeiten >
Berechtigungen > DEFAULT > documents* (*Ansehen* to read, *Bearbeiten* to manage).
