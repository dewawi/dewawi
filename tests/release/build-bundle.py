"""Checks tools/release/build-bundle.py against the published tags and refused release commits.

Usage: python3 -B tests/release/build-bundle.py

Needs the release tags in the repository. Refusals are tested in a temporary clone whose
commits change only the catalog, the snapshot reference or the installation sources.
"""
from pathlib import Path
import hashlib, json, shutil, subprocess, sys, tempfile

root = Path(__file__).resolve().parents[2]
tool = root/'tools/release/build-bundle.py'
PUBLISHED = {'1.1.9': ('1.1.8-1.1.9', '73b9a3c714e4da4362007c05dd5c1d3692d33ce4371b6c59f10ce9e009e6de5f'),
             '1.2.0': ('1.1.9-1.2.0', '07cddde5ad0fef8e0f4dc60c75c904c07456f4afbb77fb852e3fbfcaa4c67185'),
             '1.2.2': ('1.2.1-1.2.2', '080319440c7621bf1d6e97c787cfb18a6ae8fbe3a081febf89ffc2c2aa12d775')}
checks = 0


def check(condition, message):
    global checks
    if not condition:
        sys.exit('FAIL: ' + message)
    checks += 1


def build(script, commit, transition, output):
    return subprocess.run([sys.executable, '-I', str(script), commit, transition, str(output)], capture_output=True, text=True)


def git(repo, *args):
    return subprocess.run(['git', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', *args], cwd=repo, check=True, capture_output=True, text=True).stdout.strip()


work = Path(tempfile.mkdtemp(prefix='dewawi-bundle-test-'))
try:
    for tag, (transition, digest) in PUBLISHED.items():
        result = build(tool, tag, transition, work/tag)
        check(result.returncode == 0, f'{tag}: {result.stderr.strip()}')
        sql = (work/tag/f'update-{transition}.sql').read_bytes()
        check(hashlib.sha256(sql).hexdigest() == digest, f'{tag}: bundle differs from the published checksum')
        check((work/tag/f'update-{transition}.sql.sha256').read_text() == f'{digest}  update-{transition}.sql\n', f'{tag}: checksum file')
    result = build(tool, '1.2.2', '1.2.1-1.2.2', work/'1.2.2')
    check(result.returncode == 1 and 'exists' in result.stderr, 'an existing bundle is not overwritten')
    check(hashlib.sha256((work/'1.2.2/update-1.2.1-1.2.2.sql').read_bytes()).hexdigest() == PUBLISHED['1.2.2'][1], 'refusal keeps the existing bundle')
    for commit, transition, reason in [('1.2.1', '1.2.0-1.2.1', 'configs/version.php is 1.2.0, not 1.2.1'),
                                       ('1.2.2', '1.2.0-1.2.1', 'configs/version.php is 1.2.2, not 1.2.1')]:
        result = build(tool, commit, transition, work/'refused')
        check(result.returncode == 1 and reason in result.stderr, f'{commit} {transition}: {result.stderr.strip()}')
    check(not (work/'refused').exists(), 'a refused build writes nothing')
    check(build(tool, '1.2.2', 'latest', work/'usage').returncode == 1, 'an invalid transition name is refused')

    # Refused release commits, built on the tag 1.2.2 in a clone that runs the tool under test.
    clone = work/'clone'
    git(root, 'clone', '--quiet', '--shared', '--no-checkout', str(root), str(clone))
    git(clone, 'checkout', '--quiet', '--detach', '1.2.2')
    script = clone/'tools/release/build-bundle.py'
    script.write_bytes(tool.read_bytes())
    migrations = clone/'install/config/migrations'
    base = git(clone, 'rev-parse', 'HEAD')

    def commit_variant(change):
        git(clone, 'checkout', '--quiet', '--force', '--detach', base)
        script.write_bytes(tool.read_bytes())
        change()
        git(clone, 'add', '--all', '--', 'install', 'tools/migrations', 'configs')
        git(clone, 'commit', '--quiet', '-m', 'variant')
        return git(clone, 'rev-parse', 'HEAD')

    def add_migration(transition, file, extend):
        registry = json.loads((migrations/'registry.json').read_text())
        if extend:
            registry['transitions'][-1]['migrations'].append({'file': file, 'depends': []})
        else:
            registry['transitions'].append({'from': '1.2.2', 'to': '1.2.3', 'migrations': [{'file': file, 'depends': []}]})
        (migrations/'registry.json').write_text(json.dumps(registry, indent=4) + '\n')
        (migrations/transition).mkdir(exist_ok=True)
        (migrations/transition/file).write_text('CREATE TABLE `bundle_test` (`id` int NOT NULL) ENGINE=InnoDB;\n')

    variants = [
        ('later transition', lambda: add_migration('1.2.2-1.2.3', '001-bundle-test.sql', False), '1.2.1-1.2.2 is not the last transition'),
        ('uncovered migration', lambda: add_migration('1.2.1-1.2.2', '005-bundle-test.sql', True), 'does not cover the whole catalog'),
        ('changed sources', lambda: (clone/'install/config/structure.sql').open('a').write('-- changed\n'), 'does not match structure.sql/data.sql'),
        ('missing snapshot', lambda: (clone/'tools/migrations/snapshots/1.2.2.json').unlink(), 'snapshot reference 1.2.2.json is missing'),
        ('unregistered file', lambda: (migrations/'1.2.1-1.2.2/005-stray.sql').write_text('CREATE TABLE `stray` (`id` int) ENGINE=InnoDB;\n'), 'the migration catalog is invalid'),
    ]
    for label, change, reason in variants:
        result = build(script, commit_variant(change), '1.2.1-1.2.2', work/label)
        check(result.returncode == 1 and reason in result.stderr, f'{label}: {result.stderr.strip()}')
        check(not (work/label).exists(), f'{label}: nothing written')
    # The tool reads the commit, not the working tree of the clone.
    git(clone, 'checkout', '--quiet', '--force', '--detach', base)
    script.write_bytes(tool.read_bytes())
    (clone/'install/config/structure.sql').open('a').write('-- uncommitted\n')
    result = build(script, base, '1.2.1-1.2.2', work/'committed')
    check(result.returncode == 0 and PUBLISHED['1.2.2'][1] in result.stdout, 'uncommitted changes do not affect the bundle')
finally:
    shutil.rmtree(work)
print(f'PASS: {checks} checks')
