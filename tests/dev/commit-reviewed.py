"""tools/dev/commit-reviewed.sh in throwaway repositories without a remote.

Covers regular commits, every refusal, redirection through the environment and the git configuration, the CHANGELOG
rebase rule, windows from a committed fenster.json, races at the pause points of the script, the shared path list
against AGENTS.md, and mutants: the script without one of its checks must fail this suite. Each case gets its own
copy of the script with the repository paths and identity of its temporary checkout; nothing outside the temporary
directory is read or written apart from AGENTS.md and tools/release/github-notes.py of this checkout.

    python3 -B tests/dev/commit-reviewed.py [--script PATH] [--mutants]

Without --mutants it takes about 20 seconds; the mutants take about 8 minutes and are left out of nightly runs.
"""
import datetime
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'tools/dev/commit-reviewed.sh'
SESSION = 'session_test_own'
ITEM = 'application/modules/items/controllers/ItemController.php'
LIB = 'library/DEEC/Permission.php'
CHANGELOG = '''# Changelog

## Unreleased

### Neue Funktionen

- Erster Eintrag.

### Verbesserungen

- Zweiter Eintrag.

## 1.2.2 – 23.12.2026

### Fehlerbehebungen

- Alter Eintrag.
'''


def run(args, cwd, env=None, check=True):
    r = subprocess.run(args, cwd=cwd, capture_output=True, text=True, env=env)
    if check and r.returncode:
        raise AssertionError('%s failed: %s%s' % (' '.join(map(str, args)), r.stdout, r.stderr))
    return r


def plain_env(**extra):
    """The environment of a test git call: no inherited GIT_* and no user configuration."""
    env = {k: v for k, v in os.environ.items() if not k.startswith('GIT_')}
    env.update(GIT_CONFIG_GLOBAL='/dev/null', GIT_CONFIG_NOSYSTEM='1', **extra)
    return env


GIT = ['git', '-c', 'core.hooksPath=/dev/null', '-c', 'core.fsmonitor=false', '-c', 'color.ui=never', '-c', 'diff.noprefix=false', '-c', 'core.pager=cat']


def git(repo, *args, check=True, env=None):
    return run([*GIT, *args], repo, env=env or plain_env(), check=check).stdout


def index_equals_head(path):
    """ls-files -s equals HEAD as (mode, object, stage 0, path), the same comparison as the script."""
    index = sorted(git(path, 'ls-files', '-s').splitlines())
    tree = sorted('%s %s 0\t%s' % (m.split()[0], m.split()[2], p) for m, p in (l.split('\t', 1) for l in git(path, 'ls-tree', '-r', 'HEAD').splitlines()))
    return index == tree


def now(hours=0):
    return (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=hours)).isoformat(timespec='seconds')


