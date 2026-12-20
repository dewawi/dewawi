#!/usr/bin/env python3
"""The documents' library files/library through a real Apache: refused with the shipped .htaccess in every spelling, as a
listing and as a script; the protection check of DEEC_Storage judges it protected there, exposed where the web server
ignores .htaccess, and protected again with the equivalent server rules of docs/operations. Isolated synthetic files only."""
import grp
import json
import os
from pathlib import Path
import pwd
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which("apache2")
if not apache:
    raise SystemExit("Apache is required for this HTTP regression test")

SECRET = b"DEWAWI synthetic library content 4711"
# The rules for servers that do not read .htaccess (docs/operations.md), as an Apache server configuration.
SERVER_RULES = '<LocationMatch "(?i)^/+(?:files/+(?:library|mail|documents|import)|cache/+thumbs/+files/+(?:library|mail|documents|import))(?:/|$)">\n    Require all denied\n</LocationMatch>\n'
PROBE = r'''<?php
define('BASE_PATH', $argv[1]);
set_include_path($argv[2] . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function ($class) { if ($file = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $file; });
if ($argv[3] === 'probe') echo json_encode(DEEC_Storage::probe());
else echo DEEC_Storage::judge($argv[4], json_decode(file_get_contents('php://stdin'), true));
'''


def run(override: str, extra: str, site: Path, temp: Path):
    with socket.socket() as port_socket:
        port_socket.bind(("127.0.0.1", 0))
        port = port_socket.getsockname()[1]
    modules = Path("/usr/lib/apache2/modules")
    config = temp / "apache.conf"
    config.write_text(f'''
ServerRoot "{temp}"
DefaultRuntimeDir "{temp}"
PidFile "{temp}/apache.pid"
Listen 127.0.0.1:{port}
ServerName localhost
User {pwd.getpwuid(os.getuid()).pw_name}
Group {grp.getgrgid(os.getgid()).gr_name}
ErrorLog "{temp}/error.log"
LogLevel warn
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule php_module "{modules}/libphp8.3.so"
DocumentRoot "{site}"
<Directory "{site}">
    AllowOverride {override}
    Options FollowSymLinks
    Require all granted
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
{extra}''')
    server = subprocess.Popen([apache, "-f", str(config), "-DFOREGROUND"], stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError(server.communicate()[1].decode())
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)
    else:
        raise RuntimeError("Isolated Apache did not start")
    return server, port


def fetch(port, path):
    request = urllib.request.Request(f"http://127.0.0.1:{port}/{path}", headers={"Host": "localhost"})
    try:
        with urllib.request.urlopen(request, timeout=5) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, error.read()


def check(site: Path, temp: Path):
    script = temp / "probe.php"
    script.write_text(PROBE)
    probe = json.loads(subprocess.run(["php", str(script), str(site), str(root), "probe"], check=True, capture_output=True).stdout)
    return probe, script


def judge(site, script, probe, answers):
    return subprocess.run(["php", str(script), str(site), str(root), "judge", probe["token"]], input=json.dumps(answers).encode(), check=True, capture_output=True).stdout.decode()


with tempfile.TemporaryDirectory(prefix="dewawi-library-http-") as directory:
    temp = Path(directory)
    site = temp / "site"
    stored = site / "files/library/1/0/1/ab" / ("ab" + "0" * 62)
    stored.parent.mkdir(parents=True)
    stored.write_bytes(SECRET)
    (site / "files/library/1/0/1/ab/run.php").write_text('<?php echo "executed";')
    (site / "files/library/1/0/1/ab/page.html").write_bytes(SECRET)
    (site / "files/mail/1/0/1/knowledge/ab").mkdir(parents=True)
    (site / "files/mail/1/0/1/knowledge/ab/old").write_bytes(SECRET)
    (site / "cache/thumbs/files/library").mkdir(parents=True)
    (site / "cache/thumbs/files/library/thumb.png").write_bytes(SECRET)
    (site / "index.php").write_text('<?php http_response_code(404); echo "front";')
    shutil.copy(root / ".htaccess", site / ".htaccess")
    relative = "files/library/1/0/1/ab/ab" + "0" * 62
    spellings = [relative, relative.upper(), "FILES/Library/" + relative[14:], relative.replace("files/library", "files//library"), relative.replace("files/", "files/./"),
                 "%66iles/library/" + relative[14:], relative.replace("library", "%6cibrary"), relative + "?download=1", relative + "/", "files/library/1/0/1/ab/run.php",
                 "files/library/1/0/1/ab/page.html", "files/library/", "files/library/1/0/1/ab/", "files/mail/1/0/1/knowledge/ab/old", "cache/thumbs/files/library/thumb.png"]

    # 1. The shipped .htaccess.
    server, port = run("All", "", site, temp)
    try:
        assert fetch(port, relative)[0] == 403, "The shipped .htaccess does not refuse files/library itself"
        for path in spellings:
            status, body = fetch(port, path)
            assert status in (400, 403, 404) and SECRET not in body and b"executed" not in body, f"Library exposed with .htaccess: {path} (HTTP {status})"
        probe, script = check(site, temp)
        answers = [fetch(port, path)[1].decode("utf-8", "replace")[:4096] for path in probe["paths"]]
        assert judge(site, script, probe, answers) == "protected", "The protection check did not recognize the shipped rules"
    finally:
        server.terminate(); server.wait()

    # 2. A web server that ignores .htaccess (as nginx does): the check must see the exposure and keep private files out.
    server, port = run("None", "", site, temp)
    try:
        assert fetch(port, relative) == (200, SECRET), "Baseline did not reproduce static delivery without .htaccess"
        probe, script = check(site, temp)
        answers = [fetch(port, path)[1].decode("utf-8", "replace")[:4096] for path in probe["paths"]]
        assert judge(site, script, probe, answers) == "exposed", "The protection check missed an exposed library"
        assert json.loads((site / "files/library/protection.json").read_text())["state"] == "exposed"
    finally:
        server.terminate(); server.wait()

    # 3. The equivalent server rules without .htaccess.
    server, port = run("None", SERVER_RULES, site, temp)
    try:
        for path in spellings:
            status, body = fetch(port, path)
            assert status in (400, 403, 404) and SECRET not in body and b"executed" not in body, f"Library exposed with the server rules: {path} (HTTP {status})"
        probe, script = check(site, temp)
        answers = [fetch(port, path)[1].decode("utf-8", "replace")[:4096] for path in probe["paths"]]
        assert judge(site, script, probe, answers) == "protected", "The protection check did not recognize the server rules"
    finally:
        server.terminate(); server.wait()
    assert not list((site / "files/library/probe").glob("*.txt")), "A probe was left behind"

print(f"PASS: files/library refused through Apache in {len(spellings)} spellings, listings, scripts and thumbnails with .htaccess and with the equivalent server rules; "
      "the protection check judges protected, exposed without .htaccess, and protected again")
