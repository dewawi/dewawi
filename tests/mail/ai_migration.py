#!/usr/bin/env python3
"""AI hints across the update 018 -> 019/020, backup and restore; disposable MariaDB servers only, nothing is sent.

A release 1.1.9 installation is updated with the M1 runner to 1.2.0/018 (a catalog that ends there), where a shared
mailbox has released hints and a waiting check, a personal mailbox carries a stale mode and a foreign tenant has hints
of its own. The update plan of the consolidated 1.2.0 update then names exactly 019 and 020 and changes nothing; the
terminal run applies them and records both in the migration history; an existing result keeps its finish time as
the time of the valid result (024). The modes and checks stay as they were, nothing is
in effect without an own company access, and the first own access is a separate step of the administrator that starts
the shared mailboxes from off. The owner releases her personal mailbox and requests checks; the database is backed up
with the documented mariadb-dump call and restored, together with the installation key, into a second server, where
releases, pending checks and what each user gets match the source. The schema of source, copy and a fresh installation
agree. The worker of the isolated copy opens no provider: without the key it pauses the company, with enabled = 0 it
stops and drops the pending checks; the source stays untouched."""
from pathlib import Path
import hashlib
import json
import os
import runpy
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
BACKUP = runpy.run_path(str(ROOT/'tests/install/backup-restore.py'), run_name='dewawi_backup_restore')
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


