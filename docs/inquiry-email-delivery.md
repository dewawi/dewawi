# Shop inquiry emails: delivery path and operator check

## Sending path

`Shops_InquiryController` stores the inquiry first and then calls `sendInquiryNotification()`
(`sendOfferNotification()` for automatic offers). The Email helper builds two separate
recipient attempts in this order:

1. **Customer confirmation** to the form field `email` (required and validated before storage).
2. **Internal notification** to the shop sender address (`shop.emailsender`). If both addresses
   are identical, only one attempt is made.

Each attempt is stored before sending as its own `emailmessage` row (`module = shops`,
`controller = inquiry|offer`, `purpose = transaction`, `response = pending`) and then handed to
`DEEC_Email::sendMessage()` with the shop SMTP account (SSL, port 465). The result is stored per
row: `response = sent` (SMTP accepted), the SMTP diagnostic (rejected/failed), or
`response = blocked` with `deliveryresponse = MESSAGES_EMAIL_BLOCKED_*`. A failure of one
recipient does not change the other; the customer sees a notice on the success page when the
confirmation was not accepted. The stored inquiry is never re-submitted or re-sent automatically.

Transactional inquiry emails are **not** checked against marketing suppressions
(`DEEC_Emailsuppression::dispatch()` checks suppressions only for marketing). Technical
protection remains: stored subject/body/envelope must match the sent message, the recipient must
be valid, and invalid contexts are blocked.

**SMTP acceptance is not delivery.** `sent` only means the configured mail server accepted the
message. Delivery is confirmed only by a provider event (`deliverystatus = delivered`, currently
via the existing SES/SNS feedback endpoint); bounces arriving later go to the sender mailbox or set
`deliverystatus = bounce` where feedback is configured.

## Changes in 1.2.0 development

- Since this change, inquiry and offer messages store the inquiry ID in `emailmessage.documentid`.
  The internal inquiry view shows a section **E-Mail-Versand** with one row per recipient
  (customer confirmation / internal notification), time, message number and status:
  accepted by mail server (delivery not confirmed), delivered, bounce, complaint, blocked (with
  reason), failed (with SMTP diagnostic) or not completed. Older messages have no reference and are
  not shown.
- Security: public shop requests can no longer set `cc`, `bcc`, `replyto`, `files`,
  `__attach_paths`, `messageid`, `contactid`, `documentid` or `campaignid` for shop emails. Before,
  these values were taken from public POST/GET input for contact and inquiry forms, so a request
  could add recipients, attach readable server files to the confirmation or block both messages
  with a campaign reference. Automatic offer PDFs are passed server-side only.
- Inquiry and offer emails contain only the revalidated values of all steps passed by the controller. Unfiltered
  step data from the session is no longer merged in (see `docs/inquiry-form-recovery.md`).

## Finding for two reported inquiries (12.12.2026)

The code path sends the customer confirmation first and independently of the internal
notification; no program path suppresses only the customer copy through a marketing objection.
Without production data the cause cannot be proven. The following read-only checks decide it
(tenant 100; replace `<inquiry ids>`, `<internal message id>` and `<shop id>` with the reported values
and `<customer>` with the address from query 1):

```sql
-- 1. Inquiries and the address the confirmation was sent to
SELECT id, shopid, formid, status, created, quoteid,
       JSON_UNQUOTE(JSON_EXTRACT(data, '$.email')) AS email,
       JSON_CONTAINS_PATH(data, 'one', '$._selection.bergcold_public') AS has_selection
FROM shopinquirydata WHERE clientid = 100 AND id IN (<inquiry ids>);

-- 2. Recipient attempts around the internal notification (customer copy precedes it)
SELECT id, module, controller, purpose, documentid, campaignid, sender, recipient, subject,
       messagesent, response, providermessageid, deliverystatus, deliverydate,
       LEFT(deliveryresponse, 300) AS deliveryresponse
FROM emailmessage
WHERE clientid = 100 AND id BETWEEN <internal message id> - 5 AND <internal message id> + 6
ORDER BY id;

-- 3. Rule out an address block (transactional mail ignores marketing suppressions)
SELECT email, active, reason, suppressedat, releasedat
FROM email_suppression WHERE clientid = 100 AND email = LOWER(TRIM('<customer>'));

-- 4. Shop sender configuration (no password)
SELECT id, clientid, emailsender, smtphost, smtpuser FROM shop WHERE id = <shop id>;
```

PHP error log around the submission time: `Email transport did not confirm SMTP acceptance
(message #…)`, `Email protection blocked message …`, `Stored shop inquiry could not be emailed`,
`Stored shop inquiry internal notification was not accepted`.

| Result of query 2 for the customer row | Meaning | Next step |
| --- | --- | --- |
| No row for the customer address | Program/config error before the attempt | Check the PHP error log |
| `response` = SMTP text, e.g. `550 …`, relay/auth errors | Rejected by the shop SMTP server | Fix SMTP account (relay to external domains, sender authorisation, sandbox/limits) |
| `response = blocked`, `deliveryresponse = MESSAGES_EMAIL_BLOCKED_RECIPIENT` | Address could not be prepared (e.g. unusual/IDN address) | Check the address from query 1 |
| `response = blocked`, other key | Context check failed | Check the error log line `Email protection blocked message <id>` |
| `response = pending` | Process ended during sending | Error log / PHP timeouts |
| `response = sent` | SMTP accepted; external delivery problem | Search SMTP server logs for header `X-DEWAWI-Emailmessage-ID: <id>` or the recipient; check bounces in the sender mailbox; check SPF/DKIM/DMARC of the sender domain and the customer's spam folder |

The internal message reached `info@renocold.com`, which is the sender domain itself; such mail
often does not leave the provider. A customer address at another domain additionally depends on
relay permission and on SPF/DKIM/DMARC alignment of the sender domain, so a `sent` result with
missing receipt points to external delivery or spam filtering. A test message should be sent by
the operator only deliberately, not by resubmitting the inquiry.
