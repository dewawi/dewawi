"""Personal sending over port 465 with implicit TLS and full certificate verification (E3 3.2), started by run.py.

The check runs again in a user and network namespace of its own (`unshare --user --map-root-user --net`): only a
loopback interface of its own exists there, port 465 can be bound without privileges, and nothing of the host's network,
services or settings is reachable or changed. The synthetic SMTP server (smtp_server.py, nothing relayed) serves port
465 first with the valid certificate of the test CA, then with a certificate for another name and an expired one;
port465.php sends through the application's code, which verifies against the test CA only (mail.ini [tls] cafile).
Without such a namespace the proof is reported as not verified (open); another port never replaces it.
"""
import json
import os
import socket
import subprocess
import sys
import time
from pathlib import Path

root = Path(__file__).resolve().parents[2]
work = Path(sys.argv[1])

if os.environ.get('DEWAWI_PORT465_NAMESPACE') != '1':
    namespace = ['unshare', '--user', '--map-root-user', '--net']
    try:
        probe = subprocess.run(namespace + ['true'], capture_output=True).returncode
    except FileNotFoundError:
        probe = 1
    if probe:
        print('Port 465: OPEN - no unprivileged network namespace available here, the proof was not run', flush=True)
        raise SystemExit(0)
    raise SystemExit(subprocess.run(namespace + [sys.executable, '-B', __file__, str(work)], env=dict(os.environ, DEWAWI_PORT465_NAMESPACE='1')).returncode)

# Inside the namespace: only its own loopback interface, then port 465 must be free.
subprocess.run(['ip', 'link', 'set', 'lo', 'up'], check=True)
interfaces = sorted(line.split(':')[0].strip() for line in Path('/proc/self/net/dev').read_text().splitlines()[2:])
if interfaces != ['lo']:
    raise SystemExit(f'Port 465: namespace not isolated: {interfaces}')
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 465))
accounts = json.loads((work/'smtp.json').read_text())['accounts']


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


for cert in ['valid', 'wrongname', 'expired']:
    control, ready = free_port(), work/f'smtp465-{cert}.ready'
    (work/'smtp465.json').write_text(json.dumps({'control': control, 'port': 465, 'cert': cert, 'pki': str(work/'pki'), 'ready': str(ready), 'accounts': accounts}))
    server = subprocess.Popen([sys.executable, '-I', str(root/'tests/mail/smtp_server.py'), str(work/'smtp465.json')])
    try:
        for _ in range(100):
            if ready.exists() or server.poll() is not None:
                break
            time.sleep(.05)
        if not ready.exists():
            raise SystemExit('Port 465: synthetic SMTP server did not start')
        result = subprocess.run(['php', str(root/'tests/mail/port465.php'), cert, str(control)])
        if result.returncode:
            raise SystemExit(result.returncode)
    finally:
        server.terminate()
        server.wait()
print('Port 465: verified in an isolated network namespace (valid certificate accepted, wrong name and expired refused)', flush=True)
