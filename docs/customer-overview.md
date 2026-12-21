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
| Quotes | `Sales_Service_QuoteMonitoring` filter `action_required` | issued, not cancelled, not continued by a final order, invoice or delivery note; step and date from the quote monitoring | sales `quote` view |
| Processes | `process` by contact number | not completed, cancelled or finished | processes `process` view |
| Drafts | sales and purchase documents without a number | not cancelled | view permission per document type |
| Shop inquiries | `shopinquirydata` | status new or in progress, shop tenant only | contacts view |
| Messages | `Contacts_Model_Get::communication()` | the three newest messages the user may read | mail access rules of `Mail_Service_Links` |

Rows of the owning tenant of each module are read (`client['modules']`), so a child tenant sees its
own quotes, processes and tasks for the shared parent contact, and never those of another tenant.
Hidden sections show neither a title nor a count. An assignment of a message to the contact grants
no read right.

The overview does not judge invoices or payments: DEWAWI has no reliable payment state, so open or
overdue invoices are not shown. Appointments are not shown because calendar entries have no contact
relation.

## Related changes

- The contact history lists the contact's tasks.
- The actions sidebar of a contact offers "Create task" and "Create process" for the contact.

## Performance

All counts and rows are bounded queries (`COUNT(*)` plus `LIMIT 3`), six sections per page. The
document tables have no `contactid` index; on large tenants an index `(clientid, contactid, deleted)`
needs an agreed migration in a future transition.

Tests: `tests/contacts/overview-http.py` (permissions, tenants, empty and large contacts, timings,
browser DE/EN desktop/mobile), `tests/contacts/history-states.php`.
