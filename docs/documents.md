# Documents (Unterlagen)

*Unterlagen* in the main menu is the tenant's central, private store of documents: data sheets,
manuals, certificates, price lists, drawings and other files. It is a function of the tenant of its
own, reachable at `/documents` without a mailbox and without access to the AI, so that purchasing,
sales, stock, engineering, item management and other modules can use the same stock later. Email
(suggestions, AI excerpts, search on a message) is one of its users.

One check (`Application_Service_Documents`, `application/services/Documents.php`) decides for every
use: the documents page, the search on a message, suggestions, the AI excerpts and downloads. Files
are stored once per tenant, content-addressed by their SHA-256 (`files/mail/<tenant>/knowledge/`,
outside the web root); a document in several folders and the same file uploaded twice are never copied.
The tables keep their historical names (`mailknowledge`, `mailknowledgefile`, `mailknowledgefolder`,
`mailknowledgeplace`, `mailknowledgelog`, `mailknowledgepassage`).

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
- **Details.** Kind (data sheet, manual, certificate, spare parts list, price list, drawing, other)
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

## Data and update

Migration `1.1.9-1.2.0/032-mail-documents.sql` adds `mailknowledgefolder` and `mailknowledgeplace`,
the details (`manufacturer`, `model`, `itemnumber`, `doctype`, `unclear`) and own decisions
(`readers`, `answers`, `external`, `send`) of `mailknowledge`, makes the release of a version open
(`mailknowledgefile.audience`/`external` NULL: as the folder) and adds `mailknowledgefile.send` and
the document and folder of `mailknowledgelog`. Existing documents get `readers = 'email'`; releases,
revisions and the log stay; no folder is created and no permission granted. It creates tables with
foreign keys and changes data, so a plan containing it runs on the terminal route (see
[Operation of the AI hints](mail-inbox.md#operation-of-the-ai-hints)).

After the update, administrators decide who reads or manages documents: *Benutzer bearbeiten >
Berechtigungen > DEFAULT > documents* (*Ansehen* to read, *Bearbeiten* to manage).
