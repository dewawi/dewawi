"""Patch releases without SQL on the disposable M2G fixture: a code label above the last published catalog needs no
database update, no maintenance, no DDL right and no new operator; a direct upgrade from the previous release still
runs the registered transition once; a fresh installation of the patch registers the matching release snapshot."""
import hashlib
import itertools
import json
import re
import subprocess


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    get, post, evidence, technical, cli_args, configure, designate, token = [h[k] for k in ['get', 'post', 'evidence', 'technical', 'cli_args', 'configure', 'designate', 'token']]
    start = c['checks']
    # The published chain ends at the newest release snapshot. A patch package of that release carries exactly this
    # catalog and the release's installation sources; transitions after it belong to the next development version.
    registry = json.loads((c['ROOT']/'install/config/migrations/registry.json').read_text())
    # A release without SQL changes has its own snapshot over the catalog of the release before it: the database migration
    # level stays the end of the last released transition.
    newest = max((json.loads(p.read_text()) for p in (c['ROOT']/'tools/migrations/snapshots').glob('*.json')), key=lambda s: tuple(map(int, s['version'].split('.'))))
    released = newest['version']
    ends = list(itertools.accumulate(len(t['migrations']) for t in registry['transitions']))
    published = registry['transitions'][:ends.index(len(newest['migrations'])) + 1]
    level = published[-1]['to']
    development = registry['transitions'][len(published):]
    previous = published[-1]['from']
    major, minor, patch = map(int, released.split('.'))
    first, second = '%d.%d.%d' % (major, minor, patch + 1), '%d.%d.%d' % (major, minor, patch + 2)
    label = source/'configs/version.php'; original = label.read_bytes()
    # The installation sources belong to every release package; the fixture copies only the migration catalog. Until its
    # tag exists, the release under test is the tree itself.
    tagged = subprocess.run(['git', 'rev-parse', '--verify', '-q', released + '^{commit}'], cwd=c['ROOT'], capture_output=True).returncode == 0
    release_sources = {name: subprocess.run(['git', 'show', (released if tagged else 'HEAD') + ':install/config/' + name], cwd=c['ROOT'], check=True, capture_output=True).stdout for name in ['structure.sql', 'data.sql']}
    for name, content in release_sources.items(): (source/'install/config'/name).write_bytes(content)
    # Without development transitions the sources of the tree under test are those of the release.
    if not development:
        check(all((c['ROOT']/'install/config'/name).read_bytes() == content for name, content in release_sources.items()), 'Installation sources changed without a transition after ' + released)

    def catalog():
        c['catalog'](None)
        folder = source/'install/config/migrations'
        # Only registered files count; the folders stay for the shared catalog restore of the other suites.
        for transition in development:
            for entry in (folder/(transition['from'] + '-' + transition['to'])).glob('*.sql'): entry.unlink()
        (folder/'registry.json').write_text(json.dumps({'transitions': published}, indent=4) + '\n')
    prepare_form = re.compile(r'action="[^"]*/prepare"')

    def code(version):
        label.write_text("<?php\n\nreturn '" + version + "';\n")

    def head(body):
        return re.search(r'data-update-head="([a-z_]+)"', body)[1]

    def shows(body, version, level, locale='de'):
        names = ('Veröffentlichte Anwendungsversion', 'Migrationsstand der Datenbank') if locale == 'de' else ('Released application version', 'Database migration level')
        return names[0] + '</dt><dd>' + version + '</dd>' in body and names[1] + '</dt><dd>' + level + '</dd>' in body

    def state():
        return sql('SELECT id, payload FROM dewawi_system_update ORDER BY id', c['database']), sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id', c['database'])

    def installer(name, root):
        # The release installer's own registration (install/helper.php), as after its import step.
        result = subprocess.run(['php', '-d', 'mysqli.default_socket=' + str(work/'mysql.sock'), '-r', 'require $argv[1]; echo installerRegisterSnapshot("localhost", "root", "", $argv[2]);', '--', str(root/'install/helper.php'), name],
                                capture_output=True, text=True)
        check(result.returncode == 0, 'Installer registration failed: ' + result.stdout[-2000:] + result.stderr[-2000:])
        return result.stdout

    def install(name, structure, data, root, fixture_operator):
        catalog()
        sql('SET GLOBAL read_only=0; CREATE DATABASE ' + name + ' CHARACTER SET utf8mb4')
        sql(structure, name); sql(data, name)
        snapshot = installer(name, root)
        operators = sql("SELECT GROUP_CONCAT(id) FROM user WHERE systemoperator = 1", name) if sql("SHOW COLUMNS FROM user LIKE 'systemoperator'", name) else None
        columns = '(id,password,clientid,admin,activated,deleted' + (',systemoperator' if operators is not None else '') + ')'
        sql("INSERT INTO user " + columns + " VALUES (42,'fixture',7,1,1,0" + (',' + ('1' if fixture_operator else '0') if operators is not None else '') + ")", name)
        sql('CREATE TABLE tenant_fixture (id int PRIMARY KEY, balance int); INSERT INTO tenant_fixture VALUES (7,100),(8,200)', name)
        sql('GRANT ALL ON ' + name + '.* TO dbupdates@localhost')
        c['database'] = name
        configure(); c['browser'] = c['client']()
        return snapshot, operators

    try:
        # 1. The previous release, installed by its own installer, updated directly by the code of a later patch release:
        # the registered transition runs once, in order. A transition with 038 waits for the operator designation of its
        # first run; a later one keeps the operator of the installation, who approves it, in the browser where eligible.
        older = work/'patch-older'; older.mkdir()
        archive = subprocess.run(['git', 'archive', previous, 'install', 'tools', 'library'], cwd=c['ROOT'], check=True, capture_output=True).stdout
        subprocess.run(['tar', '-x', '-C', str(older)], input=archive, check=True)
        # 1.2.1 was tagged without its snapshot reference; its verified package carries the (immutable) reference.
        reference = older/'tools/migrations/snapshots'/(previous + '.json')
        if not reference.exists(): reference.write_bytes((c['ROOT']/'tools/migrations/snapshots'/(previous + '.json')).read_bytes())
        code(first)
        expected = [previous + '-' + level + '/' + m['file'] for m in published[-1]['migrations']]
        designation = any(m.endswith('-user-system-operator.sql') for m in expected)
        snapshot, operators = install('patch_older', (older/'install/config/structure.sql').read_text(), (older/'install/config/data.sql').read_text(), older, not designation)
        check(snapshot == 'snapshot/' + previous, 'Release installer of ' + previous + ' did not register its snapshot: ' + snapshot)
        body = get()
        pending = ('pending', str(len(expected)) + ' Datenbank-Updates ausstehend') if len(expected) > 1 else ('pending_one', '1 Datenbank-Update ausstehend')
        check(head(body) == pending[0] and pending[1] in body and shows(body, first, previous), 'Patch code over ' + previous + ' does not show the open transition')
        check('Unveröffentlicht (' not in body and 'Entwicklungsstand im installierten Code' not in body, 'Released transition marked as development state under a patch label')
        # The open update leaves the application running until its start (the notice before 038 came after 1.2.0).
        check(request('/ordinary-write')[0] == 200, 'The open update paused the application before its start')
        post('prepare'); data = evidence()
        check('<code>' + first + '</code>' in get(), 'Plan not bound to the installed code label')
        if designation:
            result = technical(data, operator=False)
            check('no operator of the installation is designated yet' in result.stdout, 'First run of 038 did not name the operator designation: ' + result.stdout)
            check(request('/ordinary-write')[0] == 503 and sql("SELECT JSON_VALUE(payload,'$.awaiting') FROM dewawi_system_update WHERE id='maintenance'", c['database']) == 'operator', 'Maintenance released without an operator')
            designate()
        elif json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id='job:" + data['job'] + "'", c['database']))['http']:
            post('run', data); h['assert_state']('completed')
        else:
            technical(data, operator=False)
        check(request('/ordinary-write')[0] == 200 and sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='maintenance'", c['database']) == '0', 'Update did not end its maintenance')
        if not designation:
            check(sql("SELECT GROUP_CONCAT(id ORDER BY id) FROM user WHERE systemoperator = 1", c['database']) == operators + ',42', 'Operators of the installation changed by the update')
        history = sql("SELECT migration_id, status FROM dewawi_schema_migration ORDER BY migration_id", c['database']).splitlines()
        check([line.split('\t')[0] for line in history if line.startswith(previous + '-')] == expected and all(line.endswith('\tcompleted') for line in history)
              and any(line.startswith('snapshot/' + previous + '\t') for line in history), 'Direct upgrade history incomplete or out of order: ' + str(history))
        body = get()
        check(head(body) == 'current' and shows(body, first, level) and not prepare_form.search(body) and 'updates-operator-notice' not in body, 'Completed direct upgrade not shown as current')
        before = state()
        replay = subprocess.run(cli_args(data), capture_output=True, text=True)
        check(replay.returncode != 0 and 'executed no migration' in replay.stderr and state()[1] == before[1], 'Repeated update command ran again or rewrote history: ' + replay.stderr)

        # 2. The next patch release without SQL on this installation: nothing to do, no maintenance, no designation.
        before = state()
        code(second)
        for locale in ['', '?locale=en_US']:
            body = get(locale)
            check(head(body) == 'current' and shows(body, second, level, 'en' if locale else 'de'), 'Patch without SQL not shown as current: ' + locale)
            check(not prepare_form.search(body) and 'updates-operator-notice' not in body and 'id="update-sql-' not in body and 'nreleased (' not in body and 'Unveröffentlicht (' not in body, 'Patch without SQL offers an update step: ' + locale)
        check(request('/ordinary-write')[0] == 200 and state() == before, 'Patch without SQL paused the application or wrote update state')
        status = subprocess.run(['php', str(source/'tools/migrate.php'), '--config=' + str(source/'configs/database.ini'), '--environment=production'], capture_output=True, text=True)
        check(status.returncode == 0 and json.loads(status.stdout)['pending'] == [] and state() == before, 'M1 runner sees pending work for a patch without SQL: ' + status.stdout + status.stderr)
        post('prepare', token())
        check(state() == before and request('/ordinary-write')[0] == 200, 'Preparing a patch without SQL created a request or maintenance')

        # 3. An application account without DDL rights runs and checks a patch without SQL; nothing asks for more rights.
        sql("CREATE USER dbpatch@localhost IDENTIFIED BY 'db-test'; GRANT SELECT, INSERT, UPDATE, DELETE ON " + c['database'] + ".* TO dbpatch@localhost")
        configure('dbpatch')
        body = get()
        check(head(body) == 'current' and 'Fehlende Rechte' not in body and 'fehlen Rechte' not in body and request('/ordinary-write')[0] == 200, 'Patch without SQL demands rights or fails without DDL rights')
        post('prepare', token())
        check(state() == before and 'Fehlende Rechte' not in get(), 'Preparation without SQL demanded rights or wrote state')
        configure()

        # 4. Maintenance of another reason stays when an operator exists; only the operator wait ends with the designation.
        sql("INSERT INTO dewawi_system_update (id, payload) VALUES ('maintenance', '{\"id\":\"" + 'a' * 32 + "\",\"since\":1}')", c['database'])
        check(request('/ordinary-write')[0] == 503 and get() and request('/ordinary-write')[0] == 503, 'Independent maintenance released by an existing operator or the update page')
        sql("UPDATE dewawi_system_update SET payload = '{\"id\":\"" + 'a' * 32 + "\",\"since\":1,\"awaiting\":\"operator\"}' WHERE id = 'maintenance'", c['database'])
        check(request('/ordinary-write')[0] == 200 and sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='maintenance'", c['database']) == '0', 'Operator wait not ended although an operator exists')

        # 5. A fresh installation of the patch release: its unchanged installation sources register the release snapshot
        # they match, the installing account is the operator, and nothing is pending or paused.
        code(first)
        sources = {name: hashlib.sha256(content).hexdigest() for name, content in release_sources.items()}
        matching = [json.loads(p.read_text())['id'] for p in sorted((source/'tools/migrations/snapshots').glob('*.json')) if json.loads(p.read_text()).get('sources') == sources]
        check('snapshot/' + released in matching, 'Installation sources of ' + released + ' do not match its release snapshot: ' + str(matching))
        snapshot, operators = install('patch_fresh', (source/'install/config/structure.sql').read_text(), (source/'install/config/data.sql').read_text(), source, True)
        check(snapshot == 'snapshot/' + released and operators == '1', 'Fresh patch installation: snapshot ' + snapshot + ', operators ' + str(operators))
        check(request('/ordinary-write')[0] == 200, 'Fresh patch installation paused')
        body = get()
        check(head(body) == 'current' and shows(body, first, level) and not prepare_form.search(body) and 'updates-operator-notice' not in body, 'Fresh patch installation not shown as current')
        check(sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE status <> 'completed' OR statement_number <> 0", c['database']) == '0'
              and sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'Fresh patch installation executed or recorded work')
    finally:
        label.write_bytes(original)
    print('PASS: ' + str(c['checks'] - start) + ' checks of patch labels without SQL above the last published catalog (' + previous + ' -> ' + first + ' -> ' + second + ', fresh ' + first
          + (', catalog up to ' + level + ' without ' + ', '.join(t['from'] + '-' + t['to'] for t in development) if development else '') + ')', flush=True)
