"""Synthetic IMAP4rev1 server for DEWAWI mail tests (loopback only, standard library only).

The command log never contains credentials, literals or message content. Received passwords are only
compared with the SHA-256 of a marker password; write commands and \\Seen changes from audited listeners
are recorded as violations, except SELECT of the INBOX and UID STORE of exactly \\Seen on listed UIDs, which are
recorded in `stores`. A JSON-line control port adds messages, changes UIDVALIDITY, expunges, sets flags as
another client would and configures fault injection (also missing or contradictory UIDNEXT/EXISTS, refused or
dropped STORE, missing or contradictory FLAGS, CONDSTORE); `generate` adds many small synthetic messages at once
and `state` reports the bytes exchanged with IMAP clients. HIGHESTMODSEQ grows with every change of a mailbox.
Folders: every op takes an optional `folder` (default INBOX; state keys are `mailbox` or `mailbox:folder`); `folders`
sets the listed folders of an account (names exactly as sent, attributes, subscription, literal transfer), `rename`,
`delfolder` and `move` change them as another client would; the flags list_no, list_broken and list_drop disturb LIST.
A folder item may be `hidden` (selectable but missing from LIST) or `refuse` (listed but SELECT/EXAMINE answer NO).
APPEND stores into the named folder and answers APPENDUID; the flags append_no (refused), append_nouid (stored without
APPENDUID) and append_drop (connection closed after the literal was stored, no answer) disturb it. UID SEARCH HEADER
searches one header field (no_header_search refuses it); `add` takes the message as `data`, `data64` (exact bytes) or `path`.
UID SEARCH DELETED lists the UIDs flagged \\Deleted; deleted_no refuses it, deleted_bad answers BAD and deleted_drop closes the
connection without an answer; every search is recorded with the mode (EXAMINE or SELECT) of the open folder in `searches`.
UID MOVE (announced with the flag `move`) moves listed UIDs into another folder with new UIDs and answers COPYUID; the flags
move_no (refused, nothing moved), move_partial (only the first UID moved, then NO), move_nouid (moved without COPYUID),
move_drop (moved, then the connection closes without an answer) and move_drop_before (closed before anything moved)
disturb it. A target that is not listed answers NO [TRYCREATE]. Moves are recorded in `moves`.
"""
import asyncio
import base64
import hashlib
import json
import re
import ssl
import subprocess
import sys
from pathlib import Path

WRITE_COMMANDS = {'SELECT', 'STORE', 'EXPUNGE', 'CLOSE', 'COPY', 'MOVE', 'APPEND', 'CREATE', 'DELETE', 'RENAME', 'SUBSCRIBE', 'UNSUBSCRIBE'}
# The only writes DEWAWI may send: opening a folder for writing, setting or removing \\Seen on listed UIDs, moving listed
# UIDs into a named folder of the account and storing one sent message as read in a folder other than the INBOX (copy in
# Sent, one literal).
ALLOWED_WRITES = re.compile(r'(SELECT "(?:[^"\\]|\\.)+"( \(CONDSTORE\))?|UID STORE [0-9]+(,[0-9]+)* [+-]FLAGS\.SILENT \(\\Seen\)|UID MOVE [0-9]+(,[0-9]+)* "(?:[^"\\]|\\.)+"|APPEND "(?!INBOX")(?:[^"\\]|\\.)+" \(\\Seen\) \x00[0-9]+\x00)')


def key(name, folder='INBOX'):
    return name if folder == 'INBOX' else f'{name}:{folder}'


