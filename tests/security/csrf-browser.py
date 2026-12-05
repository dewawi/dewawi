from pathlib import Path
import subprocess
import tempfile
import re

root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dewawi-csrf-browser-') as directory:
    work = Path(directory)
    page = work/'fixture.html'
    page.write_text(Path(__file__).with_suffix('.html').read_text().replace('__ROOT__', root.as_uri()))
    run = subprocess.run(['chromium', '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir='+str(work/'profile'), '--virtual-time-budget=1500', '--dump-dom', page.as_uri()], capture_output=True, text=True, timeout=30)
    result = re.search(r'<pre id="result">(.*?)</pre>', run.stdout, re.S)
    print(result.group(1) if result else run.stdout[-1000:])
    if run.returncode or not result or not result.group(1).startswith('PASS:'):
        raise SystemExit(1)
