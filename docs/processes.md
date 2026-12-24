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
- No payment or processing state is inferred, and the process fields for delivery and payment status
  stay manual. The delivery progress of sales orders is derived next to them only where the documents
  allow it (see [Delivery progress](#delivery-progress-block-e)).

### Open tasks

Open tasks (not completed, cancelled or finished) that refer to a document of the case by its
number or are linked to the process (see [Tasks of a process](#tasks-of-a-process-block-c)). They are sorted by due date; overdue tasks and tasks due today are marked. Tasks have no
permission column of their own and keep the module default, as in the contact overview. Only
numbers of documents the case found are followed.

### Delivery progress (block E)

Next to the manual delivery status, the block shows for every issued, active sales order of the case
how far its delivery notes deliver it: per item the ordered, delivered and open quantity, returns and
excess deliveries, and per order "not delivered yet", "partially delivered" or "fully delivered". The
same section stands in the shipping tab of a process, above the manual delivery status it never changes.

Only unique relations count (`Application_Service_DeliveryProgress`):

- A delivery note belongs to the sales order whose number it carries (its `salesorderid`); several
  delivery notes of one order (partial deliveries) add up. Cancelled delivery notes do not count;
  drafts are named but not counted.
- A delivery position belongs to the order position of the same item and unit; several positions of
  one item add up. Negative quantities on an issued delivery note are returns and are subtracted.
- An order shows no quantities, only "not certain" and the reason, when a position has no item, the
  units differ, a delivered item is not in the order, more is returned than delivered, or the case
  contains an issued delivery note that names no order of it (then no order is certain). Order numbers
  several orders carry are already left out by the document chain.
- Purchases have no receipt documents; the receipts of purchase orders appear as stock planning
  entries (block D) with their fulfilled quantity.

Sales orders and delivery notes are read with their view permission in the tenant that owns sales;
without the view permission of delivery notes the section is left out. Nothing is written: no
document, position or status changes. At most five orders and ten items per order are listed; on
the page of a sales order the order itself is named, not linked.
`partials/delivery-progress.phtml` renders it.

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

Document pages (the types `Mail_Service_Links` assigns: quote requests, purchase orders, quotes,
sales orders, invoices) and task pages show the open emails assigned to that record in the same way;
messages of other records of the case are not shown there.

### Open emails in the case

Below the open emails of the record, *Open emails in this case* names the other documents of the case
that have open emails for the user, each with its number of open emails and the rank of the most
pressing one, the most pressing first (`Mail_Service_Links::mattersFor()`, counted as `matters()`
counts, with the same rights). A document or task page also names its process: the process a task
names, or the one process that carries the number of the document (`Processes_Service_ProcessChain`;
none when several do). It shows counts and ranks only, never subjects or senders; the entry opens the
record, whose own section lists the messages. The counts take one grouped read for the whole page.

`partials/mail-matters.phtml` renders the entries and is shared with the contact overview. Parameters:
`rows` (the rows of `matters()`), `origin` (`type:id` of the record, for the way back) and `classes`
(`list`, `item`, `meta` of the surrounding section). Heading, count and "more" belong to the caller.
Only ranks of `Mail_Model_Inbox::OPEN_RANKS` are shown.

## Tasks of a process (block C)

A task can name the process it belongs to (`task.processid`, migration `1.2.1-1.2.2/003`). The link is
optional: existing tasks and tasks of no process stay as they are, and a process stays usable without
tasks or documents.

- The overview tab of a process offers "Create task for this process" (POST with CSRF). The new task
  takes over the customer and the document numbers of the process and is linked to it.
- The task form offers the open processes of the task's customer, the linked one and "No process".
- The related information of a task links its process next to its contact; the open tasks of a
  process include its linked tasks, also for a process without documents.

`Processes_Service_TaskLink` checks every link: only with the view permission of processes, and only
an undeleted process of the tenant that owns processes for the user. Anything else is neither offered,
stored nor shown; a stored link to another tenant's process stays invisible. Without the view
permission of processes the task form has no process field.

## Process list: next step (block B)

The process list shows the next step of each process: its open task that is due first (overdue and
due today marked), with its day and the number of more open tasks. A task counts when it is linked to
the process or names one of the document numbers the process itself carries, of a type the user may
view and that exactly one document of the type has (`Processes_Service_NextSteps`; one batch of
queries per page). The related information of the process follows the whole case.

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
- `casematters` (`true`): the open emails of the other documents of the case and of the record's
  process, counted per record. Process, document and task pages pass it.
- `process`: the process a task names; shown as link when the user may see it.
- `processtasks`: the id of a process whose linked tasks join the open tasks.
- `tasks`, `delivery`, `stock` (default on) and `rounds` (default four).

A record with nothing but itself renders nothing; with a contact or process only those links. A seed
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
- delivery progress with partial and multiple deliveries, a return, an excess delivery with a draft,
  and the uncertain cases (position without item, other unit, item not ordered, delivery note without
  order), per right and tenant, and the shipping tab next to the unchanged manual status;
- open emails on quote and task pages, only of the record itself;
- tasks of a process: link shown, offered and stored only within the tenant and with the process view,
  removed, created from the process (POST only), and refused for other tenants;
- the next step in the process list per right and tenant;
- stock planning with shortage and receipt, drafts, cancelled, deleted and foreign entries, the child
  tenant with the parent's stock, and roles without stock permission;
- roles without the view permission of document types or contacts;
- unchanged records and page times;
- the shared entry: current document and task, contact link, standalone documents and drafts,
  an ambiguous own number, and a role that may not see the seed type;
- German and English at 1280 and 390 px, including the way to the messages tab.
