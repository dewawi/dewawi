# Contact overview ("Aktuell")

The first tab of a contact (edit and read-only view) starts with a compact block of current matters.
It connects existing records and stores nothing of its own: there is no activity table, no cache and
no new status. Older entries stay in the existing history and message tabs.

Implementation: `Contacts_Service_ContactOverview` (data), `contacts/contact/overview.phtml`
(rendering), `css/contact-overview.css`, `js/contact-overview.js`.

## Sections

Each section shows at most three entries, with its total and a link to the full list in the existing
tab. A section without entries is not shown; a contact without current matters shows no block.

| Section | Source | "Current" means | Permission |
| --- | --- | --- | --- |
| Tasks | `task` by contact number | not completed, cancelled or finished; sorted by due date, overdue/today marked | tasks module default (no own permission column) |
| Open emails | `Mail_Service_Links::matters()`, rendered by `partials/mail-matters.phtml` | the assigned messages (also of the contact's persons and documents) the open view of the inbox lists for the user, in its rank and order: due, urgent, to answer, to do, waiting, to check; with deadline, follow-up, whom we wait for and who works on it. Stored states only, no AI request | mail access rules of `Mail_Service_Links`: only readable mailboxes, private reminders only for their creator, done messages never |
| Quotes | `Sales_Service_QuoteMonitoring` filter `action_required` | issued, not cancelled, not continued by a final order, invoice or delivery note; step and date from the quote monitoring | sales `quote` view |
| Sales orders | `salesorder` by contact number, follow-ups via `DEEC_Document_Chain` | issued, not cancelled and not continued by an issued invoice naming its number; without the invoice view the orders of the last 90 days instead. Each order shows its issued delivery note or one in progress (delivery note view) and an invoice in progress (invoice view) | sales `salesorder` view, follow-ups per type |
| Deliveries and invoices | `deliveryorder`, `invoice` by contact number | issued, not cancelled, dated within the last 90 days; an invoice shows the date of its latest issued reminder | view per type; reminders need the reminder view |
| Processes | `process` by contact number | not completed, cancelled or finished; shows the delivery and payment status the user stored in the process | processes `process` view |
| Drafts | sales and purchase documents without a number | not cancelled | view permission per document type |
| Shop inquiries | `shopinquirydata` | status new or in progress, shop tenant only | contacts view |
| Messages | `Contacts_Model_Get::communication()` | the three newest messages the user may read | mail access rules of `Mail_Service_Links` |
| Documents | `Application_Service_RecordDocuments::latest()` | the three newest documents of the contact the user reads, as the files tab lists them; no total, "+" and the link to the files tab when there are more | the record's view right; library documents only for their readers, withdrawn and unread ones are neither shown nor counted |

Rows of the owning tenant of each module are read (`client['modules']`), so a child tenant sees its
own quotes, processes and tasks for the shared parent contact, and never those of another tenant.
Hidden sections show neither a title nor a count. An assignment of a message to the contact grants
no read right.

The overview does not judge invoices or payments: DEWAWI has no reliable payment state, so open or
overdue invoices are not shown; only facts are: the reminders of an invoice and the statuses a user
stored in a process. Documents follow each other by the numbers they carry. A number that more than
one order of the tenant carries links none of them to a follow-up ("number used more than once"); the
missing link is not guessed. Without the view of a document type nothing in the overview depends on
documents of that type: titles, counts, order and badges stay the same whether they exist or not. Appointments are not shown because calendar entries have no contact
relation.

## Related changes

- Sales and purchase documents and tasks start their overview with the block "Related" of the processes
  (`Application_Service_DocumentContext`, `partials/document-context.phtml`, see [processes](processes.md)):
  the link to the contact, the documents of the business case with their own state, open tasks and stock
  planning, each with its own permission and tenant. The document itself is marked, not linked; the seeds come
  from the row the controller loaded (`DEEC_Controller_DocumentAction::getDocumentContext()`, task numbers in
  `Tasks_TaskController`). Nothing is written, finalized documents stay unchanged.
- The history tab of a contact is loaded when it is opened, not with the page, and opens with the
  section chosen last; "Show all" of a section jumps to its section of the history.

- The contact history lists the contact's tasks.
- The actions sidebar of a contact offers "Create task" and "Create process" for the contact.

## Performance

All counts and rows are bounded queries (`COUNT(*)` plus `LIMIT 3`), ten sections per page (documents: one
query for their uses, then only as many as are shown plus one); the
follow-ups of the three orders and invoices shown are read in one bounded chain step each. The
document tables have no `contactid` index; on large tenants an index `(clientid, contactid, deleted)`
needs an agreed migration in a future transition.

Tests: `tests/contacts/overview-http.py` (permissions, tenants, empty and large contacts, timings,
browser DE/EN desktop/mobile), `tests/contacts/history-states.php`.
