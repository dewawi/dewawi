# Mail sorting quality: rules and corpus

How well the inbox sorts mail is measured against a labelled synthetic corpus (`tests/mail/quality/corpus.php`). Each
case carries the result a person should see, derived from the rules below. The rules and labels are fixed before a
measurement and are never fitted to a result. Only synthetic data is used: no original messages, no real senders, no
real addresses.

What is measured is what DEWAWI makes of a message and of a given AI hint: the group in *Was ist offen?*, whether it is
among *Zuerst bearbeiten*, the order, the deadline shown and the tidy group. In the test the stand-in answers with the
hint the case gives, so the AI's own classification is not measured there. The real model is measured only in the real
check below, with paid calls the user makes in an isolated test installation.

## Cases

A case is one synthetic message: mailbox (team or personal), sender, subject, own text, language (de, en, tr), age in
hours, optional headers (mailing list, automatic notification, spam flag) and optionally a decision people already made.
A case with an AI hint also exists as a twin without any hint (same message, never checked), so the same message is
measured once with and once without AI. Counter-cases check that nothing is sorted too high: newsletters and
notifications with "dringend", "urgent" or "acil" in the subject, a resolved issue, "nicht dringend", suspected spam
and automatic messages. Decoys check a signal without AI: words of a failure in a message from a person that reports
it resolved or gone, names it in an invoice, advertises against it without a list header, asks about a past one, or
answers a report of one ("AW: Störung …").