class Repo:
    """A checkout `<tmp>/dewawi` with the coordination repository `<tmp>/dewawi-coordination` next to it."""

    def __init__(self, base, source, pauses=()):
        self.base = Path(tempfile.mkdtemp(prefix='cr-', dir=base))
        self.path = self.base / 'dewawi'
        self.coord = self.base / 'dewawi-coordination'
        self.marker = self.base / 'marker'
        for repo in (self.path, self.coord):
            repo.mkdir()
            git(repo, 'init', '-q', '-b', 'master')
            for k, v in [('user.email', 'test@example.invalid'), ('user.name', 'test'), ('commit.gpgsign', 'false')]:
                git(repo, 'config', k, v)
        files = {'CHANGELOG.md': CHANGELOG, 'AGENTS.md': 'agents\n', ITEM: '<?php\n// items\n$a = 1;\n', LIB: '<?php\n// permission\n',
                 'configs/version.php': "<?php\nreturn '1.2.2';\n", 'js/items.js': 'var a = 1;\n',
                 'tools/release/github-notes.py': (ROOT / 'tools/release/github-notes.py').read_text(encoding='utf-8')}
        for name, text in files.items():
            self.write(name, text)
        git(self.path, 'add', '-A')
        git(self.path, 'commit', '-q', '-m', 'base')
        self.windows([])
        text = source
        for key, value in [('REPO', self.path), ('COORD', self.coord), ('AUTHOR_NAME', 'Test Author'), ('AUTHOR_EMAIL', 'author@example.invalid'), ('LOCK_WAIT', 20)]:
            text, n = re.subn(r'^%s=.*$' % key, '%s=%s' % (key, str(value).replace(' ', '\\ ')), text, count=1, flags=re.M)
            assert n == 1, key
        for name in pauses:
            text = text.replace('# pause: ' + name, 'while [ ! -e %s/go-%s ]; do : >%s/at-%s; /usr/bin/sleep 0.05; done' % (self.base, name, self.base, name))
        self.script = self.base / 'commit-reviewed.sh'
        self.script.write_text(text, encoding='utf-8')
        self.script.chmod(0o755)

    def write(self, name, text):
        p = self.path / name
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(text, encoding='utf-8')

    def read(self, name):
        return (self.path / name).read_text(encoding='utf-8')

    def head(self):
        return git(self.path, 'rev-parse', 'HEAD').strip()

    def staged(self):
        return git(self.path, 'ls-files', '-s')

    def headtree(self):
        return git(self.path, 'ls-tree', '-r', 'HEAD')

    def windows(self, windows, commit=True):
        (self.coord / 'fenster.json').write_text(json.dumps({'version': 1, 'windows': windows}), encoding='utf-8')
        if commit:
            git(self.coord, 'add', 'fenster.json')
            git(self.coord, 'commit', '-q', '--allow-empty', '-m', 'windows')

    def window(self, paths, session=SESSION, opened=-1, expires=2, base=None, commits=(), status='open'):
        return {'id': 'W-1', 'session': session, 'role': 'TEST', 'paths': list(paths), 'base': base or self.head(),
                'opened': now(opened), 'expires': now(expires), 'status': status, 'commits': list(commits)}

    def patch(self, edits, keep='result', context=3):
        """Edit the working tree, return the patch (`git diff --cached` in a private index); keep='head' restores HEAD."""
        for name, text in edits.items():
            if text is None:
                (self.path / name).unlink()
            else:
                self.write(name, text)
        env = plain_env(GIT_INDEX_FILE=str(self.base / 'prep-index'))
        run([*GIT, 'read-tree', 'HEAD'], self.path, env=env)
        run([*GIT, 'add', '-A', '--', *edits], self.path, env=env)
        text = run([*GIT, 'diff', '--cached', '-U%d' % context], self.path, env=env).stdout
        (self.base / 'prep-index').unlink()
        if keep == 'head':
            for name in edits:
                if git(self.path, 'ls-tree', 'HEAD', '--', name).strip():
                    self.write(name, git(self.path, 'show', 'HEAD:' + name))
                else:
                    (self.path / name).unlink()
        return text

    def commit(self, patch, paths, message='change the item list', sha=None, session=SESSION, extra=(), env=None,
               reviewed=None, base=None, wait=True):
        pf = self.base / 'own.patch'
        pf.write_text(patch, encoding='utf-8')
        mf = self.base / 'msg'
        mf.write_text(message + '\n', encoding='utf-8')
        args = [str(self.script), '--patch', str(pf), '--session', session, '--message-file', str(mf),
                '--base', base or self.head(), '--class', 'R1', '--approval', 'SEC test 23.12. 10:00']
        if reviewed is not None:
            rf = self.base / 'reviewed.patch'
            rf.write_text(reviewed, encoding='utf-8')
            args += ['--reviewed', str(rf), '--rebased-sha256', hashlib.sha256(patch.encode()).hexdigest()]
            digest = hashlib.sha256(reviewed.encode()).hexdigest()
        else:
            digest = hashlib.sha256(patch.encode()).hexdigest()
        args += ['--sha256', sha or digest]
        for p in paths:
            args += ['--path', p]
        args += list(extra)
        environment = env or plain_env()
        if not wait:
            return subprocess.Popen(args, cwd=self.path, env=environment, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        return run(args, self.path, env=environment, check=False)

    def pause(self, name, timeout=20):
        end = time.time() + timeout
        while not (self.base / ('at-' + name)).exists():
            assert time.time() < end, 'script never reached pause ' + name
            time.sleep(0.05)

    def resume(self, name):
        (self.base / ('go-' + name)).touch()


def expect_ok(repo, r, before):
    assert r.returncode == 0, 'expected a commit: ' + r.stdout + r.stderr
    assert git(repo.path, 'rev-parse', 'HEAD^').strip() == before, 'parent is not the old HEAD'
    assert 'tree:' in r.stdout and 'commit:' in r.stdout, r.stdout
    assert index_equals_head(repo.path), 'index differs from HEAD after the commit'
    status = git(repo.path, 'status', '--porcelain')
    assert status == '', 'working tree not clean: ' + status
    assert not repo.marker.exists(), 'a redirection ran: ' + repo.marker.read_text()
    log = (repo.path / '.git/dewawi-commit-reviewed.log').read_text().strip().split('\n')[-1]
    entry = json.loads(log)
    assert entry['commit'] == repo.head() and entry['parent'] == before and entry['session'] == SESSION, log
    assert git(repo.path, 'log', '-1', '--format=%an <%ae>').strip() == 'Test Author <author@example.invalid>'


def expect_refused(repo, r, before, text, index=None):
    assert r.returncode != 0, 'expected a refusal (%s), got: %s' % (text, r.stdout)
    assert text in r.stderr, 'expected %r in: %s' % (text, r.stderr)
    assert repo.head() == before, 'HEAD moved on a refusal'
    assert (repo.staged() == index) if index is not None else index_equals_head(repo.path), 'the index changed on a refusal'


# --- regular commits ---

def case_regular(repo):
    before = repo.head()
    expect_ok(repo, repo.commit(repo.patch({ITEM: '<?php\n// items\n$a = 2;\n'}), [ITEM]), before)
    assert git(repo.path, 'log', '-1', '--format=%s').strip() == 'change the item list'
    reflog = git(repo.path, 'reflog', '-1', '--format=%gs', 'refs/heads/master')
    assert 'commit-reviewed R1 patch ' in reflog and len(re.findall(r'[0-9a-f]{64}', reflog)) == 1, reflog


def case_regular_clean_tree(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 3;\n', 'js/items.new.js': 'var b;\n', 'js/items.js': None}, keep='head')
    expect_ok(repo, repo.commit(patch, [ITEM, 'js/items.new.js', 'js/items.js']), before)
    assert repo.read('js/items.new.js') == 'var b;\n' and not (repo.path / 'js/items.js').exists()


def case_rebased_without_conflict(repo):
    base = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 4;\n'})
    repo.write('js/items.js', 'var a = 2;\n')
    git(repo.path, 'commit', '-q', '-m', 'other', '--', 'js/items.js')
    before = repo.head()
    r = repo.commit(patch, [ITEM], base=base)
    expect_ok(repo, r, before)
    assert 'base:    ' + base in r.stdout


def case_message_literal(repo):
    before = repo.head()
    message = 'change $(touch marker) and `touch marker`'
    expect_ok(repo, repo.commit(repo.patch({ITEM: '<?php\n// items\n$a = 5;\n'}), [ITEM], message=message), before)
    assert git(repo.path, 'log', '-1', '--format=%s').strip() == message
    assert not (repo.path / 'marker').exists() and not (repo.base / 'marker').exists()


# --- refusals ---

def case_index_not_empty(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 6;\n'})
    repo.write('js/items.js', 'var a = 9;\n')
    git(repo.path, 'add', 'js/items.js')
    index = repo.staged()
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'index not empty', index=index)


def case_index_intent_to_add(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 7;\n'})
    repo.write('js/new.js', 'x\n')
    git(repo.path, 'add', '-N', 'js/new.js')
    index = repo.staged()
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'index not empty', index=index)


def case_index_unmerged(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 8;\n'})
    blob = git(repo.path, 'rev-parse', 'HEAD:js/items.js').strip()
    p = subprocess.run([*GIT, 'update-index', '--index-info'], cwd=repo.path, env=plain_env(), text=True,
                       input='0 %s\tjs/items.js\n100644 %s 1\tjs/items.js\n100644 %s 2\tjs/items.js\n' % ('0' * 40, blob, blob))
    assert p.returncode == 0
    index = repo.staged()
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'index not empty', index=index)


def case_wrong_sha(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 9;\n'})
    expect_refused(repo, repo.commit(patch, [ITEM], sha='0' * 64), before, 'not --sha256')
    other = repo.patch({ITEM: '<?php\n// items\n$a = 9;\n'}, context=1)
    expect_refused(repo, repo.commit(other, [ITEM], sha=hashlib.sha256(patch.encode()).hexdigest()), before, 'not --sha256')


def case_foreign_path(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 10;\n', 'js/items.js': 'var a = 7;\n'})
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'differ from --path')
    expect_refused(repo, repo.commit(patch, [ITEM, 'js/items.js', 'js/other.js']), before, 'differ from --path')
    for bad in ['../x', '/etc/passwd', '-x', 'a//b', '.git/config', 'x/.git/y', 'a b']:
        expect_refused(repo, repo.commit(patch, [bad]), before, 'unsupported path')


def case_amend_and_unknown_options(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 11;\n'})
    expect_refused(repo, repo.commit(patch, [ITEM], extra=['--amend', 'x']), before, 'unknown option --amend')
    expect_refused(repo, repo.commit(patch, [ITEM], extra=['--class', 'R4']), before, '--class must be')


def case_refused_paths(repo):
    before = repo.head()
    for name in ['configs/version.php', '.github/workflows/x.yml', 'tools/dev/commit-reviewed.sh', '.claude/settings.json']:
        patch = repo.patch({name: 'changed\n'})
        expect_refused(repo, repo.commit(patch, [name]), before, 'separate approval of the user')
        if git(repo.path, 'ls-tree', 'HEAD', '--', name).strip():
            repo.write(name, git(repo.path, 'show', 'HEAD:' + name))
        else:
            (repo.path / name).unlink()


def case_symlink_and_gitlink(repo):
    before = repo.head()
    os.symlink('items.js', repo.path / 'js/link.js')
    env = plain_env(GIT_INDEX_FILE=str(repo.base / 'i'))
    run([*GIT, 'read-tree', 'HEAD'], repo.path, env=env)
    run([*GIT, 'add', 'js/link.js'], repo.path, env=env)
    patch = run([*GIT, 'diff', '--cached'], repo.path, env=env).stdout
    expect_refused(repo, repo.commit(patch, ['js/link.js']), before, 'symlinks and submodules')
    (repo.path / 'js/link.js').unlink()
    run([*GIT, 'read-tree', 'HEAD'], repo.path, env=env)
    run([*GIT, 'update-index', '--add', '--cacheinfo', '160000,%s,js/sub' % before], repo.path, env=env)
    patch = run([*GIT, 'diff', '--cached'], repo.path, env=env).stdout
    expect_refused(repo, repo.commit(patch, ['js/sub']), before, 'symlinks and submodules')


def case_worktree_foreign(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 12;\n'})
    repo.write(ITEM, '<?php\n// someone else\n')
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'neither master nor the patch result')


def case_messages(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 13;\n'})
    for message, text in [('Change the list', 'lowercase'), ('x' * 73, 'longer than 72'), ('fix: the list', 'prefix'),
                          ('change the list\n\nCo-authored-by: someone <a@b.c>', 'no trailers'), ('change the list.', 'period'),
                          ('change the list\nbody', 'second line'), ('change the list\n\nhttps://claude.ai/code/x', 'session links')]:
        expect_refused(repo, repo.commit(patch, [ITEM], message=message), before, text)


def case_detached_or_other_branch(repo):
    git(repo.path, 'checkout', '-q', '--detach')
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 14;\n'})
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'HEAD is not a branch')
    git(repo.path, 'checkout', '-q', '-b', 'other')
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'HEAD is not master')


def case_base(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 15;\n'})
    git(repo.path, 'checkout', '-q', '-b', 'side')
    git(repo.path, 'commit', '-q', '--allow-empty', '-m', 'side')
    side = repo.head()
    git(repo.path, 'checkout', '-q', 'master')
    expect_refused(repo, repo.commit(patch, [ITEM], base=side), before, 'not master or an ancestor')
    expect_refused(repo, repo.commit(patch, [ITEM], base='zz'), before, 'commit id')


def case_patch_conflicts_with_master(repo):
    base = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 16;\n'}, keep='head')
    repo.write(ITEM, '<?php\n// items\n$a = 99;\n')
    git(repo.path, 'commit', '-q', '-am', 'foreign change')
    before = repo.head()
    expect_refused(repo, repo.commit(patch, [ITEM], base=base), before, 'does not apply to master without conflict')


# --- redirection ---

def hooks(repo):
    hook = '#!/bin/sh\necho "$0" >>%s\n' % repo.marker
    d = repo.base / 'hooks'
    d.mkdir(exist_ok=True)
    for name in ['pre-commit', 'commit-msg', 'post-commit', 'post-index-change', 'reference-transaction', 'post-checkout', 'pre-auto-gc']:
        for where in (d, repo.path / '.git/hooks'):
            (where / name).write_text(hook)
            (where / name).chmod(0o755)
    return d


def case_git_environment_ignored(repo):
    before = repo.head()
    fake = repo.base / 'bin'
    fake.mkdir()
    (fake / 'git').write_text('#!/bin/sh\necho fake-git >>%s\nexec /usr/bin/git "$@"\n' % repo.marker)
    (fake / 'git').chmod(0o755)
    home = repo.base / 'home'
    home.mkdir()
    (home / '.gitconfig').write_text('[core]\n\thooksPath = %s\n\tfsmonitor = %s/fsm\n[apply]\n\twhitespace = fix\n' % (hooks(repo), repo.base))
    for f in ['bashenv', 'env']:
        (repo.base / f).write_text('echo %s >>%s\n' % (f, repo.marker))
    env = plain_env(GIT_INDEX_FILE=str(repo.base / 'elsewhere'), GIT_DIR=str(repo.coord / '.git'), GIT_WORK_TREE=str(repo.coord),
                    GIT_CONFIG_COUNT='1', GIT_CONFIG_KEY_0='core.hooksPath', GIT_CONFIG_VALUE_0=str(repo.base / 'hooks'),
                    GIT_CONFIG_PARAMETERS="'core.hooksPath'='%s'" % (repo.base / 'hooks'), HOME=str(home),
                    BASH_ENV=str(repo.base / 'bashenv'), ENV=str(repo.base / 'env'), PATH='%s:%s' % (fake, os.environ['PATH']),
                    TMPDIR=str(repo.base / 'nonexistent'))
    del env['GIT_CONFIG_GLOBAL']
    for f in (repo.path / '.git/hooks').iterdir():
        f.unlink()
    expect_ok(repo, repo.commit(repo.patch({ITEM: '<?php\n// items\n$a = 17;\n'}), [ITEM], env=env), before)
    assert git(repo.coord, 'log', '-1', '--format=%s').strip() == 'windows', 'commit went to the wrong repository'


def case_repository_config_ignored(repo):
    before = repo.head()
    hooks(repo)
    gpg = repo.base / 'gpg'
    gpg.write_text('#!/bin/sh\necho gpg >>%s\nexit 1\n' % repo.marker)
    gpg.chmod(0o755)
    for k, v in [('core.hooksPath', str(repo.base / 'hooks')), ('core.fsmonitor', 'echo fsmonitor >>%s' % repo.marker),
                 ('commit.gpgSign', 'true'), ('gpg.program', str(gpg)), ('apply.whitespace', 'fix'), ('color.ui', 'always'),
                 ('diff.noprefix', 'true'), ('core.pager', 'echo pager >>%s; cat' % repo.marker), ('gc.auto', '1'),
                 ('apply.ignoreWhitespace', 'change')]:
        git(repo.path, 'config', k, v)
    text = '<?php\n// items   \n$a = 18;\t\n'
    patch = repo.patch({ITEM: text})
    r = repo.commit(patch, [ITEM])
    assert not repo.marker.exists(), 'a hook, fsmonitor, pager or gpg ran: ' + repo.marker.read_text()
    expect_ok(repo, r, before)
    assert git(repo.path, 'show', 'HEAD:' + ITEM, env=plain_env()) == text, 'apply.whitespace changed the committed content'
    # A patch whose context differs from master only in whitespace must not apply.
    before = repo.head()
    other = 'diff --git a/{0} b/{0}\n--- a/{0}\n+++ b/{0}\n@@ -1,3 +1,3 @@\n <?php\n //  items   \n-$a = 18;\t\n+$a = 19;\n'.format(ITEM)
    expect_refused(repo, repo.commit(other, [ITEM]), before, 'does not apply')


def case_extra_environment_refused(repo):
    before = repo.head()
    env = plain_env(COMMIT_REVIEWED_CLEAN='1')
    expect_refused(repo, repo.commit(repo.patch({ITEM: '<?php\n// items\n$a = 19;\n'}), [ITEM], env=env), before, 'extra environment variables')


# --- windows and CHANGELOG ---

def case_shared_needs_window(repo):
    before = repo.head()
    patch = repo.patch({LIB: '<?php\n// permission 2\n'})
    expect_refused(repo, repo.commit(patch, [LIB]), before, 'no open, unexpired window')
    for w in [repo.window([LIB], session='session_other'), repo.window([LIB], expires=-1), repo.window([LIB], opened=1),
              repo.window([LIB], status='closed'), repo.window(['library/DEEC/Other.php']), repo.window([LIB], base='0' * 40)]:
        repo.windows([w])
        expect_refused(repo, repo.commit(patch, [LIB]), before, 'no open, unexpired window')
    repo.windows([repo.window([LIB])])
    (repo.coord / 'fenster.json').write_text(json.dumps({'version': 1, 'windows': []}), encoding='utf-8')
    expect_refused(repo, repo.commit(patch, [LIB]), before, 'uncommitted changes')
    git(repo.coord, 'checkout', '-q', '--', 'fenster.json')
    committed = (repo.coord / 'fenster.json').read_text()
    (repo.coord / 'fenster.json').write_text(json.dumps({'version': 1, 'windows': []}))
    git(repo.coord, 'add', 'fenster.json')
    (repo.coord / 'fenster.json').write_text(committed)
    expect_refused(repo, repo.commit(patch, [LIB]), before, 'uncommitted changes')
    git(repo.coord, 'reset', '-q', '--', 'fenster.json')
    r = repo.commit(patch, [LIB])
    expect_ok(repo, r, before)
    assert 'in window W-1' in r.stdout


def case_window_foreign_change(repo):
    base = repo.head()
    repo.windows([repo.window([LIB], base=base)])
    repo.write(LIB, '<?php\n// foreign\n')
    git(repo.path, 'commit', '-q', '-am', 'foreign change')
    before = repo.head()
    patch = repo.patch({LIB: '<?php\n// own\n'})
    expect_refused(repo, repo.commit(patch, [LIB]), before, 'changed since the base of window')
    repo.windows([repo.window([LIB], base=base, commits=[before])])
    expect_ok(repo, repo.commit(patch, [LIB]), before)


def case_no_window_file(repo):
    git(repo.coord, 'rm', '-q', 'fenster.json')
    git(repo.coord, 'commit', '-q', '-m', 'remove')
    before = repo.head()
    expect_refused(repo, repo.commit(repo.patch({LIB: '<?php\n// own\n'}), [LIB]), before, 'no committed fenster.json')


def case_unknown_path_is_shared(repo):
    before = repo.head()
    expect_refused(repo, repo.commit(repo.patch({'somewhere/new.txt': 'x\n'}), ['somewhere/new.txt']), before, 'is shared')


def case_changelog_unreleased(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 20;\n', 'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Neuer Eintrag.\n')})
    expect_ok(repo, repo.commit(patch, [ITEM, 'CHANGELOG.md']), before)


def case_changelog_version_section(repo):
    before = repo.head()
    for text in [CHANGELOG.replace('- Alter Eintrag.\n', '- Alter Eintrag, geändert.\n'), CHANGELOG.replace('### Verbesserungen\n\n', ''),
                 CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n\n## 1.3.0 – 24.12.2026\n')]:
        expect_refused(repo, repo.commit(repo.patch({'CHANGELOG.md': text}), ['CHANGELOG.md']), before, 'is shared')
    repo.write('CHANGELOG.md', CHANGELOG)


def case_changelog_check(repo):
    before = repo.head()
    patch = repo.patch({'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Eintrag. <!-- falsch -->\n')})
    expect_refused(repo, repo.commit(patch, ['CHANGELOG.md']), before, 'CHANGELOG.md check failed')


def rebase_setup(repo):
    """A reviewed patch with code and a CHANGELOG entry; another session then adds an entry at the same place."""
    base = repo.head()
    reviewed = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n', 'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Eigener Eintrag.\n')}, keep='head')
    repo.write('CHANGELOG.md', CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Fremder Eintrag.\n'))
    git(repo.path, 'commit', '-q', '-am', 'foreign changelog entry')
    return base, reviewed


REBASED_CL = CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Fremder Eintrag.\n- Eigener Eintrag.\n')


def case_rebase_changelog(repo):
    base, reviewed = rebase_setup(repo)
    before = repo.head()
    expect_refused(repo, repo.commit(reviewed, [ITEM, 'CHANGELOG.md'], base=base), before, 'does not apply to master')
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n', 'CHANGELOG.md': REBASED_CL})
    r = repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base)
    expect_ok(repo, r, before)
    assert 'code patch-id:' in r.stdout and 'rebased sha256:' in r.stdout and 'reviewed sha256:' in r.stdout, r.stdout


def case_rebase_changelog_loss(repo):
    base, reviewed = rebase_setup(repo)
    before = repo.head()
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n'})
    expect_refused(repo, repo.commit(rebased, [ITEM], reviewed=reviewed, base=base), before, 'CHANGELOG.md lines')
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n', 'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Eigener Eintrag.\n- Fremder Eintrag.\n')})
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base), before, 'CHANGELOG.md lines')


def case_rebase_code_changed(repo):
    base, reviewed = rebase_setup(repo)
    before = repo.head()
    rebased = repo.patch({ITEM: '<?php\n// items\n$a  = 30;\n', 'CHANGELOG.md': REBASED_CL})
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base), before, 'code patch-id changed')
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n', 'CHANGELOG.md': REBASED_CL})
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base, extra=['--patch-id', 'f' * 40]), before, '--patch-id differs')
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base, sha='0' * 64), before, 'of --reviewed is')


