#!/usr/bin/env python3
"""Message assignments with filled data across upgrade, backup and restore (A16); disposable MariaDB servers only.

A release 1.1.9 installation (its structure, data and registered snapshot) gets old sending history, mailboxes,
memberships and messages, then the M1 runner applies the pending migrations of 1.2.0 (001-020 and later). Status checks stay
read-only and nothing is assigned automatically. Confirmed shared and personal assignments and a logged correction
follow through the regular services. The database is backed up with the documented mariadb-dump call
(TECHNICAL_MODERNIZATION.md, tests/install/backup-restore.py) and restored into a second, separate server, where
messages, assignments, their log, sending history, migration history, schema and the effective rights of owner,
reader, user without mailbox, administrator and the foreign tenant must match the source; the schema also matches a
fresh installation."""
from pathlib import Path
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
    """One isolated MariaDB below a work directory that tests/mail/bootstrap.php accepts."""

    def __init__(self):
        self.work = Path(tempfile.mkdtemp(prefix='dewawi-mail-', dir='/tmp'))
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
        result = subprocess.run(['php', str(ROOT/'tests/mail/links_restore.php')] + list(args), env=dict(os.environ, DEWAWI_MAIL_TEST=str(self.work)), capture_output=True, text=True)
        check(result.returncode == 0, 'PHP step failed: ' + ' '.join(args[:1]) + '\n' + result.stdout + result.stderr)
        return json.loads(result.stdout)

    def stop(self):
        self.process.terminate()
        self.process.wait(timeout=30)
        shutil.rmtree(self.work)


def git_show(path, revision='1.1.9'):
    return subprocess.run(['git', 'show', f'{revision}:{path}'], cwd=ROOT, check=True, capture_output=True).stdout


# Contents that must survive: original columns of the release tables, everything of the new tables.
def contents(server):
    queries = {
        'mailmessage': 'SELECT id, clientid, mailboxid, sourcekey, folder, fromaddress, subject, receivedutc, bodytext, rawpath, rawsha256, created FROM mailmessage ORDER BY id',
        'emailmessage': 'SELECT * FROM emailmessage ORDER BY id',
        'mailboxuser': 'SELECT clientid, mailboxid, userid, created, createdby FROM mailboxuser ORDER BY clientid, mailboxid, userid',
        'mailbox': 'SELECT id, clientid, name, address, created, deleted FROM mailbox ORDER BY id',
        'quote': 'SELECT id, quoteid, contactid, title, state, total, modified, deleted FROM quote ORDER BY id',
        'contact': 'SELECT id, contactid, name1, modified FROM contact ORDER BY id',
        'contactperson': 'SELECT id, parentid, firstname, lastname, modified FROM contactperson ORDER BY id',
        'permission': 'SELECT userid, clientid, contacts, sales FROM permission ORDER BY userid',
    }
    return {name: server.sql(query) for name, query in queries.items()}


def complete(server, tables=('mailmessage', 'mailmessagelink', 'mailmessagelinklog', 'emailmessage', 'mailbox', 'mailboxuser', 'mailboxlog', 'dewawi_schema_migration', 'permission', 'user', 'quote', 'contact', 'contactperson', 'maildraft', 'mailsend', 'mailsendlink')):
    return {table: server.sql(f'SELECT * FROM `{table}` ORDER BY 1, 2, 3') for table in tables}


def checksums(server):
    tables = server.sql("SELECT GROUP_CONCAT(CONCAT('`', TABLE_NAME, '`') ORDER BY TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mail_test' AND TABLE_TYPE = 'BASE TABLE'")
    return server.sql('CHECKSUM TABLE ' + tables + ' EXTENDED')


def schema(server, database='mail_test'):
    code = ('set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});'
            'require $argv[1]."/tools/migrations/Migrator.php";$db=Zend_Db::factory("Pdo_Mysql",["host"=>"localhost","unix_socket"=>$argv[2],"username"=>"root","password"=>"","dbname"=>$argv[3],"charset"=>"utf8mb4"]);'
            'echo json_encode(DewawiSqlMigrator::schema($db));')
    return json.loads(subprocess.run(['php', '-r', code, '--', str(ROOT), str(server.sock), database], check=True, capture_output=True, text=True).stdout)