The corpus holds 104 cases and 95 twins: failures and standstills (also in a personal mailbox, never checked),
deadlines today, past, on a certain later day, in vague words and on the weekday of the message itself, requests for
a reply, a call back, an order and internal work, unclear content, a decision to wait, the counter-cases and the
decoys (the German ones also in a personal mailbox, never checked). Further cases are a supplier's offer to check, a
price change and an order confirmation that only inform, an appointment and its move, a message with several requests
(a reply, a call back and an action), a platform asking for a confirmation by a later day, file transfers, security
codes and a sign-in link (to check), a contract to return by a later day,
a message in two languages, a reply above a long quote, a "reply later" and an order confirmation. Most exist in German,
English and Turkish. Deadlines are relative to the time of the measurement, so every day of the week gives the same
labels. Where the rules leave the AI category open (an offer may be filed as an offer request, an order or an invoice),
the case lists the categories it accepts; group, urgency, deadline and tidy group stay fixed.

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
  shown without any words. Shown means what the open row shows (its day, or its words unless people set a deadline or
  the AI's one expired); only a message not in the open view falls back to the AI's day. The AI's day is a stage of its
  own (*ai day* per case): *ai day not shown* lists where the display dropped or replaced it (expired, set by people,
  taken over by a later message), *shown without ai day* a day shown that the AI did not give.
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

## Real check

The real check measures the real model on 50 of the cases (`MailQualityCorpus::REAL`): 30 for calibration, whose
results are read one by one to find causes, and 20 held back, which round 1 reports only as sums, so no fix is fitted to
them. The labels above are fixed and committed before the first call. The user runs it in an isolated test installation
with the AI key stored there, following [mail-quality-pruefung.md](mail-quality-pruefung.md) (German); the user approved
at most 120 paid calls, retries included: round 1 with 50 before the fixes, round 2 with the same 50 after them, at most
20 in reserve.

`tests/mail/quality/real.php` runs on the command line only (`--mode=prepare|plan|check|evaluate|replay --round=N`):

- *prepare* creates a synthetic tenant of its own (refused when it exists) with the administrator `ki-pruefung` and a
  one-time password, and per round a shared mailbox with manual checks and the 50 messages (`*.quality.invalid`). No
  call, no AI access, no limit.
- *plan* shows the messages not yet checked, the access, the daily limit, today's calls and all calls of the tenant.
- *check* checks each message not yet checked once, as "Jetzt prüfen" does (`Mail_Model_Inbox::analyse()`,
  `Mail_Service_AiWorker::now()`), with the providers of the installation narrowed to that tenant: the daily limit,
  pauses, the operator stop and the rule never to repeat an unclear call apply unchanged. It stops at the limit, at a
  pause or stop and after a retryable error, which only the cron retries, as everywhere. The provider of the tenant is
  wrapped so that each answer it returns (status, data, usage; nothing of the request) is kept in
  `logs/mail-quality-rohantworten.jsonl`, for the owner only.
- *evaluate* reads only and writes `logs/mail-quality-runde-N.json`.
- *replay* makes no call and builds no provider: it imports the same messages into a mailbox of its own and runs the
  recorded raw answers of round N through today's validation (`Mail_Service_Ai::validate()`) and processing
  (`Mail_Service_AiWorker::columns()`), then evaluates (`logs/mail-quality-runde-N-wiederholung-K.json`). The answers of
  round N stay untouched. A change of DEWAWI's own processing is measured this way for free; a new paid round is needed
  only after a change of the instruction or of what the AI receives.

**Reference time.** Every round and replay is dated and judged as of the moment round 1 was prepared (the creation time
of its mailbox): the messages carry the same dates, and the inbox reads "today" for deadlines, follow-ups and waiting
times from `Mail_Service_Deadline::now()`, which the tool fixes on the command line only
(`Mail_Service_Deadline::reference()`). A later day therefore changes no verdict. The AI input holds no date, and the
daily limit still counts by the real day. The browser always shows the real time.

Each case is compared per stage: the raw answer as recorded (right or wrong against the label, and which of its right
parts the validation lost), the stored answer (category among those accepted, urgency, reply needed, kinds of reply
missing or extra, a deadline named, summary and next step present, fit for reply preparation as `Mail_Service_Suggest`
decides it, and what summary and next step say), its processing (the day read from the deadline), and what the inbox shows (group, *Zuerst bearbeiten*,
urgency, deadline, tidy group, place). A right raw answer that is no longer right when stored counts as *changed by
validation*; a right stored answer whose shown result misses counts as *downstream*. Per set the report gives hits,
false alarms and misses of urgency, reply needed, reply preparation, *Zuerst bearbeiten* and shown urgency, never one
overall rate, and the critical errors apart: a missed request or order, a missed deadline, business mail treated as
advertising or offered for tidying, a wrong urgency, a needless reply preparation, a missed reply, something done shown
as open, a wrong statement, a number or day the message does not name.

**Summary and next step.** For each calibration case `MailQualityCorpus::FACTS`, fixed on 2027-01-01 before any paid
call, names the parts a right German summary and next step contain (one of a few word stems each, case ignored), or for a
case the label answers with *Keiner* that the next step names no action (empty, *Keiner*, no action needed, note, file,
delete as spam, unsubscribe; `NO_STEP`). The report counts right and wrong per field among the checked calibration cases
(`summary facts`, `next facts`); the held-back cases have no criteria, so their results stay sealed. Critical apart:
*wrong statement*, where a fixed pattern of the case contradicts the message (who asked whom, a quoted offer read as
the sender's, a step that would confirm access data or send a password, ordering from advertising, answering a platform
question by e-mail), and for every case *invented number or day*: a number in digits the message names neither in digits
nor as a word up to twelve, or a day, a weekday or a month it does not name in German, English or Turkish
(`MailQualityReal::invented()`). The AI receives no date, so a day it computes is invented. Word stems cannot judge
every wording: a right text that uses none of them counts as wrong, so a wrong result is read before it is counted as a
cause. The report names mode, round, replay, reference time, the code (version label and a checksum of the mail
sources), model, calls and tokens. The held-back cases appear one by one only in the evaluation of the last round
(`--final`, from round 2); before that, and in every replay, only as sums.

`tests/mail/quality_real.php` checks the tool in the mail test fixture with a stand-in instead of the provider.
