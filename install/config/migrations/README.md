# Versioned SQL catalog

The catalog contains the published 1.1.8 → 1.1.9 transition: 001 shop shipping,
002 shipping tax, 003 shop payment, 004 contact geocoding, 005 durable email suppression, 006 product
selection identities/revisions and 007 inbound email (mailboxes, explicit
mailbox members, received messages, attachment metadata). Migration 006 creates
empty configuration/history tables; it never imports or activates a publication.
Migration 007 creates empty tables only and changes no existing outgoing email
table; see [inbound email](../../../docs/mail-inbox.md). See the
[SQL inventory and reconciliation procedure](../../../docs/sql-migration-reconciliation.md).
These migrations were published with release 1.1.9 and are immutable.

The 1.1.9 → 1.2.0 transition was published with release 1.2.0 (snapshot `snapshots/1.2.0.json`,
bundle `update-1.1.9-1.2.0.sql`); its migrations 001–038 are immutable and no step is appended to
it. A new transition is added only together with its first real migration, after the update and
version planning have agreed on its target (see `AGENTS.md`). It contains:

- `001` inbound email IMAP sync: the `permission.mail` column (no grant), mailbox
  connection/sync/credential columns, folder progress, skipped sources, additional source
  identities, per-user read state, a full-text search index, the mailbox audit log and the worker
  heartbeat. It migrates no data and stores no plain-text secret; existing mailboxes become shared
  mailboxes without IMAP and with sync disabled.
- `002` replaces the inbound email full-text index with one over subject, sender and `searchtext`
  (which carries recipient and CC names and addresses) instead of the stored JSON address lists; it
  changes no data, and the mail worker fills `searchtext` of existing messages.
- `003` adds `user.smtpbinding` and `config.smtpbinding`: the server, port, transport and account a
  sending password was entered for, recorded when the password is saved. The inbox only reuses a
  sending password while this binding matches; existing passwords stay unbound until they are saved
  again. It changes no data.
- `004` adds `smtpcredential` to `user`, `config` and `shop`: the encrypted SMTP password, bound to
  owner and endpoint. It changes no data; existing plaintext passwords are converted afterwards by
  the separately approved tool `application/cli/smtp-credentials.php` (see `docs/mail-inbox.md`,
  SMTP passwords), never by a migration.
- `005` adds `mailfolder.uidnext` and `mailfolder.fullsync`: the retrieval state that lets the mail
  worker fetch only new server copies between complete comparisons. Both start empty, so the first
  run after the update compares completely; it changes no data.
