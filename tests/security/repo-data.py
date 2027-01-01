"""Check the tracked tree for personal data, customer identifiers and secrets.

Usage: python3 tests/security/repo-data.py [--require-list] [--require-originals] [--suggest] [--root=<dir>]
       python3 tests/security/repo-data.py --hash < text

Part A (repository rules, always): e-mail addresses outside reserved domains, Message-IDs in mail
header context, IBANs with a valid check digit, international telephone numbers and secrets (private
keys, provider tokens, JWTs, credentials in URLs, password assignments in configuration files). Every
path is checked like a line. Office files (xlsx, docx, ods, odt) are checked through their XML
entries; other binary files are skipped and counted. Third-party code is exempt by path, except for
secrets. An intended value (synthetic, a standard test value, a public project address) is listed in
repo-data-allow.json with file, category, SHA-256 of the canonical value and a reason; phone and IBAN
entries may omit the file and then hold for that value everywhere. An entry that matches nothing
fails the check. Real personal or customer data is replaced, never allowed. --suggest prints the
entries for the current findings with an empty reason, for review before they are added.

Part B (local only): identifiers of a list outside the repository, by default the coordination
folder's repo-data-identifiers.txt or DEWAWI_REPO_DATA_LIST. A line is
"sha256:<hex> n=<tokens> first=<hex>" and holds no plain text; --hash reads the text from stdin and
prints that line. Text is normalised with NFKC and casefold and split into runs of letters and digits;
n consecutive tokens with the same hash are a finding, across line breaks; the line of the first token
is reported. Without a list part B is skipped, unless --require-list is given.

Part C (local only, never in CI): no tracked file is a copy of a test data original. The originals are the files below
/home/ai-dev/work/dewawi-testdaten and /home/ai-dev/work/dewawi-pilot-ergebnisse or the directories of
DEWAWI_REPO_DATA_ORIGINALS (separated by ":"); symbolic links there are not followed. A tracked file is a finding if its Git
blob hash (as git hash-object computes it, without writing an object) is that of an original, or if its file name equals
the name of an original regardless of case; empty files and the generic name README.md count only by content. The hashes
of the originals are cached outside the repository (DEWAWI_REPO_DATA_CACHE, by default ~/.cache/dewawi/repo-data-originals.json,
mode 0600), keyed by a hash of the path with size and modification time, so the cache holds no file name. Without the
directories part C is skipped, unless --require-originals is given. A hash finds only whole copies: extracts, prices and
expected values taken from an original are left to part B.

Parts A and B also check a decoded variant of each line with HTML entities, JSON \\uXXXX escapes and
percent-encoding; a finding only there reports its line. Limits: telephone numbers only in
international form, IBANs only in capitals; binary files (PDF, images including EXIF) are not read;
text in docx can be split over several w:t runs; archive entries over 50 MB count as unreadable. The
working tree is read, so stage 1 runs in a test copy (run.py --in or --commit), never in the shared
checkout, where uncommitted changes of other sessions would count. The identifier list is confidential:
unsalted hashes of short names can be reversed with a dictionary, so it stays local, outside Git and
out of messages.

The output names file, line and category, never a value; a finding in a path shows the path only up to
the segment that holds it, and --suggest leaves such findings out. Exit code 0 pass, 1 findings, 2
configuration error (invalid allowlist, unreadable or invalid list, missing originals with --require-originals, a cache
inside the repository, no Git checkout).
"""
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path
import bisect, hashlib, html, io, json, multiprocessing, os, re, subprocess, sys, unicodedata, urllib.parse, zipfile

