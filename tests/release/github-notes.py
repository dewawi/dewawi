"""Checks tools/release/github-notes.py against a synthetic changelog and the real CHANGELOG.md.

Usage: python3 -B tests/release/github-notes.py
"""
from pathlib import Path
import re, subprocess, sys, tempfile

root = Path(__file__).resolve().parents[2]
tool = root/'tools/release/github-notes.py'
checks = 0


def run(*args):
    return subprocess.run([sys.executable, '-I', str(tool), *args], capture_output=True, text=True)


def check(condition, message):
    global checks
    if not condition:
        sys.exit('FAIL: ' + message)
    checks += 1


SAMPLE = """# Changelog

## Unreleased

Entwicklung für **9.9.9**.

### Neue Funktionen

- Artikel: neue Ansicht
  über zwei Zeilen ([Doku](docs/items.md#ansicht)).
- Intern: Testumbau <!-- intern -->

### Fehlerbehebungen

- Lager: richtige Summe.
- Cron: neuer Takt für `mail-ai.php` <!-- betrieb -->

### Sicherheit

- Export: Formelschutz <!-- betrieb -->

### Upgrade-Hinweise

- Datenbank sichern <!-- betrieb -->

## 9.9.8 – 01.01.2027

### Fehlerbehebungen

- Alt: behoben.
"""

with tempfile.TemporaryDirectory() as tmp:
    path = Path(tmp)/'CHANGELOG.md'
    path.write_text(SAMPLE, encoding='utf-8')
    result = run('--changelog=' + str(path))
    out = result.stdout
    check(result.returncode == 0, 'draft from Unreleased: ' + result.stderr)
    check('## DEWAWI <version>' in out and 'Entwicklung für **9.9.9**.' in out, 'title and intro')
    check('### New features\n\n- Artikel: neue Ansicht über zwei Zeilen (Doku (`docs/items.md`)).' in out, 'continuation lines joined, repository link made a plain path')
    check('Testumbau' not in out and 'intern' not in out, 'internal entries left out')
    check('### Fixes\n\n- Lager: richtige Summe.\n' in out, 'user entry under its heading')
    check('### For operators\n\n- Cron: neuer Takt für `mail-ai.php`' in out and '<!--' not in out.split('\n', 1)[1], 'operator entry under For operators, marker removed')
    check('### Upgrade\n\n- Datenbank sichern' in out, 'upgrade notes always listed under their heading')
    check('### Security\n\n- Export: Formelschutz\n' in out and out.count('Formelschutz') == 1, 'security entries for operators stay under Security')
    check(out.index('### Upgrade') < out.index('### For operators'), 'section order')
    check('Alt: behoben' not in out, 'only the requested section')
    check('6 entries (users 2, operators 3, internal 1)' in result.stderr, 'counts: ' + result.stderr)

    result = run('--changelog=' + str(path), '--version=9.9.8')
    check(result.returncode == 0 and '## DEWAWI 9.9.8' in result.stdout and '- Alt: behoben.' in result.stdout and 'Lager' not in result.stdout, 'published section by version')

    check(run('--changelog=' + str(path), '--version=9.9.7').returncode != 0, 'missing section refused')
    for old, new, reason in [('- Lager: richtige Summe.', '- Lager: richtige Summe. <!-- extern -->', 'unknown visibility'),
                             ('### Fehlerbehebungen', '### Fixes', 'unknown heading'),
                             ('- Export: Formelschutz <!-- betrieb -->', '- Export: Formelschutz <!-- intern -->', 'security entries are never internal')]:
        path.write_text(SAMPLE.replace(old, new, 1), encoding='utf-8')
        result = run('--changelog=' + str(path), '--check')
        check(result.returncode == 1 and reason in result.stderr, 'refused: ' + reason + ': ' + result.stderr)
    path.write_text(SAMPLE, encoding='utf-8')
    result = run('--changelog=' + str(path), '--check')
    check(result.returncode == 0 and result.stdout.startswith('PASS: 6 entries'), 'check passes on a valid section')

# The real changelog: its newest section (Unreleased, or the version section of a release commit) is
# always valid, and the published 1.2.2 section renders.
newest = re.search(r'^## (\S+)', (root/'CHANGELOG.md').read_text(encoding='utf-8'), re.M)[1]
result = run('--check', *([] if newest == 'Unreleased' else ['--version=' + newest]))
check(result.returncode == 0, 'CHANGELOG.md ' + newest + ': ' + result.stderr)
result = run('--version=1.2.2')
check(result.returncode == 0 and '### Upgrade' in result.stdout and '### Known limitations' in result.stdout, '1.2.2 section renders')

print('PASS: %d github-notes checks' % checks)
