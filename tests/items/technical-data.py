import os
from pathlib import Path
import signal
import subprocess
import tempfile
import time
import shutil
import sys

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-technical-test-'))
# Temporary files of all steps, browsers included, stay in a directory of this run. It is not inside work: a browser socket
# below the nested directory of a WebDriver step would exceed the 107 characters of a socket path.
tmp = tempfile.mkdtemp(prefix='dewawi-tmp-')
os.environ['TMPDIR'] = tmp
server = None
try:
    # The upgrade starts from the repository's real tagged 1.1.7 schema.
    historical = subprocess.run(['git', 'show', '1.1.7:install/config/structure.sql'], cwd=root, check=True, capture_output=True)
    (work / 'structure-1.1.7.sql').write_bytes(historical.stdout)
    result = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], capture_output=True, text=True)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    socket = str(work / 'mysql.sock')
    (work / 'sql-tmp').mkdir()
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work/'sql-tmp'), '--socket='+socket, '--skip-networking', '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work / 'server.log').read_text())
        if Path(socket).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket='+socket, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    else:
        raise RuntimeError('Isolated MariaDB not ready: ' + (work / 'server.log').read_text())
    result = subprocess.run(['php', str(Path(__file__).with_suffix('.php')), socket, str(work), *sys.argv[1:]], cwd=root, capture_output=True, text=True)
    print(result.stdout, end='')
    if result.stderr:
        print(result.stderr, end='')
    if result.returncode:
        raise SystemExit(result.returncode)
    if '--php-only' in sys.argv:
        sys.exit(0)
    if '--selection-storage-only' in sys.argv:
        sys.exit(0)
    if '--envelope-revisions-only' in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket, 'envelopes'], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/envelope-batch.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/bergcold-admin.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-form-admin.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-equipment.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/item-options.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-conversion.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/sales-equipment.py'), str(work)], cwd=root, check=True)
        sys.exit(0)
    if '--bergcold-attributes-only' in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/bergcold-attributes.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket, 'attributes'], cwd=root, check=True)
        sys.exit(0)
    if '--bergcold-public-only' in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket], cwd=root, check=True)
        sys.exit(0)
    if '--bergcold-selection-only' in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold.py'), str(work), socket], cwd=root, check=True)
        sys.exit(0)
    if '--article-files-only' not in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-technical.py'), str(work), socket], cwd=root, check=True)
    if '--inquiry-technical-only' not in sys.argv:
        subprocess.run(['python3', str(root / 'tests/ui/item-technical.py'), str(work), socket], cwd=root, check=True)
    if (work / 'bergcold-selection.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold.py'), str(work), socket], cwd=root, check=True)
    if (work / 'bergcold-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket], cwd=root, check=True)
    if (work / 'bergcold-attribute-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket, 'attributes'], cwd=root, check=True)
    if (work / 'bergcold-attributes.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/bergcold-attributes.py'), str(work), socket], cwd=root, check=True)
    if (work / 'bergcold-envelope-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-bergcold-public.py'), str(work), socket, 'envelopes'], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/envelope-batch.py'), str(work), socket], cwd=root, check=True)
    if (work / 'bergcold-admin.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/bergcold-admin.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-form-admin.py'), str(work), socket], cwd=root, check=True)
    if (work / 'selection-equipment-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-equipment.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/item-options.py'), str(work), socket], cwd=root, check=True)
    if (work / 'selection-fluid-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-glycol.py'), str(work), socket], cwd=root, check=True)
    if (work / 'selection-hydraulics-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-hydraulics.py'), str(work), socket], cwd=root, check=True)
    if (work / 'selection-media-public.json').exists():
        subprocess.run(['python3', str(root / 'tests/ui/inquiry-conversion.py'), str(work), socket], cwd=root, check=True)
        subprocess.run(['python3', str(root / 'tests/ui/sales-equipment.py'), str(work)], cwd=root, check=True)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(tmp, ignore_errors=True)
    shutil.rmtree(work)
