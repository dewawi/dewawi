"""Generate tools/migrations/snapshots/<version>.json from a disposable MariaDB instance.

Usage: python3 tools/release/snapshot-reference.py 1.1.9
Never connects to an existing database server. Refuses to overwrite a reference.
"""
from pathlib import Path
import shutil, subprocess, sys, tempfile, time

root = Path(__file__).resolve().parents[2]
version = sys.argv[1] if len(sys.argv) == 2 else sys.exit(__doc__)
output = root/'tools/migrations/snapshots'/(version + '.json')
if output.exists():
    sys.exit(f'{output} exists; released snapshot references are immutable')
work = Path(tempfile.mkdtemp(prefix='dewawi-snapshot-'))
server = None
try:
    subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work/'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, capture_output=True)
    socket = str(work/'mysql.sock')
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work/'data'), '--socket=' + socket, '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work/'server.pid'), '--log-error=' + str(work/'server.log')], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket=' + socket, '-uroot']
    for _ in range(200):
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(.1)
    subprocess.run(client + ['-e', 'CREATE DATABASE snapshot'], check=True)
    output.parent.mkdir(exist_ok=True)
    subprocess.run(['php', str(root/'tools/release/snapshot-reference.php'), '--socket=' + socket, '--database=snapshot', '--version=' + version, '--output=' + str(output)], check=True)
finally:
    if server:
        server.terminate()
        server.wait(timeout=30)
    shutil.rmtree(work)
