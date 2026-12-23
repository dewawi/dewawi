"""Prepare the GitHub release text of a version from CHANGELOG.md.

Usage: python3 tools/release/github-notes.py [--version=<x.y.z>] [--changelog=<path>] [--check]

Reads the section "## Unreleased" (default) or "## <x.y.z> – <date>" and writes a Markdown draft to
stdout. Every entry is a "- " item with indented continuation lines. Visibility is a marker at the end
of the entry, invisible in the rendered changelog:

    (no marker)          users       listed under its heading
    <!-- betrieb -->     operators   listed under "For operators"
    <!-- intern -->      internal    left out

Security, database and migrations, upgrade notes and known limitations stay under their own heading
for operators too; security entries are never internal.

The entries stay German: the draft is translated and then checked by the user. Repository links become
plain paths, because relative links do not work in a GitHub release text. With --check nothing is
written; the exit code is 1 when an entry carries an unknown marker, stands outside a known heading or
marks a security entry internal. Nothing is published.
"""
from pathlib import Path
import re, sys

HEADINGS = {
    'Neue Funktionen': 'New features',
    'Verbesserungen': 'Improvements',
    'Fehlerbehebungen': 'Fixes',
    'Sicherheit': 'Security',
    'Datenbank und Migrationen': 'Database and migrations',
    'Upgrade-Hinweise': 'Upgrade',
    'Bekannte Einschränkungen': 'Known limitations',
}
# Sections every reader needs under their own heading, whatever their markers say.
ALWAYS = {'Sicherheit', 'Datenbank und Migrationen', 'Upgrade-Hinweise', 'Bekannte Einschränkungen'}
MARKER = re.compile(r'\s*<!--\s*([^>]*?)\s*-->\s*$')
VISIBILITY = {'': 'users', 'betrieb': 'operators', 'intern': 'internal'}


def section(text, version):
    title = r'Unreleased' if version is None else re.escape(version) + r' – [^\n]+'
    match = re.search(r'^## ' + title + r'\n(.*?)(?=^## |\Z)', text, re.M | re.S)
    if not match:
        raise SystemExit('no section "## %s" in the changelog' % (version or 'Unreleased'))
    return match[1]


def parse(body):
    """Return (intro, [(heading, [lines of one entry], visibility)], errors)."""
    intro, entries, errors = [], [], []
    heading, current = None, None
    for number, line in enumerate(body.splitlines(), 1):
        if line.startswith('### '):
            heading, current = line[4:].strip(), None
            if heading not in HEADINGS:
                errors.append('unknown heading "%s"' % heading)
        elif line.startswith('- '):
            if heading is None:
                errors.append('entry before the first heading: ' + line[:60])
            current = [line[2:]]
            entries.append([heading, current, None])
        elif line.startswith('  ') and current is not None:
            current.append(line.strip())
        elif line.strip() == '':
            current = None
        elif heading is None:
            intro.append(line)
        else:
            current = None
            entries.append([heading, [line], None])
    for entry in entries:
        marker = MARKER.search(entry[1][-1])
        value = marker[1].lower() if marker else ''
        if value not in VISIBILITY:
            errors.append('unknown visibility "%s" in: %s' % (value, entry[1][0][:60]))
        elif value == 'intern' and entry[0] == 'Sicherheit':
            errors.append('security entries are never internal: ' + entry[1][0][:60])
        if marker:
            entry[1][-1] = entry[1][-1][:marker.start()]
        entry[2] = VISIBILITY.get(value, 'users')
    return intro, [tuple(e) for e in entries], errors


def plain(text):
    # [text](docs/x.md#a) -> text (`docs/x.md`); external links stay.
    text = re.sub(r'\[([^\]]+)\]\((?!https?://)([^)#]+)(#[^)]*)?\)', lambda m: '%s (`%s`)' % (m[1], m[2]) if m[1] != m[2] else '`%s`' % m[2], text)
    return re.sub(r'\s+', ' ', text).strip()


def render(version, intro, entries):
    out = ['<!-- Draft from CHANGELOG.md, section %s. Translate the entries, shorten them for readers and let the user check the text. -->' % (version or 'Unreleased'), '', '## DEWAWI %s' % (version or '<version>'), '']
    if intro:
        out += [plain(' '.join(intro)), '']
    operators = []
    for german, english in HEADINGS.items():
        items = [e for e in entries if e[0] == german and (e[2] == 'users' or (german in ALWAYS and e[2] != 'internal'))]
        operators += [e for e in entries if e[0] == german and e[2] == 'operators' and german not in ALWAYS]
        if items:
            out += ['### ' + english, ''] + ['- ' + plain(' '.join(lines)) for _, lines, _ in items] + ['']
    if operators:
        out += ['### For operators', ''] + ['- ' + plain(' '.join(lines)) for _, lines, _ in operators] + ['']
    return '\n'.join(out)


def main(argv):
    args = dict(a[2:].split('=', 1) if '=' in a else (a[2:], '') for a in argv)
    if not all(a.startswith('--') for a in argv) or set(args) - {'version', 'changelog', 'check'}:
        raise SystemExit(__doc__)
    path = Path(args.get('changelog') or Path(__file__).resolve().parents[2]/'CHANGELOG.md')
    version = args.get('version') or None
    intro, entries, errors = parse(section(path.read_text(encoding='utf-8'), version))
    if errors:
        print('\n'.join('changelog: ' + e for e in errors), file=sys.stderr)
        return 1
    counts = {v: sum(1 for e in entries if e[2] == v) for v in VISIBILITY.values()}
    if 'check' in args:
        print('PASS: %d entries (%s)' % (len(entries), ', '.join('%s %d' % kv for kv in counts.items())))
        return 0
    sys.stdout.write(render(version, intro, entries))
    print('%d entries (%s)' % (len(entries), ', '.join('%s %d' % kv for kv in counts.items())), file=sys.stderr)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