class Server:
    """One isolated MariaDB below a work directory that tests/mail/bootstrap.php accepts, with its configs directory."""

    def __init__(self):
        self.work = Path(tempfile.mkdtemp(prefix='dewawi-mail-', dir='/tmp'))
        (self.work/'configs').mkdir(mode=0o770)
        self.sock = self.work/'mysql.sock'
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(self.work/'data'), '--tmpdir='+str(self.work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        (self.work/'dbtmp').mkdir()
        self.process = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(self.work/'data'), '--socket='+str(self.sock), '--skip-networking', '--tmpdir='+str(self.work/'dbtmp'), '--pid-file='+str(self.work/'server.pid'),
                                         '--log-error='+str(self.work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.client = self.work/'client.cnf'
        self.client.write_text(f'[client]\nsocket={self.sock}\nuser=root\npassword=\n')
        self.client.chmod(0o600)
        for _ in range(200):
            if self.process.poll() is not None:
                raise RuntimeError((self.work/'server.log').read_text())
            if subprocess.run(self.command(), input=b'SELECT 1', capture_output=True).returncode == 0:
                return
            time.sleep(.1)
        raise RuntimeError('Isolated server not ready')

    def command(self, database=None):
        return ['mariadb', '--defaults-extra-file='+str(self.client), '--batch', '--skip-column-names', '--default-character-set=utf8mb4'] + ([database] if database else [])

    def sql(self, statement, database='mail_test'):
        result = subprocess.run(self.command(database), input=statement, capture_output=True, text=True)
        if result.returncode:
            raise RuntimeError(statement[:200] + ': ' + result.stderr)
        return result.stdout.rstrip('\n')

    def load(self, content, database='mail_test'):
        subprocess.run(self.command(database), input=content, check=True, capture_output=True)

    def php(self, *args):
        # Real provider variables of the calling shell never reach the steps.
        env = {key: value for key, value in os.environ.items() if key not in ('ANTHROPIC_API_KEY', 'DEWAWI_MAIL_AI_KEY_FILE')}
        result = subprocess.run(['php', str(ROOT/'tests/mail/ai_migration.php')] + list(args), env=dict(env, DEWAWI_MAIL_TEST=str(self.work)), capture_output=True, text=True)
        check(result.returncode == 0, 'PHP step failed: ' + ' '.join(args[:1]) + '\n' + result.stdout + result.stderr)
        return json.loads(result.stdout)

    def stop(self):
        self.process.terminate()
        self.process.wait(timeout=30)
        shutil.rmtree(self.work)


def complete(server, tables=('mailbox', 'mailboxuser', 'mailboxlog', 'mailmessage', 'mailai', 'mailaiusage', 'mailaiaccess', 'mailaiaccesslog', 'mailaibulk', 'dewawi_schema_migration', 'user', 'permission')):
    return {table: server.sql(f'SELECT * FROM `{table}` ORDER BY 1, 2, 3') for table in tables}


def checksums(server):
    tables = server.sql("SELECT GROUP_CONCAT(CONCAT('`', TABLE_NAME, '`') ORDER BY TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mail_test' AND TABLE_TYPE = 'BASE TABLE'")
    return server.sql('CHECKSUM TABLE ' + tables + ' EXTENDED')


def schema(server, database='mail_test'):
    code = ('set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});'
            'require $argv[1]."/tools/migrations/Migrator.php";$db=Zend_Db::factory("Pdo_Mysql",["host"=>"localhost","unix_socket"=>$argv[2],"username"=>"root","password"=>"","dbname"=>$argv[3],"charset"=>"utf8mb4"]);'
            'echo json_encode(DewawiSqlMigrator::schema($db));')
    return json.loads(subprocess.run(['php', '-r', code, '--', str(ROOT), str(server.sock), database], check=True, capture_output=True, text=True).stdout)


# Columns of the AI tables as 018 created them: the update must keep each value.
OLD = {'mailbox': 'SELECT id, clientid, name, type, owneruserid, aimode FROM mailbox ORDER BY id', 'mailboxlog': 'SELECT * FROM mailboxlog ORDER BY id',
       'mailai': 'SELECT id, clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, generation, requested FROM mailai ORDER BY id', 'mailaiusage': 'SELECT * FROM mailaiusage',
       'mailmessage': 'SELECT id, clientid, mailboxid, subject, rawsha256 FROM mailmessage ORDER BY id'}

source = restored = None
try:
    source = Server()
    work = source.work
    # 1. Release installation 1.1.9 as its installer leaves it: structure, data and the verified snapshot entry.
    source.sql('CREATE DATABASE mail_test CHARACTER SET utf8mb4', None)
    source.load(subprocess.run(['git', 'show', '1.1.9:install/config/structure.sql'], cwd=ROOT, check=True, capture_output=True).stdout)
    source.load(subprocess.run(['git', 'show', '1.1.9:install/config/data.sql'], cwd=ROOT, check=True, capture_output=True).stdout)
    release = work/'release'
    release.mkdir()
    archive = subprocess.run(['git', 'archive', '1.1.9', 'install', 'tools', 'library'], cwd=ROOT, check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(release)], input=archive, check=True)
    snapshot = subprocess.run(['php', '-d', 'mysqli.default_socket='+str(source.sock), '-r', 'require $argv[1]; echo installerRegisterSnapshot("localhost", "root", "", "mail_test");', '--', str(release/'install/helper.php')],
                              check=True, capture_output=True, text=True).stdout
    check(snapshot == 'snapshot/1.1.9', 'Release installation did not register its snapshot: ' + snapshot)

    # 2. The M1 runner of the current sources from a mirror whose catalog ends with 1.2.0/018, as an installation updated
    #    before 019 was published.
    mirror = work/'mirror'
    (mirror/'install/config').mkdir(parents=True)
    shutil.copytree(ROOT/'tools/migrations', mirror/'tools/migrations', ignore=shutil.ignore_patterns('__pycache__'))
    shutil.copy(ROOT/'tools/migrate.php', mirror/'tools/migrate.php')
    shutil.copytree(ROOT/'install/config/migrations', mirror/'install/config/migrations')
    (mirror/'library').symlink_to(ROOT/'library', target_is_directory=True)
    for name in ['helper.php', 'SqlSplitter.php']:
        (mirror/'install'/name).symlink_to(ROOT/'install'/name)
    catalog = mirror/'install/config/migrations'
    registry = json.loads((ROOT/'install/config/migrations/registry.json').read_text())
    entries = registry['transitions'][1]['migrations']
    # Everything after 018 is pending for such an installation: 019, 020 and any later migration.
    at = [entry['file'] for entry in entries].index('018-mail-ai-hints.sql')
    later = [entry['file'] for entry in entries[at + 1:]]
    check(later[:2] == ['019-mail-ai-access.sql', '020-mail-ai-bulk.sql'], 'Catalog does not continue 1.2.0/018 with 019 and 020')
    # The catalog of release 1.2.0 (later transitions in development are not part of this update).
    for transition in registry['transitions'][2:]:
        shutil.rmtree(catalog/(transition['from'] + '-' + transition['to']))
    registry['transitions'] = registry['transitions'][:2]
    truncated = json.loads(json.dumps(registry))
    truncated['transitions'][1]['migrations'] = entries[:at + 1]
    (catalog/'registry.json').write_text(json.dumps(truncated, indent=2))
    for name in later:
        (catalog/'1.1.9-1.2.0'/name).unlink()
    config = work/'database.ini'
    config.write_text(f'[test]\nresources.db.adapter = pdo_mysql\nresources.db.params.unix_socket = {source.sock}\nresources.db.params.username = root\nresources.db.params.password = ""\nresources.db.params.dbname = mail_test\n')

    def migrate(command, server_config=config, *extra):
        result = subprocess.run(['php', str(mirror/'tools/migrate.php'), '--config='+str(server_config), '--environment=test', '--command='+command, *extra], capture_output=True, text=True)
        check(result.returncode == 0, f'Migration {command} failed: {result.stdout}{result.stderr}')
        return json.loads(result.stdout)

    migrate('apply')
    history = source.sql("SELECT migration_id FROM dewawi_schema_migration WHERE migration_id LIKE '1.1.9-1.2.0/%' AND status = 'completed' ORDER BY migration_id").splitlines()
    check(len(history) == 18 and history[-1] == '1.1.9-1.2.0/018-mail-ai-hints.sql' and source.sql("SHOW TABLES LIKE 'mailaiaccess'") == '', 'Installation at 018: ' + str(history[-2:]))

    # 3. AI hints in use at 018.
    ids = source.php('old')
    before = {name: source.sql(query) for name, query in OLD.items()}
    # For the update only: the foreign check has a result, which 024 keeps valid with its finish time (undone after the update).
    source.sql(f"UPDATE mailai SET state = 'done', finished = '2026-12-01 10:00:00' WHERE mailmessageid = {int(ids['foreign'])}")

    # 4. The current catalog: the plan of the consolidated update names 019, 020 and the later migrations only and reads only.
    (catalog/'registry.json').write_text(json.dumps(registry, indent=2))
    for name in later:
        shutil.copy(ROOT/'install/config/migrations/1.1.9-1.2.0'/name, catalog/'1.1.9-1.2.0'/name)
    expected = ['1.1.9-1.2.0/' + name for name in later]
    bundle = work/'update-1.1.9-1.2.0.sql'
    subprocess.run(['php', str(mirror/'tools/migrate.php'), '--command=bundle', '--transition=1.1.9-1.2.0', '--output='+str(bundle)], check=True, capture_output=True)
    unchanged = checksums(source)
    for command, extra in [('status', ()), ('plan', ('--bundle='+str(bundle),))]:
        plan = migrate(command, config, *extra)
        check(plan['pending'] == expected and plan['baseline'] == 'completed' and checksums(source) == unchanged, f'{command} before the update: ' + json.dumps(plan['pending']))

    # 5. Terminal run of the consolidated update; history with the catalog checksums, then nothing pending.
    applied = migrate('apply', config, '--bundle='+str(bundle))
    rows = source.sql("SELECT migration_id, status, checksum FROM dewawi_schema_migration WHERE migration_id IN ('" + "', '".join(expected) + "') ORDER BY migration_id").splitlines()
    check(rows == [f"{item}\tcompleted\t{hashlib.sha256((ROOT/'install/config/migrations'/item).read_bytes()).hexdigest()}" for item in expected], 'History of 019/020: ' + str(rows) + json.dumps(applied)[:400])
    for _ in range(2):
        unchanged = checksums(source)
        check(migrate('status')['pending'] == [] and checksums(source) == unchanged, 'Status after the update pending or not read-only')
    # The application of this checkout needs every migration of the current catalog (also a transition in
    # development), as an installation takes the later updates before it runs the new code.
    shutil.rmtree(catalog)
    shutil.copytree(ROOT/'install/config/migrations', catalog)
    migrate('apply')
    check(migrate('status')['pending'] == [], 'Pending after taking the installation on to the current catalog')

    check(source.sql('SELECT mailmessageid, state, checked FROM mailai ORDER BY mailmessageid').splitlines() == [f"{ids['shared']}\twaiting\tNULL", f"{ids['foreign']}\tdone\t2026-12-01 10:00:00"],
          '024 takes over the time of existing results only')
    source.sql(f"UPDATE mailai SET state = 'waiting', finished = NULL, checked = NULL WHERE mailmessageid = {int(ids['foreign'])}")

    # 6. The update keeps modes, log, checks and usage; it creates no access, no check of existing messages.
    check({name: source.sql(query) for name, query in OLD.items()} == before, 'The update changed modes, log, checks, usage or messages')
    check(source.sql('SELECT (SELECT COUNT(*) FROM mailaiaccess) + (SELECT COUNT(*) FROM mailaiaccesslog) + (SELECT COUNT(*) FROM mailaibulk) + (SELECT COUNT(*) FROM mailai WHERE bulkid IS NOT NULL OR bulkstate IS NOT NULL)') == '0',
          'The update created an access, a check of existing messages or linked a check')
    upgraded = source.php('upgraded', json.dumps(ids))
    check(upgraded['modes'] == {'1': 'manual', '2': 'auto', '3': 'auto'} and upgraded['effective'] == {'shared': 'off', 'personal': 'off', 'setting': {'mode': 'off', 'personal': True, 'available': False, 'reason': 'missing', 'setup': False, 'reply': False, 'company': False}},
          'Stored modes kept, none in effect without an own access: ' + json.dumps(upgraded))
    check(upgraded['hint'] is None and upgraded['release'] == 'MAIL_AI_UNAVAILABLE/0' and upgraded['request'] == 'MAIL_NOT_FOUND/404' and list(upgraded['jobs'].values()) == ['waiting/manual/1', 'waiting/auto/1'],
          'No hint, release or request before the company has an access; the checks wait unchanged: ' + json.dumps(upgraded))
    check(upgraded['admin'] == {'source': None, 'released': ['Info'], 'waiting': 1, 'personal': 0}, 'The setup page names the released mailbox and the open check beforehand: ' + json.dumps(upgraded['admin']))

    # 7. The first own access is a separate step: shared mailboxes start from off, the open check is dropped; the personal
    #    mailbox and the foreign tenant stay as they were.
    setup = source.php('setup', json.dumps(ids))
    shared, personal, foreign = str(ids['shared']), str(ids['personal']), str(ids['foreign'])
    check(setup['modes'] == {'1': 'off', '2': 'auto', '3': 'auto'} and setup['log'][-1] == '1/ai_off/2201' and setup['jobs'] == {shared: 'discarded/manual/1', foreign: 'waiting/auto/1'}
          and setup['effective'] == {'shared': 'off', 'personal': 'off'} and setup['access'] == ['created', 'key_stored', 'enabled'], 'First own access: ' + json.dumps(setup))
    key = work/'configs/mail-credentials.key'
    check(key.stat().st_mode & 0o777 == 0o600 and b'synthetic-migration-key' not in source.sql('SELECT credential FROM mailaiaccess').encode(), 'Installation key not 0600 or provider key stored readable')

    # 8. The owner releases her mailbox and asks for checks; the administrator releases "Info" again.
    released = source.php('release', json.dumps(ids))
    ids = released['ids']
    check(released['refused'] == {'admin': 'MAIL_DENIED/403', 'unconfirmed': 'MAIL_AI_CONFIRM/0', 'foreign': 'MAIL_NOT_FOUND/404'} and released['requested'] == ['requested', 'requested']
          and released['offer'] == 2 and released['started'] == 2, 'Release and requests: ' + json.dumps(released))
    check(released['modes'] == {'1': 'manual', '2': 'manual', '3': 'auto'} and released['log'][-2:] == ['2/ai_manual/2202', '1/ai_manual/2201'], 'Release log: ' + json.dumps(released['log']))
    state = source.php('state', json.dumps(ids))
    check(state['owner']['mode'] == 'manual' and state['owner']['setting']['available'] and state['owner']['hint'] == {'state': 'waiting', 'canrequest': True, 'reader': False}
          and state['editor'] == {'state': 'waiting', 'canrequest': True, 'reader': False}, 'Owner and editor: ' + json.dumps(state))
    check(state['others'] == {'admin': 'MAIL_NOT_FOUND/404', 'editor': 'MAIL_NOT_FOUND/404', 'foreign': 'MAIL_NOT_FOUND/404'} and state['admin']['personal'] == 1 and state['admin']['released'] == ['Info']
          and state['admin']['readable'] and state['admin']['waiting'] == 4 and [bulk['state'] for bulk in state['bulks']] == ['active'], 'Others and company page: ' + json.dumps(state))

    # 9. Backup with the documented call, restore with the installation key into a second, separate server.
    tables = complete(source)
    sums = checksums(source)
    dump = work/'backup/database.sql'
    BACKUP['create_database_backup'](source.client, 'mail_test', dump)
    check(dump.stat().st_mode & 0o777 == 0o600 and b'CREATE DATABASE' in dump.read_bytes()[:4000], 'Backup file missing, readable by others or without its database')
    restored = Server()
    subprocess.run(restored.command(), stdin=dump.open('rb'), check=True, capture_output=True)
    copy = restored.work/'configs/mail-credentials.key'
    shutil.copy2(key, copy)
    check(copy.stat().st_mode & 0o777 == 0o600 and complete(restored) == tables and checksums(restored) == sums, 'Restored tables or key mode differ')
    restored_config = work/'restored.ini'
    restored_config.write_text(config.read_text().replace(str(source.sock), str(restored.sock)))
    check(migrate('status', restored_config)['pending'] == [] and checksums(restored) == sums, 'Restored migration status pending or not read-only')
    check(restored.php('state', json.dumps(ids)) == state, 'Releases, pending checks or what each user gets differ after the restore')

    # 10. Schema: updated and restored installation, both already at the current catalog (applying it again changes
    #     nothing), and a fresh installation agree.
    shutil.rmtree(catalog)
    shutil.copytree(ROOT/'install/config/migrations', catalog)
    for server_config in [config, restored_config]:
        migrate('apply', server_config)
        check(migrate('status', server_config)['pending'] == [], 'Pending after taking the installation on to the current catalog')
    tables = complete(source)
    source.sql('CREATE DATABASE fresh_test CHARACTER SET utf8mb4', None)
    source.load((ROOT/'install/config/structure.sql').read_bytes(), 'fresh_test')
    updated = schema(source)
    check(updated == schema(restored) and updated == schema(source, 'fresh_test'), 'Updated, restored and fresh schema differ')

    # 11. Isolated restart of the copy: no provider is ever opened. Without the key the company pauses and its checks wait;
    #     with enabled = 0 the worker stops and drops them, so they are never sent later either.
    copy.unlink()
    run = restored.php('restart', json.dumps(ids))
    pending = {str(item): value for item, value in state['jobs'].items() if item != foreign}
    check(run['opened'] == 0 and run['result']['calls'] == 0 and run['result']['blocked'] == {'1': 'key'} and {item: value for item, value in run['jobs'].items() if item != foreign} == pending
          and run['jobs'][foreign] == 'discarded/auto/1', 'Restart without the key: ' + json.dumps(run))
    shutil.copy2(key, copy)
    (restored.work/'configs/mail.ini').write_text('[ai]\nenabled = 0\n')
    run = restored.php('restart', json.dumps(ids))
    check(run['opened'] == 0 and run['result']['calls'] == 0 and run['result']['stopped'] == 'disabled' and run['stop'] == 'operator'
          and all(value.startswith('discarded/') for value in run['jobs'].values()) and run['modes'] == state['modes'], 'Restart with enabled = 0: ' + json.dumps(run))

    # 12. The copy is separate: the source keeps its releases and pending checks.
    check(complete(source) == tables and source.php('state', json.dumps(ids)) == state, 'A change in the restored copy reached the source')
    print(f'PASS: {checks} checks: 1.2.0/018 with AI hints in use updated over 019/020 (plan, terminal run, history), modes and checks kept, first own access separately, '
          'personal release and pending checks backed up and restored with the installation key, same schema as a fresh installation, no provider opened on the isolated restart')
finally:
    for server in [restored, source]:
        if server:
            server.stop()
