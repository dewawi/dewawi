"""Stage 1 without a database: every release tag's migrations, registry, snapshot references, baseline and bundles stay
as published, each snapshot reference describes exactly its release, the catalog parses as M1 reads it, and installation
sources change only together with a development transition. Needs a clone with the release tags; takes seconds."""
import hashlib
import json
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
# Bundles published (1.1.9, 1.2.0, 1.3.0) or built and verified from their tags (1.2.1, 1.2.2, 1.3.1), as documented in AGENTS.md;
# every bundle is also compared with its tag's build.
PUBLISHED_BUNDLES = {'1.1.8-1.1.9': '73b9a3c714e4da4362007c05dd5c1d3692d33ce4371b6c59f10ce9e009e6de5f',
                     '1.1.9-1.2.0': '07cddde5ad0fef8e0f4dc60c75c904c07456f4afbb77fb852e3fbfcaa4c67185',
                     '1.2.0-1.2.1': '99feadb890b1d6e55f00803ec66afdc8f84cf9f17516770d3cd0a29ef03350d9',
                     '1.2.1-1.2.2': '080319440c7621bf1d6e97c787cfb18a6ae8fbe3a081febf89ffc2c2aa12d775',
                     '1.2.2-1.3.0': '7413038f261aca14e7dd43185922f93c778e8dec8efa495aadcfa8570f0e908d',
                     '1.3.0-1.3.1': '80bfa8c2e6cb1de9bda5768f47088d7f750583b80a87bb886612edb78f81bc19'}
# Published files compared byte for byte with every release tag that contains them; registry.json is compared by transitions.
PUBLISHED = ['install/config/migrations', 'install/config/update-1.1.7-1.1.8.sql', 'tools/migrations/baseline-1.1.8.json', 'tools/migrations/snapshots']
CHECKS = 0


def check(condition, message):
    global CHECKS
    if not condition:
        print('FAIL: '+message, file=sys.stderr)
        raise SystemExit(1)
    CHECKS += 1


def git(*args):
    return subprocess.run(['git', *args], cwd=ROOT, check=True, capture_output=True).stdout


def version(text):
    return tuple(map(int, text.split('.')))


def catalog(root):
    """The catalog and snapshot coverage as the M1 inspector reads them, without a database connection."""
    script = ('require $argv[1]; try { $i = new DewawiMigrationInspector(null, $argv[2]); } catch (Throwable $e) { echo json_encode(["error" => $e->getMessage()]); exit; }'
              ' echo json_encode((fn() => ["catalog" => array_map(fn($e) => [$e["id"], $e["checksum"], $e["definition"]], array_values($this->catalog)),'
              ' "snapshots" => array_map(fn($s) => $s["covers"] === null ? null : array_keys($s["covers"]), $this->snapshots)])->call($i));')
    result = subprocess.run(['php', '-r', script, str(root/'tools/migrations/Inspector.php'), str(root/'install/config/migrations')], capture_output=True, text=True)
    check(result.returncode == 0 and result.stdout.startswith('{'), 'Catalog inspection failed: '+result.stdout+result.stderr)
    return json.loads(result.stdout)


def bundle(root, transition, folder):
    output = Path(folder)/(transition+'.sql')
    result = subprocess.run(['php', str(root/'tools/migrate.php'), '--command=bundle', '--transition='+transition, '--output='+str(output)], cwd=root, capture_output=True, text=True)
    check(result.returncode == 0 and output.is_file(), 'Bundle of '+transition+' not generated from '+str(root)+': '+result.stderr)
    return hashlib.sha256(output.read_bytes()).hexdigest()


tags = sorted((t for t in git('tag', '--list').decode().split() if re.fullmatch(r'\d+\.\d+\.\d+', t) and version(t) >= (1, 1, 8)), key=version)
check(tags and tags[0] == '1.1.8', 'Release tags missing: use a clone with tags, not an exported tree')
current = catalog(ROOT)
check('error' not in current, 'Catalog not accepted by M1: '+current.get('error', ''))
ids = [entry[0] for entry in current['catalog']]
registry = json.loads((ROOT/'install/config/migrations/registry.json').read_text())
releases = {}