def make_pki(directory):
    """CA plus server certificates (valid for *.test names, localhost and 127.0.0.1; wrong name; expired)."""
    d = Path(directory)
    d.mkdir(parents=True, exist_ok=True)
    run = lambda *args: subprocess.run(['openssl', *args], cwd=d, check=True, capture_output=True)
    run('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'ca.key', '-out', 'ca.pem', '-days', '2', '-subj', '/CN=DEWAWI Test CA')
    (d/'index.txt').write_text('')
    (d/'serial').write_text('1000\n')
    for name, sans in [('valid', 'DNS:mail.test,DNS:imap.provider.test,DNS:attacker.test,DNS:localhost,IP:127.0.0.1'), ('wrongname', 'DNS:other.test'), ('expired', 'DNS:mail.test,DNS:localhost,IP:127.0.0.1')]:
        (d/f'{name}.cnf').write_text(f"[ca]\ndefault_ca=test\n[test]\ndir=.\ndatabase=index.txt\nserial=serial\nnew_certs_dir=.\ncertificate=ca.pem\nprivate_key=ca.key\ndefault_md=sha256\npolicy=any\ncopy_extensions=none\nunique_subject=no\nx509_extensions=ext\n[any]\ncommonName=supplied\n[ext]\nsubjectAltName={sans}\nbasicConstraints=CA:FALSE\n")
        run('req', '-newkey', 'rsa:2048', '-nodes', '-keyout', f'{name}.key', '-out', f'{name}.csr', '-subj', f'/CN={name}')
        dates = ['-startdate', '20200101000000Z', '-enddate', '20200102000000Z'] if name == 'expired' else ['-days', '2']
        run('ca', '-batch', '-config', f'{name}.cnf', '-in', f'{name}.csr', '-out', f'{name}.pem', *dates)
    return d


class Server:
    def __init__(self, config):
        self.config = config
        self.log, self.violations, self.stores, self.moves, self.searches = [], [], [], [], []
        self.bytes = {'sent': 0, 'received': 0}
        self.marker = {name: 0 for name in config['listeners']}
        self.logins = {name: 0 for name in config['listeners']}
        self.flags = {name: dict(listener.get('flags', {})) for name, listener in config['listeners'].items()}
        self.mailboxes = {}
        # Listed folders per account mailbox: name as sent, attributes, subscription and literal transfer of the name.
        self.folders = {}

    def listed(self, name):
        return self.folders.get(name, {'delimiter': '/', 'items': [{'name': 'INBOX', 'attributes': [], 'subscribed': True}]})

    def mailbox(self, name):
        return self.mailboxes.setdefault(name, {'uidvalidity': 1, 'uidnext': 1, 'modseq': 1, 'messages': []})

    def record(self, listener, entry):
        self.log.append({'listener': listener, 'command': entry})

    async def control(self, reader, writer):
        while line := await reader.readline():
            request = json.loads(line)
            op, result = request['op'], {'ok': True}
            if op == 'add':
                box = self.mailbox(key(request['mailbox'], request.get('folder', 'INBOX')))
                data = Path(request['path']).read_bytes() if 'path' in request else base64.b64decode(request['data64']) if 'data64' in request else request['data'].encode()
                message = {'uid': box['uidnext'], 'flags': set(request.get('flags', [])), 'date': request.get('internaldate', '01-Dec-2026 10:00:00 +0000'), 'data': data}
                box['uidnext'] += 1
                box['modseq'] += 1
                box['messages'].append(message)
                result['uid'] = message['uid']
            elif op == 'generate':
                box = self.mailbox(key(request['mailbox'], request.get('folder', 'INBOX')))
                for number in range(request['count']):
                    subject = f"{request.get('prefix', 'Generated')} {number}"
                    data = (f'From: Sender <sender@mail.test>\r\nTo: inbox@mail.test\r\nSubject: {subject}\r\nMessage-ID: <{request.get("prefix", "g")}-{number}@mail.test>\r\n'
                            f'Date: Tue, 01 Dec 2026 10:00:00 +0000\r\n\r\nSynthetic body {number}\r\n').encode()
                    box['messages'].append({'uid': box['uidnext'], 'flags': set(), 'date': request.get('internaldate', '01-Dec-2026 10:00:00 +0000'), 'data': data})
                    box['uidnext'] += 1
                box['modseq'] += 1
                result['uidnext'] = box['uidnext']
            elif op == 'uidvalidity':
                box = self.mailbox(key(request['mailbox'], request.get('folder', 'INBOX')))
                box['uidvalidity'] = request['value']
                for number, message in enumerate(box['messages'], 1):
                    message['uid'] = number
                box['uidnext'] = len(box['messages']) + 1
                box['modseq'] += 1
            elif op == 'expunge':
                box = self.mailbox(key(request['mailbox'], request.get('folder', 'INBOX')))
                box['messages'] = [m for m in box['messages'] if m['uid'] != request['uid']]
                box['modseq'] += 1
            elif op == 'flag':
                # Another client sets or removes a flag; `silent` leaves HIGHESTMODSEQ unchanged (a broken server).
                box = self.mailbox(key(request['mailbox'], request.get('folder', 'INBOX')))
                for message in box['messages']:
                    if message['uid'] in request['uids']:
                        (message['flags'].add if request.get('set', True) else message['flags'].discard)(request.get('flag', '\\Seen'))
                if not request.get('silent'):
                    box['modseq'] += 1
            elif op == 'folders':
                self.folders[request['mailbox']] = {'delimiter': request.get('delimiter', '/'), 'items': [{'attributes': [], 'subscribed': True, **item} for item in request['folders']]}
            elif op == 'rename':
                listed = self.listed(request['mailbox'])
                for item in listed['items']:
                    if item['name'] == request['from']:
                        item['name'] = request['to']
                self.folders[request['mailbox']] = listed
                box = self.mailboxes.pop(key(request['mailbox'], request['from']), None)
                if box is not None:
                    if request.get('uidvalidity'):
                        box['uidvalidity'] = request['uidvalidity']
                    self.mailboxes[key(request['mailbox'], request['to'])] = box
            elif op == 'delfolder':
                listed = self.listed(request['mailbox'])
                listed['items'] = [item for item in listed['items'] if item['name'] != request['name']]
                self.folders[request['mailbox']] = listed
                self.mailboxes.pop(key(request['mailbox'], request['name']), None)
            elif op == 'move':
                # Another client moves a message: it leaves the source folder and gets a new UID in the target, same bytes,
                # flags and arrival time.
                source, target = self.mailbox(key(request['mailbox'], request['from'])), self.mailbox(key(request['mailbox'], request['to']))
                message = next(m for m in source['messages'] if m['uid'] == request['uid'])
                source['messages'].remove(message)
                source['modseq'] += 1
                target['messages'].append({**message, 'uid': target['uidnext'], 'flags': set(message['flags'])})
                result['uid'] = target['uidnext']
                target['uidnext'] += 1
                target['modseq'] += 1
            elif op == 'configure':
                self.flags[request['listener']] = dict(request.get('flags', {}))
            elif op == 'state':
                result.update(log=self.log, violations=self.violations, stores=self.stores, moves=self.moves, searches=self.searches, marker=self.marker, logins=self.logins, bytes=self.bytes,
                              modseq={name: box['modseq'] for name, box in self.mailboxes.items()})
                if not request.get('brief'):
                    result.update(flags={name: {str(m['uid']): sorted(m['flags']) for m in box['messages']} for name, box in self.mailboxes.items()},
                                  uids={name: [m['uid'] for m in box['messages']] for name, box in self.mailboxes.items()})
            elif op == 'reset':
                self.log, self.violations, self.stores, self.moves, self.searches = [], [], [], [], []
                self.bytes = {'sent': 0, 'received': 0}
                self.marker = {name: 0 for name in self.config['listeners']}
                self.logins = {name: 0 for name in self.config['listeners']}
            writer.write((json.dumps(result) + '\n').encode())
            await writer.drain()
        writer.close()

    def context(self, cert):
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        pki = Path(self.config['pki'])
        context.load_cert_chain(pki/f'{cert}.pem', pki/f'{cert}.key')
        return context

    async def session(self, name, reader, writer):
        listener = self.config['listeners'][name]
        session = Session(self, name, listener, reader, writer)
        try:
            await session.run()
        except (ConnectionError, asyncio.IncompleteReadError, ssl.SSLError, ValueError):
            pass
        finally:
            writer.close()


class Session:
    def __init__(self, server, name, listener, reader, writer):
        self.server, self.name, self.listener, self.reader, self.writer = server, name, listener, reader, writer
        self.tls = listener['mode'] == 'tls'
        self.user = None
        self.box = None
        self.selected = 'INBOX'
        self.readonly = True

    @property
    def flags(self):
        return self.server.flags[self.name]

    async def send(self, data):
        if self.flags.get('delay'):
            await asyncio.sleep(self.flags['delay'])
        data = data if isinstance(data, bytes) else (data + '\r\n').encode()
        self.server.bytes['sent'] += len(data)
        self.writer.write(data)
        await self.writer.drain()

    async def command_line(self):
        """Reads one command including literals; returns (text with literals replaced, literals)."""
        line, literals = (await self.reader.readline()), []
        if not line:
            raise ConnectionError
        self.server.bytes['received'] += len(line)
        text = line.decode('latin-1').rstrip('\r\n')
        while (match := re.search(r'\{(\d+)(\+?)\}$', text)):
            if not match.group(2):
                await self.send('+ go ahead')
            literals.append(await self.reader.readexactly(int(match.group(1))))
            text = text[:match.start()] + '\0' + str(len(literals) - 1) + '\0' + (await self.reader.readline()).decode('latin-1').rstrip('\r\n')
        return text, literals

    def capabilities(self):
        if 'capabilities' in self.flags:
            return self.flags['capabilities']
        caps = ['IMAP4rev1', 'AUTH=PLAIN', 'SASL-IR', 'UIDPLUS'] + (['CONDSTORE'] if self.flags.get('condstore') else []) + (['MOVE'] if self.flags.get('move') else [])
        if self.listener['mode'] == 'starttls' and not self.tls:
            caps = ['IMAP4rev1', 'STARTTLS', 'LOGINDISABLED']
        return caps

    def password(self, user, password):
        if hashlib.sha256(password).hexdigest() == self.server.config['marker_sha256']:
            self.server.marker[self.name] += 1
        account = self.server.config['accounts'].get(user.decode('utf-8', 'replace'))
        if self.flags.get('auth_fail') or not account or hashlib.sha256(password).hexdigest() != account['password_sha256']:
            return False
        self.user = account
        self.server.logins[self.name] += 1
        return True

    async def run(self):
        if self.flags.get('greeting'):
            return await self.send(self.flags['greeting'])
        await self.send('* OK DEWAWI synthetic IMAP ready')
        while True:
            text, literals = await self.command_line()
            parts = text.split(' ', 2)
            if len(parts) < 2:
                await self.send('* BAD missing tag')
                continue
            tag, verb, args = parts[0], parts[1].upper(), parts[2] if len(parts) > 2 else ''
            if verb == 'UID':
                sub = args.split(' ', 1)
                verb, args = 'UID ' + sub[0].upper(), sub[1] if len(sub) > 1 else ''
            audited = self.listener.get('audit', True)
            redacted = verb in ('LOGIN', 'AUTHENTICATE')
            self.server.record(self.name, verb + (' [redacted]' if redacted else (' ' + re.sub(r'\0\d+\0', '[literal]', args) if args else '')))
            base = verb.replace('UID ', '')
            if audited and base in WRITE_COMMANDS and not ALLOWED_WRITES.fullmatch(verb + ' ' + args):
                self.server.violations.append({'listener': self.name, 'command': verb})
            handler = getattr(self, 'cmd_' + verb.replace(' ', '_').lower(), None)
            if handler is None:
                await self.send(f'{tag} BAD unknown command')
                continue
            if await handler(tag, args, literals) == 'close':
                return

    async def cmd_capability(self, tag, args, literals):
        if self.flags.get('longline'):
            await self.send('* CAPABILITY ' + 'X' * 4200000)
        await self.send('* CAPABILITY ' + ' '.join(self.capabilities()))
        await self.send(f'{tag} OK CAPABILITY completed')

    async def cmd_noop(self, tag, args, literals):
        await self.send(f'{tag} OK NOOP completed')

    async def cmd_logout(self, tag, args, literals):
        await self.send('* BYE logging out')
        await self.send(f'{tag} OK LOGOUT completed')
        return 'close'

    async def cmd_starttls(self, tag, args, literals):
        if self.listener['mode'] != 'starttls' or self.tls:
            return await self.send(f'{tag} BAD STARTTLS not available')
        await self.send(f'{tag} OK begin TLS')
        await self.writer.start_tls(self.server.context(self.listener['cert']))
        self.tls = True

    async def authenticated(self, tag, ok):
        if not ok:
            return await self.send(f'{tag} NO [AUTHENTICATIONFAILED] invalid credentials')
        await self.send(f'{tag} OK logged in')
        if self.flags.get('bye_after_login'):
            await self.send('* BYE server shutting down')
            return 'close'

    async def cmd_login(self, tag, args, literals):
        if 'LOGINDISABLED' in self.capabilities():
            return await self.send(f'{tag} NO LOGIN disabled')
        values = [literals[int(m[1])] if m[1] else m[0].strip('"').encode() for m in re.findall(r'("(?:[^"\\]|\\.)*"|\0(\d+)\0|[^\s"\0]+)', args)]
        return await self.authenticated(tag, len(values) == 2 and self.password(values[0], values[1]))

    async def cmd_authenticate(self, tag, args, literals):
        mechanism, _, initial = args.partition(' ')
        if mechanism.upper() != 'PLAIN' or 'AUTH=PLAIN' not in self.capabilities():
            return await self.send(f'{tag} NO mechanism not supported')
        if not initial:
            await self.send('+ ')
            initial = (await self.reader.readline()).decode('latin-1').strip()
        try:
            _, user, password = __import__('base64').b64decode(initial, validate=True).split(b'\0', 2)
        except Exception:
            return await self.send(f'{tag} BAD invalid response')
        return await self.authenticated(tag, self.password(user, password))

    def folder(self, args):
        match = re.match(r'"((?:[^"\\]|\\.)*)"', args)
        name = re.sub(r'\\(.)', r'\1', match.group(1)) if match else args.split(' ')[0]
        if name.upper() == 'INBOX':
            return 'INBOX'
        for item in self.server.listed(self.user['mailbox'])['items']:
            if item['name'] == name and not item.get('refuse') and not {'\\Noselect', '\\NonExistent'} & set(item['attributes']):
                return name
        return None

    async def open(self, tag, args, readonly):
        if not self.user:
            return await self.send(f'{tag} NO not authenticated')
        folder = self.folder(args)
        if folder is None:
            self.box = None
            return await self.send(f'{tag} NO [NONEXISTENT] no such folder')
        self.selected = folder
        self.box = self.server.mailbox(key(self.user['mailbox'], folder))
        self.readonly = readonly
        box = self.box
        await self.send(f"* {len(box['messages']) + self.flags.get('exists_offset', 0)} EXISTS")
        await self.send('* 0 RECENT')
        await self.send(f"* OK [UIDVALIDITY {box['uidvalidity']}] UIDs valid")
        if 'CONDSTORE' in args.upper() and 'CONDSTORE' in self.capabilities():
            await self.send('* OK [NOMODSEQ] no modseq' if self.flags.get('nomodseq') else f"* OK [HIGHESTMODSEQ {box['modseq']}] modseq")
        if not self.flags.get('no_uidnext'):
            await self.send(f"* OK [UIDNEXT {box['uidnext'] + self.flags.get('uidnext_offset', 0)}] next UID")
        await self.send('* FLAGS (\\Seen \\Answered \\Flagged \\Deleted \\Draft)')
        if not readonly and self.flags.get('select_readonly'):
            self.readonly = readonly = True
        state = 'READ-ONLY' if readonly and not self.flags.get('no_readonly') else 'READ-WRITE'
        await self.send(f'{tag} OK [{state}] completed')

    async def listing(self, tag, verb):
        if not self.user:
            return await self.send(f'{tag} NO not authenticated')
        if self.flags.get('list_no'):
            return await self.send(f'{tag} NO [UNAVAILABLE] list not available')
        listed = self.server.listed(self.user['mailbox'])
        delimiter = 'NIL' if listed['delimiter'] is None else '"' + listed['delimiter'].replace('\\', '\\\\').replace('"', '\\"') + '"'
        for number, item in enumerate(listed['items']):
            if item.get('hidden') or verb == 'LSUB' and not item['subscribed']:
                continue
            if self.flags.get('list_drop') and number == 1:
                return 'close'
            if self.flags.get('list_broken') and number == 1:
                await self.send(f'* {verb} (\\HasNoChildren "/" broken')
                continue
            name = item['name']
            raw = name.encode()
            if item.get('literal'):
                await self.send(f'* {verb} ({" ".join(item["attributes"])}) {delimiter} {{{len(raw)}}}\r\n'.encode() + raw + b'\r\n')
            else:
                await self.send(f'* {verb} ({" ".join(item["attributes"])}) {delimiter} "' + name.replace('\\', '\\\\').replace('"', '\\"') + '"')
        await self.send(f'{tag} OK {verb} completed')

    async def cmd_list(self, tag, args, literals):
        return await self.listing(tag, 'LIST')

    async def cmd_lsub(self, tag, args, literals):
        if self.flags.get('lsub_no'):
            return await self.send(f'{tag} NO lsub not available')
        return await self.listing(tag, 'LSUB')

    async def cmd_examine(self, tag, args, literals):
        await self.open(tag, args, True)

    async def cmd_select(self, tag, args, literals):
        await self.open(tag, args, False)

    def matching(self, spec):
        uids = set()
        highest = max([m['uid'] for m in self.box['messages']] or [0])
        for part in spec.split(','):
            low, _, high = part.partition(':')
            low = highest if low == '*' else int(low)
            high = low if not high else (highest if high == '*' else int(high))
            uids.update(range(min(low, high), max(low, high) + 1))
        return [(number, m) for number, m in enumerate(self.box['messages'], 1) if m['uid'] in uids]

    async def cmd_uid_search(self, tag, args, literals):
        if not self.box:
            return await self.send(f'{tag} NO no mailbox selected')
        criteria = args.split(' ', 1)
        if criteria[0].upper() == 'UID' and len(criteria) == 2:
            uids = [m['uid'] for _, m in self.matching(criteria[1])]
        elif args.upper() == 'ALL':
            uids = [m['uid'] for m in self.box['messages']]
        elif args.upper() == 'UNSEEN':
            uids = [m['uid'] for m in self.box['messages'] if '\\Seen' not in m['flags']]
        elif args.upper() == 'DELETED':
            self.server.searches.append({'listener': self.name, 'mailbox': self.user['mailbox'], 'folder': self.selected, 'criteria': 'DELETED', 'readonly': self.readonly})
            if self.flags.get('deleted_no'):
                return await self.send(f'{tag} NO search not possible')
            if self.flags.get('deleted_bad'):
                return await self.send(f'{tag} BAD search not understood')
            if self.flags.get('deleted_drop'):
                return 'close'
            uids = [m['uid'] for m in self.box['messages'] if '\\Deleted' in m['flags']]
        elif (header := re.match(r'HEADER (\S+) "((?:[^"\\]|\\.)*)"$', args, re.I)):
            # Substring search in one header field (RFC 9051 6.4.4), case-insensitive, over the unfolded fields.
            if self.flags.get('no_header_search'):
                return await self.send(f'{tag} NO search not possible')
            name, needle = header.group(1).lower().encode(), re.sub(r'\\(.)', r'\1', header.group(2)).lower().encode()
            uids = [m['uid'] for m in self.box['messages'] if any(field.split(b':', 1)[0].strip().lower() == name and needle in field.split(b':', 1)[1].lower()
                                                                   for field in re.split(rb'\r\n(?![ \t])', m['data'].split(b'\r\n\r\n', 1)[0]) if b':' in field)]
        else:
            return await self.send(f'{tag} BAD unsupported search')
        if self.flags.get('bad_search'):
            await self.send('* SEARCH 1 x2')
        elif not self.flags.get('no_search'):
            await self.send('* SEARCH' + ''.join(f' {uid}' for uid in uids))
        await self.send(f'{tag} OK SEARCH completed')

    async def cmd_uid_fetch(self, tag, args, literals):
        if not self.box:
            return await self.send(f'{tag} NO no mailbox selected')
        spec, _, items = args.partition(' ')
        items = items.strip('()').upper().split()
        audited = self.listener.get('audit', True)
        for number, message in self.matching(spec):
            if self.flags.get('malformed'):
                await self.send(f'* {number} FETCH (UID')
                continue
            parts = [f"UID {message['uid']}"]
            body = None
            for item in items:
                if item == 'RFC822.SIZE':
                    parts.append(f"RFC822.SIZE {len(message['data'])}")
                elif item == 'FLAGS' and not (self.flags.get('flags_missing') and items == ['UID', 'FLAGS']):
                    flags = set(message['flags'])
                    if self.flags.get('flags_inverted') and items == ['UID', 'FLAGS']:
                        flags ^= {'\\Seen'}
                    parts.append('FLAGS (' + ' '.join(sorted(flags)) + ')')
                elif item == 'INTERNALDATE':
                    parts.append(f'INTERNALDATE "{message["date"]}"')
                elif item in ('BODY.PEEK[]', 'BODY[]', 'RFC822'):
                    body = message['data']
                    if item != 'BODY.PEEK[]':
                        if audited:
                            self.server.violations.append({'listener': self.name, 'command': 'FETCH ' + item})
                        if not self.readonly and '\\Seen' not in message['flags']:
                            message['flags'].add('\\Seen')
                            self.box['modseq'] += 1
            if body is None:
                await self.send(f"* {number} FETCH ({' '.join(parts)})")
                continue
            size = 999999999 if self.flags.get('huge_literal') else len(body)
            head = f"* {number} FETCH ({' '.join(parts)} BODY[] {{{size}}}\r\n".encode()
            if self.flags.get('drop_literal'):
                await self.send(head + body[:len(body) // 2])
                return 'close'
            await self.send(head + body + b')\r\n')
        await self.send(f'{tag} OK FETCH completed')

    async def cmd_uid_store(self, tag, args, literals):
        spec, _, rest = args.partition(' ')
        mode, _, flags = rest.partition(' ')
        if not self.box or self.readonly or self.flags.get('store_no'):
            return await self.send(f'{tag} NO [CANNOT] read state cannot be changed')
        if self.flags.get('store_drop'):
            return 'close'
        targets = self.matching(spec)
        if not self.flags.get('store_ignore'):
            for _, message in targets:
                values = set(flags.strip('()').split())
                before = set(message['flags'])
                message['flags'] = message['flags'] | values if mode.upper().startswith('+') else message['flags'] - values if mode.upper().startswith('-') else values
                if message['flags'] != before:
                    self.box['modseq'] += 1
            self.server.stores.append({'listener': self.name, 'mailbox': self.user['mailbox'], 'folder': self.selected, 'mode': mode, 'flags': flags, 'uids': [m['uid'] for _, m in targets]})
        if self.flags.get('store_drop_after'):
            return 'close'
        await self.send(f'{tag} OK STORE completed')

    async def cmd_store(self, tag, args, literals):
        await self.cmd_uid_store(tag, args, literals)

    async def cmd_uid_move(self, tag, args, literals):
        spec, _, rest = args.partition(' ')
        if 'MOVE' not in self.capabilities():
            return await self.send(f'{tag} BAD unknown command')
        if not self.box or self.readonly:
            return await self.send(f'{tag} NO [CANNOT] no folder selected for writing')
        target = self.folder(rest)
        if target is None:
            return await self.send(f'{tag} NO [TRYCREATE] no such folder')
        if self.flags.get('move_no'):
            return await self.send(f'{tag} NO [CANNOT] messages cannot be moved')
        if self.flags.get('move_drop_before'):
            return 'close'
        destination = self.server.mailbox(key(self.user['mailbox'], target))
        moving = [m for _, m in self.matching(spec)]
        if self.flags.get('move_partial'):
            moving = moving[:1]
        pairs = []
        for message in moving:
            number = self.box['messages'].index(message) + 1
            self.box['messages'].remove(message)
            destination['messages'].append({**message, 'uid': destination['uidnext'], 'flags': set(message['flags'])})
            pairs.append((message['uid'], destination['uidnext'], number))
            destination['uidnext'] += 1
        if pairs:
            self.box['modseq'] += 1
            destination['modseq'] += 1
        self.server.moves.append({'listener': self.name, 'mailbox': self.user['mailbox'], 'from': self.selected, 'to': target, 'uids': [p[0] for p in pairs], 'new': [p[1] for p in pairs]})
        if self.flags.get('move_drop'):
            return 'close'
        if pairs and not self.flags.get('move_nouid'):
            await self.send(f"* OK [COPYUID {destination['uidvalidity']} {','.join(str(p[0]) for p in pairs)} {','.join(str(p[1]) for p in pairs)}] moved")
        for _, _, number in sorted(pairs, key=lambda p: -p[2]):
            await self.send(f'* {number} EXPUNGE')
        if self.flags.get('move_partial') and self.matching(spec):
            return await self.send(f'{tag} NO [CANNOT] some messages could not be moved')
        await self.send(f'{tag} OK MOVE completed')

    async def cmd_expunge(self, tag, args, literals):
        self.box['messages'] = [m for m in self.box['messages'] if '\\Deleted' not in m['flags']]
        self.box['modseq'] += 1
        await self.send(f'{tag} OK EXPUNGE completed')

    async def cmd_close(self, tag, args, literals):
        self.box = None
        await self.send(f'{tag} OK CLOSE completed')

    async def cmd_append(self, tag, args, literals):
        match = re.match(r'"((?:[^"\\]|\\.)*)"', args)
        folder = re.sub(r'\\(.)', r'\1', match.group(1)) if match else args.split(' ', 1)[0]
        if self.flags.get('append_no') or not literals:
            return await self.send(f'{tag} NO [TRYCREATE] cannot append')
        box = self.server.mailbox(key(self.user['mailbox'], folder))
        uid = box['uidnext']
        flags = {'\\Seen'} if '(\\Seen)' in args else set()
        box['messages'].append({'uid': uid, 'flags': flags, 'date': '01-Dec-2026 12:00:00 +0000', 'data': literals[-1]})
        box['uidnext'] += 1
        box['modseq'] += 1
        if self.flags.get('append_drop'):
            return 'close'
        await self.send(f'{tag} OK APPEND completed' if self.flags.get('append_nouid') else f"{tag} OK [APPENDUID {box['uidvalidity']} {uid}] APPEND completed")

async def main(config_path):
    config = json.loads(Path(config_path).read_text())
    server = Server(config)
    servers = [await asyncio.start_server(server.control, '127.0.0.1', config['control'])]
    for name, listener in config['listeners'].items():
        context = server.context(listener['cert']) if listener['mode'] == 'tls' else None
        handler = (lambda n: lambda r, w: server.session(n, r, w))(name)
        servers.append(await asyncio.start_server(handler, '127.0.0.1', listener['port'], ssl=context, limit=8 * 1024 * 1024))
    Path(config['ready']).write_text('ready')
    await asyncio.gather(*(s.serve_forever() for s in servers))


if __name__ == '__main__':
    asyncio.run(main(sys.argv[1]))
