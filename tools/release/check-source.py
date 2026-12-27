"""Check the source code archive of one committed revision, the form in which a release is published.

Usage: python3 tools/release/check-source.py <commit>

Extracts `git archive <commit>` (never the working tree) into a temporary directory, checks the tracked files and
installs the locked runtime libraries there with `composer install --no-dev`, as an operator does after unpacking.
Builds, keeps and publishes nothing. Exit code 0 pass, 1 findings.
"""
from pathlib import Path
import hashlib, json, os, re, shutil, subprocess, sys, tempfile

root = Path(__file__).resolve().parents[2]
if len(sys.argv) != 2:
    sys.exit(__doc__)
commit = subprocess.check_output(['git', 'rev-parse', '--verify', sys.argv[1] + '^{commit}'], cwd=root, text=True).strip()
findings = []

# Installation secrets, operator settings and keys are never tracked, also not by mistake (all private entries of
# .gitignore, local agent settings, environment files except samples, keys and certificates).
PRIVATE = re.compile(r'''^(?:configs/(?:database\.ini|mail\.ini|site\.ini|magento\.ini|albis\.env|update-storage[^/]*\.json
    |mail-credentials\.key[^/]*)|(?:.*/)?\.claude(?:/.*)?|(?:.*/)?(?![^/]*\.sample\.env$)[^/]*\.env|.*\.(?:pem|key)
    |(?:.*/)?id_(?:rsa|dsa|ecdsa|ed25519)[^/]*)$''', re.X)
# Every tests/ path that a runtime PHP file requires must stay in the archive (e.g. after an export-ignore).
REQUIRE = re.compile(r"require(?:_once)?\s+dirname\(__DIR__\)\s*\.\s*'/(tests/[^']+)'")
# Every local runtime file a view, layout or installer page names literally must exist, and so must the fonts, icons
# and pictures of those stylesheets. Names built from variables are not checked.
ASSET = r'(?:library|js|css|images|img|fonts)/[A-Za-z0-9_./-]+\.(?:js|css|png|jpe?g|gif|svg|ico|webp|woff2?|ttf|eot)'
LITERAL = re.compile(r"""(?:baseUrl\(\);?\s*\?>\s*|baseUrl\(\)\s*\.\s*['"]|baseUrl\(['"]|href=["']|src=["'])/?(""" + ASSET + ')')
URL = re.compile(r"""url\(\s*['"]?(?!data:|https?:|//|#)([^'")?#]+)""")

# Only regular files and executables: no symbolic links (120000) and no submodules (160000).
entries = subprocess.check_output(['git', 'ls-tree', '-r', '-z', '--full-tree', commit], cwd=root, text=True).split('\0')
for entry in filter(None, entries):
    meta, path = entry.split('\t', 1)
    mode = meta.split(' ')[0]
    if mode not in ('100644', '100755'):
        findings.append(f'{path}: mode {mode} (symbolic link or submodule)')
    if PRIVATE.match(path):
        findings.append(f'{path}: private file is tracked')
    if path.startswith('vendor/'):
        findings.append(f'{path}: vendor/ is tracked; it is installed with composer install --no-dev')

work = Path(tempfile.mkdtemp(prefix='dewawi-source-'))
try:
    tree = work/'dewawi'
    tree.mkdir()
    archive = subprocess.run(['git', 'archive', '--format=tar', commit], cwd=root, check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(tree)], input=archive, check=True)

    # The snapshot reference of a release describes exactly the installation sources of the archive.
    sources = {name: hashlib.sha256((tree/'install/config'/name).read_bytes()).hexdigest() for name in ['structure.sql', 'data.sql']}
    if not any(json.loads(p.read_text()).get('sources') == sources for p in (tree/'tools/migrations/snapshots').glob('*.json')):
        findings.append('no tools/migrations/snapshots reference matches structure.sql/data.sql')

    # Composer runs no code of the project or of packages: no scripts, no extra repositories, no plugins.
    manifest = json.loads((tree/'composer.json').read_text())
    for key in ('scripts', 'repositories'):
        if key in manifest:
            findings.append(f'composer.json defines {key}')
    if manifest.get('config', {}).get('allow-plugins', {}) not in ({}, False):
        findings.append('composer.json allows plugins')
    lock = json.loads((tree/'composer.lock').read_text())
    for package in lock.get('packages', []) + lock.get('packages-dev', []):
        if package.get('type') == 'composer-plugin':
            findings.append(f"composer.lock contains the plugin {package['name']}")
    env = dict(os.environ, COMPOSER_NO_INTERACTION='1', COMPOSER_ALLOW_SUPERUSER='0')
    for command in (['validate', '--strict', '--no-check-publish', '--no-check-all'],
                    ['install', '--no-dev', '--prefer-dist', '--no-scripts', '--no-plugins', '--no-progress']):
        result = subprocess.run(['composer', *command], cwd=tree, env=env, capture_output=True, text=True)
        if result.returncode:
            findings.append(f'composer {command[0]} failed:\n{result.stdout}{result.stderr}')
    if not (tree/'vendor/autoload.php').is_file():
        findings.append('vendor/autoload.php missing after composer install --no-dev')

    for php in tree.rglob('*.php'):
        if 'vendor' in php.relative_to(tree).parts:
            continue
        for match in REQUIRE.findall(php.read_text(errors='replace')):
            if not (tree/match).is_file():
                findings.append(f'{php.relative_to(tree)} requires {match}, which is not in the archive')
    sheets = set()
    for base, views in [(tree, tree.glob('application/**/*.ph*')), (tree/'install', tree.glob('install/*.php')), (tree/'install', tree.glob('install/templates/*.php'))]:
        for view in views:
            for match in LITERAL.finditer(view.read_text(errors='replace')):
                if not (base/match[1]).is_file():
                    findings.append(f'{view.relative_to(tree)}: {match[1]} is not in the archive')
                elif match[1].endswith('.css'):
                    sheets.add(base/match[1])
    for sheet in sheets:
        for match in URL.finditer(sheet.read_text(errors='replace')):
            if not (sheet.parent/match[1]).resolve().is_file():
                findings.append(f'{sheet.relative_to(tree)}: {match[1]} is not in the archive')
finally:
    shutil.rmtree(work)

for finding in findings:
    print('FAIL: ' + finding)
print(('FAIL: %d findings' % len(findings)) if findings else f'PASS: source archive of {commit}')
sys.exit(1 if findings else 0)
