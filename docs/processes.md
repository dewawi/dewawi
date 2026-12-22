# Processes ("Vorgänge")

A process tracks a business case: a customer order, a purchase, a delivery, a payment or any other
piece of work. It is usable on its own and never requires a particular document. Its notes, its
fields and their auto-save stay as they are.

This document describes the process workspace of the 1.2.2 development line. It is extended block by
block.

## Related information ("Zusammenhang", block A)

The overview tab of a process (edit page and read-only view) starts with what belongs to the
process. The block is derived from relations that exist, stores nothing and changes no record.
A process without related documents, tasks, open emails or messages shows no block.

Implementation: `DEEC_Document_Chain` (document chain), `Application_Service_DocumentContext`
(sections), `partials/document-context.phtml`, `css/document-context.css`;
`Processes_Service_ProcessContext` passes the numbers and the messages of the process. Document and
task pages use the same entry (see [Shared entry](#shared-entry-for-documents-and-tasks)).

### Documents of the case

Documents refer to each other by document number: a sales order carries the number of its quote,
a delivery note those of its order and invoice, a credit note and a reminder that of the invoice,
a purchase order those of the sales documents it was generated from. A process carries the numbers
of the documents it was generated from, or numbers entered by hand (quote, sales order, delivery
note, invoice, prepayment invoice, credit note, purchase order).

`DEEC_Document_Chain::resolve()` starts from the numbers of the process. Every document that has one
of the known numbers, or names one, belongs to the case; its own numbers and the numbers it names
extend the case (at most four rounds). So several delivery notes (partial deliveries), several
invoices, credit notes, reminders, purchase orders and quote requests appear as they exist, without a
fixed process structure.

| Type | Numbers it names |
| --- | --- |
| Quote request | quote, sales order, invoice |
| Quote | – |
| Sales order | quote |
| Purchase order | quote, sales order, invoice, quote request |
| Delivery note | quote, sales order, invoice |
| Invoice | quote, sales order, delivery note |
| Credit note | quote, sales order, invoice |
| Reminder | invoice |

The quote monitoring uses the same columns for the follow-up documents of a quote (`quoteid` of
sales orders, invoices and delivery notes).

Every document shows its own number (or "draft"), state, date, total and title, in the order of a
business case and by date. Cancelled documents stay visible and are marked. Issued documents open
read-only, drafts open for editing when the user may edit them. At most ten documents per type are
listed; more are counted.

Rules:

- Each document type is read only with its view permission and in the tenant that owns its module's
  data (`client['modules']`, as `DEEC_Permission::getObjectContext()`), without deleted documents.
  A type the user may not see neither appears nor extends the case, and is not counted.
- Numbers are unique per document type and tenant. A number that several documents of one type carry
  is ambiguous: it is not resolved and not followed. The block names it, so it can be corrected.
- A number entered on the process for which no document of a visible type exists is named as well.
- No delivery, payment or processing state is inferred. The process fields for delivery and payment
  status stay manual.

### Open tasks

Open tasks (not completed, cancelled or finished) that refer to a document of the case by its
number. They are sorted by due date; overdue tasks and tasks due today are marked. Tasks have no
permission column of their own and keep the module default, as in the contact overview. Only
numbers of documents the case found are followed.

### Stock (block D)

The stock planning entries of the case: reservations for its sales orders and expected receipts of
its purchase orders, matched by the ids of the documents the case found (so only documents the user
may view). They are read in the tenant that owns items (the parent of a child tenant), only for
items of that tenant, and only with the view permission for stock planning. Drafts, planned and
completed entries are listed, cancelled and released ones are not. For a planned reservation with a
remaining quantity the block shows whether the stock covers it on its date, the shortage and the
first date with sufficient stock, exactly as `Items_Service_StockPlanning::getAvailability()`
calculates them (read-only instance for the owner of items, without the entry itself). Nothing is
derived from stock columns and nothing is written. Positions without a planning entry show nothing:
without a warehouse there is no reliable availability.

### Messages

The three newest messages of the process as its messages tab lists them
(`Contacts_Model_Get::communication()`): sendings from DEWAWI and mailbox messages assigned to the
process, with the access rules of `Mail_Service_Links`; personal mailboxes stay with their owner.
A mailbox message opens in the mailbox with the way back to the process, a sending opens the
messages tab.

### Open emails

The mailbox messages assigned to the process that are still open for the user, as the open view of
the inbox ranks them (`Mail_Service_Links::matters()`): due, urgent, to answer, to do, waiting, to
check; done ones never. The section counts them and lists the three most pressing with their rank,
deadline or follow-up, what the team waits for, who works on it in a shared mailbox, receipt, sender
and mailbox. Only messages of mailboxes the user is a member of, with the view permission of the
process and its tenant; a private reminder counts only for its owner. Nothing is changed: opening the
page marks nothing as read. A message opens in the mailbox with the way back to the process.

`partials/mail-matters.phtml` renders the entries and is shared with the contact overview. Parameters:
`rows` (the rows of `matters()`), `origin` (`type:id` of the record, for the way back) and `classes`
(`list`, `item`, `meta` of the surrounding section). Heading, count and "more" belong to the caller.
Only ranks of `Mail_Model_Inbox::OPEN_RANKS` are shown.

## Shared entry for documents and tasks

`Application_Service_DocumentContext::build($seeds, $options)` gives the same sections for any record
the request may open; `partials/document-context.phtml` renders them
(`$this->partial('partials/document-context.phtml', ['context' => $context, 'messagesTab' => '#tab…'])`).
The translations are global (`DOCUMENT_CONTEXT_*` in `languages/*/default/document.php`), so the
partial works on every module page.

- `$seeds`: document numbers by type, for a document `DEEC_Document_Chain::seeds($type, $row)` (its
  own number and the numbers it names; a draft has only the numbers it names).
- `current` (`['type' => …, 'id' => …]`): the record itself, matched by id, so drafts work. A document
  stays in its list, marked and not linked, and is not counted; a task is left out of the tasks.
- `contact`: the contact number the record carries. The service shows it as link only when the user
  may view contacts and exactly one undeleted contact of the tenant that owns contacts has it (the
  parent tenant for a child tenant); the link opens for editing only with the edit permission.
- `messages` (`['documentid', 'module', 'controller', 'contactid']`): the latest messages of the
  record. Document pages leave it out, they have their own messages tab.
- `matters` (`['type', 'id']`, a target of `Mail_Service_Links`): the open emails of the record.
- `tasks`, `stock` (default on) and `rounds` (default four).

A record with nothing but itself renders nothing; with a contact only the contact link. A seed
number of a visible type that is ambiguous or missing is named, the record's own number included.
Seed numbers of types the user may not see are neither named nor followed to tasks.

## Tests

`tests/processes/context-http.py` runs the real application (Apache, PHP, MariaDB, `index.php`) and
Chromium. It checks:

- the chain with partial deliveries, a cancelled delivery note, a draft invoice, a credit note,
  a reminder, a purchase order and a quote request;
- deleted, unrelated, foreign-tenant and child-tenant documents with the same numbers;
- ambiguous and missing numbers;
- tasks and messages, including mailbox membership and a personal mailbox;
- open emails: a due matter of a shared mailbox with follow-up, waiting reason and worker, a personal
  one for its owner only, nothing without a mailbox, a link to the same process id of another tenant,
  and mail states unchanged;
- stock planning with shortage and receipt, drafts, cancelled, deleted and foreign entries, the child
  tenant with the parent's stock, and roles without stock permission;
- roles without the view permission of document types or contacts;
- unchanged records and page times;
- the shared entry: current document and task, contact link, standalone documents and drafts,
  an ambiguous own number, and a role that may not see the seed type;
- German and English at 1280 and 390 px, including the way to the messages tab.

## Next blocks

- B: the process list shows the derived documents and the next step.
- C: tasks and follow-ups created on a process. This needs a database relation and is planned with
  the update session.
- E: derived delivery progress next to the manual delivery status, without overwriting it.