DEFAULT_LIST = '/home/ai-dev/work/dewawi-coordination/repo-data-identifiers.txt'
DEFAULT_ORIGINALS = ('/home/ai-dev/work/dewawi-testdaten', '/home/ai-dev/work/dewawi-pilot-ergebnisse')
# Names that the originals share with the repository's own documentation; such a file is compared by content only.
GENERIC_NAMES = ('readme.md',)
ORIGINAL = 'matches a test data original'
# Third-party code and package metadata: their contents are exempt from the data rules of parts A and B, never from the
# secret rules; their paths are checked like all others.
THIRD_PARTY = ('library/Bootstrap/', 'library/FileManager/', 'library/jQuery/', 'library/Leaflet/', 'library/ManagerAssets/',
	'library/MediaManager/', 'library/pChart/', 'library/PdfFonts/', 'library/PHPMailer/', 'library/TinyMCE/', 'library/Zend/',
	'tools/pdf/font-sources/', 'composer.lock', 'tests/documents/fixtures/pdf-engine-candidate.lock')
OFFICE = ('.xlsx', '.docx', '.ods', '.odt')
CATEGORIES = ('email', 'message-id', 'iban', 'phone', 'secret')
FILELESS = ('iban', 'phone')
CONFIG = re.compile(r'(?:^|/)(?:configs?/[^/]+|[^/]*\.(?:ini|env|ya?ml|toml|cfg|conf|properties)|\.env[^/]*)$')

# Addresses are found from their "@" and domain, the local part is read backwards.
AT = re.compile(r'@((?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z]{2,24})(?![\w-])')
LOCAL = re.compile(r'[A-Za-z0-9][A-Za-z0-9._%+-]*$')
HEADER = re.compile(r'message|in-reply-to|references', re.I)
NOT_TLD = {'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico', 'js', 'css', 'php', 'phtml', 'html', 'json', 'map', 'min', 'pdf', 'xml', 'txt', 'md'}
IBAN = re.compile(r'(?<![A-Za-z0-9])([A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,4})?)(?![A-Za-z0-9])')
PHONE_REST = r'(?:[ ./-]?\(0\))?(?:[ ./-]?\d+){1,6}(?![\w-])'
PHONES = (re.compile(r'\+[1-9]\d{0,2}' + PHONE_REST), re.compile(r'00(?:49|43|41)' + PHONE_REST))
SECRETS = {
	'PRIVATE KEY': r'-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-----',
	'AKIA': r'(?<![A-Za-z0-9])AKIA[0-9A-Z]{16}(?![A-Za-z0-9])',
	'ASIA': r'(?<![A-Za-z0-9])ASIA[0-9A-Z]{16}(?![A-Za-z0-9])',
	'gh': r'(?<![A-Za-z0-9])(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{22,})',
	'xox': r'(?<![A-Za-z0-9])xox[abposr]-[A-Za-z0-9-]{10,}',
	'AIza': r'(?<![A-Za-z0-9])AIza[0-9A-Za-z_-]{35}',
	'sk-': r'(?<![A-Za-z0-9])sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}',
	'k_live_': r'(?<![A-Za-z0-9])[sr]k_live_[A-Za-z0-9]{16,}',
	'eyJ': r'(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*',
	# User name and password between the scheme and the host of a URL
	'://': r'(?<=[A-Za-z0-9+.-])://[^\s:/@"\'<>()]+:[^\s/@"\'<>()]+@[A-Za-z0-9.-]+',
}
SECRETS = {marker: re.compile(pattern) for marker, pattern in SECRETS.items()}
ASSIGNMENT = re.compile(r'(?i)(?<![A-Za-z0-9])(?:password|passwd|secret|api[_-]?key|access[_-]?token|client[_-]?secret)["\']?\s*(?:=>|=|:)\s*["\']?([^\s"\'$<>{}%;,]{8,})')
TOKEN = re.compile(r'[^\W_]+')
ENCODED = re.compile(r'&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);?|\\u[0-9a-fA-F]{4}|%[0-9a-fA-F]{2}')
SURROGATES = re.compile(r'\\u([dD][89abAB][0-9a-fA-F]{2})\\u([dD][c-fC-F][0-9a-fA-F]{2})')
ESCAPE = re.compile(r'\\u([0-9a-fA-F]{4})')
LIMIT = 50 * 1024 * 1024