# Every file a release published stays byte-identical, and the registry keeps each release's transitions as a prefix.
for tag in tags:
    for path in git('ls-tree', '-r', '--name-only', tag, '--', *PUBLISHED).decode().split():
        if path.endswith('/README.md') or path.endswith('/registry.json'): continue
        check((ROOT/path).is_file() and (ROOT/path).read_bytes() == git('show', tag+':'+path), 'Published file of '+tag+' changed or removed: '+path)
    if git('ls-tree', '--name-only', tag, '--', 'install/config/migrations/registry.json').strip():
        published = json.loads(git('show', tag+':install/config/migrations/registry.json'))['transitions']
        check(registry['transitions'][:len(published)] == published, 'Registry transitions of release '+tag+' changed')
        releases[tag] = published
newest = max(releases, key=version)
published = releases[newest]
count = sum(len(t['migrations']) for t in published)

# Each snapshot reference covers an unchanged catalog prefix: a released one exactly its release's migrations and sources,
# one without tag (a release candidate above the newest release) the whole catalog and the current sources.
candidates, covering = [], {}
for file in sorted((ROOT/'tools/migrations/snapshots').glob('*.json')):
    snapshot = json.loads(file.read_text()); name = file.stem
    check(snapshot.get('id') == 'snapshot/'+name and snapshot.get('version') == name, 'Snapshot reference named inconsistently: '+file.name)
    covered = current['snapshots'].get('snapshot/'+name)
    check(covered is not None, 'Snapshot '+name+' does not cover an unchanged prefix of the catalog')
    if name in tags:
        check(name in releases and covered == ids[:sum(len(t['migrations']) for t in releases[name])], 'Snapshot '+name+' does not cover exactly the migrations of release '+name)
        sources = {n: hashlib.sha256(git('show', name+':install/config/'+n)).hexdigest() for n in ['structure.sql', 'data.sql']}
    else:
        candidates.append(name)
        check(version(name) > version(newest) and covered == ids, 'Snapshot '+name+' without release tag does not cover the whole catalog above '+newest)
        sources = {n: hashlib.sha256((ROOT/'install/config'/n).read_bytes()).hexdigest() for n in ['structure.sql', 'data.sql']}
    check(snapshot.get('sources') == sources, 'Snapshot '+name+' does not describe the installation sources of its release')
    covering.setdefault(json.dumps(sources, sort_keys=True), {})[name] = covered
check(len(candidates) <= 1, 'More than one unreleased snapshot reference: '+', '.join(candidates))
# A release without SQL changes keeps the sources of the release before it; references of the same sources install the
# same schema, so they cover the same migrations (the installer registers the highest of them).
for names in covering.values(): check(len({tuple(c) for c in names.values()}) == 1, 'Snapshot references with the same installation sources cover different migrations: '+', '.join(sorted(names)))

# Installation sources differ from the newest release only together with a development transition.
development = registry['transitions'][len(published):]
changed = [n for n in ['structure.sql', 'data.sql'] if (ROOT/'install/config'/n).read_bytes() != git('show', newest+':install/config/'+n)]
check(development or not changed, 'Installation sources changed without a transition after '+newest+': '+', '.join(changed))

# Bundles are reproducible: the current code builds each released transition exactly as the code of the tag that released it.
work = Path(tempfile.mkdtemp(prefix='dewawi-catalog-static-'))
try:
    for index, transition in enumerate(published):
        name = transition['from']+'-'+transition['to']
        tag = min((t for t, r in releases.items() if len(r) > index), key=version)
        tree = work/tag
        if not tree.exists():
            tree.mkdir()
            archive = git('archive', tag, 'tools/migrate.php', 'tools/migrations', 'tools/updates', 'library/DEEC', 'install')
            subprocess.run(['tar', '-x', '-C', str(tree)], input=archive, check=True)
        released = bundle(tree, name, tree)
        check(bundle(ROOT, name, work) == released, 'Bundle of '+name+' differs from the build of release '+tag)
        if name in PUBLISHED_BUNDLES: check(released == PUBLISHED_BUNDLES[name], 'Bundle of '+name+' differs from its published SHA-256')
    check(set(PUBLISHED_BUNDLES) <= {t['from']+'-'+t['to'] for t in published}, 'A published bundle names no released transition')
finally:
    shutil.rmtree(work)

print('PASS: '+str(CHECKS)+' catalog checks without a database (releases '+', '.join(sorted(releases, key=version))+'; '+str(len(ids))+' migrations, '
      +str(len(ids)-count)+' in development'+(', snapshot candidate '+candidates[0] if candidates else '')+')', flush=True)
