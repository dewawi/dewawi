"""Synthetic SMTP submission server for the DEWAWI compose tests (loopback only, implicit TLS, standard library only).

Nothing is relayed: accepted messages stay in memory and are reported over a JSON-line control port. Logins are only
compared with SHA-256 values of the configured passwords; the log never contains credentials or message content.
Configuration: `port` (implicit TLS with `cert`, default the valid certificate of the test CA) and optional `listeners`
(certificate name => port) for handshakes that must be refused.
Control ops: `configure` sets the behaviour (reject: addresses answered 550 at RCPT TO; data: accept, reject (554 after
the content), drop (connection closed after the content, no answer) or before (closed before DATA); auth: ok or fail),
`state` reports logins, the command log and the received messages (envelope, size, SHA-256, base64 content), `reset`.
A provider that stores its own copy of every accepted message in a folder of the synthetic IMAP server: behaviour
`provider` names its control port, account mailbox and folder, `headers` added in front (such as Received or Bcc),
optionally `alter` (text appended to the body) and `when`: accept (stored before the 250 answer) or hold (kept until the
control op `release`, so a test decides exactly when it appears).
"""
import asyncio
import base64
import hashlib
import json
import re
import ssl
import sys
from pathlib import Path


class Server:
    def __init__(self, config):
        self.config = config
        self.reset()

    def reset(self):
        self.behaviour = {'reject': [], 'data': 'accept', 'auth': 'ok'}
        self.log, self.messages, self.logins, self.failures, self.held = [], [], 0, 0, []

    async def provide(self, copies):
        """Stores the provider's copies over the IMAP server's control port, in order."""
        provider = self.behaviour['provider']
        reader, writer = await asyncio.open_connection('127.0.0.1', provider['control'])
        for copy in copies:
            writer.write((json.dumps({'op': 'add', 'mailbox': provider['mailbox'], 'folder': provider.get('folder', 'Sent'), 'data64': base64.b64encode(copy).decode(), 'flags': ['\\Seen']}) + '\n').encode())
            await writer.drain()
            await reader.readline()
        writer.close()

    def copy(self, content):
        provider = self.behaviour['provider']
        copy = provider.get('headers', '').encode() + content
        return copy + provider['alter'].encode() if provider.get('alter') else copy

    async def control(self, reader, writer):
        while line := await reader.readline():
            request, result = json.loads(line), {'ok': True}
            if request['op'] == 'configure':
                self.behaviour = {'reject': [], 'data': 'accept', 'auth': 'ok', **(request.get('behaviour') or {})}
            elif request['op'] == 'state':
                result.update(log=self.log, logins=self.logins, failures=self.failures, messages=self.messages, held=len(self.held))
            elif request['op'] == 'release':
                held, self.held = self.held, []
                await self.provide(held)
                result['released'] = len(held)
            elif request['op'] == 'reset':
                self.reset()
            writer.write((json.dumps(result) + '\n').encode())
            await writer.drain()
        writer.close()

    async def session(self, reader, writer):
        try:
            await Session(self, reader, writer).run()
        except (ConnectionError, asyncio.IncompleteReadError, ssl.SSLError, ValueError):
            pass
        finally:
            writer.close()


