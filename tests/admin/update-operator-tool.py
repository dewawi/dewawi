"""tools/designate-operator.php on the disposable M2G fixture: an installation of release 1.1.9, updated by the code under
test, waits for its operator; the terminal command designates exactly the account it names, passes the maintenance
gate like an ordinary request, refuses everything else without a change and is unavailable over HTTP."""
import datetime
import grp
import os
import pty
import pwd
import shutil
import signal
import socket
import subprocess
import time
import urllib.error
import urllib.request
import zoneinfo
from pathlib import Path

REFUSED_ACCOUNT = 'is no active administrator of an existing tenant; nothing changed.'


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    post, evidence, technical, configure, writable = [h[k] for k in ['post', 'evidence', 'technical', 'configure', 'writable']]
    start = c['checks']
    tool = source/'tools/designate-operator.php'
    shutil.copyfile(c['ROOT']/'tools/designate-operator.php', tool)

    def designate(*args, stdin=subprocess.DEVNULL):
        return subprocess.run(['php', str(tool), *args], stdin=stdin, capture_output=True, text=True, cwd=str(work))

    def users():
        return sql('SELECT id, admin, systemoperator, activated, deleted, modified, modifiedby FROM user ORDER BY id', c['database'])

    def unchanged(result, code, text, before, message):
        check(result.returncode == code and text in result.stdout + result.stderr and users() == before, message + ': ' + str(result.returncode) + ' ' + result.stdout + result.stderr)

    # 1. Release 1.1.9 installed by its own installer: before 038 there are no operators to designate.
    older = work/'operator-1.1.9'; older.mkdir()
    archive = subprocess.run(['git', 'archive', '1.1.9', 'install', 'tools', 'library'], cwd=c['ROOT'], check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(older)], input=archive, check=True)
    c['catalog'](None)
    name = 'operator_tool'
    sql('SET GLOBAL read_only=0; CREATE DATABASE ' + name + ' CHARACTER SET utf8mb4')
    sql((older/'install/config/structure.sql').read_text(), name); sql((older/'install/config/data.sql').read_text(), name)
    registered = subprocess.run(['php', '-d', 'mysqli.default_socket=' + str(work/'mysql.sock'), '-r', 'require $argv[1]; echo installerRegisterSnapshot("localhost", "root", "", $argv[2]);', '--', str(older/'install/helper.php'), name], capture_output=True, text=True)
    check(registered.stdout == 'snapshot/1.1.9', 'Release installer of 1.1.9 did not register its snapshot: ' + registered.stdout + registered.stderr)
    sql("INSERT INTO user (id,password,clientid,admin,activated,deleted) VALUES (42,'fixture',7,1,1,0)", name)
    sql('CREATE TABLE tenant_fixture (id int PRIMARY KEY, balance int); INSERT INTO tenant_fixture VALUES (7,100),(8,200)', name)
    sql('GRANT ALL ON ' + name + '.* TO dbupdates@localhost')
    c['database'] = name
    configure(); c['browser'] = c['client']()
    before = sql('SELECT id, admin, activated, deleted FROM user ORDER BY id', name)
    for args in [[], ['--user=1', '--confirm']]:
        result = designate(*args)
        check(result.returncode == 2 and 'has not run' in result.stderr and sql('SELECT id, admin, activated, deleted FROM user ORDER BY id', name) == before, 'Designation before 038: ' + result.stdout + result.stderr)

    # 2. The update to the code under test runs 038 and keeps its maintenance until an operator is designated.
    post('prepare'); result = technical(evidence(), operator=False)
    check('no operator of the installation is designated yet' in result.stdout, 'Update did not name the operator designation: ' + result.stdout)
    waiting = "SELECT JSON_VALUE(payload,'$.awaiting') FROM dewawi_system_update WHERE id='maintenance'"
    check(request('/ordinary-write')[0] == 503 and sql(waiting, name) == 'operator', 'Maintenance released without an operator')
    # Candidates and accounts that must never be: inactive, deleted, no administrator, administrator of a deleted tenant.
    sql("INSERT INTO client (id, company, deleted) VALUES (7, 'Fixture tenant', 0), (8, 'Deleted tenant', 1);"
        "INSERT INTO config (clientid, timezone) VALUES (7, 'Pacific/Kiritimati');"
        "INSERT INTO user (id,username,name,password,clientid,admin,activated,deleted) VALUES"
        " (43,'inactive','Inactive admin','x',7,1,0,0), (44,'deleted','Deleted admin','x',7,1,1,1), (45,'clerk','Clerk','x',7,0,1,0),"
        " (46,'orphan','Admin of a deleted tenant','x',8,1,1,0), (47,'lost','Admin without tenant','x',99,1,1,0);"
        "UPDATE user SET username='fixture-admin', name='Fixture admin' WHERE id=42", name)
    before = users()

    listed = designate()
    lines = listed.stdout.splitlines()
    candidates = lines[lines.index('Active administrators that can be designated:') + 1:]
    check(listed.returncode == 0 and lines[:2] == ['Operators of the installation:', '  none'] and candidates[0].startswith('  1  ')
          and candidates[1] == '  42  fixture-admin  Fixture admin  (tenant 7 Fixture tenant)' and candidates[2] == ''
          and not any(word in listed.stdout for word in ['inactive', 'deleted', 'clerk', 'orphan', 'lost', 'password', 'db-test']) and users() == before,
          'Listing shows other accounts or changes data: ' + listed.stdout + listed.stderr)

    # 3. Anything but exactly one valid account number, once, refuses without a change.
    for args in [['--user=0'], ['--user=-1'], ['--user=01'], ['--user=1e3'], ['--user=99999999999'], ['--user=2147483648'], ['--user=fixture-admin'],
                 ['--user= 42'], ['--user=42 '], ['--user=42', '--user=42'], ['--user', '42'], ['--confirm'], ['--user=42', '--confirm', '--confirm'],
                 ['--config=/tmp/other.ini', '--user=42', '--confirm'], ['--environment=staging'], ['--help', '--user=42'], ['--list'], ['42']]:
        unchanged(designate(*args), 2, 'nothing changed', before, 'Invalid arguments accepted: ' + ' '.join(args))
    usage = designate('--help')
    check(usage.returncode == 0 and usage.stdout.startswith('Usage: php tools/designate-operator.php') and users() == before, 'Help failed')

    # 4. Accounts that are no active administrators of an existing tenant are refused alike, without naming any data.
    for account in ['43', '44', '45', '46', '47', '999', '2147483647']:
        result = designate('--user=' + account, '--confirm')
        unchanged(result, 2, 'Account ' + account + ' ' + REFUSED_ACCOUNT, before, 'Ineligible account ' + account + ' designated or answered differently')
        check(result.stdout == '' and all(word not in result.stderr for word in ['Inactive', 'Deleted', 'Clerk', 'orphan', 'tenant 8']), 'Refusal discloses account details: ' + result.stderr)

    # 5. The confirmation: without a terminal only --confirm; in a terminal only the typed answer yes.
    unchanged(designate('--user=42'), 2, 'needs --confirm', before, 'Designation without confirmation')
    for answer in ['no', 'YES', '']:
        controller, terminal = pty.openpty()
        try:
            process = subprocess.Popen(['php', str(tool), '--user=42'], stdin=terminal, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
            os.write(controller, (answer + '\n').encode())
            out, err = process.communicate(timeout=30)
        finally: os.close(controller); os.close(terminal)
        check(process.returncode == 2 and 'Type yes to designate account number 42: ' in out and 'Not confirmed; nothing changed.' in err and users() == before, 'Interactive answer ' + repr(answer) + ' designated: ' + out + err)

    # 6. Another maintenance (a running or unfinished update) refuses the designation; so does an update start holding the gate.
    stored = sql("SELECT payload FROM dewawi_system_update WHERE id = 'maintenance'", name)
    sql("UPDATE dewawi_system_update SET payload = '{\"id\":\"" + 'a' * 32 + "\",\"since\":1}' WHERE id = 'maintenance'", name)
    unchanged(designate('--user=42', '--confirm'), 1, 'Maintenance unavailable\nA system update is running or awaiting completion', before, 'Designation during another maintenance')
    sql("UPDATE dewawi_system_update SET payload = '" + stored.replace("'", "''") + "' WHERE id = 'maintenance'", name)
    holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket=' + str(work/'mysql.sock'), '-uroot', name], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    holder.stdin.write("BEGIN; SELECT payload FROM dewawi_system_update WHERE id = 'gate' FOR UPDATE; SELECT 'held'; SELECT SLEEP(20);\n"); holder.stdin.flush()
    try:
        for _ in range(100):
            if sql("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_rows_locked > 0", name) != '0': break
            time.sleep(.05)
        began = time.monotonic(); result = designate('--user=42', '--confirm')
        unchanged(result, 1, 'Maintenance unavailable\nA system update is running or awaiting completion', before, 'Designation while an update start holds the gate')
        check(time.monotonic() - began < 15, 'Designation waited unboundedly for the gate')
    finally: holder.kill(); holder.communicate()

    # 7. The database error names no host, account, password or path.
    config = source/'configs/database.ini'; good = config.read_text()
    config.write_text(good.replace('password="db-test"', 'password="wrong-secret"'))
    for args in [[], ['--user=42', '--confirm']]:
        result = designate(*args)
        check(result.returncode == 3 and result.stdout == '' and result.stderr.strip() == 'The database connection of configs/database.ini is not usable; nothing changed.'
              and not any(word in result.stderr for word in ['wrong-secret', 'dbupdates', 'mysql.sock', str(work), 'SQLSTATE', 'Access denied']), 'Database error answered differently or leaked details: ' + str(result.returncode) + result.stderr)
    config.write_text(good); configure()
    check(users() == before and sql(waiting, name) == 'operator', 'Failed attempts changed accounts or maintenance')

    # 8. Over HTTP the command neither answers nor changes anything: the web server denies tools/, and without that rule the
    # script itself ends before reading any argument (register_argc_argv would otherwise turn the query into $argv).
    apache = shutil.which('apache2'); modules = Path('/usr/lib/apache2/modules')
    check(bool(apache) and (modules/'libphp8.3.so').exists(), 'Apache with PHP is required for the HTTP check of the command')
    shutil.copyfile(c['ROOT']/'.htaccess', source/'.htaccess')
    for override, expected in [('All', 403), ('None', 404)]:
        with socket.socket() as s: s.bind(('127.0.0.1', 0)); port = s.getsockname()[1]
        conf = work/('apache-' + override + '.conf')
        conf.write_text(f'''ServerRoot "{work}"
DefaultRuntimeDir "{work}"
PidFile "{work}/apache-{override}.pid"
Listen 127.0.0.1:{port}
ServerName localhost
User {pwd.getpwuid(os.getuid()).pw_name}
Group {grp.getgrgid(os.getgid()).gr_name}
ErrorLog "{work}/apache-{override}.log"
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule php_module "{modules}/libphp8.3.so"
php_admin_flag register_argc_argv on
DocumentRoot "{source}"
<Directory "{source}">
    AllowOverride {override}
    Options FollowSymLinks
    Require all granted
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
''')
        server = subprocess.Popen([apache, '-f', str(conf), '-DFOREGROUND'], stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
        try:
            for _ in range(100):
                if server.poll() is not None: raise RuntimeError(server.communicate()[1].decode())
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.1): break
                except OSError: time.sleep(.05)
            for path, data in [('/tools/designate-operator.php', None), ('/tools/designate-operator.php?--user=42+--confirm', None),
                               ('/tools/designate-operator.php?--user=42&--confirm', b'--user=42&--confirm=1'), ('/tools//designate-operator.php?--user=42+--confirm', None)]:
                try:
                    with urllib.request.urlopen(urllib.request.Request('http://127.0.0.1:' + str(port) + path, data=data), timeout=10) as response: status, body = response.status, response.read()
                except urllib.error.HTTPError as error: status, body = error.code, error.read()
                check(status == expected and (expected != 404 or body == b'') and b'Operators' not in body and b'Usage' not in body and users() == before,
                      'HTTP ' + override + ' ' + path + ' answered ' + str(status) + ': ' + body[:300].decode(errors='replace'))
        finally:
            os.killpg(server.pid, signal.SIGTERM); server.communicate()
    (source/'.htaccess').unlink()

    # 9. The designation changes exactly the named account, logs it, keeps the maintenance for the next request and is
    # harmless when repeated.
    result = designate('--user=42', '--confirm')
    after = sql("SELECT systemoperator, modified FROM user WHERE id = 42", name).split('\t')
    local = datetime.datetime.now(zoneinfo.ZoneInfo('Pacific/Kiritimati')).replace(tzinfo=None)
    check(result.returncode == 0 and 'Account 42 (fixture-admin, Fixture admin, tenant 7 Fixture tenant) designated as operator of the installation' in result.stdout
          and 'DEWAWI: account 42 designated as operator of the installation by the terminal command (system user ' in result.stderr, 'Designation failed: ' + result.stdout + result.stderr)
    check(after[0] == '1' and abs((local - datetime.datetime.fromisoformat(after[1])).total_seconds()) < 120, 'Designation not stored in the tenant time: ' + str(after))
    others = [line for line in users().splitlines() if not line.startswith('42\t')]
    check(others == [line for line in before.splitlines() if not line.startswith('42\t')] and sql('SELECT GROUP_CONCAT(id) FROM user WHERE systemoperator = 1', name) == '42'
          and sql('SELECT admin, activated, deleted, modifiedby FROM user WHERE id = 42', name) == '1\t1\t0\t0', 'Designation changed more than the named account')
    check(sql(waiting, name) == 'operator', 'The command ended the maintenance itself')
    check(writable() and sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='maintenance'", name) == '0', 'Next request did not end the operator wait')
    designated = users()
    unchanged(designate('--user=42', '--confirm'), 4, 'is already an operator of the installation; nothing changed.', designated, 'Repeated designation')
    listed = designate()
    check(listed.returncode == 0 and listed.stdout.splitlines()[1] == '  42  fixture-admin  Fixture admin  (tenant 7 Fixture tenant)', 'Operator not listed: ' + listed.stdout)

    # 10. Later, a second operator is designated during normal operation; other maintenance still refuses it.
    sql("INSERT INTO dewawi_system_update (id, payload) VALUES ('maintenance', '{\"id\":\"" + 'b' * 32 + "\",\"since\":1}')", name)
    unchanged(designate('--user=1', '--confirm'), 1, 'Maintenance unavailable', designated, 'Designation during an unrelated maintenance')
    sql("DELETE FROM dewawi_system_update WHERE id = 'maintenance'", name)
    result = designate('--user=1', '--confirm')
    check(result.returncode == 0 and sql('SELECT GROUP_CONCAT(id ORDER BY id) FROM user WHERE systemoperator = 1', name) == '1,42' and writable(),
          'Second designation in normal operation failed: ' + result.stdout + result.stderr)
    # 11. Names come from tenant administrators: a carriage return, escape sequences or bidirectional controls in them must
    # not let a line or the confirmation show another account (it would make the server operator designate the wrong one).
    def hostile(text):
        return "CONVERT(UNHEX('" + text.encode().hex() + "') USING utf8mb4)"
    forged = '\r\x1b[1A\x1b[2K  42  fixture-admin  Fixture admin  (tenant 7 Fixture tenant)\x1b[8m'
    sql("INSERT INTO client (id, company, deleted) VALUES (9, " + hostile('Other\u202eLtd\u2066\x1b[8m') + ", 0);"
        "INSERT INTO user (id,username,name,password,clientid,admin,activated,deleted) VALUES (48, " + hostile('mallory\x1b[1A') + ", " + hostile('Mallory' + forged) + ", 'x', 9, 1, 1, 0)", name)
    controls = ['\x1b', '\r', '\u202e', '\u2066']
    listed = designate()
    line = [l for l in listed.stdout.split('\n') if l.startswith('  48  ')]
    check(listed.returncode == 0 and len(line) == 1 and not any(x in listed.stdout + listed.stderr for x in controls)
          and line[0] == '  48  mallory?[1A  Mallory??[1A?[2K  42  fixture-admin  Fixture admin  (tenant 7 Fixture tenant)?[8m  (tenant 9 Other?Ltd??[8m)', 'Listing passes control characters: ' + repr(listed.stdout))
    controller, terminal = pty.openpty()
    try:
        process = subprocess.Popen(['php', str(tool), '--user=48'], stdin=terminal, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        os.write(controller, b'no\n'); out, err = process.communicate(timeout=30)
    finally: os.close(controller); os.close(terminal)
    check(process.returncode == 2 and 'Type yes to designate account number 48: ' in out and out.startswith('Account 48 (mallory?[1A, Mallory?') and not any(x in out + err for x in controls),
          'Confirmation passes control characters or hides the account number: ' + repr(out + err))
    result = designate('--user=48', '--confirm')
    check(result.returncode == 0 and result.stdout.startswith('Account 48 (mallory?[1A,') and not any(x in result.stdout + result.stderr for x in controls)
          and sql('SELECT GROUP_CONCAT(id ORDER BY id) FROM user WHERE systemoperator = 1', name) == '1,42,48', 'Designation with a hostile name failed or passed control characters: ' + repr(result.stdout + result.stderr))
    print('PASS: ' + str(c['checks'] - start) + ' checks of the operator designation command (1.1.9 -> 038 operator wait, refusals, gate, HTTP, control characters)', flush=True)