def reserved(domain):
	domain = domain.lower()
	return domain.rsplit('.', 1)[-1] in ('test', 'invalid', 'example', 'localhost') or re.search(r'(?:^|\.)example\.(?:com|org|net)$', domain) is not None


def iban_valid(value):
	return 15 <= len(value) <= 34 and int(''.join(str(int(c, 36)) for c in value[4:] + value[:4])) % 97 == 1


def sha(text):
	return hashlib.sha256(text.encode('utf-8')).hexdigest()


def normalised(text):
	return unicodedata.normalize('NFKC', text).casefold()


def decoded(text):
	"""Return (full, changed) for the text with HTML entities, JSON escapes and percent-encoding decoded line by line: full
	keeps every line, changed only the decoded ones (others empty); both None if nothing is encoded."""
	if not ENCODED.search(text):
		return None, None
	lines, changed = text.split('\n'), []
	for index, line in enumerate(lines):
		if ENCODED.search(line):
			line = SURROGATES.sub(lambda m: chr(0x10000 + (int(m[1], 16) - 0xD800) * 0x400 + int(m[2], 16) - 0xDC00), line)
			line = ESCAPE.sub(lambda m: chr(int(m[1], 16)), line)
			line = urllib.parse.unquote(html.unescape(line), errors='replace')
			# Decoding keeps the line count, so findings keep their line.
			line = re.sub(r'[\r\n\u2028\u2029\x0b\x0c\x1c-\x1e\x85]', ' ', line)
			if line != lines[index]:
				lines[index] = line
				changed.append(index)
	if not changed:
		return None, None
	sparse = [''] * len(lines)
	for index in changed:
		sparse[index] = lines[index]
	return '\n'.join(lines), '\n'.join(sparse)


def list_line(text):
	tokens = TOKEN.findall(normalised(text))
	if not tokens:
		raise SystemExit('no letters or digits in the input')
	return 'sha256:%s n=%d first=%s' % (sha(' '.join(tokens)), len(tokens), sha(tokens[0]))


def findings_a(text, third_party, config):
	"""Yield (offset, category, canonical value) for one text."""
	if not third_party:
		for match in AT.finditer(text):
			domain, start, end = match[1], match.start(), match.end()
			# A file name such as icon@2x.png is no address, one such as offer-a@shop.test.pdf still holds one.
			while '.' in domain and domain.rsplit('.', 1)[-1].lower() in NOT_TLD:
				domain = domain.rsplit('.', 1)[0]
			local = LOCAL.search(text, max(0, start - 64), start)
			if not local or '.' not in domain or not domain.rsplit('.', 1)[-1].isalpha() or reserved(domain):
				continue
			begin = local.start()
			header = text[begin - 1:begin] == '<' and text[end:end + 1] == '>' and HEADER.search(text, text.rfind('\n', 0, begin) + 1, begin)
			yield begin, 'message-id' if header else 'email', (local[0] + '@' + domain).lower()
		for match in IBAN.finditer(text):
			value = match[1].replace(' ', '')
			if iban_valid(value):
				yield match.start(), 'iban', value
		for pattern in PHONES:
			for match in pattern.finditer(text):
				before = text[match.start() - 1:match.start()]
				digits = re.sub(r'\D', '', match[0].replace('(0)', '')).lstrip('0')
				if not (before and (before.isalnum() or before in '_+/.-')) and 9 <= len(digits) <= 15:
					yield match.start(), 'phone', digits
	for marker, pattern in SECRETS.items():
		if marker in text:
			for match in pattern.finditer(text):
				yield match.start(), 'secret', match[0]
	if config:
		for match in ASSIGNMENT.finditer(text):
			yield match.start(), 'secret', match[1]


