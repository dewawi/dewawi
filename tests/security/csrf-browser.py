from pathlib import Path
import signal
import subprocess
import tempfile
import re

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dewawi-csrf-browser-') as directory:
    work = Path(directory)
    page = work/'fixture.html'
    checks = 0
    for label, required, allowed in [('settings', False, True), ('edit', True, True), ('denied', True, False)]:
        html = Path(__file__).with_suffix('.html').read_text().replace('__ROOT__', root.as_uri())
        for key, value in {'__LOCK_META__': '<meta name="dewawi-edit-lock" content="1">' if required else '', '__MODULE__': 'contacts' if required else 'admin', '__CONTROLLER__': 'contact' if required else 'shipping', '__LOCK_REQUIRED__': str(required).lower(), '__LOCK_ALLOWED__': str(allowed).lower()}.items():
            html = html.replace(key, value)
        page.write_text(html)
        run = subprocess.run(['chromium', '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir='+str(work/label), '--virtual-time-budget=1500', '--dump-dom', page.as_uri()], capture_output=True, text=True, timeout=30)
        result = re.search(r'<pre id="result">(.*?)</pre>', run.stdout, re.S)
        print(label+': '+(result.group(1) if result else run.stdout[-1000:]))
        passed = result and re.match(r'PASS: (\d+) ', result.group(1))
        if run.returncode or not passed:
            raise SystemExit(1)
        checks += int(passed.group(1))
    print(f'PASS: {checks} CSRF browser checks in three lock states (settings, edit, denied)')