class Session:
    def __init__(self, server, reader, writer):
        self.server, self.reader, self.writer = server, reader, writer
        self.user, self.sender, self.recipients = None, None, []

    async def send(self, line):
        self.writer.write((line + '\r\n').encode())
        await self.writer.drain()

    async def line(self):
        data = await self.reader.readline()
        if not data:
            raise ConnectionError
        return data.decode('latin-1').rstrip('\r\n')

    def login(self, user, password):
        expected = self.server.config['accounts'].get(user)
        ok = self.server.behaviour['auth'] == 'ok' and expected is not None and hashlib.sha256(password.encode('latin-1')).hexdigest() == expected
        if ok:
            self.server.logins += 1
            self.user = user
        else:
            self.server.failures += 1
        return ok

    async def run(self):
        await self.send('220 mail.test DEWAWI synthetic SMTP')
        while True:
            text = await self.line()
            verb = text.split(' ', 1)[0].upper()
            self.server.log.append('AUTH [redacted]' if verb == 'AUTH' else re.sub(r'<[^>]*>', '<address>', text))
            if verb in ('EHLO', 'HELO'):
                await self.send('250-mail.test')
                await self.send('250-AUTH PLAIN LOGIN')
                await self.send('250 8BITMIME')
            elif verb == 'AUTH':
                parts = text.split(' ')
                if parts[1].upper() == 'PLAIN':
                    if len(parts) < 3:
                        await self.send('334 ')
                        parts.append(await self.line())
                    _, user, password = base64.b64decode(parts[2]).decode('latin-1').split('\0')
                else:
                    await self.send('334 VXNlcm5hbWU6')
                    user = base64.b64decode(await self.line()).decode('latin-1')
                    await self.send('334 UGFzc3dvcmQ6')
                    password = base64.b64decode(await self.line()).decode('latin-1')
                await self.send('235 Authenticated' if self.login(user, password) else '535 Authentication failed')
            elif verb == 'MAIL':
                if not self.user:
                    await self.send('530 Authentication required')
                    continue
                self.sender, self.recipients = re.search(r'<([^>]*)>', text).group(1), []
                await self.send('250 OK')
            elif verb == 'RCPT':
                address = re.search(r'<([^>]*)>', text).group(1)
                if address.lower() in self.server.behaviour['reject']:
                    await self.send('550 Mailbox unavailable')
                else:
                    self.recipients.append(address)
                    await self.send('250 OK')
            elif verb == 'DATA':
                if self.server.behaviour['data'] == 'before':
                    return
                if not self.recipients:
                    await self.send('554 No valid recipients')
                    continue
                await self.send('354 End data with <CR><LF>.<CR><LF>')
                lines = []
                while (data := await self.reader.readline()) not in (b'.\r\n', b''):
                    lines.append(data[1:] if data.startswith(b'..') else data)
                # The CRLF before the final dot belongs to the terminator <CRLF>.<CRLF>, not to the message.
                content = b''.join(lines)[:-2] if lines else b''
                mode = self.server.behaviour['data']
                if mode in ('accept', 'drop'):
                    self.server.messages.append({'from': self.sender, 'to': self.recipients, 'size': len(content), 'sha256': hashlib.sha256(content).hexdigest(),
                                                 'data': base64.b64encode(content).decode()})
                    provider = self.server.behaviour.get('provider')
                    if provider and provider.get('when', 'accept') == 'hold':
                        self.server.held.append(self.server.copy(content))
                    elif provider:
                        await self.server.provide([self.server.copy(content)])
                if mode == 'drop':
                    return
                await self.send('554 Message rejected' if mode == 'reject' else '250 Queued locally, never relayed')
            elif verb == 'RSET':
                self.sender, self.recipients = None, []
                await self.send('250 OK')
            elif verb == 'QUIT':
                await self.send('221 Bye')
                return
            else:
                await self.send('502 Not implemented')


async def main(config_path):
    config = json.loads(Path(config_path).read_text())
    server = Server(config)
    pki = Path(config['pki'])

    def context(cert):
        result = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        result.load_cert_chain(pki/f'{cert}.pem', pki/f'{cert}.key')
        return result
    # The main port presents `cert` (default: the valid certificate); `listeners` adds ports with other certificates
    # of the test CA (wrongname, expired) for the refused handshakes.
    ports = {config['port']: config.get('cert', 'valid')} | {port: cert for cert, port in config.get('listeners', {}).items()}
    servers = [await asyncio.start_server(server.control, '127.0.0.1', config['control'])]
    servers += [await asyncio.start_server(server.session, '127.0.0.1', port, ssl=context(cert), limit=64 * 1024 * 1024) for port, cert in ports.items()]
    Path(config['ready']).write_text('ready')
    await asyncio.gather(*(s.serve_forever() for s in servers))


if __name__ == '__main__':
    asyncio.run(main(sys.argv[1]))