class Identifiers:
	"""Part B: hashed token sequences."""

	def __init__(self, path):
		self.full, self.first, self.cache = {}, set(), {}
		for number, line in enumerate(path.read_text(encoding='utf-8').splitlines(), 1):
			line = line.strip()
			if not line or line.startswith('#'):
				continue
			match = re.fullmatch(r'sha256:([0-9a-f]{64}) n=([1-9]\d?) first=([0-9a-f]{64})', line)
			if not match:
				raise ValueError('line %d is not "sha256:<hex> n=<tokens> first=<hex>"' % number)
			self.full.setdefault(int(match[2]), set()).add(match[1])
			self.first.add(match[3])
		self.count = sum(len(v) for v in self.full.values())

	def hashed(self, token):
		value = self.cache.get(token)
		if value is None:
			value = self.cache[token] = sha(token)
		return value

	def candidate(self, normal):
		"""Return the tokens of a normalised text that are the first token of a listed sequence."""
		return {t for t in set(TOKEN.findall(normal)) if self.hashed(t) in self.first}

	def offsets(self, normal, ascii, present):
		"""Yield (line, offset) of each listed token sequence in the token stream of a whole normalised text; present are its
		first tokens from candidate(). The offset is exact in ASCII and the line start otherwise."""
		tokens = TOKEN.findall(normal)
		hits = [i for i, token in enumerate(tokens) if token in present and any(i + n <= len(tokens) and sha(' '.join(tokens[i:i + n])) in hashes for n, hashes in self.full.items())]
		if not hits:
			return
		starts = [m.start() for m in TOKEN.finditer(normal)]
		newlines = [m.start() for m in re.finditer('\n', normal)]
		for index in hits:
			line = bisect.bisect_left(newlines, starts[index])
			yield line + 1, starts[index] if ascii else (newlines[line - 1] + 1 if line else 0)


def blob(data):
	"""The Git blob hash of some bytes, as git hash-object computes it."""
	return hashlib.sha1(b'blob %d\0' % len(data) + data).hexdigest()


class Originals:
	"""Part C: the blob hashes and file names of the test data originals."""

	def __init__(self, directories, cache_path):
		try:
			cache = json.loads(cache_path.read_text())['entries']
		except (OSError, ValueError, KeyError, TypeError):
			cache = {}
		entries, self.blobs, self.names, self.count = {}, set(), set(), 0
		for directory in directories:
			for folder, _, files in os.walk(directory):
				for file in files:
					path = os.path.join(folder, file)
					if os.path.islink(path) or not os.path.isfile(path):
						continue
					stat = os.stat(path)
					key = sha(os.path.abspath(path))
					known = cache.get(key)
					if not (isinstance(known, list) and known[:2] == [stat.st_size, stat.st_mtime_ns]):
						digest = hashlib.sha1(b'blob %d\0' % stat.st_size)
						with open(path, 'rb') as handle:
							for chunk in iter(lambda: handle.read(1 << 20), b''):
								digest.update(chunk)
						known = [stat.st_size, stat.st_mtime_ns, digest.hexdigest()]
					entries[key] = known
					self.count += 1
					self.blobs.add(known[2])
					if file.casefold() not in GENERIC_NAMES:
						self.names.add(file.casefold())
		cache_path.parent.mkdir(parents=True, exist_ok=True)
		temporary = cache_path.with_name(cache_path.name + '.%d.tmp' % os.getpid())
		with os.fdopen(os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), 'w') as handle:
			json.dump({'entries': entries}, handle)
		os.replace(temporary, cache_path)

	def match(self, name, data):
		return bool(data) and blob(data) in self.blobs or os.path.basename(name).casefold() in self.names


def texts(root, name, data):
	"""Yield (label, text) for a tracked file; None marks a skipped binary file."""
	if name.lower().endswith(OFFICE):
		with zipfile.ZipFile(io.BytesIO(data)) as archive:
			for entry in archive.infolist():
				if entry.filename.endswith(('.xml', '.rels')):
					if entry.file_size > LIMIT:
						raise OSError('archive entry over the size limit')
					yield name + '!' + entry.filename, archive.read(entry).decode('utf-8', 'replace')
		return
	if b'\0' in data[:8192]:
		yield name, None
		return
	yield name, data.decode('utf-8', 'replace')