source = restored = None
try:
    source = Server()
    work = source.work
    # 1. Release installation 1.1.9 as its installer leaves it: structure, data and the verified snapshot entry.
    source.sql('CREATE DATABASE mail_test CHARACTER SET utf8mb4', None)
    source.load(git_show('install/config/structure.sql'))
    source.load(git_show('install/config/data.sql'))
    release = work/'release'
    release.mkdir()
    archive = subprocess.run(['git', 'archive', '1.1.9', 'install', 'tools', 'library'], cwd=ROOT, check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(release)], input=archive, check=True)
    snapshot = subprocess.run(['php', '-d', 'mysqli.default_socket='+str(source.sock), '-r', 'require $argv[1]; echo installerRegisterSnapshot("localhost", "root", "", "mail_test");', '--', str(release/'install/helper.php')],
                              check=True, capture_output=True, text=True).stdout
    check(snapshot == 'snapshot/1.1.9', 'Release installation did not register its snapshot: ' + snapshot)

    # 2. Filled release data: sending history, mailboxes, memberships and messages of two tenants.
    ids = source.php('old')
    before = contents(source)

    # 3. The M1 runner of the current sources from a mirror (no installation config next to it), as an operator runs it.
    mirror = work/'mirror'
    (mirror/'install/config').mkdir(parents=True)
    shutil.copytree(ROOT/'tools/migrations', mirror/'tools/migrations', ignore=shutil.ignore_patterns('__pycache__'))
    shutil.copy(ROOT/'tools/migrate.php', mirror/'tools/migrate.php')
    shutil.copytree(ROOT/'install/config/migrations', mirror/'install/config/migrations')
    (mirror/'library').symlink_to(ROOT/'library', target_is_directory=True)
    for name in ['helper.php', 'SqlSplitter.php']:
        (mirror/'install'/name).symlink_to(ROOT/'install'/name)
    config = work/'database.ini'
    config.write_text(f'[test]\nresources.db.adapter = pdo_mysql\nresources.db.params.unix_socket = {source.sock}\nresources.db.params.username = root\nresources.db.params.password = ""\nresources.db.params.dbname = mail_test\n')

    def migrate(command, server_config=config):
        result = subprocess.run(['php', str(mirror/'tools/migrate.php'), '--config='+str(server_config), '--environment=test', '--command='+command], capture_output=True, text=True)
        check(result.returncode == 0, f'Migration {command} failed: {result.stdout}{result.stderr}')
        return json.loads(result.stdout)

    registry = json.loads((ROOT/'install/config/migrations/registry.json').read_text())
    # Everything after the release: 1.1.9 -> 1.2.0 and any later transition of the catalog (e.g. 1.2.0 -> 1.2.1 in development).
    later = [transition['from'] + '-' + transition['to'] + '/' for transition in registry['transitions'][1:]]
    expected = [prefix + entry['file'] for prefix, transition in zip(later, registry['transitions'][1:]) for entry in transition['migrations']]
    check(expected[19] == '1.1.9-1.2.0/020-mail-ai-bulk.sql' and len(expected) >= 20, 'Catalog does not contain 1.2.0/001-020')
    status = migrate('status')
    check([item['id'] if isinstance(item, dict) else item for item in status['pending']] == expected, 'Pending migrations of the release installation: ' + json.dumps(status)[:800])
    applied = migrate('apply')
    for _ in range(2):
        unchanged = checksums(source)
        status = migrate('status')
        check(status['pending'] == [] and checksums(source) == unchanged, 'Status after the upgrade is not read-only or still pending: ' + json.dumps(status)[:800])
    history = source.sql("SELECT migration_id, status FROM dewawi_schema_migration ORDER BY migration_id").splitlines()
    check([line for line in history if line.startswith(tuple(later))] == [item + '\tcompleted' for item in expected] and all(line.endswith('\tcompleted') for line in history)
          and any(line.startswith('snapshot/1.1.9\t') for line in history), 'Migration history after the upgrade: ' + str(history))

    # 4. The upgrade keeps every old row and assigns nothing; existing memberships stay read only.
    check(contents(source) == before, 'Upgrade changed old messages, sending history, memberships or records')
    check(source.sql('SELECT COUNT(*) FROM mailmessagelink') == '0' and source.sql('SELECT COUNT(*) FROM mailmessagelinklog') == '0', 'Upgrade created assignments')
    check(source.sql('SELECT GROUP_CONCAT(canwork) FROM mailboxuser') == '0,0,0', 'Upgrade granted the work right to existing members')
    # E4.3: nobody may move messages on the server, no move is requested.
    check(source.sql('SELECT GROUP_CONCAT(canmove) FROM mailboxuser') == '0,0,0' and source.sql('SELECT (SELECT COUNT(*) FROM mailmove) + (SELECT COUNT(*) FROM mailmoveitem)') == '0',
          'Upgrade granted the move permission or requested moves')
    # E3: no member may send, no mailbox has a sender or a copy in Sent, no draft, attempt or copy job exists.
    check(source.sql('SELECT GROUP_CONCAT(cansend) FROM mailboxuser') == '0,0,0' and source.sql('SELECT COUNT(*) FROM mailbox WHERE sendmode IS NOT NULL OR sentcopy <> 0 OR smtpcredential IS NOT NULL') == '0'
          and source.sql('SELECT (SELECT COUNT(*) FROM maildraft) + (SELECT COUNT(*) FROM maildraftfile) + (SELECT COUNT(*) FROM mailsend) + (SELECT COUNT(*) FROM mailsendlink)') == '0', 'Upgrade granted sending or created jobs')
    # E4.1/E4.1a: every mailbox keeps its AI hints off; no check is queued or counted and no tenant gets an own AI access.
    check(source.sql("SELECT COUNT(*) FROM mailbox WHERE aimode <> 'off'") == '0' and source.sql('SELECT (SELECT COUNT(*) FROM mailai) + (SELECT COUNT(*) FROM mailaiusage)'
          ' + (SELECT COUNT(*) FROM mailaiaccess) + (SELECT COUNT(*) FROM mailaiaccesslog) + (SELECT COUNT(*) FROM mailaibulk)'
          ' + (SELECT COUNT(*) FROM mailguideline) + (SELECT COUNT(*) FROM mailsuggest)') == '0', 'Upgrade switched AI hints on, queued checks or created an AI access')

    # 5. Confirmed assignments through the services, a logged correction and refusals that change nothing.
    changes = source.php('links', json.dumps(ids))
    ids['personal'] = changes['personal']
    refused = changes['refused']
    check(refused['reader'] == 'MAIL_LINK_DENIED/403' and refused['foreign_message'] == 'MAIL_NOT_FOUND/404' and refused['other_tenant_message'] == 'MAIL_NOT_FOUND/404'
          and refused['foreign_target'] == 'MAIL_NOT_FOUND/404', 'Refusals: ' + json.dumps(refused))
    links = source.sql('SELECT mailmessageid, targettype, targetid, targetclientid, createdby FROM mailmessagelink ORDER BY mailmessageid, targettype').splitlines()
    check(links == [f"{ids['request']}\tcontactperson\t3011\t1\t2001", f"{ids['request']}\tquote\t4001\t1\t2001", f"{ids['extra']}\tquote\t4001\t1\t2001", f"{ids['personal']}\tquote\t4001\t1\t2001"], 'Stored assignments: ' + str(links))
    log = source.sql('SELECT mailmessageid, action, targettype, targetid, actor FROM mailmessagelinklog ORDER BY id').splitlines()
    check(len(log) == 6 and log[-1] == f"{ids['extra']}\tunlinked\tcontact\t3001\t2001", 'Assignment log: ' + str(log))
    check(source.sql('SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = 1 AND userid = 2001') == '1', 'Granted work right not logged')
    rights = source.php('rights', json.dumps(ids))
    request, extra, personal = str(ids['request']), str(ids['extra']), str(ids['personal'])
    sent = ['sent: Ihr Angebot 41123']
    check(rights['owner']['quote'] == ['mail: Privat: Angebot 41123', 'mail: Nachtrag Maße Kühlzelle', 'mail: Rückfrage zu Angebot 41123'] + sent, 'Owner at the quote: ' + json.dumps(rights['owner']))
    check(rights['reader']['quote'] == ['mail: Nachtrag Maße Kühlzelle', 'mail: Rückfrage zu Angebot 41123'] + sent and rights['reader']['messages'][personal] == 'MAIL_NOT_FOUND/404'
          and rights['reader']['messages'][request] == {'targets': ['contactperson:3011', 'quote:4001'], 'canlink': False}, 'Reader: ' + json.dumps(rights['reader']))
    check(rights['owner']['messages'][request] == {'targets': ['contactperson:3011', 'quote:4001'], 'canlink': True} and rights['owner']['messages'][extra]['targets'] == ['quote:4001'], 'Owner targets: ' + json.dumps(rights['owner']['messages']))
    check('mail: Rückfrage zu Angebot 41123' in rights['owner']['contact'] and 'sent: Ihre Anfrage' in rights['owner']['contact'] and 'mail: Nachtrag Maße Kühlzelle' in rights['owner']['contact'],
          'Owner at the contact: ' + json.dumps(rights['owner']['contact']))
    for role in ['no_mailbox', 'admin']:
        check(rights[role]['quote'] == sent and all(value == 'MAIL_NOT_FOUND/404' for value in rights[role]['messages'].values()), f'{role}: ' + json.dumps(rights[role]))
    check(rights['foreign']['quote'] == [] and rights['foreign']['contact'] == [] and all(value == 'MAIL_NOT_FOUND/404' for value in rights['foreign']['messages'].values()), 'Foreign tenant: ' + json.dumps(rights['foreign']))

    # 6. Backup with the documented call, restore into a second, separate server.
    state = complete(source)
    sums = checksums(source)
    dump = work/'backup/database.sql'
    BACKUP['create_database_backup'](source.client, 'mail_test', dump)
    check(dump.stat().st_mode & 0o777 == 0o600 and b'CREATE DATABASE' in dump.read_bytes()[:4000], 'Backup file missing, readable by others or without its database')
    restored = Server()
    subprocess.run(restored.command(), stdin=dump.open('rb'), check=True, capture_output=True)
    check(complete(restored) == state, 'Restored messages, assignments, log, sending, membership or migration history differ')
    check(checksums(restored) == sums, 'Restored table checksums differ')
    check(contents(restored) == contents(source), 'Restored release data differ')
    restored_config = work/'restored.ini'
    restored_config.write_text(config.read_text().replace(str(source.sock), str(restored.sock)))
    status = migrate('status', restored_config)
    check(status['pending'] == [] and checksums(restored) == sums, 'Restored migration status pending or not read-only: ' + json.dumps(status)[:800])
    check(restored.php('rights', json.dumps(ids)) == rights, 'Effective rights differ after the restore')

    # 7. Schema: upgraded, restored and fresh installation agree.
    source.sql('CREATE DATABASE fresh_test CHARACTER SET utf8mb4', None)
    source.load((ROOT/'install/config/structure.sql').read_bytes(), 'fresh_test')
    upgraded = schema(source)
    check(upgraded == schema(restored) and upgraded == schema(source, 'fresh_test'), 'Upgraded, restored and fresh schema differ')

    # 8. The copy is separate: a change there leaves the source untouched.
    restored.sql(f"DELETE FROM mailmessagelink WHERE mailmessageid = {ids['personal']}")
    check(complete(restored) != state and complete(source) == state, 'The comparison misses a change, or a change in the restored copy reached the source')
    print(f"PASS: {checks} checks: release 1.1.9 with data upgraded to 1.2.0 without assignments, send rights, AI checks or AI access, {len(links)} confirmed assignments and {len(log)} log entries "
          'backed up and restored separately with the same messages, sending and migration history, rights and schema')
finally:
    for server in [restored, source]:
        if server:
            server.stop()
