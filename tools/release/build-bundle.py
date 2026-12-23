"""Build the verified consolidated SQL update of one release commit.

Usage: python3 tools/release/build-bundle.py <commit> <from>-<to> <output-directory>

Exports exactly the tracked files of <commit> (never the working tree) and refuses
unless the transition is the last one of the catalog, <to> equals the version label,
and the snapshot reference of that version matches structure.sql/data.sql and covers
the whole catalog. The bundle is generated twice through tools/migrate.php; both
must be byte-identical. Writes update-<from>-<to>.sql with a .sha256 file and never
overwrites existing files. Needs no database. Nothing is published.
"""
from pathlib import Path
import hashlib, json, re, shutil, subprocess, sys, tempfile

root = Path(__file__).resolve().parents[2]
if len(sys.argv) != 4 or not re.fullmatch(r'(\d+\.\d+\.\d+)-(\d+\.\d+\.\d+)', sys.argv[2]):
    sys.exit(__doc__)
commit = subprocess.check_output(['git', 'rev-parse', '--verify', sys.argv[1] + '^{commit}'], cwd=root, text=True).strip()
transition = sys.argv[2]
start, version = transition.split('-')
target = Path(sys.argv[3]).resolve()
name = f'update-{transition}.sql'

# The Inspector validates the catalog and evaluates which catalog prefix each snapshot reference covers.
INSPECT = r'''
require 'tools/migrations/Inspector.php';
$inspector = new class(null, getcwd() . '/install/config/migrations') extends DewawiMigrationInspector {
    public function report(): array { return ['catalog' => array_keys($this->catalog), 'transitions' => array_keys($this->transitions), 'snapshots' => array_map(static fn($s) => $s['covers'] === null ? null : array_keys($s['covers']), $this->snapshots)]; }
};
echo json_encode($inspector->report(), JSON_THROW_ON_ERROR);
'''


def fail(message):
    sys.exit('bundle failed: ' + message)


for path in [target/name, target/(name + '.sha256')]:
    if path.exists():
        fail(f'{path} exists')
work = Path(tempfile.mkdtemp(prefix='dewawi-bundle-'))
try:
    tree = work/'dewawi'
    tree.mkdir()
    archive = subprocess.run(['git', 'archive', '--format=tar', commit], cwd=root, check=True, capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(tree)], input=archive, check=True)
    label = re.search(r"'([0-9]+\.[0-9]+\.[0-9]+)'", (tree/'configs/version.php').read_text())
    if not label or label[1] != version:
        fail(f'configs/version.php is {label[1] if label else "unlabelled"}, not {version}')

    result = subprocess.run(['php', '-r', INSPECT], cwd=tree, capture_output=True, text=True)
    if result.returncode:
        fail('the migration catalog is invalid: ' + (result.stdout + result.stderr).strip())
    report = json.loads(result.stdout)
    if not report['transitions'] or report['transitions'][-1] != transition:
        fail(f'{transition} is not the last transition of the catalog ({", ".join(report["transitions"])})')
    snapshot = tree/f'tools/migrations/snapshots/{version}.json'
    if not snapshot.is_file():
        fail(f'snapshot reference {version}.json is missing')
    sources = {file: hashlib.sha256((tree/'install/config'/file).read_bytes()).hexdigest() for file in ['structure.sql', 'data.sql']}
    if json.loads(snapshot.read_text()).get('sources') != sources:
        fail(f'snapshot reference {version}.json does not match structure.sql/data.sql')
    if report['snapshots'].get(f'snapshot/{version}') != report['catalog']:
        fail(f'snapshot reference {version}.json does not cover the whole catalog')

    # Two independent generations must be byte-identical and match the digest migrate.php reports.
    contents = []
    for run in ['first', 'second']:
        output = work/run
        result = subprocess.run(['php', 'tools/migrate.php', '--command=bundle', f'--transition={transition}', f'--output={output}'], cwd=tree, capture_output=True, text=True)
        if result.returncode:
            fail('tools/migrate.php refused the bundle: ' + (result.stdout + result.stderr).strip())
        content = output.read_bytes()
        if json.loads(result.stdout)['bundle_sha256'] != hashlib.sha256(content).hexdigest():
            fail('the reported bundle checksum does not match the written file')
        contents.append(content)
    if contents[0] != contents[1]:
        fail('two generations of the bundle differ')

    digest = hashlib.sha256(contents[0]).hexdigest()
    target.mkdir(parents=True, exist_ok=True)
    with open(target/name, 'xb') as file:
        file.write(contents[0])
    with open(target/(name + '.sha256'), 'x') as file:
        file.write(f'{digest}  {name}\n')
    print(f'{target/name}\nsha256 {digest}\ncommit {commit}\nmigrations {sum(1 for line in contents[0].decode().splitlines() if line.startswith("-- migration "))}')
finally:
    shutil.rmtree(work)
