#!/usr/bin/env python3
"""Check the suite list tests/suites.json against the tracked test scripts; no database, server or browser.

    python3 -B tests/infrastructure/suites.py

Every tracked tests/**/*.py and *.php is listed exactly once: as a suite, as a part with the script that runs it, or as
other (module, helper, tool, report). A part's parent names it and its chain ends in a suite or in a module or helper a
suite loads; every module and helper is used by a test script, and no script of tests/security is a tool or report. No
call is listed twice, requires names an exclusive suite, the exclusive suites are the serial suites of tests/run.py (a serial
part belongs to a suite whose serial variant is listed), and
the security block of tests/README.md is marked.
"""
import ast
import json
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OPTIONS = {'exclusive': bool, 'security': bool, 'matrix': bool, 'repeats': bool, 'release': bool, 'paid': bool, 'runs': list, 'release_runs': list,
           'requires': list, 'local_args': list, 'may_skip': bool}
# Chains that may end in a tool or report instead of a suite; none at present, each one would be a decision of its own.
TOOL_ENDS = set()
KINDS = ('module', 'helper', 'tool', 'report')
SECURITY = {'tests/security/auth-http.py', 'tests/security/tenant-access-http.py', 'tests/security/csrf-http.py', 'tests/security/session-http.py',
            'tests/security/route-canonical-http.py', 'tests/security/stored-output.php', 'tests/security/html-sanitizer.php',
            'tests/security/shop-checkout-db.py'}

failures = []


def check(condition, message):
    if not condition:
        failures.append(message)


manifest = json.loads((ROOT / 'tests/suites.json').read_text())
check(set(manifest) == {'about', 'suites', 'parts', 'other'}, f'Unexpected sections: {sorted(manifest)}')
suites, parts, other = manifest.get('suites', {}), manifest.get('parts', {}), manifest.get('other', {})
tracked = set(subprocess.check_output(['git', '-C', str(ROOT), 'ls-files', '--', 'tests/*.py', 'tests/*.php'], text=True).split())

listed = list(suites) + list(parts) + list(other)
check(len(listed) == len(set(listed)), f'Listed more than once: {sorted({f for f in listed if listed.count(f) > 1})}')
check(not tracked - set(listed), f'Not in tests/suites.json: {sorted(tracked - set(listed))}')
check(not set(listed) - tracked, f'Listed but not tracked: {sorted(set(listed) - tracked)}')

for path, options in suites.items():
    check(isinstance(options, dict) and all(key in OPTIONS and isinstance(value, OPTIONS[key]) for key, value in options.items()),
          f'{path}: unknown or malformed options {options}')
    for key in ('runs', 'release_runs', 'local_args', 'requires'):
        value = options.get(key, [])
        check(all(isinstance(run, list) and all(isinstance(word, str) for word in run) for run in value) if key.endswith('runs') else all(isinstance(word, str) for word in value),
              f'{path}: {key} must hold argument lists')
    runs = [tuple(run) for run in options.get('runs', [[]]) + options.get('release_runs', [])]
    check(all(re.fullmatch(r'\{tmp:dewawi-[A-Za-z0-9_-]+\}', placeholder) for run in runs for word in run for placeholder in re.findall(r'\{tmp:[^}]*\}', word)),
          f'{path}: a {{tmp:...}} placeholder must name a prefix dewawi-<letters, digits, _ or ->')
    check(len(runs) == len(set(runs)), f'{path}: a call is listed twice')
    for name in options.get('requires', []):
        check(suites.get(name, {}).get('exclusive') and not suites.get(name, {}).get('requires'), f'{path}: requires {name}, which is no exclusive suite of its own')

texts = {path: (ROOT / path).read_text(errors='replace') for path in tracked}
# The modules and helpers a suite loads, also through its parts and through other modules and helpers.
shared = [path for path, kind in other.items() if kind in ('module', 'helper')]
names = {path: re.compile(rf'(?<![\w-]){re.escape(Path(path).name)}\b|(?<![\w-]){re.escape(Path(path).stem.replace("-", "_"))}\b') for path in shared}
def chain_end(path):
    seen, current = {path}, parts[path]
    while current in parts and current not in seen:
        seen.add(current)
        current = parts[current]
    return current


loaded = set(suites) | {part for part in parts if chain_end(part) in suites}
while True:
    more = {path for path in shared if path not in loaded and any(names[path].search(texts.get(user, '')) for user in loaded if user != path)}
    if not more:
        break
    loaded |= more
for path, parent in parts.items():
    current = chain_end(path)
    check(current in suites or current in loaded and other.get(current) in ('module', 'helper') or path in TOOL_ENDS,
          f'{path}: its chain does not end in a suite or in a module or helper a suite loads ({parent} -> {current})')
    if parent in tracked:
        check(re.search(rf'(?<![\w-]){re.escape(Path(path).name)}\b', (ROOT / parent).read_text(errors='replace')) or Path(parent).with_suffix('') == Path(path).with_suffix('')
              or Path(parent).name == 'run.py' and Path(path).parent == Path(parent).parent, f'{path}: its parent {parent} does not name it')

for path, kind in other.items():
    check(not (path.startswith('tests/security/') and kind in ('tool', 'report')), f'{path}: a script of tests/security is a suite, part, module or helper, not a {kind}')
for path, kind in other.items():
    check(kind in KINDS, f'{path}: unknown kind {kind}')
    if kind in ('module', 'helper') and path in tracked:
        name = re.compile(rf'(?<![\w-]){re.escape(Path(path).name)}\b|(?<![\w-]){re.escape(Path(path).stem.replace("-", "_"))}\b')
        check(any(name.search(text) for user, text in texts.items() if user != path), f'{path}: no test script uses this {kind}')

run_py = (ROOT / 'tests/run.py').read_text()
serial = set(re.findall(r"'(tests/[^']+)'", re.search(r'SERIAL = \(([^)]*)\)', run_py).group(1)))
variants = ast.literal_eval(re.search(r'SERIAL_VARIANTS = (\{[^}]*\})', run_py).group(1))
check({path for path, options in suites.items() if options.get('exclusive')} == serial & set(suites), f'Exclusive suites differ from the suites in SERIAL of tests/run.py: {sorted(serial & set(suites))}')
# A serial script that is no suite of its own is a part of a suite whose serial variant (SERIAL_VARIANTS) is a listed call.
for path in sorted(serial - set(suites)):
    parent = parts.get(path)
    check(parent in variants and any(variants[parent] in run for run in suites.get(parent, {}).get('runs', [])),
          f'{path}: serial in tests/run.py, but neither a suite nor a part of a suite whose serial variant is listed')
check(SECURITY <= {path for path, options in suites.items() if options.get('security')}, f'Security block not marked: {sorted(SECURITY)}')

if failures:
    print('\n'.join(failures))
    print(f'FAIL: {len(failures)} suite list checks')
    sys.exit(1)
print(f'PASS: {len(tracked)} test scripts listed: {len(suites)} suites, {len(parts)} parts, {len(other)} others; chains end in suites or in modules and helpers a suite loads, '
      f'parents name their parts, modules and helpers used, no tool or report in tests/security, no call twice, requires on exclusive suites, '
      f'exclusive suites match tests/run.py, security block marked')