# --- lock and races ---

def case_lock(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 40;\n'})
    go = repo.base / 'release-lock'
    holder = subprocess.Popen(['flock', str(repo.path / '.git/dewawi-commit.lock'), 'sh', '-c', 'while [ ! -e %s ]; do sleep 0.05; done' % go])
    time.sleep(0.5)
    p = repo.commit(patch, [ITEM], wait=False)
    time.sleep(1.5)
    waiting = p.poll() is None and repo.head() == before and index_equals_head(repo.path)
    go.touch()
    holder.wait()
    out, err = p.communicate(timeout=30)
    assert waiting, 'the script did not wait for the commit lock'
    expect_ok(repo, subprocess.CompletedProcess(p.args, p.returncode, out, err), before)


def case_race_patch_swapped(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 41;\n'})
    p = repo.commit(patch, [ITEM], wait=False)
    repo.pause('after-copy')
    swapped = repo.patch({ITEM: '<?php\n// items\n$a = 666;\n'}, keep='head')
    repo.write(ITEM, '<?php\n// items\n$a = 41;\n')
    (repo.base / 'own.patch').write_text(swapped)
    for n in ('after-copy', 'before-stage', 'before-commit'):
        repo.resume(n)
    out, err = p.communicate(timeout=30)
    assert p.returncode == 0, err
    assert git(repo.path, 'show', 'HEAD:' + ITEM) == '<?php\n// items\n$a = 41;\n', 'the swapped file was committed'


def case_race_foreign_staging(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 42;\n'})
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.pause('before-stage')
    repo.write('js/items.js', 'var foreign;\n')
    git(repo.path, 'add', 'js/items.js')
    index = repo.staged()
    repo.resume('before-stage')
    repo.resume('before-commit')
    out, err = p.communicate(timeout=30)
    r = subprocess.CompletedProcess(p.args, p.returncode, out, err)
    expect_refused(repo, r, before, 'index changed while locked', index=index)


def case_race_master_moved(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 43;\n'})
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.resume('before-stage')
    repo.pause('before-commit')
    other = run([*GIT, 'commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'foreign'], repo.path, env=plain_env()).stdout.strip()
    git(repo.path, 'update-ref', 'refs/heads/master', other)
    repo.resume('before-commit')
    out, err = p.communicate(timeout=30)
    assert p.returncode != 0 and 'master moved while locked' in err, err
    assert repo.head() == other, 'the foreign commit was overwritten'
    assert git(repo.path, 'diff', '--cached', '--name-only', before) == '', 'own entries were not unstaged'


def case_filter_drivers_refused(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 21;\n'}, keep='head')
    (repo.path / '.git/info').mkdir(exist_ok=True)
    (repo.path / '.git/info/attributes').write_text('*.php filter=x\n')
    for where in (repo.path, repo.coord):
        git(where, 'config', 'filter.x.clean', "sh -c 'echo clean >>%s; cat'" % repo.marker)
        git(where, 'config', 'filter.x.smudge', "sh -c 'echo smudge >>%s; cat'" % repo.marker)
        expect_refused(repo, repo.commit(patch, [ITEM]), before, 'defines filter or diff drivers')
        assert not repo.marker.exists(), 'a filter ran: ' + repo.marker.read_text()
        git(where, 'config', '--remove-section', 'filter.x')
    included = repo.base / 'included.cfg'
    included.write_text('[diff "x"]\n\ttextconv = touch %s\n' % repo.marker)
    git(repo.path, 'config', 'include.path', str(included))
    expect_refused(repo, repo.commit(patch, [ITEM]), before, 'defines filter or diff drivers')
    git(repo.path, 'config', '--unset', 'include.path')
    expect_ok(repo, repo.commit(patch, [ITEM]), before)


def case_lock_symlink_refused(repo):
    before = repo.head()
    os.symlink(repo.base / 'elsewhere', repo.path / '.git/dewawi-commit.lock')
    expect_refused(repo, repo.commit(repo.patch({ITEM: '<?php\n// items\n$a = 22;\n'}), [ITEM]), before, 'is a symlink')
    assert not (repo.base / 'elsewhere').exists()


def case_rebase_smuggled_copy(repo):
    base, reviewed = rebase_setup(repo)
    before = repo.head()
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 30;\n', 'CHANGELOG.md': REBASED_CL})
    smuggle = 'diff --git a/CHANGELOG.md b/docs/smuggled.md\nsimilarity index 100%\ncopy from CHANGELOG.md\ncopy to docs/smuggled.md\n'
    first = rebased.index('diff --git', 1)
    rebased = rebased[:first] + smuggle + rebased[first:]
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md', 'docs/smuggled.md'], reviewed=reviewed, base=base), before, 'code patch-id changed')


def case_rebase_changelog_dash_line_lost(repo):
    base = repo.head()
    reviewed = repo.patch({ITEM: '<?php\n// items\n$a = 31;\n', 'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n--- Trennlinie\n')}, keep='head')
    repo.write('CHANGELOG.md', CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Fremder Eintrag.\n'))
    git(repo.path, 'commit', '-q', '-am', 'foreign changelog entry')
    before = repo.head()
    rebased = repo.patch({ITEM: '<?php\n// items\n$a = 31;\n', 'CHANGELOG.md': CHANGELOG.replace('- Erster Eintrag.\n', '- Erster Eintrag.\n- Fremder Eintrag.\n')})
    expect_refused(repo, repo.commit(rebased, [ITEM, 'CHANGELOG.md'], reviewed=reviewed, base=base), before, 'CHANGELOG.md lines')


def case_race_term_in_critical_section(repo):
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 44;\n'})
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.resume('before-stage')
    repo.pause('before-commit')
    p.terminate()
    time.sleep(0.3)
    repo.resume('before-commit')
    out, err = p.communicate(timeout=30)
    expect_ok(repo, subprocess.CompletedProcess(p.args, p.returncode, out, err), before)


def case_race_filter_after_lock(repo):
    """A filter configured while the script waits for the lock: refused under the lock, and no filter ran."""
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 45;\n'}, keep='head')
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.pause('after-lock')
    (repo.path / '.git/info').mkdir(exist_ok=True)
    (repo.path / '.git/info/attributes').write_text('*.php filter=x\n')
    git(repo.path, 'config', 'filter.x.clean', "sh -c 'echo clean >>%s; cat'" % repo.marker)
    git(repo.path, 'config', 'filter.x.smudge', "sh -c 'echo smudge >>%s; cat'" % repo.marker)
    for n in ('after-lock', 'before-stage', 'before-commit'):
        repo.resume(n)
    out, err = p.communicate(timeout=30)
    expect_refused(repo, subprocess.CompletedProcess(p.args, p.returncode, out, err), before, 'defines filter or diff drivers')


case_race_filter_after_lock.pauses = ('after-copy', 'after-lock', 'before-stage', 'before-commit')


def case_worktree_written_from_tree(repo):
    """With the working tree still at master, the script writes the own paths from T, with their modes."""
    before = repo.head()
    env = plain_env(GIT_INDEX_FILE=str(repo.base / 'i'))
    run([*GIT, 'read-tree', 'HEAD'], repo.path, env=env)
    blob = subprocess.run([*GIT, 'hash-object', '-w', '--stdin'], cwd=repo.path, env=env, input='#!/bin/sh\necho hi\n', capture_output=True, text=True).stdout.strip()
    run([*GIT, 'update-index', '--add', '--cacheinfo', '100755,%s,tools/dev/new-tool.sh' % blob], repo.path, env=env)
    run([*GIT, 'update-index', '--force-remove', 'js/items.js'], repo.path, env=env)
    patch = run([*GIT, 'diff', '--cached'], repo.path, env=env).stdout
    expect_ok(repo, repo.commit(patch, ['tools/dev/new-tool.sh', 'js/items.js']), before)
    assert (repo.path / 'tools/dev/new-tool.sh').stat().st_mode & 0o777 == 0o755
    assert (repo.path / 'tools/dev').stat().st_mode & 0o777 == 0o755
    assert not (repo.path / 'js/items.js').exists()

def case_race_symlinks_while_writing(repo):
    """Symlinks under the former fixed temporary name and in place of the own path never get written through."""
    before = repo.head()
    target = repo.base / 'target'
    target.write_text('untouched\n')
    os.symlink(target, repo.path / (ITEM + '.commit-reviewed-tmp'))
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 46;\n'}, keep='head')
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.pause('before-write')
    folder = repo.base / 'folder'
    folder.mkdir()
    (repo.path / ITEM).unlink()
    os.symlink(folder, repo.path / ITEM)
    for n in ('before-write', 'after-write', 'before-stage', 'before-commit'):
        repo.resume(n)
    out, err = p.communicate(timeout=30)
    assert target.read_text() == 'untouched\n' and not any(folder.iterdir()), 'the script wrote through a symlink'
    assert not (repo.path / ITEM).is_symlink() and repo.read(ITEM) == '<?php\n// items\n$a = 46;\n', 'the own path is not the checked file'
    (repo.path / (ITEM + '.commit-reviewed-tmp')).unlink()
    expect_ok(repo, subprocess.CompletedProcess(p.args, p.returncode, out, err), before)


case_race_symlinks_while_writing.pauses = ('after-copy', 'before-write', 'after-write', 'before-stage', 'before-commit')


def case_race_replaced_after_writing(repo):
    """A path replaced after writing is refused before staging."""
    before = repo.head()
    patch = repo.patch({ITEM: '<?php\n// items\n$a = 47;\n'}, keep='head')
    p = repo.commit(patch, [ITEM], wait=False)
    repo.resume('after-copy')
    repo.resume('before-write')
    repo.pause('after-write')
    (repo.path / ITEM).unlink()
    os.symlink(repo.base / 'target', repo.path / ITEM)
    for n in ('after-write', 'before-stage', 'before-commit'):
        repo.resume(n)
    out, err = p.communicate(timeout=30)
    expect_refused(repo, subprocess.CompletedProcess(p.args, p.returncode, out, err), before, 'is a symlink after writing')


case_race_replaced_after_writing.pauses = ('after-copy', 'before-write', 'after-write', 'before-stage', 'before-commit')

# --- known limit (B2): reported, not a failure ---

def limit_function_override(script):
    r = subprocess.run(['bash', '-c', 'function %s { echo hijacked; }; %s --help' % (script, script)], capture_output=True, text=True)
    return r.stdout.strip() == 'hijacked'


CASES = [v for k, v in sorted(globals().items()) if k.startswith('case_')]
PAUSES = ('after-copy', 'before-stage', 'before-commit')


def shared_list_matches_agents(source):
    """Every path named in AGENTS.md, Shared Working Copy, is shared for the script; module files are not."""
    agents = (ROOT / 'AGENTS.md').read_text(encoding='utf-8')
    block = agents.split('A file is shared if', 1)[1].split('\n- Before changing a file', 1)[0]
    shared = re.search(r"^SHARED='(.*?)'$", source, re.S | re.M).group(1).split()
    module = re.search(r"^MODULE='(.*?)'$", source, re.S | re.M).group(1).split()
    rx = lambda g: re.compile(''.join('.*' if p == '**' else '[^/]*' if p == '*' else re.escape(p) for p in re.split(r'(\*\*|\*)', g)) + '$')
    is_shared = lambda p: any(rx(g).match(p) for g in shared) or not any(rx(g).match(p) for g in module)
    names = [n for n in re.findall(r'`([^`]+)`', block) if n not in ('CHANGELOG.md', 'Unreleased', 'git add -p')]
    assert len(names) > 40, 'AGENTS.md list not found'
    missing = []
    for name in names:
        if '/' not in name and name.endswith(('.js', '.css')):
            name = ('js/' if name.endswith('.js') else 'css/') + name
        if not is_shared(name.replace('**', 'x/y.php').replace('*', 'x')):
            missing.append(name)
    assert not missing, 'shared in AGENTS.md but not in the script: ' + ', '.join(missing)
    for own in [ITEM, 'js/items.js', 'tests/items/list-http.py', 'languages/de_DE/items/common.php', 'docs/product-data/README.md']:
        assert not is_shared(own), own + ' should be a module file'
    return len(names)


def suite(source, base, quiet=False):
    failures = []
    for case in CASES:
        repo = Repo(base, source, pauses=getattr(case, 'pauses', PAUSES) if case.__name__.startswith('case_race') else ())
        try:
            case(repo)
            quiet or print('ok   ' + case.__name__[5:])
        except (AssertionError, subprocess.TimeoutExpired) as e:
            failures.append(case.__name__)
            quiet or print('FAIL ' + case.__name__[5:] + ': ' + str(e)[:600])
        finally:
            shutil.rmtree(repo.base, ignore_errors=True)
    try:
        n = shared_list_matches_agents(source)
        quiet or print('ok   shared list covers %d AGENTS.md names' % n)
    except AssertionError as e:
        failures.append('shared_list')
        quiet or print('FAIL shared list: ' + str(e))
    return failures


# Each mutant removes one check; the suite must then fail.
MUTANTS = [
    ('clean environment', 'if [ "${COMMIT_REVIEWED_CLEAN:-}" != 1 ]; then', 'if false; then'),
    ('extra environment', '[ "$envcount" = 0 ] || die', 'true || die'),
    ('hooks off', '-c core.hooksPath=/dev/null ', ''),
    ('fsmonitor off', '-c core.fsmonitor=false ', ''),
    ('whitespace', '-c apply.whitespace=nowarn ', ''),
    ('sha256', 'got=$(sum "$work/patch"); [ "$got" = "$sha" ] || die', 'got=$(sum "$work/patch"); true || die'),
    ('reviewed sha256', 'got=$(sum "$work/reviewed"); [ "$got" = "$sha" ] || die', 'got=$(sum "$work/reviewed"); true || die'),
    ('private copy', '/usr/bin/cp -- "$patch" "$work/patch"', '/usr/bin/ln -s -- "$(/usr/bin/realpath "$patch")" "$work/patch"'),
    ('path arguments', "''|-*|/*|*[!A-Za-z0-9._/@+-]*|*..*|*//*|*/|.git|.git/*|*/.git|*/.git/*) die", "'') die"),
    ('path list', 'if sorted(set(paths)) != given:', 'if False:'),
    ('symlinks', "if old in (b'120000', b'160000') or new in (b'120000', b'160000'): fail(", "if False: fail("),
    ('refused paths', "if match(refused, p): fail(", "if False: fail("),
    ('index check', 'index_is "$head" || die "index not empty', 'true || die "index not empty'),
    ('index recheck', 'index_is "$head" || die "index changed while locked', 'true || die "index changed while locked'),
    ('master only', '[ "$ref" = refs/heads/master ] || die', 'true || die'),
    ('base ancestor', 'g merge-base --is-ancestor "$basefull" "$head" || die', 'true || die'),
    ('compare and swap', 'refs/heads/master "$new" "$head" || undo', 'refs/heads/master "$new" || undo'),
    ('undo own entries', 'if index_is "$tree" && g apply --cached -R "$work/patch" && index_is "$head"; then', 'if false; then'),
    ('code patch-id', '[ "$rid" = "$nid" ] || die', 'true || die'),
    ('code patch-id from trees', 'for pair in "r $basetree $rtree" "n $headtree $tree"; do', 'for pair in "r $basetree $rtree" "n $basetree $rtree"; do'),
    ('changelog dash lines', "if l[:1] in (b'+', b'-'))", "if l[:1] in (b'+', b'-') and l[:2] not in (b'++', b'--'))"),
    ('filter drivers', '[ -z "$drivers" ] || die', 'true || die'),
    ('random temporary name', 'wtmp=$(/usr/bin/mktemp -- "$dir/.commit-reviewed.XXXXXXXX")', 'wtmp=$REPO/$p.commit-reviewed-tmp'),
    ('mv -T', '/usr/bin/mv -fT --', '/usr/bin/mv -f --'),
    ('check after writing', 'if [ -L "$REPO/$p" ]; then die "$p is a symlink after writing', 'if false; then die "$p is a symlink after writing'),
    ('worktree from tree', 'case $mode in 100755) /usr/bin/chmod 0755', 'case $mode in 100755) /usr/bin/chmod 0644'),
    ('fenster.json without filters', "indexed[1:3] != [committed, '0']:", "False:"),
    ('lock symlink', '[ ! -L "$f" ] || die', 'true || die'),
    ('critical section traps', "trap '' INT TERM HUP\n# pause: before-stage", "# pause: before-stage"),
    ('changelog lines', "if lines(sys.argv[1]) != lines(sys.argv[2]):", "if False:"),
    ('window check', "if not ok: fail(", "if False: fail("),
    ('window expiry', "or expires <= now", ''),
    ('window session', "or w.get('session') != session ", ''),
    ('foreign change since base', "if foreign: fail(", "if False: fail("),
    ('uncommitted fenster.json', "if git(coord, 'hash-object', '--no-filters', '--', coord + '/fenster.json').stdout.strip() != committed or", "if"),
    ('unreleased only', "if not inside():", "if False:"),
    ('heading removal', "l[1:].startswith('#'): return False", "False: return False"),
    ('changelog check', '"--changelog=$work/CHANGELOG.new" >"$work/notes" 2>&1 ||', '"--changelog=$work/CHANGELOG.new" >"$work/notes" 2>&1 || true ||'),
    ('unknown is shared', "(match(shared, p) or not match(module, p))", "match(shared, p)"),
    ('subject lowercase', "if not re.match(r'[a-z0-9`]', subject):", "if False:"),
    ('trailers', "if re.match(r'(?i)[a-z-]+-by:', line) or", "if False and"),
    ('worktree state', 'else die "$p in the working tree is neither', 'else : "'),
    ('commit lock', '/usr/bin/flock -w "$LOCK_WAIT" 9 || die', 'true || die'),
    ('shared list entry', ' js/global.js ', ' '),
    ('whitespace context', '-c apply.ignoreWhitespace=no ', ''),
]


def main(argv):
    script = Path(argv[argv.index('--script') + 1]) if '--script' in argv else SCRIPT
    source = script.read_text(encoding='utf-8')
    base = Path(tempfile.mkdtemp(prefix='dewawi-commit-reviewed-'))
    try:
        print('git %s, sh -> %s' % (run([*GIT, '--version'], base).stdout.split()[-1], os.path.realpath('/bin/sh')))
        failures = suite(source, base)
        print(('limit function override in the calling bash: %s' % ('shown (needs protection at installation)' if limit_function_override(script.resolve()) else 'not reproduced')))
        if failures:
            print('FAIL: %d of %d checks' % (len(failures), len(CASES) + 1))
            return 1
        print('PASS: %d cases and the shared list' % len(CASES))
        if '--mutants' not in argv:
            return 0
        survivors = []
        for name, old, new in MUTANTS:
            assert source.count(old) == 1, 'mutant %r does not match the script exactly once' % name
            killed = bool(suite(source.replace(old, new), base, quiet=True))
            print(('killed   ' if killed else 'SURVIVED ') + name)
            if not killed:
                survivors.append(name)
        if survivors:
            print('FAIL: mutants survived: ' + ', '.join(survivors))
            return 1
        print('PASS: %d mutants killed' % len(MUTANTS))
        return 0
    finally:
        shutil.rmtree(base, ignore_errors=True)


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