IDENTIFIERS = ORIGINALS = None


def scan(root, names):
	"""Return (findings, files, office, binary) for some tracked files; a finding is (file, label, line, category, sha256)."""
	findings, files, office, binary = [], 0, 0, 0
	for name in names:
		path = root / name
		if not path.exists() and not path.is_symlink():
			continue
		files += 1
		third_party, config = name.startswith(THIRD_PARTY), CONFIG.search(name) is not None
		office += name.lower().endswith(OFFICE)
		items = [(None, name)]
		try:
			data = os.readlink(path).encode() if path.is_symlink() else path.read_bytes()
			if ORIGINALS and ORIGINALS.match(name, data):
				findings.append((name, name, 0, ORIGINAL, ''))
			items += list(texts(root, name, data))
		except (OSError, zipfile.BadZipFile) as error:
			findings.append((name, name, 0, 'unreadable', ''))
		for label, text in items:
			if text is None:
				binary += 1
				continue
			newlines = None
			def where(offset, line=None):
				"""Return (label, line); a path is shown up to the segment with the finding, never with the value."""
				nonlocal newlines
				if label is None:
					return name[:name.rfind('/', 0, offset) + 1] + '<…> (path)', 0
				if line is None:
					if newlines is None:
						newlines = [m.start() for m in re.finditer('\n', text)]
					line = bisect.bisect_left(newlines, offset) + 1
				return label, line
			full, changed = decoded(text)
			# Part A reads only the decoded lines, part B the whole decoded stream. Offsets of a decoded variant are not those
			# of the text: its findings report the line, and in a path mask the whole path.
			# Part B reads a stream only if it holds the first token of a listed sequence; the whole decoded stream only
			# matters where the text or its decoded lines hold one.
			normal = lambda value: value.lower() if value.isascii() else normalised(value)
			streams = []
			if IDENTIFIERS and (label is None or not third_party):
				raw = normal(text)
				present = IDENTIFIERS.candidate(raw)
				if present:
					streams.append((text, raw, present))
				if full is not None:
					present |= IDENTIFIERS.candidate(normal(changed))
					if present:
						streams.append((full, normal(full), present))
			for variant in (text, changed):
				if variant is None:
					continue
				exact = variant is text
				for offset, category, value in findings_a(variant, third_party and label is not None, config and label is not None):
					findings.append((name, *(where(offset) if exact else where(0, None if label is None else variant.count('\n', 0, offset) + 1)), category, sha(value)))
			for variant, stream, present in streams:
				exact = variant is text
				for line, offset in IDENTIFIERS.offsets(stream, variant.isascii(), present):
					findings.append((name, *(where(offset, line) if exact else where(0, None if label is None else line)), 'identifier', ''))
	return findings, files, office, binary


