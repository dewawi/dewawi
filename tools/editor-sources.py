"""Package the locally served GPL editor integration sources; --check verifies freshness."""
import argparse
import gzip
import hashlib
import io
import json
from pathlib import Path
import tarfile

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('--check', action='store_true')
args = parser.parse_args()
paths = ['LICENSE.txt', 'application/views/helpers/TinyMCE.php', 'js/editor.js', 'docs/editor-html-contract.md', 'tools/editor-sources.py', 'application/controllers/MediaController.php', 'js/filemanager.js', 'library/FileManager/ajax_calls.php', 'library/MediaManager/ajax_calls.php', 'library/FileManager/js/include.js', 'library/MediaManager/js/include.js', 'library/FileManager/lang/de.php', 'library/FileManager/lang/en_EN.php', 'library/MediaManager/lang/de.php', 'library/MediaManager/lang/en_EN.php', 'library/ManagerAssets/compatibility-patches.json']
output = io.BytesIO()
records = []
with gzip.GzipFile(filename='', fileobj=output, mode='wb', mtime=0) as compressed:
    with tarfile.open(fileobj=compressed, mode='w', format=tarfile.USTAR_FORMAT) as archive:
        for path in paths:
            data = (root/path).read_bytes()
            item = tarfile.TarInfo('dewawi-editor/'+path)
            item.size = len(data)
            item.mode = 0o644
            archive.addfile(item, io.BytesIO(data))
            records.append({'file': path, 'sha256': hashlib.sha256(data).hexdigest()})
raw = output.getvalue()
target = root/'library/TinyMCE/source/dewawi-editor-integration.tar.gz'
metadata = root/'library/TinyMCE/sources.json'
manifest = json.loads(metadata.read_text())
record = {'archive': str(target.relative_to(root)), 'sha256': hashlib.sha256(raw).hexdigest(), 'files': records, 'command': 'python3 tools/editor-sources.py'}
if args.check:
    if target.read_bytes() != raw or manifest.get('integration') != record:
        raise SystemExit('Editor integration source archive is stale; run python3 tools/editor-sources.py')
else:
    target.write_bytes(raw)
    manifest['integration'] = record
    metadata.write_text(json.dumps(manifest, indent=2)+'\n')
print('PASS: matching local editor integration sources, licenses and archive' if args.check else 'Recorded local editor integration sources')