- `006` adds `mailmessageuser.serverstate`, `serverrevision` and `serverattempts` (read state
  changes of personal IMAP mailboxes still to be written to the server, or refused by it) and
  `mailfolder.flagmodseq` and `flagsync` (the last comparison of the server's read flags). Existing
  read states get no pending change, so nothing stored before the update is written to a server;
  personal mailboxes adopt the server's read state at their first run. It changes no data.
- `007` adds the folder structure columns to `mailfolder` (exact server name with its path
  separator, standard role, selectability, subscription, sync choice, per-folder schedule and
  removal mark) and `mailbox.foldersync` and `folderpending` (last complete folder list, messages of
  further folders still to be imported). Existing INBOX rows keep their progress and get the inbox
  role; messages, read states and pending read state changes are not altered.
- `008` adds `ebayaccount.ftpcredential`, `tokencredential` and `certcredential` (the encrypted SFTP
  password, eBay token and certificate ID, bound to tenant, account and, for the SFTP password,
  server, port and login) and `ftphostkey` (the server key an administrator confirmed for that
  server and port). It changes no data; existing plaintext values are converted inside the update
  maintenance or by `application/cli/ebay-credentials.php` (see `docs/ebay-credentials.md`), never
  by a migration.
- `009` adds the index `mailmessage.mailbox_content` (tenant, mailbox, SHA-256 of the original),
  with which the mail worker compares each new server copy with the stored messages of its mailbox
  instead of reading the whole table; it changes no data.
- `010` adds the generic option data to `itemopt`: `deliverymode`, `configgroup`, `recommended`,
  `technicalref`, `includes`, `excludes` and `requires`, maintained with the option import (see
  `docs/product-selection.md`, equipment rules). All start empty, so existing options keep their
  behaviour; it changes no data.
- `011` adds the shared processing of requests in shared mailboxes: `mailmessage.workstate`,
  `workuserid`, `workby`, `workchanged` and `workrevision` with the index `mailbox_work`,
  `mailboxuser.canwork` (edit permission; existing members keep reading only) and
  `mailfolder.arrivaluid`/`arrivalsince` (the arrival boundary of new requests). Existing messages
  get no state. The boundary is set only for folders whose retrieval is complete, so only messages
  arriving after the update become open requests (see `docs/mail-inbox.md`).
- `012` adds the index `mailmessage.search_pending` on the first character of `searchtext`, with
  which each start of the mail worker finds the messages still without search text directly instead
  of reading the whole message table; it changes no data.
- `013` adds `mailmessagelink` (confirmed assignments of stored messages to contacts and ERP
  objects, by mail tenant, message, fixed target type, target tenant and internal target ID),
  `mailmessagelinklog` (who linked, corrected and removed which target, without texts or addresses)
  and the index `mailmessage.mailbox_inreplyto` for the conversation view; existing messages get no
  assignments.
- `014` adds writing email: `mailboxuser.cansend` (send permission, 0 for existing members), the
  sender of a shared mailbox (`mailbox.sendmode`, `sendaddress`, `sendername`, `sendsignature`, an
  own SMTP account with the encrypted, endpoint-bound password `smtpcredential`, and the approval
  `sendbinding`, `sendauthorized`, `sendauthorizedby`), the copy in Sent (`mailbox.sentcopy`, off,
  `sentfolderid`) and the tables `maildraft`, `maildraftfile`, `mailsend` (one attempt per draft
  revision, unique) and `mailsendlink`; it changes no data and creates no jobs.
- `015` widens `emailmessage.recipient`, `cc`, `bcc` and `subject` to `text` and stores the texts of
  sent messages (`sender`, `recipient`, `cc`, `bcc`, `replyto`, `subject`, `body`) in utf8mb4 with
  the named collation `utf8mb4_general_ci`, not the server default; values stay unchanged, the table
  is rebuilt once (about 11 s for 200,000 messages of 2.3 KB in the test) and writes to it wait
  meanwhile. An earlier, never published draft of 015 (local commit `8b1cb8f1`, file SHA-256
  `64a48275…9837b87`, without the named collation) differs from the catalog file
  (`31e07e87…0b7152`); no installation with it is known. A database whose history holds that
  checksum stops with a changed checksum and is a separate reconciliation case
  (`docs/sql-migration-reconciliation.md`): no history correction, repair, reinstallation or
  cleanup.
- `016` adds `maildraft.token` with the unique key `user_token` (tenant, author, token): the key of
  a message begun in the mail editor, so repeated or parallel first requests of one editor create
  one draft and send it at most once; existing drafts keep NULL and no data changes.
- `017` adds `mailsend.copybinding`: the account of the mailbox a copy in Sent was planned for when
  sending, so the mail worker never writes an older copy into a changed account; existing attempts
  keep NULL, are not written anymore and no data changes.
- `018` adds the AI hints of shared mailboxes: `mailbox.aimode` (`off` for every mailbox), `mailai`
  (one job and result per message, removed with it) and `mailaiusage` (calls, failures and tokens
  per tenant and day); it creates no jobs and sends nothing.
- `019` adds `mailaiaccess` (the own Anthropic access of a tenant: encrypted key, activation, daily
  limit and a revision against stale forms and outdated work) and `mailaiaccesslog` (who changed it
  and when); it creates no rows, so every tenant keeps its previous state.
- `020` adds `mailaibulk` (a check of existing messages of a shared INBOX started by an editor: who,
  how many, active, stopped or done) and `mailai.bulkid` (its queued work items); it creates no rows
  and checks nothing until an editor starts it.
- `021` adds the inbox triage: `mailmessage.bulkkind` and `bulkkey` (header features of mass mail
  and the List-Id of a mailing; NULL until the mail worker has read the stored original of an
  existing message), `mark`, `markby` and `marked` (a member's correction: important, or done in a
  personal mailbox) and `mailreview` (the end of a user's last review per mailbox); it creates no
  rows and changes no data.
- `022` adds moving messages on the mail server: `mailboxuser.canmove` (the explicit move permission
  of a member of a shared mailbox, withdrawn for every existing member), `mailmove` (a user's
  request: mailbox, source and target folder, state, the request a move back reverses) and
  `mailmoveitem` (its fixed messages with the server location they had, outcome, reason and new
  location); it creates no rows and changes no data.
- `023` adds the reasons of failed AI checks: `mailai.detail` (the fixed reason of an unusable
  answer, such as max_tokens) and `mailaifailure` (failed calls per tenant, day, error and reason);
  neither holds content, it creates no rows and changes no data.
- `024` adds `mailai.checked` (the time of the AI result an item holds, kept while a repeated check
  runs or fails) and sets it for existing results to the time they were finished; no other data
  changes.
- `025` adds `mailai.bulkstate` (the state a message had in its check of existing messages when a
  later request took it over, so the progress of that check stays as it was); existing items get
  none, it changes no data.
- `026` adds `mailai.omitted` (the optional parts of an AI hint left out instead of being shortened,
  so the hint asks for a look at the original); existing results get none, it changes no data.
- `027` adds `mailai.duedate` (the day an AI deadline names unambiguously), `mailfollow` (the open
  matter as members decided it, a confirmed deadline, the follow-up day and private reminders) and
  `mailfollowlog` (who changed it or the processing state, and when, as fixed codes); it creates no
  rows and changes no data.
- `028` adds `mailguideline` (versions of a tenant's guidelines for reply suggestions) and
  `mailsuggest` (per message and user the requested reply suggestion, its state and text); it
  creates no rows and changes no data.
- `029` adds `mailsuggest.instruction` (the optional note of the user for one suggested reply);
  existing suggestions get none, it changes no data.
- `030` adds `mailsuggest.basis` (the SHA-256 of the conversation a suggestion was written from,
  compared by content on display and take); suggestions written before it have none and count as
  written on a changed basis, it changes no data.
- `031` adds `mailattachmenttext` (text read locally from an attachment on a user's request),
  `mailknowledge`, `mailknowledgefile`, `mailknowledgepassage` and `mailknowledgelog` (the tenant's
  company knowledge: documents, their versions with release, permission for external AI, validity
  and withdrawal, their text page by page and the log of changes), `mailaisource` (a tenant's
  release of attachment text for suggestions), `mailsuggest.sources` and `mailsuggest.rights` (the
  sources and the user's mailbox rights a suggestion was requested with) and
  `maildraft.suggestsources` (the released sources of suggestions taken into a draft); it creates no
  rows, releases nothing and changes no data.
- `032` adds `mailknowledgefolder` and `mailknowledgeplace` (the tenant's folders of documents with
  their decisions on readers, customer answers, external AI and sending, and where each document
  lies), the details and own decisions of `mailknowledge`, the open (inherited) release and the
  sending decision of `mailknowledgefile` and the document and folder of a `mailknowledgelog` entry;
  it creates no folder or place, keeps every release, revision and log entry and sets the readers of
  existing documents to `email` (everyone with access to email, the reach they had before; the value
  is only kept, never set anew). Reading and managing documents is the permission
  `default`/`documents` (view, edit), granted explicitly; the update grants it to no one.
- `033` adds `mailknowledgepackage` and `mailknowledgepackageitem` (packages of documents: a named
  choice of documents, never of copies or versions); it creates no package and changes no data.
- `034` adds `maildraftfile.knowledgefileid` and `knowledgerevision` (a document version attached to
  a draft by reference, with the revision of its decisions the author saw); it changes no data.
- `035` renames the tables of 031-033 for every module (`mailknowledge` → `librarydocument`,
  `mailknowledgefile` → `libraryversion`, `mailknowledgefolder` → `libraryfolder`,
  `mailknowledgeplace` → `libraryplace`, `mailknowledgepassage` → `librarypassage`,
  `mailknowledgelog` → `librarylog`, `mailknowledgepackage` → `librarypackage`,
  `mailknowledgepackageitem` → `librarypackageitem`) and their foreign keys, keeping every row, id
  and column; it adds `librarycontent` (each content of a tenant once, filled from the versions,
  which refer to it instead of being unique themselves), `librarydocument.record`/`recordid` (a file
  kept with one record only) and `libraryuse` (documents used by a record); it releases, moves and
  removes nothing.
- `036` adds `user.operator` (operator of the installation, separate from the tenant administrator
  `admin`): it is created empty, filled with `admin`, so every administrator stays an operator, and
  then defaults to 0 for new accounts; until it is filled DEWAWI treats every administrator as an
  operator, so no step of the update can lock the operators out.
- `037` adds `pagedraft` and `pagedraftblock` (an unpublished draft of a CMS page and its blocks,
  published at once and then removed; the public website never reads them); it changes no data.
- `038` replaces `user.operator` of 036 by an empty `user.systemoperator`: a mark copied from `admin`
  grants nothing, and the server operator designates the operators of the installation explicitly
  (see [the operator after 038](../../../tools/updates/DATABASE.md#operator-of-the-installation-after-038));
  until then the completed update keeps maintenance active. Tenant administrator rights stay
  unchanged.

The 1.2.0 → 1.2.1 transition of release 1.2.1 contains (snapshot reference added after the tag; the
consolidated `update-1.2.0-1.2.1.sql` was built but not published, see
[release notes](../../../docs/release-1.2.1.md)):

- `001` adds `mailsuggest.notes` (the user's earlier instructions for a reply suggestion, a JSON list
  of at most 8 entries) and `mailsuggest.previous` (the version before the current suggestion), so a
  suggestion can be revised without losing what the user stated or the last valid version (see
  [revising a suggestion](../../../docs/mail-inbox.md#antwort-vorschlagen)); both start empty and it
  changes no data.

The 1.2.1 → 1.2.2 transition of release 1.2.2 (snapshot reference in the tag, no consolidated update, see
[release notes](../../../docs/release-1.2.2.md)). Each step
adds only new tables or columns without position or index, so the whole transition can run in the
browser where the update page allows it. It contains:

- `001` adds the optional website icon `shop.favicon`: a published picture of the tenant's media that
  the site layout links as the browser tab and bookmark icon. The column starts empty for every
  existing website, which keeps the browser's default icon; no data changes.
- `002` adds product master data independent of manufacturers and suppliers: the table `brand` (public
  brands of a tenant) and `item.brandid`, `item.seriesid` (a product series kept as a `category` of type
  `series`), `item.lifecycle` (product status `active`, `in_development`, `phasing_out`, `discontinued`,
  `archived`) and `item.discontinuedate`, plus the status history `itemlifecyclelog`. Existing items
  start as `active` without brand, series or date, so public visibility, documents and stock stay
  unchanged; `active` is a technical default, not a confirmation that a product is still made. It
  changes no data and adds no index on `item`.
- `003` adds `task.processid` (the process a task belongs to, of the same tenant; optional); existing
  tasks get none and it changes no data (see [tasks of a process](../../../docs/processes.md#tasks-of-a-process-block-c)).
- `004` records the email message a version of a record's own file was filed from
  (`libraryversion.mailmessageid`, NULL for all other and existing versions). Without foreign key or
  index: the file stays when the message is deleted; only users who may read the message see where it
  came from. It changes no data.

The 1.2.2 → 1.3.0 transition of release 1.3.0: its tag carries the snapshot reference, and the
consolidated update `update-1.2.2-1.3.0.sql` was published with it
([release notes](../../../docs/release-1.3.0.md)). Because `001` and `002` rebuild `mailmessage`, a
plan with them runs through the terminal command; `003` and `004` alone usually run on the update
page. It contains:

- `001` counts the files of an email apart from the images its text embeds (logos, signature pictures):
  `mailmessage.filecount`, NULL until determined, and the mail worker's cursor `mailworker.filecursor`.
  New messages are counted at import; the worker counts existing ones in steps of 500 from their stored
  parts and HTML text only, never from the mail server (see the [message
  page](../../../docs/mail-inbox.md#message-page)). Until then the count of all parts applies, as
  before. It changes no data. It adds a column to `mailmessage`, whose full-text index makes MariaDB
  rebuild the table: the update page offers the supervised terminal command, and the step takes
  longer the more messages are stored (about 0.2 s per 1,000 messages on a test server, depending on
  disk and load).
- `002` records messages another mail program marked for deletion on the server (`\Deleted`) but did
  not remove yet, such as the source of a move between accounts in Thunderbird:
  `mailmessage.serverdeleted`, NULL when not marked or not known, and `mailfolder.deletedsync`, the
  time of the last complete check of the folder, NULL meaning unknown. The mail worker checks with a
  read-only search, never sets or removes the flag and never expunges; the first retrieval
  after the update checks every folder in full (see [synchronization
  rules](../../../docs/mail-inbox.md#synchronization-rules)). It changes no data. Like `001` it
  adds a column to `mailmessage`, so the update page offers the supervised terminal command (about
  0.2 s per 1,000 messages on a test server).
- `003` adds `item.archivepublic`, the release of an archive page for a product no longer sold: a
  discontinued or archived item that stays assigned to its website keeps its shop address as a page
  without price or cart when the flag is 1. It is 0 for every existing item, so no archive page
  appears through the update; the column alone never makes an item public. It changes no data and
  usually runs on the update page without rebuilding the table.
- `004` creates the empty table `itemrelation` for relations between items of one tenant: successor,
  replacement, alternative, accessory and spare part, read from `itemid` to `relateditemid`, with the
  confirmation of successors and replacements (`approved`, `approvedby`, `approvedtime`), an optional
  period (`validfrom`, `validuntil`) and a note. One row per tenant, item, related item and type; a
  removed relation keeps its row with `deleted` = 1. It changes no data and usually runs on the update page.

The 1.3.0 → 1.3.1 transition of release 1.3.1: its tag carries the snapshot reference, and the
consolidated update `update-1.3.0-1.3.1.sql` was built and verified but not published, as 1.3.1 is
published only as the source archive of its tag ([release notes](../../../docs/release-1.3.1.md)).
Because `006`, `014`, `015` and `016` rebuild `itematr`, `item` and `category`, a plan with them runs
through the terminal command. It contains:

- `001` adds `item.generation`, the generation of an item as entered text (NULL for every existing
  item), and creates the empty table `itemalias` for former or other designations of an item of one
  tenant: a former number (`sku`), manufacturer number (`manufacturersku`), GTIN (`gtin`) or model
  name (`model`), each with an optional period (`validfrom`, `validuntil`) and source. They serve
  search and import matching only: nothing is renumbered or merged, and stored documents keep their
  numbers. The same value may name several items; the application then refuses to match instead of
  choosing one. A removed alias keeps its row with `deleted` = 1, and the foreign key on the item of
  the same tenant prevents an item with aliases from being removed from the database. It changes no
  data and usually runs on the update page.
- `002` adds five facts to `media` for a download: its document kind (`doctype`, one of the fixed
  kinds), its language (`language`, such as `de_DE`), its revision as text (`revision`) and the dates
  it is valid from and until (`validfrom`, `validuntil`). NULL means not stated, which every existing
  file keeps: it stays listed as before. The shop lists a download only in its website's language (or
  for all languages) and within its validity; the file itself stays reachable at its address. Columns
  at the end of the table without index; it changes no data and usually runs on the update page.
- `003` adds `item.metatitle` and `item.metadescription`, the search engine title and description
  maintained for a product page (NULL for every existing item). Without them the website keeps deriving
  title and description from the shop title or title and the shop description, as before; heading,
  structured data and product feed keep the product name and description. It changes no data and
  usually runs on the update page without rebuilding the table.
- `004` adds `item.specialpricefrom` and `item.specialpriceuntil`, the first and last day of the special
  price (`specialprice`), both included; NULL leaves that side open. Both are NULL for every existing
  item, so every stored special price keeps applying without limit. It changes no data and usually runs
  on the update page.
- `005` adds `item.purchaseenabled` and `item.salesenabled`, the purchase and sales approval of an
  item: 0 blocks the item for new purchase or sales positions, NULL (not set, every existing item) and
  1 allow it. Both are independent of the status, the stock and the shop release, and stored
  documents keep their positions. It changes no data, so no item becomes blocked, and usually runs on
  the update page.
- `006` gives item attributes an identity, a data type and a visibility (PD-02 P1): `itematr.attrkey`
  names the same technical property across the items of a tenant, `itematr.instancekey` tells several
  values of one property apart (such as two water connections), and `itematr.datatype` is `text`,
  `number` or `boolean` (NULL = text). `itematr.visibility` and `itematrset.visibility` are `public`,
  `documents` (customer documents only) or `internal`; the strictest level of attribute and group
  applies, and NULL on both keeps each output channel's previous rule. The generated column
  `itematr.activekey` with the unique key `itematr_active_identity` (clientid, activekey) allows only one
  active row per tenant, item, key and instance; rows without key and removed rows stay free. Every
  existing row keeps NULL, so nothing is shown or hidden differently through the update. The generated
  column, the unique key and the enumerations make the update page offer the supervised terminal
  command (about 1 s per 100,000 attribute rows on a test server); take a backup before it. The step
  fails with error 1062, and stays failed, if two active rows of one tenant already share item, key and
  instance; before this step no key exists, so this cannot happen on an upgrade.
- `007` adds the tables `pricelist` (an imported manufacturer price list of a tenant: title, manufacturer,
  version, price date, currency, price unit, file name and SHA-256 of the file, `state` active or
  withdrawn) and `itemprice` (one list price of an item as stated in the list, net, in its own currency
  and price unit, never converted, with an optional period). Both reference items and lists of the same
  tenant with `ON DELETE RESTRICT`: a list is withdrawn and keeps its prices, an item with list prices is
  only soft-deleted. Both tables start empty; it changes no data and usually runs on the update page.
- `008` adds `item.producerid`, the production partner of an item: a contact of the contact client of
  the item's owner (for a child client its parent), NULL for every existing item. There is no foreign
  key, because contacts of a child client live in its parent; the application accepts only a contact
  of that client that is not removed. The partner is internal: no shop page, feed or AI export holds
  it and the import does not change it; only the full product data export names it, to users with the
  right to view contacts. It changes no data and usually runs on the update page.
- `009` creates the empty tables `itemsupplier` and `supplierterms`. `itemsupplier` names a supplier of
  an item of the same tenant (a contact of the owner's contact client, checked by the application, as
  contacts of a child client live in its parent) with its order number, an optional purchase price,
  minimum order quantity, delivery days, period and note; `isdefault` marks the usual supplier, at most
  one per item. `supplierterms` holds a condition of a supplier, optionally limited to a manufacturer,
  brand or category: a discount in percent off the manufacturer list price or a net amount, with an
  optional period. Both are purchase data, visible only with the purchase price right, and never
  public. `item.cost` stays the own purchase price and is never written from here. The item foreign
  key is `ON DELETE RESTRICT`; removed rows keep `deleted` = 1. It changes no data and usually runs on
  the update page.
- `010` creates the empty tables `productimportlog` and `productimportitem`, the log of confirmed
  product imports that changed something: time, account, SHA-256 and format of the uploaded file (never
  its name or content), areas, list modes and the numeric counters of the preview, and the ids of the
  items the file names. Entries are only added, inside the import transaction. The log references the
  tenant and the item rows the log entry of the same tenant, both `ON DELETE RESTRICT`; there is no
  foreign key to `item`, which is only soft-deleted. Entries are kept without limit until a retention
  period is decided. It changes no data and usually runs on the update page.
- `011` adds `shop.feedcondition`, the condition a website states for all its products in the product
  feed: `new`, `refurbished` or `used`. NULL (every existing website) states none, as before; the
  application accepts only these values. It changes no data and usually runs on the update page.
- `012` creates the empty table `itemtext`, the website texts of an item in another language: shop title,
  short description, description, meta title and meta description for one language (as `shop.language`)
  and either every website of that language (`shopid` 0) or one website. An empty text is not translated,
  so the website shows the next text: the same language for all websites, then the item itself. The
  table references the item of the same tenant, `ON DELETE RESTRICT`; removing an item keeps its texts. It
  changes no data and usually runs on the update page.
- `013` adds `mailsuggest.origin` (why a reply suggestion was written without a request: `review` after
  the AI check, `assign` after taking or assigning the message; NULL when the user asked for it, so for
  every existing suggestion), `mailaiaccess.autosuggest` (the company allows replies to be prepared) and
  `mailbox.autosuggest` (the mailbox prepares them), both 0 for every company and mailbox, so nothing is
  prepared until an administrator and the mailbox switch it on. It changes no data and usually runs on
  the update page.
- `014` adds `itematr.unitcode`, the unit a numeric technical attribute is stored in (PD-02 P2): a code
  of the unit catalog registered in the application (`Items_Service_AttributeUnits`, ASCII such as `kW`,
  `degC` or `m3_h`), never a display symbol. A value converts only within its quantity; °C and K, and
  sound levels, never convert. NULL (every existing row) means no controlled unit, and `uom` stays the
  free display text. Column at the end of the table without index; it changes no data. Because the
  indexed generated column `activekey` (006) rules out an instant column change on `itematr`, the step
  rebuilds the table and runs in the terminal after a database backup, like `006`.
- `015` adds the reference conditions of technical attribute values (PD-02 P3) and the source and check
  of a value (PE-7a). `itematrcondition` holds versioned conditions of a tenant, such as a rating point,
  a seasonal efficiency climate, a sound measurement or an electrical supply: `kind` is a kind registered
  in the application (`Items_Service_AttributeConditionKinds`) with typed parameters in
  `parameters_json`; a revision a value names never changes, a change becomes a new revision with
  `supersedesid`. On `itematr`, `conditionid` names the condition of a value and `sourcedatasetid` the
  approved technical data set it was taken from, both of the same tenant; `origin` says how a value was
  entered, `sourceclientid`/`sourceversionid`/`sourcepage` name the library document version and page,
  and `reviewed`/`reviewedby`/`reviewhash` its last check, which counts only while `reviewhash` matches
  the current value. All foreign keys are composite and RESTRICT. The table starts empty and every new
  column is NULL, so no data changes. Like `014` the step rebuilds `itematr` and runs in the terminal
  after a database backup.
- `016` adds attribute templates per technical product group (PD-02 P4). A technical product group is a
  category of type `technical` of the tenant; `item.techgroupid` assigns at most one to an item (NULL =
  none). `category` gets `UNIQUE (clientid, id)` as the target of composite RESTRICT foreign keys, so the
  database keeps group and template within the tenant of the category. `itematrtemplate` holds one
  template per group, `itematrtemplateline` the attributes the group expects (key, group title, title,
  data type, allowed values of a choice, unit, default level, several values, filter and comparison by
  the shop, kind of required reference condition). A template only pre-fills and lists gaps; it never
  writes or changes a value. Removed rows keep `deleted` = 1 and their unique keys. The tables start empty
  and every item keeps no group, so no data changes. The `item` and `category` changes rebuild those
  tables and run in the terminal after a database backup.

The 1.3.1 → 1.3.3 transition of release 1.3.3: its tag carries the snapshot reference; the
consolidated update `update-1.3.1-1.3.3.sql` was built and verified with it but not published
([release notes](../../../docs/release-1.3.3.md)). Because `002`, `003` and `006` rebuild or index
`itematr` and `mailmessage`, a plan with them runs through the terminal command. It contains:

- `001` creates the empty tables `sourceformat`, `sourcejob`, `sourcejobfile` and `sourcejobblock`
  for processing manufacturer documents of the library. `sourceformat` holds a tenant's format rules
  per manufacturer, one row per revision: its kind (`pdf`, `xlsx` or `csv`) and the mapping as JSON
  in a fixed schema with its SHA-256, which the application checks and never executes (no formulas,
  class names or SQL). After its insert a revision keeps `kind`, `revision`, `mapping_json` and
  `mapping_sha256`; only `reviewed`, `reviewedby` and `deleted` change, with `modified` and
  `modifiedby`, and a changed rule is a new revision. `sourcejob` is a processing case of a tenant
  with an optional manufacturer (checked by the application, without a foreign key), its state and
  the heartbeat of the worker. `sourcejobfile` names each library version a case reads, with the
  version's SHA-256 copied at capture, its number of pages, the format rule used, the replaced
  version of the same document, its state and the worker's claim. `sourcejobblock` holds the result
  of the reader for each part of a file read (a range of pages), written once: `ok` with the result
  as JSON and its SHA-256 (texts with page and position, never a path), or the code of why the part
  could not be read. A file counts as read completely only when its parts cover all its pages
  without gap and each is `ok`; otherwise it shows as incomplete, and reading resumes at the first
  missing part, so a large catalog is read in parts and an interrupted worker loses no finished
  part. The version belongs to the library of the tenant of the case's creator, which may be another
  client than the case's tenant (a child client works on the items of its parent), so the foreign
  key goes to (`sourceclientid`, `versionid`) of `libraryversion`; the application checks that this
  tenant is the creator's own and that the creator reads the document. The same file is captured
  only once per case, and a part belongs to a file of the same case and tenant. All foreign keys
  restrict: a library version in use, a case with files, a file with parts and a file named as a
  replaced one cannot be removed from the database. Results are confidential like the documents they
  come from: they are not part of the database export. It changes no data and usually runs on the
  update page.
- `002` makes the reference condition part of the identity of technical attribute values and template
  lines (PIM-132 K3): one property can hold one value per operating point, such as the heating
  capacity at A7/W35 and at A2/W35, without instance keys. `itematrtemplateline.conditionkey` names the
  reference condition a template line expects (`''` = none, every existing line), and a line is unique
  per template, attribute key and condition. `itematr.activekey` adds `conditionid` (empty without one)
  to the identity of an active keyed value. Every existing identity only gains that part, so
  identities unique before stay unique and the step cannot fail on the data: no value is merged,
  moved, renumbered or changed, values that tell operating points apart by instance keys keep them,
  and checks stay valid. The template lines change first, in a fraction of a second; then `itematr`
  is rebuilt, about 1 s per 100,000 attribute values (MariaDB 10.11 and 10.5), during which writes
  to attribute values wait and reads continue. It runs in the terminal after a database backup.
  Nothing else may use the database during the update (no backup, reports or SQL clients): the
  maintenance mode only drains requests of the application. A long transaction on `itematr` delays
  the rebuild by up to 120 s, during which reads of attribute values wait too; then `002` is recorded
  as failed and the update stops. After an interruption between its two statements, the template
  lines are already changed and `itematr` is not; only the
  [reconciliation](../../../docs/sql-migration-reconciliation.md) clears that state, and nothing is
  repeated automatically.
- `003` stores what a delivery report of a mail system (RFC 3464) says: `mailmessage.deliveryreport`, the
  outcome for its recipients read from the *Action* fields of its delivery-status part (`failed`,
  `partial`, `delayed` or `other`), and `mailmessage.deliveryfor`, the Message-ID of the reported message
  from the report's own header part; both are NULL when the message is no report or nothing is certain,
  never set from the type of a part alone. The key `mailbox_deliveryfor` finds the reports of a message in
  its mailbox. Both are a hint only: the send state, assignment and matter of a message never change (see
  the [message page](../../../docs/mail-inbox.md#message-page)). Existing messages stay NULL; it changes
  no data. It adds columns to `mailmessage`, whose full-text index makes MariaDB rebuild the table, so the
  update page offers the supervised terminal command after a database backup: about 20 s (MariaDB 10.11)
  to 25 s (10.5) per GB of `mailmessage` on a test server (53 s and 70 s for 1 million messages of about
  2.8 KB). Reading emails goes on during the rebuild; retrieval and synchronization wait until it ends.
  Nothing else may use the database during the update (no backup, reports or SQL clients).
- `004` creates the empty table `sourcejobvalue`, the record of the item fields taken over from
  manufacturer documents: for each confirmed take-over one row per item field written, with the
  value taken over, the processing case and file it came from, its page (empty for spreadsheets),
  the time and the confirming account. Rows are only appended and never changed or removed, so the
  latest row of an item and field is the last value taken from a source; a stored value that differs
  from it was changed by hand afterwards. The workbook import and the item page write no rows. All
  foreign keys restrict (items, cases and files are only marked as deleted by the application). It
  is not part of the database export. It changes no data and usually runs on the update page.
- `005` adds `itematrcondition.published` (PIM-132 E-5): a value at an operating point appears on
  public channels (website, shop search, filters, comparison, inquiry, marketplaces, the AI export)
  only when the revision of its reference condition is marked public; internal data, history and
  sources stay as they are. Default 0: every existing condition stays internal, and nothing is
  published automatically, so values at operating points leave public pages until their condition
  is released. A new revision also starts internal, even when its predecessor was public, so a
  changed wording is published only once someone marks that revision public again. One column at
  the end of the table, no index and no data change; a brief metadata change, eligible for the
  browser.
- `006` adds the index `client_parent` (`clientid`, `parentid`, `deleted`) to `itematr` (VM-62).
  Product pages, category pages, filters and the comparison read the attributes of each item by
  `parentid`; without the index every read scanned the whole table (a category page of 25 items
  took 12–42 s at 2 million attribute values, with the index about 10 ms). No data changes. Like
  `002`, the step runs in the terminal after a database backup, because `itematr` has an indexed
  virtual column; the index is built in about 1.6–4.7 s at 2 million attribute values (MariaDB 10.11
  and 10.5), and reads and writes do not wait.
- `007` adds `mailai.replykind`, the kinds of response the AI read for a message (instruction version
  5): a sorted comma list of `schriftlich` (a written reply), `rueckruf` (a call back), `handlung`
  (another action asked for) and `intern` (internal work only), empty when none is needed. It decides
  the open rank and the reason shown, and only `schriftlich` lets a reply be prepared without a request
  (see the [AI hints](../../../docs/mail-inbox.md)). Existing results keep NULL and are not checked
  again; they rank, show and prepare replies as before. A column at the end
  of `mailai` without index; it changes no data.
- `008` creates the empty table `itematrconditiontext` (VM-93), the title and basis of one revision of
  a reference condition in another language (code as `shop.language`). An empty field is not
  translated, so websites and documents show the main-language wording of `itematrcondition`. A
  translation changes only the wording, never the kind, parameters, point, key or revision, and it is
  public exactly when its revision is; issued documents keep their archived text. One row per
  revision and language (UNIQUE `client_condition_language`); the foreign key to the condition
  restricts. It changes no data and usually runs on the update page.
- `009` creates the empty table `itematrtitletext` (VM-187), the title of an attribute key or of an
  attribute group in another language (code as `shop.language`), once per tenant: `kind` 'attribute'
  names the key (`itematr.attrkey`), `kind` 'group' the trimmed main-language group title, compared
  exactly. Without a row websites and documents show the main-language title; lookups by title, keys
  and filters keep the main-language wording, and issued documents keep their archived text. One row
  per tenant, kind, name and language (UNIQUE `client_kind_name_language`), without foreign key, as
  the name is a key or a wording, not a row: a title stays when no item uses its key or group title any
  more and applies again when one does. It changes no data and usually runs on the update page.

The 1.1.8 baseline verification accepts exactly these definitions (see [narrow
compatibility](../../../tools/migrations/README.md#narrow-compatibility-and-manual-baseline-reconciliation)).
Fresh installations from release sources register these migrations as contained through the verified
snapshot reference (`tools/migrations/snapshots/`); see [fresh
installations](../../../tools/migrations/README.md#fresh-installations-and-future-releases).

Use `FROM-TO/NNN-description.sql`, starting with
`1.1.8-1.1.9/001-description.sql`. Each transition starts at `001`; numbers are
consecutive, three digits, at most `999`. Descriptions contain lowercase ASCII
letters/digits separated by hyphens. The full relative path is the immutable ID.

The ordered `transitions` array in `registry.json` explicitly declares the release
chain. The first `from` is `1.1.8`; every subsequent `from` equals the previous
`to`; each `to` must increase numerically. Every transition has at least one
migration. Files are declared in numeric order, without gaps. No implicit
directory sorting, date sorting or filesystem order is used.

Example of the registry format (documentation only):

```json
{
    "transitions": [
        {
            "from": "1.1.8",
            "to": "1.1.9",
            "migrations": [
                {"file": "001-example.sql", "depends": []},
                {"file": "002-example.sql", "depends": ["1.1.8-1.1.9/001-example.sql"]}
            ]
        }
    ]
}
```

Every migration implicitly depends on its immediate predecessor, including across
transitions; the first depends on `baseline/1.1.8`. Additional `depends` entries
must name earlier full migration IDs. Forward, missing and cyclic dependencies
are rejected. Empty transitions, missing/extra SQL files and sequence gaps stop
the runner. Already executed files and registry entries remain permanently;
their bytes, identifiers and dependency definitions are immutable. Append a new
migration to correct an earlier one after its state has been resolved.

Use ordinary semicolon-separated CREATE TABLE/INDEX, ALTER TABLE, DROP TABLE/INDEX,
RENAME TABLE, INSERT INTO, UPDATE and DELETE FROM statements. The installer SQL
splitter is reused. Session changes, transaction control, stored programs,
DELIMITER, executable comments and writes to the history table are unsupported, and
so are `IF [NOT] EXISTS` in DDL (except `CREATE TABLE IF NOT EXISTS`, whose table is
checked before the start), grouped `ADD (...)` in ALTER TABLE and foreign keys that
ALTER TABLE adds without a constraint name: they would skip an existing or missing
object without notice or hide it from the check before the start. For the same reason
table names are unqualified, CREATE TABLE carries its column list (no `LIKE` or bare
`SELECT`), CREATE INDEX is written as `name ON table (...)`, and in ALTER TABLE no
keyword touches a quoted name (`` ADD COLUMN `x` ``, not `` ADD COLUMN`x` ``). Names in DDL
consist of ASCII letters, digits and underscores, comments in DDL stand only before the
statement (so DDL carries no `#` or `--`, also not in strings), and files contain no
control characters other than tab and line breaks, and no carriage return without line feed.
SQL files are reviewed repository code, not untrusted user input; this prefix
validation is not a general SQL sandbox. Keep statements scoped to the selected
installation and preserve tenant/data/document invariants.

See [operator and release workflow](../../../tools/migrations/README.md).
