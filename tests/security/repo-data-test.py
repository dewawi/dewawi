"""Self-test of tests/security/repo-data.py on a temporary repository with synthetic cases.

Every positive value is assembled at run time, so this file holds nothing that looks like a secret, an
address or an account. The test checks findings, exemptions, the allowlist, parts B and C, exit codes and
that no output ever names a value. The originals of part C are synthetic files in the temporary directory.
"""
from pathlib import Path
import io, json, os, subprocess, sys, tempfile, zipfile

ROOT = Path(__file__).resolve().parents[2]
TOOL = ROOT / 'tests/security/repo-data.py'
checks = 0


def check(condition, message):
	global checks
	checks += 1
	if not condition:
		raise SystemExit('FAIL: ' + message)


def iban(country, bban):
	digits = ''.join(str(int(c, 36)) for c in bban + country + '00')
	return '%s%02d%s' % (country, 98 - int(digits) % 97, bban)


at, dot = '@', '.'
EMAIL = 'kontakt' + at + 'beispielfirma' + dot + 'de'
PATH_EMAIL = 'angebot' + at + 'kundenfirma' + dot + 'de'
MESSAGE = 'a1b2c3d4e5' + at + 'mail' + dot + 'beispielfirma' + dot + 'de'
IBAN = iban('DE', '500105175407324931')
PHONE = '+' + '49 621 ' + '5550 1998'
SECRETS = {
	'aws': 'AK' + 'IA' + 'Q7' * 8,
	'github': 'gh' + 'p_' + 'aB3' * 12,
	'slack': 'xo' + 'xb-' + '1234567890-abc',
	'google': 'AI' + 'za' + 'Sy' + 'x' * 33,
	'anthropic': 'sk' + '-ant-' + 'api03-' + 'Zz9' * 8,
	'openai': 'sk' + '-proj-' + 'Yy8' * 8,
	'stripe': 'sk' + '_live_' + 'Ww7' * 8,
	'restricted': 'rk' + '_live_' + 'Vv6' * 8,
	'jwt': 'ey' + 'JhbGciOiJIUzI1NiJ9' + '.' + 'ey' + 'JzdWIiOiIxMjM0NTYifQ' + '.' + 'c2lnbmF0dXJl',
	'url': 'https' + '://' + 'deploy' + ':' + 'Hunter2Hunter2' + at + 'git' + dot + 'beispielfirma' + dot + 'de',
}
KEYS = ['-----BEGIN ' + kind + 'PRIVATE KEY-----' for kind in ('', 'RSA ', 'EC ', 'OPENSSH ', 'ENCRYPTED ', 'DSA ')]
ASSIGNED = 'Qp4' * 4
VALUES = [EMAIL, PATH_EMAIL, MESSAGE, IBAN, PHONE, ASSIGNED, *SECRETS.values(), *KEYS]


def write(repo, files):
	for name, content in files.items():
		path = repo / name
		path.parent.mkdir(parents=True, exist_ok=True)
		path.write_bytes(content if isinstance(content, bytes) else content.encode('utf-8'))
	subprocess.run(['git', '-C', str(repo), 'add', '-A'], check=True)


def run(repo, *args, stdin=None, identifiers=None, originals=None, cache=None):
	env = dict(os.environ, DEWAWI_REPO_DATA_LIST=str(identifiers or repo.parent / 'missing-list.txt'), DEWAWI_REPO_DATA_ORIGINALS=str(originals or repo.parent / 'missing-originals'),
		DEWAWI_REPO_DATA_CACHE=str(cache or repo.parent / 'originals-cache.json'))
	result = subprocess.run([sys.executable, str(TOOL), '--root=' + str(repo), *args], input=stdin, capture_output=True, text=True, env=env, timeout=120)
	output = result.stdout + result.stderr
	for value in VALUES:
		check(value not in output and value.lower() not in output and value.replace(' ', '') not in output, 'A value appears in the output: ' + repr(output[:300]))
	return result.returncode, output


