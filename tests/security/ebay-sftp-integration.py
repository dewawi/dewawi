#!/usr/bin/env python3
"""eBay SFTP upload with the real phpseclib of vendor/ against isolated loopback SFTP servers (tests/security/sftp_server.py;
synthetic credentials, no external network): server key fingerprints as ssh-keygen shows them, the key check before the
login on the same connection, no password to a changed, unproved or unconfirmed server, also not after a reconnect inside
phpseclib, network policy before connecting, connection errors and timeouts, and no secret in any output. When the OpenSSH
client is installed it confirms independently that the server modes behave as claimed."""
import base64
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time

root = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(Path(__file__).resolve().parent))
from sftp_server import HostKey, SftpServer  # noqa: E402

if not (root / 'vendor/phpseclib/phpseclib').is_dir():
    raise SystemExit('vendor/ without phpseclib: run composer install --no-dev (the source archive has no vendor/)')
PASSWORD = 'Synthetisches SFTP-Pässwort ' + os.urandom(4).hex()
WRONG = 'wrong-' + os.urandom(4).hex()
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-ebay-sftp-'))
servers = []
try:
    app = work / 'app'
    (app / 'configs').mkdir(parents=True)
    for name in ['library', 'vendor']:
        (app / name).symlink_to(root / name, target_is_directory=True)
    # Only 127.0.0.1 is allowed; 127.0.0.2 stands for a server in a network the installation does not allow.
    (app / 'configs/mail.ini').write_text('[network]\nallow[] = 127.0.0.1/32\n')
    (app / 'configs/mail-credentials.key').write_text('DEWAWI-MAIL-KEY-1 ' + base64.b64encode(os.urandom(32)).decode() + '\n')
    (app / 'configs/mail-credentials.key').chmod(0o600)
    archive = os.urandom(150000)
    (work / 'product-seller.zip').write_bytes(archive)

    keys = {name: HostKey.create(work / f'host-{name}', kind) for name, kind in [('a', 'ed25519'), ('b', 'ed25519'), ('rsa', 'rsa'), ('ecdsa', 'ecdsa')]}
    for key in keys.values():
        check(key.fingerprint == key.keygen_fingerprint(), 'Server fingerprint differs from ssh-keygen')

    def start(name, key, **options):
        server = SftpServer(key, PASSWORD, work / f'root-{name}', **options)
        servers.append(server)
        return server
    pool = {
        'a': start('a', keys['a']), 'b': start('b', keys['b']), 'rsa': start('rsa', keys['rsa']), 'ecdsa': start('ecdsa', keys['ecdsa']),
        'badsig': start('badsig', keys['a'], mode='badsig'),
        # The first connection breaks after the key exchange with aes256-ctr, which makes phpseclib reconnect
        # with 16 key bytes (its fix for old servers); the second connection follows that.
        'swap': start('swap', [keys['a'], keys['b']], mode=['garbage', 'shortkey'], ciphers=['aes256-ctr']),
        'same': start('same', [keys['a'], keys['a']], mode=['garbage', 'shortkey'], ciphers=['aes256-ctr']),
        'stall': start('stall', keys['a'], mode='stall'),
        'policy': start('policy', keys['a'], host='127.0.0.2'),
    }
    with socket.socket() as closed:
        closed.bind(('127.0.0.1', 0))
        closed_port = closed.getsockname()[1]

    # Independent reference: the OpenSSH client accepts the normal server and rejects the bad signature and the other key.
    openssh = 'NOT checked (no OpenSSH sftp client)'
    if shutil.which('sftp'):
        (work / 'askpass').write_text('#!/bin/sh\ncat "$DEWAWI_TEST_PASSWORD_FILE"\n')
        (work / 'askpass').chmod(0o700)
        (work / 'password').write_text(PASSWORD + '\n')

        def openssh_put(server, known):
            (work / 'known').write_text(f'[{server.host}]:{server.port} {known.line}\n')
            env = dict(os.environ, SSH_ASKPASS=str(work / 'askpass'), SSH_ASKPASS_REQUIRE='force', DISPLAY='none', DEWAWI_TEST_PASSWORD_FILE=str(work / 'password'))
            result = subprocess.run(['sftp', '-F', '/dev/null', '-o', 'StrictHostKeyChecking=yes', '-o', f'UserKnownHostsFile={work}/known', '-o', 'PreferredAuthentications=password',
                                     '-o', 'PubkeyAuthentication=no', '-o', 'ConnectTimeout=10', '-P', str(server.port), f'seller@{server.host}'],
                                    input=f'put {work}/product-seller.zip /store/product/openssh.zip\nbye\n', env=env, capture_output=True, text=True, timeout=60)
            time.sleep(0.2)
            return result.returncode, server.take()
        code, events = openssh_put(pool['a'], keys['a'])
        check(code == 0 and any(e['event'] == 'upload' for e in events) and any(e['event'] == 'auth' and e['matched'] for e in events), 'OpenSSH reference upload failed')
        for server, known in [(pool['badsig'], keys['a']), (pool['b'], keys['a'])]:
            code, events = openssh_put(server, known)
            check(code != 0 and not any(e['event'] in ('service', 'auth', 'upload') for e in events), 'OpenSSH reference accepted a bad signature or another key')
        openssh = 'OpenSSH reference checked'

    config = {
        'root': str(root), 'password': PASSWORD, 'wrong': WRONG,
        'keys': {name: f'{key.type} {key.fingerprint}' for name, key in keys.items()},
        'servers': {name: {'host': server.host, 'port': server.port} for name, server in pool.items()} | {'closed': {'host': '127.0.0.1', 'port': closed_port}},
    }
    (work / 'config.json').write_text(json.dumps(config))
    for server in servers:
        server.take()
    run = subprocess.run(['php', '-d', 'display_errors=stderr', '-d', 'log_errors=1', '-d', f'error_log={work}/php.log', str(Path(__file__).with_suffix('.php')), str(work), str(work / 'config.json')],
                         capture_output=True, text=True, timeout=300)
    check(run.returncode == 0, 'Driver failed: ' + run.stderr[-3000:] + run.stdout[-2000:])
    results = {item['scenario']: item for item in map(json.loads, run.stdout.splitlines())}
    time.sleep(0.3)
    events = {name: server.take() for name, server in pool.items()}

    def kinds(name, connection=None):
        return [e['event'] for e in events[name] if connection is None or e['connection'] == connection]

    def logins(name):
        return [e for e in events[name] if e['event'] == 'auth' and e['method'] == 'password']

    check(results['library']['value'] == 'phpseclib3\\Net\\SFTP', 'phpseclib 3 of vendor/ not used: ' + json.dumps(results['library']))
    # Fingerprints of the key retrieval are those of ssh-keygen; the retrieval never logs in.
    for name, scenario in [('a', 'probe-ed25519'), ('rsa', 'probe-rsa'), ('ecdsa', 'probe-ecdsa')]:
        value = results[scenario].get('value') or {}
        check(results[scenario]['result'] == 'ok' and value == {'type': keys[name].type, 'fingerprint': keys[name].keygen_fingerprint()}, f'Key retrieval {scenario}: ' + json.dumps(results[scenario]))
    # Uploads with the confirmed key: one connection, key exchange, login, file arrives unchanged.
    check(results['upload']['result'] == 'ok' and results['upload-rsa']['result'] == 'ok', 'Upload with the confirmed key failed: ' + json.dumps([results['upload'], results['upload-rsa']]))
    for name in ['a', 'rsa']:
        uploads = [e for e in events[name] if e['event'] == 'upload']
        check(uploads and all(u['path'] == '/store/product/product-seller.zip' and u['size'] == len(archive) for u in uploads)
              and (work / f'root-{name}/store/product/product-seller.zip').read_bytes() == archive, 'Uploaded archive differs')
        check(all(e['matched'] for e in logins(name) if e['connection'] in {u['connection'] for u in uploads}), 'Upload logged in with another password')
        for upload in uploads:
            check(kinds(name, upload['connection'])[:2] == ['connection', 'kex'] and 'auth' in kinds(name, upload['connection']), 'Login not on the connection that proved the key')
    # The wrong password is refused by the server (LOGIN), on the connection with the proved key.
    check(results['wrong-password']['result'] == 'EBAY_SFTP_LOGIN' and any(e['matched'] is False for e in logins('a')), 'Wrong password: ' + json.dumps(results['wrong-password']))
    probes = [c for c in {e['connection'] for e in events['a']} if 'auth' not in kinds('a', c)]
    check(len(probes) == 1, 'Key retrievals of server A logged in')
    # No password to another key, a server without the private key, or after a reconnect to another key.
    check(results['changed']['result'] == 'EBAY_HOSTKEY_CHANGED' and kinds('b') and 'kex' in kinds('b') and not set(kinds('b')) & {'service', 'auth', 'upload'}, 'Changed key: ' + json.dumps(results['changed']) + json.dumps(events['b']))
    check(results['badsig']['result'] == 'EBAY_SFTP_CONNECTION' and 'kex' in kinds('badsig') and not set(kinds('badsig')) & {'service', 'auth', 'upload'}, 'Bad signature: ' + json.dumps(results['badsig']) + json.dumps(events['badsig']))
    check(results['reconnect-other-key']['result'] == 'EBAY_SFTP_CONNECTION' and kinds('swap').count('connection') == 2 and not set(kinds('swap')) & {'auth', 'upload'},
          'Reconnect to another key: ' + json.dumps(results['reconnect-other-key']) + json.dumps(events['swap']))
    # A reconnect to the same key proves it again (signature re-verified by phpseclib); only then the login follows.
    check(results['reconnect-same-key']['result'] == 'ok' and kinds('same', 1) == ['connection', 'kex', 'service'] and 'kex' in kinds('same', 2)
          and [e['connection'] for e in logins('same')] == [2] and 'upload' in kinds('same', 2), 'Reconnect to the same key: ' + json.dumps(results['reconnect-same-key']) + json.dumps(events['same']))
    # Unconfirmed key and disallowed network: no connection at all.
    check(results['unconfirmed']['result'] == 'EBAY_HOSTKEY_UNCONFIRMED' and results['unconfirmed']['seconds'] < 1, 'Unconfirmed: ' + json.dumps(results['unconfirmed']))
    check(results['policy']['result'] == 'EBAY_SFTP_POLICY' and results['policy-probe']['result'] == 'EBAY_SFTP_POLICY' and events['policy'] == [], 'Disallowed network contacted: ' + json.dumps(events['policy']))
    # Connection errors: refused at once; a silent server ends after the timeout for the connection and the one for the
    # server identification (each 15 s; not after PHP's default_socket_timeout), which is restored afterwards.
    check(results['refused']['result'] == 'EBAY_SFTP_CONNECTION' and results['refused']['seconds'] < 5, 'Refused connection: ' + json.dumps(results['refused']))
    check(results['stall']['result'] == 'EBAY_SFTP_CONNECTION' and 14 <= results['stall']['seconds'] <= 35 and kinds('stall') == ['connection'], 'Silent server: ' + json.dumps(results['stall']))
    check(results['socket-timeout']['value'] == '45', 'Socket timeout not restored: ' + json.dumps(results['socket-timeout']))
    check(not any(r['result'] == 'unexpected' for r in results.values()), 'Unexpected exception: ' + json.dumps([r for r in results.values() if r['result'] == 'unexpected']))
    # No password, ciphertext or key material in any output or log.
    output = run.stdout + run.stderr + ((work / 'php.log').read_text() if (work / 'php.log').exists() else '') + json.dumps(events)
    for secret in [PASSWORD, WRONG, (app / 'configs/mail-credentials.key').read_text().split()[1], 'v2:']:
        check(secret not in output, 'Secret in an output or log')
    version = next(p['version'] for p in json.loads((root / 'vendor/composer/installed.json').read_text())['packages'] if p['name'] == 'phpseclib/phpseclib')
    print(f'PASS: {checks} eBay SFTP integration checks with phpseclib {version} (real key exchange, host key check before login, reconnect, policy, timeouts; silent server ended after {results["stall"]["seconds"]} s); {openssh}')
finally:
    for server in servers:
        server.stop()
    shutil.rmtree(work, ignore_errors=True)