def main(argv):
	global IDENTIFIERS, ORIGINALS
	if '--hash' in argv:
		print(list_line(sys.stdin.read()))
		return 0
	root = Path(next((a.split('=', 1)[1] for a in argv if a.startswith('--root=')), Path(__file__).resolve().parents[2]))
	allow_path = root / 'tests/security/repo-data-allow.json'
	try:
		allow = json.loads(allow_path.read_text(encoding='utf-8'))['entries']
		for index, entry in enumerate(allow):
			if not isinstance(entry, dict) or set(entry) - {'file'} != {'category', 'sha256', 'reason'} or entry['category'] not in CATEGORIES \
					or not re.fullmatch(r'[0-9a-f]{64}', str(entry['sha256'])) or not str(entry['reason']).strip() \
					or ('file' in entry and not (isinstance(entry['file'], str) and entry['file'])) or ('file' not in entry and entry['category'] not in FILELESS):
				raise ValueError('invalid entry %d' % index)
	except (OSError, ValueError, KeyError, TypeError) as error:
		print('ERROR: allowlist %s: %s' % (allow_path.name, error if isinstance(error, ValueError) else type(error).__name__))
		return 2
	list_path = Path(os.environ.get('DEWAWI_REPO_DATA_LIST') or DEFAULT_LIST)
	if list_path.exists() or '--require-list' in argv:
		try:
			IDENTIFIERS = Identifiers(list_path)
		except (OSError, ValueError, UnicodeDecodeError) as error:
			print('ERROR: identifier list: %s' % (error if isinstance(error, ValueError) else type(error).__name__))
			return 2

	directories = [d for d in (os.environ['DEWAWI_REPO_DATA_ORIGINALS'].split(':') if os.environ.get('DEWAWI_REPO_DATA_ORIGINALS') else DEFAULT_ORIGINALS) if d]
	if '--require-originals' in argv and not all(os.path.isdir(d) for d in directories):
		print('ERROR: test data originals: a directory is missing')
		return 2
	cache_path = Path(os.environ.get('DEWAWI_REPO_DATA_CACHE') or Path(os.environ.get('XDG_CACHE_HOME') or Path.home() / '.cache') / 'dewawi/repo-data-originals.json')
	if any(os.path.isdir(d) for d in directories):
		if cache_path.resolve().is_relative_to(root.resolve()):
			print('ERROR: the cache of part C lies inside the repository')
			return 2
		try:
			ORIGINALS = Originals([d for d in directories if os.path.isdir(d)], cache_path)
		except OSError as error:
			print('ERROR: test data originals: %s' % type(error).__name__)
			return 2

	try:
		names = [n for n in subprocess.run(['git', '-C', str(root), 'ls-files', '-z'], capture_output=True, check=True).stdout.decode('utf-8', 'surrogateescape').split('\0') if n]
	except (OSError, subprocess.CalledProcessError):
		print('ERROR: %s is no Git checkout' % root)
		return 2
	workers = max(1, min(8, os.cpu_count() or 1))
	with ProcessPoolExecutor(workers, mp_context=multiprocessing.get_context('fork')) as pool:
		results = list(pool.map(scan, [root] * (workers * 4), [names[i::workers * 4] for i in range(workers * 4)]))
	files, office, binary = (sum(r[i] for r in results) for i in (1, 2, 3))
	used, findings, suggested = set(), set(), {}
	for name, label, line, category, digest in (f for r in results for f in r[0]):
		match = next((i for i, e in enumerate(allow) if e['category'] == category and e['sha256'] == digest and e.get('file', name) == name), None)
		if match is None:
			findings.add((label, line, category))
			if category in CATEGORIES and line:
				entry = {'category': category, 'sha256': digest, 'reason': ''} if category in FILELESS else {'file': name, 'category': category, 'sha256': digest, 'reason': ''}
				suggested[json.dumps(entry, sort_keys=True)] = entry
		else:
			used.add(match)
	if '--suggest' in argv:
		print(json.dumps(sorted(suggested.values(), key=lambda e: (e['category'], e.get('file', ''), e['sha256'])), indent='\t'))
		return 1 if suggested else 0
	stale = [i for i in range(len(allow)) if i not in used]
	part_b = 'part B %d identifiers' % IDENTIFIERS.count if IDENTIFIERS else 'part B skipped (no list)'
	part_b += ', part C %d originals' % ORIGINALS.count if ORIGINALS else ', part C skipped (no originals)'
	for label, line, category in sorted(findings):
		print(('%s:%d %s' if line else '%s %s') % ((label, line, category) if line else (label, category)))
	for index in stale:
		print('allowlist entry %d (%s, %s) matches nothing' % (index, allow[index].get('file', 'any file'), allow[index]['category']))
	if findings or stale:
		print('FAIL: %d findings and %d unused allowlist entries in %d files; %s' % (len(findings), len(stale), files, part_b))
		return 1
	print('PASS: %d files (%d office, %d binary skipped), %d allowlisted values, %s' % (files, office, binary, len(allow), part_b))
	return 0


if __name__ == '__main__':
	sys.exit(main(sys.argv[1:]))
