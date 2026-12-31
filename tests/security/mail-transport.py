"""Actual DEEC_Email, suppression and PHPMailer; disposable DB and non-relaying SMTP sinks."""
import base64
from email import policy
from email.parser import BytesParser
import json
from pathlib import Path
import signal
import socketserver
import ssl
import subprocess
import sys
import tempfile
import threading
import time

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT/'tests/mail'))
from imap_server import make_pki  # noqa: E402

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)
DEFAULT_ENVELOPE = dict(to=['receiver@xn--bcher-kva.invalid'], cc=['cc@example.invalid'], bcc=['bcc@example.invalid'])


class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        self.server.connections.append(self.client_address)
        try:
            self.connection.settimeout(8)
            if self.server.mode.startswith('smtps'):
                self.connection = self.server.tls.wrap_socket(self.connection, server_side=True)
                self.rfile = self.connection.makefile('rb')
                self.wfile = self.connection.makefile('wb', buffering=0)
            self.wfile.write(b'220 isolated fixture\r\n')
            recipients = []
            authenticated = False
            while line := self.rfile.readline():
                upper = line.upper()
                if upper.startswith(b'EHLO'):
                    self.wfile.write(b'250-isolated\r\n')
                    if self.server.mode in ('starttls', 'untrusted') and not isinstance(self.connection, ssl.SSLSocket):
                        self.wfile.write(b'250-STARTTLS\r\n')
                    self.wfile.write(b'250-AUTH PLAIN\r\n250 SIZE 1000000\r\n')
                elif upper.startswith(b'STARTTLS') and self.server.mode == 'plain-auth':
                    self.wfile.write(b'502 Not supported\r\n')
                elif upper.startswith(b'STARTTLS'):
                    self.wfile.write(b'220 Begin TLS\r\n')
                    self.connection = self.server.tls.wrap_socket(self.connection, server_side=True)
                    self.rfile = self.connection.makefile('rb')
                    self.wfile = self.connection.makefile('wb', buffering=0)
                elif upper.startswith(b'AUTH PLAIN'):
                    self.server.logins.append(isinstance(self.connection, ssl.SSLSocket))
                    self.wfile.write(b'334 \r\n')
                    authenticated = base64.b64decode(self.rfile.readline().strip()) == b'\0fixture\0fixture-secret'
                    self.wfile.write(b'235 Accepted\r\n' if authenticated else b'535 Rejected\r\n')
                elif upper.startswith(b'MAIL FROM'):
                    self.wfile.write(b'250 OK\r\n')
                elif upper.startswith(b'RCPT TO'):
                    recipients.append(line.decode().strip().split(':', 1)[1].strip('<>'))
                    diagnostics = {
                        'reject-unicode': '550 Grüße – unverändert\r\n'.encode(),
                        'reject-invalid': b'550 Gr\xc3\xbc\xc3\x9fe invalid \xff\xe4 diagnostic-private <script>bad()</script>\r\n',
                        'reject-secret': b'550 fixture-secret Zml4dHVyZS1zZWNyZXQ= diagnostic-private\r\n',
                    }
                    self.wfile.write(diagnostics.get(self.server.mode, b'550 Rejected\r\n' if self.server.mode == 'reject-recipient' else b'250 OK\r\n'))
                elif upper.startswith(b'DATA'):
                    self.wfile.write(b'354 Continue\r\n')
                    data = []
                    while (line := self.rfile.readline()) not in (b'.\r\n', b''):
                        data.append(line[1:] if line.startswith(b'..') else line)
                    self.server.messages.append((b''.join(data), recipients, isinstance(self.connection, ssl.SSLSocket), authenticated))
                    self.wfile.write(b'554 Invalid \xff\xe4 diagnostic-private\r\n' if self.server.mode == 'reject-data-invalid' else b'554 Rejected\r\n' if self.server.mode == 'reject-data' else b'250 Captured locally\r\n')
                elif upper.startswith(b'QUIT'):
                    self.wfile.write(b'221 Bye\r\n')
                    return
                else:
                    self.wfile.write(b'250 OK\r\n')
        except (ssl.SSLError, ConnectionError, TimeoutError):
            pass


