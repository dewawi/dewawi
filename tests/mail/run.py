"""Run inbox, IMAP and compose checks with a disposable MariaDB, synthetic loopback IMAP and SMTP servers (nothing is relayed), a loopback PHP fixture and headless Chromium only.

With --performance, only the synthetic worker measurement (tests/mail/performance.php) runs on the same fixture. With
--scale, only the scale measurement of the inbox (tests/mail/scale.php, 100,400 messages in one mailbox next to 80 small
ones) runs after the base fixture of inbox.php. With --timing, only the start view with its time limits runs (tests/mail/start.php after the base fixture of inbox.php, which
creates the tenant), then the browser flow of the inbox views with their load times (tests/mail/triage_flow.py). With DEWAWI_MAIL_TIMING=separate, which only tests/run.py sets, the full run leaves those limits to
tests/mail/timing.py, which tests/run.py then runs alone."""
from pathlib import Path
import hashlib
import json
import os
import secrets
import shutil
import signal
import subprocess
import tempfile
import sys
import time

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from imap_server import make_pki  # noqa: E402
from ports import reserve, serve  # noqa: E402

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
performance = '--performance' in sys.argv[1:]
timing = '--timing' in sys.argv[1:]
scale = '--scale' in sys.argv[1:]
work = Path(tempfile.mkdtemp(prefix='dewawi-mail-'))
server = web = imap = smtp = None
try:
    # The CLI runs from a mirror so its private storage is created below the disposable directory.
    for name in ['library', 'languages']:
        (work/name).symlink_to(root/name, target_is_directory=True)
    # The worker locates its installation from its own path, so it runs from a copy inside the mirror.
    (work/'application').mkdir()
    for entry in (root/'application').iterdir():
        if entry.name != 'cli':
            (work/'application'/entry.name).symlink_to(entry, target_is_directory=entry.is_dir())
    (work/'application/cli').mkdir()
    shutil.copy(root/'application/cli/mail-sync.php', work/'application/cli/mail-sync.php')
    shutil.copy(root/'application/cli/smtp-credentials.php', work/'application/cli/smtp-credentials.php')
    shutil.copy(root/'application/cli/mail-ai.php', work/'application/cli/mail-ai.php')
    shutil.copy(root/'application/cli/mail-maintenance.php', work/'application/cli/mail-maintenance.php')
    (work/'files').mkdir()
    (work/'configs').mkdir()
    (work/'tools').mkdir()
    shutil.copy(root/'tools/mail-import.php', work/'tools/mail-import.php')
    # The SMTP tool binds conversions to the update maintenance of this mirror installation.
    for name in ['tools/updates', 'tools/migrations', 'install']:
        (work/name).symlink_to(root/name, target_is_directory=True)
    subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    # A temporary directory of this run's own: a MariaDB server removes the temporary files in its tmpdir when it starts.
    (work/'dbtmp').mkdir()
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--socket='+str(work/'mysql.sock'), '--skip-networking', '--tmpdir='+str(work/'dbtmp'), '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot']
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work/'server.log').read_text())
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(.1)
    print('Isolated server: ' + subprocess.check_output(client + ['-N', '-e', 'SELECT VERSION()'], text=True).strip(), flush=True)
    subprocess.run(client + ['-e', 'CREATE DATABASE mail_test'], check=True)
    # Fresh installation schema, exactly as the installer imports it.
    subprocess.run(client + ['mail_test'], stdin=(root/'install/config/structure.sql').open('rb'), check=True)
    # Every port stays reserved until the run ends, so a parallel run cannot take it before its server listens (VM-118).
    held = []
    def free_port():
        held.append(reserve())
        return held[-1].getsockname()[1]
    port = free_port()
    # Synthetic IMAP endpoints; the operator file allows loopback and these ports only for this fixture.
    make_pki(work/'pki')
    listeners = {'main': ('tls', 'valid'), 'starttls': ('starttls', 'valid'), 'plain': ('plain', 'valid'), 'wrongname': ('tls', 'wrongname'), 'expired': ('tls', 'expired'), 'attacker': ('tls', 'valid'), 'thunderbird': ('tls', 'valid')}
    ports = {name: free_port() for name in [*listeners, 'closed']}
    accounts = {name: {'user': f'{name}@mail.test', 'password': 'Pä ss"{w}\\ ' + secrets.token_hex(8) + ' 🔑'} for name in ['client', 'owner', 'shared', 'reconcile', 'incremental', 'tenant', 'bulk', 'huge', 'many', 'imapflags', 'personal', 'teamflags', 'tenantflags', 'largeflags', 'folders', 'teamfolders', 'proof', 'proofother', 'bigfolders', 'work', 'workbig', 'workpersonal', 'compose', 'composecopy', 'composeother', 'ai', 'aiother', 'aipersonal', 'aipersonalother', 'move', 'moveshared', 'moveother', 'moveflow', 'moveflowshared', 'groupflow', 'groupflowshared', 'trip', 'delown', 'delteam', 'delforeign'] + (['large', 'perffolders'] + [f'perf{i}' for i in range(50)] if performance else [])}
    # The longest storable mailbox password (DEEC_Mail_Credentials::MAX_PASSWORD bytes), multibyte.
    pad = 725 - len(accounts['reconcile']['password'].encode())
    accounts['reconcile']['password'] += 'ü' * (pad // 2) + 'x' * (pad % 2)
    marker = 'SMTP-' + secrets.token_hex(8)
    sha = lambda value: hashlib.sha256(value.encode()).hexdigest()
    (work/'imap.json').write_text(json.dumps({'control': free_port(), 'pki': str(work/'pki'), 'ready': str(work/'imap.ready'), 'marker_sha256': sha(marker),
        'listeners': {name: {'port': ports[name], 'mode': mode, 'cert': cert, 'audit': name != 'thunderbird'} for name, (mode, cert) in listeners.items()},
        'accounts': {a['user']: {'password_sha256': sha(a['password']), 'mailbox': name} for name, a in accounts.items()} | {f'smtp-{name}@mail.test': {'password_sha256': sha(marker), 'mailbox': name} for name in accounts}}))
    control = json.loads((work/'imap.json').read_text())['control']
    (work/'imap-fixture.json').write_text(json.dumps({'ports': ports, 'control': control, 'accounts': accounts, 'marker': marker}))
    (work/'configs/database.ini').write_text(f'[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.unix_socket = "{work}/mysql.sock"\n'
        'resources.db.params.username = root\nresources.db.params.password = ""\nresources.db.params.dbname = mail_test\nresources.db.params.charset = utf8\n')
    # Synthetic SMTP submission (implicit TLS) for the compose checks: accounts of a shared mailbox, of the tenant and of
    # further personal senders; two more ports present a certificate for another name and an expired one.
    smtp_port = free_port()
    smtp_listeners = {'wrongname': free_port(), 'expired': free_port()}
    smtp_accounts = {name: {'user': f'{name}@mail.test', 'password': 'Sm tp"' + secrets.token_hex(8) + ' 🔑'} for name in ['team', 'tenant', 'second', 'sendera', 'senderb', 'senderc', 'senderd', 'profile', 'documents']}
    (work/'smtp.json').write_text(json.dumps({'control': free_port(), 'port': smtp_port, 'listeners': smtp_listeners, 'pki': str(work/'pki'), 'ready': str(work/'smtp.ready'),
        'accounts': {a['user']: sha(a['password']) for a in smtp_accounts.values()}}))
    (work/'smtp-fixture.json').write_text(json.dumps({'port': smtp_port, 'listeners': smtp_listeners, 'control': json.loads((work/'smtp.json').read_text())['control'], 'accounts': smtp_accounts}))
    (work/'configs/mail.ini').write_text('[network]\nallow[] = 127.0.0.0/8\n' + ''.join(f'ports[] = {p}\n' for p in ports.values()) + ''.join(f'smtpports[] = {p}\n' for p in [smtp_port, *smtp_listeners.values()])
        + f'[tls]\ncafile = {work}/pki/ca.pem\n[trust]\nmap[] = "smtp.provider.test = imap.provider.test:{ports["main"]}:tls"\n'
        # The operator release of AI hints of earlier versions: without effect, a tenant needs its own access (set up by the
        # checks that need one). Every mailbox stays off unless a check turns it on.
        + '[ai]\nenabled = 1\nclients[] = 1\n')
    imap = subprocess.Popen([sys.executable, '-I', str(root/'tests/mail/imap_server.py'), str(work/'imap.json')])
    for _ in range(100):
        if (work/'imap.ready').exists() or imap.poll() is not None:
            break
        time.sleep(.05)
    if not (work/'imap.ready').exists():
        raise RuntimeError('Synthetic IMAP server did not start')
    smtp = subprocess.Popen([sys.executable, '-I', str(root/'tests/mail/smtp_server.py'), str(work/'smtp.json')])
    for _ in range(100):
        if (work/'smtp.ready').exists() or smtp.poll() is not None:
            break
        time.sleep(.05)
    if not (work/'smtp.ready').exists():
        raise RuntimeError('Synthetic SMTP server did not start')
    address = f'http://127.0.0.1:{port}'
    env = dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address)
    if performance:
        raise SystemExit(subprocess.run(['php', str(root/'tests/mail/performance.php')], env=env).returncode)
    if scale:
        subprocess.run(['php', str(root/'tests/mail/inbox.php')], check=True, env=env)
        raise SystemExit(subprocess.run(['php', str(root/'tests/mail/scale.php')], env=env).returncode)
    if timing:
        env.pop('DEWAWI_MAIL_TIMING', None)
        subprocess.run(['php', str(root/'tests/mail/inbox.php')], check=True, env=env)
        started = subprocess.run(['php', str(root/'tests/mail/start.php')], env=env).returncode
        # The load times of the views in the browser (E3), with the same limit, over the web server of the browser flows.
        with (work/'http.log').open('w') as log:
            web = serve(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], port, env=env, stdout=log, stderr=log)
            raise SystemExit(started or subprocess.run(['python3', '-B', str(root/'tests/mail/triage_flow.py'), str(work), address], env=env).returncode)
    subprocess.run(['php', str(root/'tests/mail/inbox.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/imap.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/sync.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/mailbox.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/search.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/smtp.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/flags.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/folders.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/work.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/members.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/backfill.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/links.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/compose.php')], check=True, env=env)
    # The copy in Sent against a provider that stores its own copies, counted over a second reading connection.
    subprocess.run(['php', str(root/'tests/mail/sentcopy.php')], check=True, env=env)
    # AI hints with an in-process stand-in for the model, then the real transport and CLI against a local stub of the API
    # in a network namespace of its own (no route to any other host).
    subprocess.run(['php', str(root/'tests/mail/ai.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/ai_personal.php')], check=True, env=env)
    # Inbox triage: what is open, tidy-up groups, reviews and marks (E4.2).
    subprocess.run(['php', str(root/'tests/mail/triage.php')], check=True, env=env)
    # Moving messages on the mail server: rights, lists, server effect, move back and failures (E4.3).
    subprocess.run(['php', str(root/'tests/mail/move.php')], check=True, env=env)
    # Messages another program marked for deletion on the server: read-only detection, hiding, undelete, no move (M-02d-3a).
    subprocess.run(['php', str(root/'tests/mail/deleted.php')], check=True, env=env)
    # Open matters decided by people, deadlines and follow-ups.
    subprocess.run(['php', str(root/'tests/mail/follow.php')], check=True, env=env)
    # The start view: first matters and counts per rank for 400 new mails on 20,000 existing ones.
    subprocess.run(['php', str(root/'tests/mail/start.php')], check=True, env=env)
    # The overview of a conversation from stored hints and answers.
    subprocess.run(['php', str(root/'tests/mail/overview.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/suggest.php')], check=True, env=env)
    # What a stored result leads to for the counter-cases of the review: rank, decisions, preparation and its calls.
    subprocess.run(['php', str(root/'tests/mail/actions.php')], check=True, env=env)
    # Attachments read locally and the tenant's company knowledge for suggestions (acceptance case K40).
    subprocess.run(['php', str(root/'tests/mail/text.php')], check=True, env=env)
    subprocess.run(['php', str(root/'tests/mail/knowledge.php')], check=True, env=env)
    # The evaluation of transfers before the stricter credentials check (ZS-11), with its read-only tool.
    subprocess.run(['php', str(root/'tests/mail/secret_candidates.php')], check=True, env=env)
    # The trial data without a mail server or paid AI (tests/mail/demo.php): guards, account, data, no connection, removal.
    subprocess.run(['php', str(root/'tests/mail/demo_check.php')], check=True, env=env)
    # The central documents: folder rules, inheritance, confirmed widening, versions and duplicates.
    subprocess.run(['php', str(root/'tests/mail/documents_rights.php')], check=True, env=env)
    # The protected library of the documents: protection check, reading order, move in steps, way back, CLI.
    subprocess.run(['php', str(root/'tests/mail/documents_storage.php')], check=True, env=env)
    # Documents of records: library documents used at a record, own files of the record, rights, versions, tenants.
    subprocess.run(['php', str(root/'tests/mail/record_documents.php')], check=True, env=env)
    # The worker under load: 5,000 queued checks, new arrivals and suggestions of two tenants at the same time.
    subprocess.run(['php', str(root/'tests/mail/queue.php')], check=True, env=env)
    # AI checks of chosen messages: failure reasons, checks of existing messages by date, selection and repetition.
    subprocess.run(['php', str(root/'tests/mail/ai_select.php')], check=True, env=env)
    subprocess.run([sys.executable, '-B', str(root/'tests/mail/ai_api.py'), str(work)], check=True, env=env)
    # Personal sending over port 465 (implicit TLS, certificate checked) in a network namespace of its own.
    subprocess.run([sys.executable, '-B', str(root/'tests/mail/port465.py'), str(work)], check=True, env=env)
    # The statistics of hints and suggestions: per message as on the message page, rights, tenants. After ai_api.py, which
    # clears the AI results of every tenant, so that its data stays for tests/mail/ai_statistics_flow.py.
    subprocess.run(['php', str(root/'tests/mail/ai_statistics.php')], check=True, env=env)
    with (work/'http.log').open('w') as log:
        web = serve(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], port, env=env, stdout=log, stderr=log)
        result = subprocess.run(['python3', str(root/'tests/mail/workflow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/mailbox_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/inbox_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/folder_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/work_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/context_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/links_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', str(root/'tests/mail/compose_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/compose_offline.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_personal_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/triage_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/follow_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/decide_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/next_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/page_decide_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/elsewhere_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/answer_next_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/first_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/undecided_http.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/start_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/suggest_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_statistics_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/actions_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/knowledge_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/documents_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/documents_import.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/documents_storage_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/record_documents_flow.py'), str(work), address])
        # A received attachment filed with an assigned record (RecordDocuments upload) from the message.
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/file_flow.py'), str(work), address])
        # Documents in the editor and in proposals once the library is protected (a passed protection check): their files lie
        # in files/library and are checked there; the stages before use the older place.
        if not result.returncode:
            result = subprocess.run(['php', '-r', f"require {str(root/'tests/mail/bootstrap.php')!r}; $p = DEEC_Storage::probe(); exit(DEEC_Storage::judge($p['token'], array_fill(0, count($p['paths']), '')) === 'protected' ? 0 : 1);"], env=env)
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/compose_documents.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/suggest_documents.py'), str(work), address])
        if not result.returncode:
            (work/'files/library/protection.json').unlink()
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/move_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/groups_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_select_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_select_page.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/trip_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/delivery_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_now_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_now_fault.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_skipped.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/suggest_parallel.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/suggest_revise.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_reserve.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/ai_load.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/state_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/expand_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/reply_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/prepare_flow.py'), str(work), address])
        if not result.returncode:
            result = subprocess.run(['python3', '-B', str(root/'tests/mail/answers_flow.py'), str(work), address])
        if result.returncode:
            print('\n'.join(line for line in (work/'http.log').read_text().splitlines() if not any(noise in line for noise in ['Accepted', 'Closing'])))
            raise SystemExit(result.returncode)
    # The tool of the paid real check with a stand-in (docs/mail-quality.md, Real check). Last on the fixture database: it
    # adds a tenant of its own that no earlier check counts.
    subprocess.run(['php', str(root/'tests/mail/quality_real.php')], check=True, env=env)
    # Checks with their own disposable servers: the real application pages (Apache, Chromium) and the upgrade, backup and
    # restore of a filled installation, and the AI hints across the update 018 -> 019/020, backup and restore.
    subprocess.run(['python3', '-B', str(root/'tests/mail/erp_app_http.py')], check=True)
    subprocess.run(['python3', '-B', str(root/'tests/mail/links_restore.py')], check=True)
    subprocess.run(['python3', '-B', str(root/'tests/mail/ai_migration.py')], check=True)
    # Not a pass of its own: evidence naming only this run must not miss that the time limits run elsewhere.
    if os.environ.get('DEWAWI_MAIL_TIMING') == 'separate':
        print('timing not checked here: run tests/mail/timing.py')
finally:
    for service in [web, smtp, imap, server]:
        if service:
            service.terminate()
            service.wait(timeout=20)
    if os.environ.get('DEWAWI_MAIL_KEEP'):
        print('Kept fixture: ' + str(work))
    else:
        shutil.rmtree(work)