def allow(repo, entries):
	write(repo, {'tests/security/repo-data-allow.json': json.dumps({'entries': entries})})


def suggested(repo):
	code, output = run(repo, '--suggest')
	return json.loads(output[:output.rindex(']') + 1])


def xlsx(text):
	data = io.BytesIO()
	with zipfile.ZipFile(data, 'w') as archive:
		archive.writestr('[Content_Types].xml', '<Types/>')
		archive.writestr('xl/sharedStrings.xml', '<sst><si><t>%s</t></si></sst>' % text)
	return data.getvalue()


with tempfile.TemporaryDirectory(prefix='dewawi-repo-data-') as work:
	repo = Path(work) / 'repo'
	repo.mkdir()
	subprocess.run(['git', 'init', '-q', str(repo)], check=True)

	# (a) A clean tree passes; reserved domains, file names and short or embedded numbers are no findings.
	allow(repo, [])
	write(repo, {
		'docs/clean.md': 'Mail to a%sshop.test, b%sexample.com, c%ssub.example.org or d%sbeispiel.invalid.\n' % (at, at, at, at)
			+ 'Icons icon%s2x.png and logo%s3x.min.js; a short +49 30 12 and 1000491234567890 inside a number.\n' % (at, at)
			+ iban('DE', '500105175407324931')[:-1] + '9 has a wrong check digit.\n',
		'images/blob.bin': b'\x00\x01' + EMAIL.encode(),
	})
	code, output = run(repo)
	check(code == 0 and 'PASS: 3 files (0 office, 1 binary skipped), 0 allowlisted values, part B skipped (no list)' in output, 'Clean tree: %d %s' % (code, output))

	# (b) Every data and secret rule finds its synthetic value, names file, line and category only.
	write(repo, {
		'docs/contact.md': 'Intro\nWrite to %s.\n' % EMAIL,
		'docs/mail.eml': 'Message-ID: <%s>\nTo: Kundin <%s>\n' % (MESSAGE, EMAIL),
		'tests/payment.php': "<?php\n$iban = '%s';\n$spaced = '%s';\n" % (IBAN, ' '.join(IBAN[i:i + 4] for i in range(0, len(IBAN), 4))),
		'tests/phone.php': "<?php\n\n$phone = '%s';\n$tel = 'tel:%s';\n" % (PHONE, PHONE.replace(' ', '')),
		'tests/secrets.txt': '\n'.join(SECRETS.values()) + '\n',
		'tests/keys.txt': '\n'.join(KEYS) + '\n',
		'configs/app.ini': 'api_key = %s\nhost = localhost\n' % ASSIGNED,
		'exports/%s.pdf' % PATH_EMAIL: '%PDF-1.4\n',
		'docs/sheet.xlsx': xlsx(EMAIL),
		'docs/entity.html': '<p>Kontakt</p>\n<p>%s</p>\n' % EMAIL.replace(at, '&#64;').replace(dot, '&period;'),
		'docs/mailto.md': '[Mail](mailto:%s?subject=Hallo%%20Welt)\n' % EMAIL.replace(at, '%40'),
		'docs/escaped.json': '{"to": "%s"}\n' % EMAIL.replace(at, '\\u0040'),
	})
	code, output = run(repo)
	lines = output.splitlines()
	expected = ['docs/contact.md:2 email', 'docs/mail.eml:1 message-id', 'docs/mail.eml:2 email', 'tests/payment.php:2 iban', 'tests/payment.php:3 iban',
		'tests/phone.php:3 phone', 'tests/phone.php:4 phone', 'configs/app.ini:1 secret', 'exports/<…> (path) email',
		'docs/sheet.xlsx!xl/sharedStrings.xml:1 email', 'docs/entity.html:2 email', 'docs/mailto.md:1 email', 'docs/escaped.json:1 email', 'tests/secrets.txt:%d email' % len(SECRETS)] + ['tests/secrets.txt:%d secret' % n for n in range(1, len(SECRETS) + 1)] + ['tests/keys.txt:%d secret' % n for n in range(1, len(KEYS) + 1)]
	check(code == 1, 'Findings must exit with 1: %d' % code)
	check(sorted(lines[:-1]) == sorted(expected), 'Findings differ: %s' % sorted(set(lines[:-1]) ^ set(expected)))
	check(lines[-1].startswith('FAIL: %d findings and 0 unused allowlist entries in 15 files' % len(expected)), 'Summary line: ' + lines[-1])

	# (c) Third-party code is exempt from the data rules, never from the secret rules; its paths are still checked.
	for name in ['docs/entity.html', 'docs/mailto.md', 'docs/escaped.json', 'docs/contact.md', 'docs/mail.eml', 'tests/payment.php', 'tests/phone.php', 'tests/secrets.txt', 'tests/keys.txt', 'configs/app.ini', 'docs/sheet.xlsx']:
		(repo / name).unlink(missing_ok=True)
	(repo / ('exports/%s.pdf' % PATH_EMAIL)).unlink()
	write(repo, {
		'library/Zend/Mail/Example.php': "<?php\n// %s %s %s\n" % (EMAIL, IBAN, PHONE),
		'library/Zend/Keys.php': "<?php\n$key = '%s';\n" % SECRETS['aws'],
		'library/TinyMCE/%s.txt' % PATH_EMAIL: 'x\n',
	})
	code, output = run(repo)
	check(code == 1 and sorted(output.splitlines()[:-1]) == ['library/TinyMCE/<…> (path) email', 'library/Zend/Keys.php:2 secret'], 'Third-party exemption: ' + output)

	# (d) The allowlist suppresses exactly its value: by file, or for phone and IBAN in every file; an unused entry fails.
	(repo / ('library/TinyMCE/%s.txt' % PATH_EMAIL)).unlink()
	(repo / 'library/Zend/Keys.php').unlink()
	write(repo, {'tests/a.php': "<?php\n// %s %s\n" % (EMAIL, PHONE), 'tests/b.php': "<?php\n// %s %s\n" % (EMAIL, IBAN), 'exports/%s.csv' % PATH_EMAIL: 'x\n'})
	candidates = suggested(repo)
	(repo / ('exports/%s.csv' % PATH_EMAIL)).unlink()
	write(repo, {})
	check(sorted((c['category'], c.get('file')) for c in candidates) == [('email', 'tests/a.php'), ('email', 'tests/b.php'), ('iban', None), ('phone', None)], 'Suggestions: %s' % candidates)
	entries = [dict(c, reason='synthetic test value') for c in candidates if c.get('file') != 'tests/b.php']
	allow(repo, entries)
	code, output = run(repo)
	check(code == 1 and output.splitlines()[:-1] == ['tests/b.php:2 email'], 'An address allowed for one file holds only there: ' + output)
	write(repo, {'tests/c.php': "<?php\n// %s %s\n" % (PHONE, IBAN)})
	allow(repo, entries + [dict(c, reason='synthetic test value') for c in candidates if c.get('file') == 'tests/b.php'])
	code, output = run(repo)
	check(code == 0 and '4 allowlisted values' in output, 'Phone and IBAN entries without a file hold everywhere: ' + output)
	(repo / 'tests/b.php').unlink()
	write(repo, {})
	code, output = run(repo)
	check(code == 1 and 'allowlist entry 3 (tests/b.php, email) matches nothing' in output, 'An unused entry fails: ' + output)

	# (e) An invalid allowlist is a configuration error.
	valid = dict(category='phone', sha256='0' * 64, reason='x')
	for broken in [[dict(valid, category='email')], [dict(valid, sha256='abc')], [dict(valid, reason=' ')], [dict(valid, extra=1)], [dict(valid, category='name')], [dict(valid, file='')]]:
		allow(repo, broken)
		code, output = run(repo)
		check(code == 2 and output.startswith('ERROR: allowlist'), 'Invalid allowlist %s: %d %s' % (broken, code, output))
	(repo / 'tests/security/repo-data-allow.json').write_text('{')
	check(run(repo)[0] == 2, 'Unparsable allowlist must exit with 2')
	allow(repo, [])
	check(run(Path(work) / 'no-repo')[0] == 2, 'A directory without Git checkout must exit with 2')

	# (f) An office file that cannot be opened is a finding, not a silent skip.
	write(repo, {'docs/broken.xlsx': b'PK no archive'})
	code, output = run(repo)
	check(code == 1 and output.splitlines()[0] == 'docs/broken.xlsx unreadable', 'Unreadable office file: ' + output)
	(repo / 'docs/broken.xlsx').unlink()
	write(repo, {})

	# (g) Part B: hashed identifiers, matched as token sequences after NFKC and casefold.
	for name in ['tests/a.php', 'tests/c.php', 'library/Zend/Mail/Example.php', 'docs/clean.md']:
		(repo / name).unlink()
	listed = Path(work) / 'identifiers.txt'
	lines = []
	for text in ['Kunde GmbH', 'XQ 778812', 'Müller Bäckerei', '665544']:
		code, output = run(repo, '--hash', stdin=text)
		check(code == 0 and output.startswith('sha256:') and text.lower() not in output.lower(), '--hash prints a list line')
		lines.append(output.strip())
	code, output = run(repo, '--hash', stdin='  KUNDE -- gmbh ')
	check(output.strip() == lines[0], 'Normalisation of --hash input')
	listed.write_text('# synthetic\n\n' + '\n'.join(lines) + '\n')
	write(repo, {
		'docs/b1.md': 'Siehe kunde-gmbh.de\n',
		'docs/b2.md': 'Ticket xq-778812 erledigt\n',
		'docs/b3.md': 'Lieferant ＭÜLLER BÄCKEREI\n',
		'docs/b4.md': 'Intro\nAuftrag der Kunde\nGmbH vom Montag\n',
		'docs/b5.md': 'Kundengmbh; hash a665544f, 6655440; XQ\n\nKunde-Bau GmbH\n',
		'docs/b6.json': '{"name": "M\\u00fcller B\\u00e4ckerei", "ref": "x\\ud83d\\ude00 XQ\\u0020778812"}\n',
		'docs/b7.html': '<p>Kunde&nbsp;GmbH</p>\n<p>M&uuml;ller B&#228;ckerei und M&#xFC;ller</p>\n',
		'docs/b8.md': 'Link https://shop.test/?q=Kunde%20GmbH\n',
		'exports/665544/report.txt': 'x\n',
	})
	code, output = run(repo, identifiers=listed)
	check(code == 1 and sorted(output.splitlines()[:-1]) == ['docs/b1.md:1 identifier', 'docs/b2.md:1 identifier', 'docs/b3.md:1 identifier', 'docs/b4.md:2 identifier',
		'docs/b6.json:1 identifier', 'docs/b7.html:1 identifier', 'docs/b7.html:2 identifier', 'docs/b8.md:1 identifier', 'exports/<…> (path) identifier']
		and output.splitlines()[-1].endswith('part B 4 identifiers, part C skipped (no originals)'), 'Part B findings: ' + output)
	for text in ['Kunde GmbH', '778812', 'Müller', '665544']:
		check(text.lower() not in output.lower(), 'Part B output names an identifier')
	listed.write_text(lines[0] + '\nKunde GmbH\n')
	code, output = run(repo, identifiers=listed)
	check(code == 2 and 'line 2' in output and 'Kunde' not in output, 'A plain text line is a configuration error: ' + output)
	code, output = run(repo, '--require-list')
	check(code == 2 and output.startswith('ERROR: identifier list'), 'A missing list with --require-list: %d %s' % (code, output))
	for name in ['docs/b%d%s' % (n, '.json' if n == 6 else '.html' if n == 7 else '.md') for n in range(1, 9)] + ['exports/665544/report.txt']:
		(repo / name).unlink()
	write(repo, {})
	code, output = run(repo)
	check(code == 0 and output.strip().endswith('part B skipped (no list), part C skipped (no originals)'), 'A missing list without --require-list: ' + output)

	# (h) Part C: a tracked copy of an original by content, or by its file name in any case, is a finding that names only the
	# repository path; empty files and README.md count by content only, and the cache outside the repository holds no name.
	originals = Path(work) / 'originals'
	(originals / 'kunde' / 'lieferung').mkdir(parents=True)
	table = 'Artikel;Preis\nA-1;12,50\n'
	(originals / 'kunde' / 'lieferung' / 'Preisliste-Kunde.csv').write_text(table)
	(originals / 'kunde' / 'README.md').write_text('Herkunft der Lieferung\n')
	(originals / 'kunde' / 'leer.txt').write_text('')
	os.symlink(originals / 'kunde' / 'lieferung' / 'Preisliste-Kunde.csv', originals / 'verweis-ausserhalb.csv')
	cache = Path(work) / 'cache' / 'originals.json'
	write(repo, {
		'tests/fixtures/prices.csv': table,
		'docs/PREISLISTE-KUNDE.CSV': 'anderer Inhalt\n',
		'docs/README.md': 'Eigene Dokumentation\n',
		'docs/origin.md': 'Herkunft der Lieferung\n',
		'docs/empty.txt': '',
		'docs/verweis-ausserhalb.csv': 'x\n',
	})
	code, output = run(repo, originals=originals, cache=cache)
	check(code == 1 and sorted(output.splitlines()[:-1]) == ['docs/PREISLISTE-KUNDE.CSV matches a test data original', 'docs/origin.md matches a test data original',
		'tests/fixtures/prices.csv matches a test data original'] and output.splitlines()[-1].endswith('part C 3 originals'), 'Part C findings: ' + output)
	check(str(originals) not in output and 'kunde/' not in output.lower() and 'leer.txt' not in output, 'Part C output names an original')
	check(cache.exists() and oct(cache.stat().st_mode & 0o777) == '0o600' and 'preisliste' not in cache.read_text().lower() and 'kunde' not in cache.read_text().lower(),
		'The part C cache is readable by others or holds a name')
	# The cache follows a changed original, and a second directory counts too.
	(originals / 'kunde' / 'lieferung' / 'Preisliste-Kunde.csv').write_text(table + 'A-2;9,90\n')
	second = Path(work) / 'more-originals'
	second.mkdir()
	(second / 'report.json').write_text('{"ok": true}\n')
	write(repo, {'tests/fixtures/report-copy.json': '{"ok": true}\n'})
	code, output = run(repo, originals=str(originals) + ':' + str(second), cache=cache)
	check(code == 1 and sorted(output.splitlines()[:-1]) == ['docs/PREISLISTE-KUNDE.CSV matches a test data original', 'docs/origin.md matches a test data original',
		'tests/fixtures/report-copy.json matches a test data original'], 'A changed original or a second directory: ' + output)
	code, output = run(repo, '--require-originals', originals=Path(work) / 'none', cache=cache)
	check(code == 2 and output.startswith('ERROR: test data originals'), 'Missing originals with --require-originals: %d %s' % (code, output))
	code, output = run(repo, originals=originals, cache=repo / 'tests' / 'cache.json')
	check(code == 2 and 'inside the repository' in output and not (repo / 'tests' / 'cache.json').exists(), 'A cache inside the repository: %d %s' % (code, output))

print('PASS: %d repository data check cases' % checks)