def main():
    database = None
    servers = []
    with tempfile.TemporaryDirectory(prefix='dewawi-mail-transport-') as directory:
        work = Path(directory)
        try:
            for name in ('server', 'untrusted'):
                subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1', '-keyout', str(work/(name+'.key')), '-out', str(work/(name+'.pem'))], check=True, capture_output=True)
            # Certificates of a test CA for the password checks: valid, wrong name and expired.
            make_pki(work/'pki')
            (work/'ca-bundle.pem').write_bytes((work/'server.pem').read_bytes() + (work/'pki/ca.pem').read_bytes())
            (work/'fixture.pdf').write_bytes(b'%PDF-1.4\n% isolated attachment\n%%EOF\n')
            (work/'fixture.png').write_bytes(base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j8e0AAAAASUVORK5CYII='))
            subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, capture_output=True)
            database = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--socket='+str(work/'mysql.sock'), '--skip-networking', '--tmpdir='+str(work), '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            for _ in range(100):
                if database.poll() is not None:
                    raise RuntimeError((work/'server.log').read_text())
                if (work/'mysql.sock').exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + str(work/'mysql.sock'), '--user=root', 'ping'], capture_output=True).returncode == 0:
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('Isolated MariaDB not ready: ' + (work/'server.log').read_text())
            ports = {}
            for mode in ('plain', 'starttls', 'smtps', 'untrusted', 'reject-recipient', 'reject-data', 'reject-unicode', 'reject-invalid', 'reject-secret', 'reject-data-invalid', 'plain-auth', 'smtps-wrongname', 'smtps-expired'):
                server = socketserver.ThreadingTCPServer(('127.0.0.1', 0), Sink)
                server.daemon_threads = True
                server.mode, server.messages = mode, []
                server.connections, server.logins = [], []
                server.tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                cert = {'untrusted': 'untrusted', 'smtps-wrongname': 'pki/wrongname', 'smtps-expired': 'pki/expired'}.get(mode, 'server')
                server.tls.load_cert_chain(work/(cert+'.pem'), work/(cert+'.key'))
                threading.Thread(target=server.serve_forever, daemon=True).start()
                ports[mode] = server.server_address[1]
                servers.append(server)
            # Operator file of this disposable installation: loopback and the fixture ports may receive a password,
            # the plain sink port may not; certificates are checked against the fixture CAs.
            (work/'configs').mkdir()
            (work/'library').symlink_to(ROOT/'library', target_is_directory=True)
            allowed = [ports[mode] for mode in ('starttls', 'smtps', 'untrusted', 'plain-auth', 'smtps-wrongname', 'smtps-expired')]
            (work/'configs/mail.ini').write_text('[network]\nallow[] = 127.0.0.0/8\n' + ''.join(f'smtpports[] = {port}\n' for port in allowed) + f'[tls]\ncafile = {work}/ca-bundle.pem\n')
            cases = [
                dict(name='invoice-subject-whitespace', content={'subject': '  Angebot – Grüße \t\r\n'}, port=ports['plain'], sent=True),
                dict(name='marketing-subject-whitespace', content={'subject': ' Angebot – Grüße '}, marketing=True, port=ports['plain'], sent=True),
                dict(name='blocked-then-valid', retry=True, port=ports['plain'], sent=True),
                dict(name='shared-transaction', sender=8, port=ports['plain'], sent=True),
                dict(name='subject-mismatch', transport_content={'subject': 'changed-private-subject'}, port=ports['plain'], sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                dict(name='body-mismatch', transport_content={'body': 'changed-private-body'}, port=ports['plain'], sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                dict(name='stale-context', stale=True, port=ports['plain'], sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                dict(name='plain-idn-mime', port=ports['plain'], sent=True),
                dict(name='transaction-suppressed-bcc', port=ports['plain'], block='bcc@example.invalid', sent=True),
                dict(name='marketing-allowed', port=ports['plain'], marketing=True, sent=True),
                *[dict(name='marketing-blocked-'+field, port=ports['plain'], marketing=True, block=address, sent=False, blocked=True) for field, address in [('to', 'receiver@example.invalid'), ('cc', 'cc@example.invalid'), ('bcc', 'bcc@example.invalid')]],
                dict(name='foreign-tenant', port=ports['plain'], client=8, sent=False, blocked=True),
                dict(name='shared-marketing', port=ports['plain'], marketing=True, sender=8, sent=False, blocked=True),
                dict(name='envelope-mismatch', port=ports['plain'], mismatch=True, sent=False, blocked=True),
                dict(name='verified-starttls-auth', port=ports['starttls'], secure='tls', auth=True, sent=True, debug=4),
                dict(name='verified-smtps-auth', port=ports['smtps'], secure='ssl', auth=True, sent=True),
                dict(name='untrusted-certificate', port=ports['untrusted'], secure='tls', sent=False),
                dict(name='authentication-rejected', port=ports['starttls'], secure='tls', auth=True, password='wrong', sent=False),
                # A password never travels without verified TLS, to a port or address the operator did not allow.
                dict(name='auth-port-not-allowed', port=ports['plain'], secure='tls', auth=True, sent=False, error='MESSAGES_SMTP_SERVER_NOT_ALLOWED', noconnect=True),
                dict(name='auth-address-not-allowed', host='169.254.169.254', port=ports['smtps'], secure='ssl', auth=True, sent=False, error='MESSAGES_SMTP_SERVER_NOT_ALLOWED', noconnect=True),
                dict(name='auth-no-tls-downgrade', port=ports['plain-auth'], secure='', auth=True, sent=False),
                dict(name='auth-untrusted-certificate', port=ports['untrusted'], secure='tls', auth=True, sent=False),
                dict(name='auth-wrong-certificate-name', port=ports['smtps-wrongname'], secure='ssl', auth=True, sent=False),
                dict(name='auth-expired-certificate', port=ports['smtps-expired'], secure='ssl', auth=True, sent=False),
                dict(name='recipient-rejected', port=ports['reject-recipient'], sent=False),
                dict(name='data-rejected', port=ports['reject-data'], sent=False, data_rejected=True),
                dict(name='unicode-diagnostic', port=ports['reject-unicode'], sent=False, diagnostic='unicode'),
                dict(name='invalid-diagnostic', port=ports['reject-invalid'], sent=False, diagnostic='invalid'),
                dict(name='secret-diagnostic', port=ports['reject-secret'], sent=False, diagnostic='secret'),
                dict(name='invalid-data-diagnostic', port=ports['reject-data-invalid'], sent=False, diagnostic='invalid', data_rejected=True),
            ]
            for field in ('to', 'cc', 'bcc'):
                for label, domain, ace in [('sharp-s', 'faß.invalid', 'xn--fa-hia.invalid'), ('umlaut', 'bücher.invalid', 'xn--bcher-kva.invalid'), ('final-sigma', 'ς.invalid', 'xn--3xa.invalid')]:
                    cases.append(dict(name=f'idn-{field}-{label}', port=ports['plain'], envelope={field: ['user@'+domain]}, expected_envelope={field: ['user@'+ace]}, sent=True))
                cases.extend([
                    dict(name=f'idn-{field}-ace-equivalent', port=ports['plain'], envelope={field: ['user@faß.invalid']}, transport_envelope={field: ['user@xn--fa-hia.invalid']}, expected_envelope={field: ['user@xn--fa-hia.invalid']}, sent=True),
                    dict(name=f'idn-{field}-different-recipient', port=ports['plain'], envelope={field: ['user@faß.invalid']}, transport_envelope={field: ['other@faß.invalid']}, sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                    dict(name=f'idn-{field}-transitional-alias', port=ports['plain'], envelope={field: ['user@faß.invalid']}, transport_envelope={field: ['user@fass.invalid']}, sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                    dict(name=f'idn-{field}-foreign-tenant', port=ports['plain'], envelope={field: ['user@faß.invalid']}, client=8, sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                    dict(name=f'marketing-{field}-unicode-rejected', port=ports['plain'], marketing=True, envelope={field: ['user@faß.invalid']}, sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_CONTEXT'),
                    dict(name=f'marketing-{field}-ace-suppressed', port=ports['plain'], marketing=True, envelope={field: ['user@xn--fa-hia.invalid']}, block='user@xn--fa-hia.invalid', sent=False, blocked=True, error='MESSAGES_EMAIL_BLOCKED_SUPPRESSED'),
                ])
                for label, domain in [('empty-label', 'bücher..invalid'), ('underscore', 'bücher_.invalid'), ('joiner', 'ab\u200ccd.invalid'), ('bidi', 'אa.invalid')]:
                    cases.append(dict(name=f'idn-{field}-invalid-{label}', port=ports['plain'], envelope={field: ['user@'+domain]}, sent=False, blocked=True))
            cases.extend([
                dict(name='marketing-ace-distinct-from-transitional', port=ports['plain'], marketing=True, envelope={'to': ['user@xn--fa-hia.invalid']}, expected_envelope={'to': ['user@xn--fa-hia.invalid']}, block='user@fass.invalid', sent=True),
                dict(name='marketing-transitional-distinct-from-ace', port=ports['plain'], marketing=True, envelope={'to': ['user@fass.invalid']}, expected_envelope={'to': ['user@fass.invalid']}, block='user@xn--fa-hia.invalid', sent=True),
            ])
            run = subprocess.run(['php', '-d', 'openssl.cafile='+str(work/'server.pem'), str(Path(__file__).with_suffix('.php')), str(work)], input=json.dumps(cases), capture_output=True, text=True, timeout=120, cwd=ROOT)
            if run.returncode:
                raise RuntimeError(run.stdout+run.stderr)
            assert 'fixture-secret' not in run.stderr and base64.b64encode(b'fixture-secret').decode() not in run.stderr, 'Credential leaked into diagnostics'
            assert 'subject_mismatch' in run.stderr and 'body_mismatch' in run.stderr and 'message_context' in run.stderr, 'Missing safe failure classification'
            assert 'changed-private-subject' not in run.stderr and 'changed-private-body' not in run.stderr, 'Protection diagnostics leaked content'
            assert 'Content-Transfer-Encoding: base64' not in run.stderr, 'Message content leaked into debug output'
            evidence = json.loads(run.stdout)
            cases_by_name = {case['name']: case for case in cases}
            captured = {}
            for server in servers:
                for raw, recipients, tls, authenticated in server.messages:
                    mail = BytesParser(policy=policy.default).parsebytes(raw)
                    name = mail['X-Fixture-Case']
                    case = cases_by_name[name]
                    envelope = dict(DEFAULT_ENVELOPE)
                    if case.get('marketing'):
                        envelope['to'] = ['receiver@example.invalid']
                    envelope.update(case.get('expected_envelope', {}))
                    assert sorted(recipients) == sorted(address for addresses in envelope.values() for address in addresses), name
                    for field in ('to', 'cc'):
                        assert [address.addr_spec for address in mail[field].addresses] == envelope[field], (name, field)
                    captured[name] = mail
                    assert str(mail['Subject']) == 'Angebot – Grüße' and str(mail['From']) == 'Jörg – DEWAWI <sender@example.invalid>'
                    assert mail['Bcc'] is None
                    assert 'Grüße &amp; hello' in mail.get_body(('html',)).get_content()
                    assert mail.get_body(('plain',)).get_content().strip() == 'Grüße & hello'
                    parts = list(mail.walk())
                    pdf = next(p for p in parts if p.get_filename() == 'Angebot ä.pdf')
                    assert pdf.get_payload(decode=True) == (work/'fixture.pdf').read_bytes()
                    image = next(p for p in parts if p['Content-ID'] == '<fixture-image>')
                    assert image.get_payload(decode=True) == (work/'fixture.png').read_bytes()
                    assert str(mail['Reply-To']) == 'reply@example.invalid' and mail['X-DEWAWI-Emailmessage-ID']
                    assert not mail.defects
                    if name.startswith('verified-'):
                        assert tls and authenticated
                    if name == 'plain-idn-mime':
                        assert 'receiver@xn--bcher-kva.invalid' in recipients
            expected = {c['name'] for c in cases if c['sent'] or c.get('data_rejected')}
            assert set(captured) == expected, (set(captured), expected)
            plain = next(server for server in servers if server.mode == 'plain')
            assert len(plain.connections) == sum(case['port'] == ports['plain'] and not case.get('blocked') and not case.get('noconnect') for case in cases), 'Blocked recipient reached SMTP'
            servers_by_mode = {server.mode: server for server in servers}
            for mode in ('plain-auth', 'untrusted', 'smtps-wrongname', 'smtps-expired'):
                assert servers_by_mode[mode].connections and not servers_by_mode[mode].logins, mode + ' received a login'
            assert all(all(server.logins) for server in servers), 'A password was sent without TLS'
            assert servers_by_mode['starttls'].logins and servers_by_mode['smtps'].logins, 'Verified servers received no login'
            print(json.dumps(dict(version=evidence['version'], cases=len(cases), captured=len(captured), results=evidence['results'], checks='transport, TLS/auth, password policy (port, address, downgrade, CA, name, expiry), recipient protection, tenant scope, UTF-8/IDN, MIME, attachment bytes and status passed'), ensure_ascii=False, indent=2))
            print(f'PASS: {len(cases)} mail transport cases, {len(captured)} delivered messages checked')
        finally:
            for server in servers:
                server.shutdown()
                server.server_close()
            if database is not None:
                database.terminate()
                database.wait(timeout=20)


if __name__ == '__main__':
    main()
