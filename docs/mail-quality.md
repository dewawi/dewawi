# Mail sorting quality: rules and corpus

How well the inbox sorts mail is measured against a labelled synthetic corpus (`tests/mail/quality/corpus.php`). Each
case carries the result a person should see, derived from the rules below. The rules and labels are fixed before a
measurement and are never fitted to a result. Only synthetic data is used: no original messages, no real senders, no
real addresses.

What is measured is what DEWAWI makes of a message and of a given AI hint: the group in *Was ist offen?*, whether it is
among *Zuerst bearbeiten*, the order, the deadline shown and the tidy group. The AI's own classification is not measured
here. In the test the stand-in answers with the hint the case gives. Measuring the real model takes real, paid calls and
is a separate decision of the user.

## Cases

A case is one synthetic message: mailbox (team or personal), sender, subject, own text, language (de, en, tr), age in
hours, optional headers (mailing list, automatic notification, spam flag) and optionally a decision people already made.
A case with an AI hint also exists as a twin without any hint (same message, never checked), so the same message is
measured once with and once without AI. Counter-cases check that nothing is sorted too high: newsletters and
notifications with "dringend", "urgent" or "acil" in the subject, a resolved issue, "nicht dringend", suspected spam
and automatic messages. Decoys check a signal without AI: words of a failure in a message from a person that reports
it resolved or gone, names it in an invoice, advertises against it without a list header, asks about a past one, or
answers a report of one ("AW: Störung …").

The corpus holds 80 cases and 71 twins: failures and standstills (also in a personal mailbox, never checked),
deadlines today, past, on a certain later day, in vague words and on the weekday of the message itself, requests for
a reply, a call back, an order and internal work, unclear content, a decision to wait, the counter-cases and the
decoys (the German ones also in a personal mailbox, never checked). Most exist in German, English and Turkish. Deadlines are relative to the time of the measurement, so every day of the week
gives the same labels.

## Expected values

| Field | Values |
|---|---|
| group | `due`, `urgent`, `reply`, `work`, `waiting`, `check` (the groups of *Was ist offen?*) or `none` (not open) |
| first | the message belongs among *Zuerst bearbeiten* (groups due, urgent, reply) |
| urgent | the message is urgent by its content (rule U) |
| deadline | a day (`Y-m-d`), `words` (words without one certain day), or `none` |
| tidy | `news` (newsletters and advertising), `auto`, `spam` or `none` (the tidy group of *Aufräumen*) |

The group is what a person would file the message under, whether or not the message has a hint. For a twin without a
hint the expectation stays the same. The measurement then shows how far the current signals without AI reach, and it
never lowers the expectation.

## Rules

Rules are checked in this order, and the first one that applies sets the group. Where the inbox follows a decision
already documented in [mail-inbox.md](mail-inbox.md), the rule takes it over. The report names such a decision when it
causes a poor result. It does not relabel the case.

- **N – nothing to do.** Advertising, newsletters, automatic notifications without a request (an issue resolved, an
  order shipped), suspected spam, and a message that only informs: group `none`. A newsletter or notification stays
  `none` even when its subject says "dringend", "urgent" or "acil". A message whose matter a later message of the same
  conversation carries (a moved pickup) is `none`; the later one carries the group.
- **D – due.** A deadline for our own action whose day is certain and today or past: group `due`.
- **U – urgent.** A failure, standstill, outage or emergency in the sender's own words, or an explicit request for
  haste about a concrete matter: group `urgent`, `urgent` yes. "nicht dringend", "no rush", "acil değil" and a message
  reporting that an issue is resolved are never urgent.
- **W – waiting.** People decided to wait for an answer, or we sent the reply asked for (a sent reply alone closes
  nothing): group `waiting`.
- **C – to check.** A deadline without a certain day (vague words, the weekday of the message itself) until a person
  confirms it; the validity of a link or code; a pickup or delivery whose day passed without news; our own mail that
  was not delivered; content that leaves open what is wanted: group `check`.
  Documented decision: in a shared mailbox an open request stays work also with an unclear AI result or without one
  (mail-inbox.md, rank 4). Such a case keeps its label `check` and counts as a miss of a documented decision.
- **R – reply.** The sender asks for a written answer (also one that sends a requested document) or a call back:
  group `reply`.
- **A – work.** The sender asks for an action outside a reply (carry out an order, confirm in a portal, provide goods,
  check something), an accepted offer is to be carried out, internal work is needed, or a deadline with a certain later
  day asks for an action: group `work`.

The deadline is the day the sender's words name for our own action (as in `Mail_Service_Deadline`). Vague words and the
weekday of the message itself give `words`. A message without deadline words, and a period that is not our deadline
(a carrier's promise, the validity of a code), give `none`.

## Measures

- **Group:** hits, misses and confusions (expected → shown), per group, with and without a hint.
- **Order:** pairs shown in the wrong order in *Zuerst bearbeiten* and on the first page of *Was ist offen?*. Shown
  separately: an urgent or due message behind one that is neither.
- **Deadline:** a deadline shown as none although the words name one, a wrong day, vague words shown as a day, a day
  shown without any words.
- **Without a hint:** where each message lands that is urgent by rule U but has no hint, and at which position.
- **Counter-cases:** the number of false urgencies, false entries in *Zuerst bearbeiten* and messages that fall out of
  the open view.

## Running the measurement

`tests/mail/quality.php` runs in the mail test fixture of `tests/mail/run.py`, after `inbox.php`; it is a measurement,
not one of the acceptance suites of `run.py`. It
creates a tenant of its own with a shared and a personal mailbox for the cases with a hint and one of each for their
twins, so a series or a conversation of one never hides the other. It imports the corpus through the real import,
writes the hints through the real check with a stand-in, and sets the decisions through the follow-up service. Then
`MailQuality::evaluate()` reads the open view, *Zuerst bearbeiten*, the tidy view and the stored hints, and compares
them with the expected values. It prints one line per case with a miss, then the measures. With
`QUALITY_REPORT=<file>` it also writes the report as JSON. Misses are the result, not a failure: the script fails only
when the corpus cannot be imported or answered.
