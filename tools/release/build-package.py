"""Build a reproducible DEWAWI installation package from one committed revision.

Usage: python3 tools/release/build-package.py <commit> <output-directory>

Exports exactly the tracked files of <commit> (never the working tree), installs
the locked runtime libraries with Composer into vendor/ and writes
dewawi-<label>-<commit>.zip with a .sha256 file. Composer is needed only here;
the package installs without Composer or SSH. Nothing is published.
"""
from pathlib import Path
import hashlib, json, os, re, shutil, subprocess, sys, tempfile, time, zipfile

root = Path(__file__).resolve().parents[2]
if len(sys.argv) != 3:
    sys.exit(__doc__)
commit = subprocess.check_output(['git', 'rev-parse', '--verify', sys.argv[1] + '^{commit}'], cwd=root, text=True).strip()
target = Path(sys.argv[2]).resolve()
target.mkdir(parents=True, exist_ok=True)

# Development-only content. tests/ is dropped except files that runtime tools require.
EXCLUDE = ['.claude', '.gitignore', 'AGENTS.md', 'tests', 'tools/release']
RUNTIME_TESTS = ['tests/documents/document-recovery.php', 'tests/documents/document-review.php',
                 'tests/documents/document-archive-migration.php']


def fail(message):
    sys.exit('build failed: ' + message)


work = Path(tempfile.mkdtemp(prefix='dewawi-package-'))
try:
    tree = work/'dewawi'
    tree.mkdir()
    archive = subprocess.run(['git', 'archive', '--format=tar', commit], cwd=root, check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(tree)], input=archive, check=True)
    label = re.search(r"'([0-9]+\.[0-9]+\.[0-9]+)'", (tree/'configs/version.php').read_text())
    label = label[1] if label else fail('configs/version.php has no version label')
    # Installation secrets and operator settings are never part of a package, even if tracked by mistake.
    for private in ['configs/mail-credentials.key', 'configs/mail.ini', 'configs/site.ini', 'configs/database.ini']:
        if (tree/private).exists():
            fail(f'{private} must not be committed')

    # The release snapshot reference must describe exactly these installation sources.
    sources = {name: hashlib.sha256((tree/'install/config'/name).read_bytes()).hexdigest() for name in ['structure.sql', 'data.sql']}
    snapshots = [json.loads(p.read_text()) for p in sorted((tree/'tools/migrations/snapshots').glob('*.json'))]
    if not any(s.get('sources') == sources for s in snapshots):
        fail('no tools/migrations/snapshots reference matches structure.sql/data.sql; regenerate it with tools/release/snapshot-reference.py')

    env = dict(os.environ, COMPOSER_NO_INTERACTION='1', COMPOSER_ALLOW_SUPERUSER='0')
    subprocess.run(['composer', 'install', '--no-dev', '--prefer-dist', '--no-scripts', '--no-plugins', '--no-progress', '--optimize-autoloader'], cwd=tree, env=env, check=True)
    subprocess.run(['composer', 'validate', '--no-check-publish', '--no-check-all'], cwd=tree, env=env, check=True, capture_output=True)
    if not (tree/'vendor/autoload.php').is_file():
        fail('vendor/autoload.php missing after composer install')

    kept = {path: (tree/path).read_bytes() for path in RUNTIME_TESTS}
    for path in EXCLUDE:
        target_path = tree/path
        if target_path.is_dir():
            shutil.rmtree(target_path)
        elif target_path.exists():
            target_path.unlink()
    for path, data in kept.items():
        (tree/path).parent.mkdir(parents=True, exist_ok=True)
        (tree/path).write_bytes(data)
    # Every tests/ path required by a packaged PHP file must be present.
    for php in tree.rglob('*.php'):
        if 'vendor' in php.relative_to(tree).parts:
            continue
        for match in re.findall(r"require(?:_once)?\s+dirname\(__DIR__\)\s*\.\s*'/(tests/[^']+)'", php.read_text(errors='replace')):
            if not (tree/match).is_file():
                fail(f'{php.relative_to(tree)} requires {match}, which is not packaged')
    # Every local runtime file a view, layout or installer page names literally must be packaged, and so
    # must the fonts, icons and pictures of those stylesheets. Names built from variables are not checked.
    asset = r'(?:library|js|css|images|img|fonts)/[A-Za-z0-9_./-]+\.(?:js|css|png|jpe?g|gif|svg|ico|webp|woff2?|ttf|eot)'
    literal = re.compile(r"""(?:baseUrl\(\);?\s*\?>\s*|baseUrl\(\)\s*\.\s*['"]|baseUrl\(['"]|href=["']|src=["'])/?(""" + asset + ')')
    missing, sheets = set(), set()
    for base, views in [(tree, tree.glob('application/**/*.ph*')), (tree/'install', tree.glob('install/*.php')), (tree/'install', tree.glob('install/templates/*.php'))]:
        for view in views:
            for match in literal.finditer(view.read_text(errors='replace')):
                if not (base/match[1]).is_file():
                    missing.add(f'{view.relative_to(tree)}: {match[1]}')
                elif match[1].endswith('.css'):
                    sheets.add(base/match[1])
    for sheet in sheets:
        for match in re.finditer(r"""url\(\s*['"]?(?!data:|https?:|//|#)([^'")?#]+)""", sheet.read_text(errors='replace')):
            if not (sheet.parent/match[1]).resolve().is_file():
                missing.add(f'{sheet.relative_to(tree)}: {match[1]}')
    if missing:
        fail('referenced runtime files are not packaged:\n' + '\n'.join(sorted(missing)))

    # Deterministic ZIP: sorted entries, commit timestamp, normalized permissions.
    stamp = int(subprocess.check_output(['git', 'show', '-s', '--format=%ct', commit], cwd=root, text=True))
    date = tuple(time.gmtime(max(stamp, 315532800))[:6])
    name = f'dewawi-{label}-{commit[:8]}'
    package = target/(name + '.zip')
    if package.exists():
        fail(f'{package} exists')
    entries = sorted(p for p in tree.rglob('*') if p.is_file() or p.is_symlink())
    with zipfile.ZipFile(package, 'x', zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for path in entries:
            if path.is_symlink():
                fail(f'symbolic link {path.relative_to(tree)} cannot be packaged')
            info = zipfile.ZipInfo('dewawi/' + path.relative_to(tree).as_posix(), date)
            info.external_attr = (0o100755 if os.access(path, os.X_OK) else 0o100644) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(info, path.read_bytes(), compresslevel=9)
    digest = hashlib.sha256(package.read_bytes()).hexdigest()
    (target/(name + '.zip.sha256')).write_text(f'{digest}  {package.name}\n')
    print(f'{package}\nsha256 {digest}\ncommit {commit}\nfiles {len(entries)}')
finally:
    shutil.rmtree(work)
