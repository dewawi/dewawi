"""Second, independent reading IMAP connection for the copy checks (Python's imaplib, not DEWAWI's client).

Usage: imap_reader.py <work directory> <account> <folder> <Message-ID>...
Logs in on the unaudited listener of the synthetic IMAP server (AUTHENTICATE PLAIN, certificate checked against the
test CA), opens the folder read-only (EXAMINE), reads every message with BODY.PEEK[] and prints JSON: the UIDVALIDITY,
the number of messages and per Message-ID the UIDs of the messages carrying it. Nothing is written; no credential or
message content is printed.
"""
import email.parser
import email.policy
import imaplib
import json
import ssl
import sys
from pathlib import Path

work, account, folder, ids = Path(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4:]
fixture = json.loads((work/'imap-fixture.json').read_text())
context = ssl.create_default_context(cafile=str(work/'pki/ca.pem'))
client = imaplib.IMAP4_SSL('127.0.0.1', fixture['ports']['thunderbird'], ssl_context=context)
credentials = fixture['accounts'][account]
client.authenticate('PLAIN', lambda _: b'\0' + credentials['user'].encode() + b'\0' + credentials['password'].encode())
status, _ = client.select('"' + folder.replace('\\', '\\\\').replace('"', '\\"') + '"', readonly=True)
if status != 'OK':
    raise SystemExit('folder not opened')
validity = int(client.response('UIDVALIDITY')[1][0])
status, data = client.uid('SEARCH', None, 'ALL')
uids = [int(uid) for uid in data[0].split()]
found = {message_id: [] for message_id in ids}
parser = email.parser.BytesHeaderParser(policy=email.policy.compat32)
for uid in uids:
    status, data = client.uid('FETCH', str(uid), '(BODY.PEEK[])')
    raw = next(part[1] for part in data if isinstance(part, tuple))
    message_id = (parser.parsebytes(raw)['Message-ID'] or '').strip().strip('<>')
    if message_id in found:
        found[message_id].append(uid)
client.logout()
print(json.dumps({'uidvalidity': validity, 'count': len(uids), 'ids': found}))
