#!/usr/bin/env python3
"""Check that every hard-coded text candidate of the current translation scan (audit.py) has a reviewed classification.

The assessments live in hardcode-review.json, one per candidate. An assessment is keyed by file, kind, text and a
fingerprint of the candidate's source line without whitespace, so that a changed context (which can make a technical
string visible) needs a new review of that candidate only. The script fails on a current candidate without an assessment
and on an assessment without a candidate. T3's frozen classification of its 204 T2 candidates stays in t3-hardcodes.json.
Run: python3 -B tests/translations/classify-hardcodes.py [--draft | --json]
(--draft prints the entries to review for what fails, --json the classified candidates instead of the summary)"""
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
REVIEW = ROOT / 'tests/translations/hardcode-review.json'
CATEGORIES = {
    'visible_translatable': 'tatsächlich sichtbarer, übersetzbarer Text',
    'technical_internal': 'technischer oder interner String',
    'dynamic_or_translated': 'dynamisch beziehungsweise bereits übersetzt',
    'business_unclear': 'fachlich unklar',
}


def context(candidate):
    """The fingerprint of the candidate's source line without whitespace."""
    lines = (ROOT / candidate['file']).read_text(errors='replace').splitlines()
    line = lines[candidate['line'] - 1] if 0 < candidate['line'] <= len(lines) else ''
    return hashlib.sha256(re.sub(r'\s+', '', line).encode()).hexdigest()[:12]


def key(entry):
    return (entry['file'], entry['kind'], entry['text'], entry['context'])


def main():
    draft, export = '--draft' in sys.argv[1:], '--json' in sys.argv[1:]
    scan = json.loads(subprocess.run([sys.executable, '-B', str(ROOT / 'tests/translations/audit.py')], cwd=ROOT, capture_output=True, text=True, check=True).stdout)
    candidates = [{**c, 'context': context(c)} for c in scan['hardcoded_candidates']]
    review = json.loads(REVIEW.read_text())
    assessments = {}
    failures = []
    for entry in review['assessments']:
        if entry['classification'] not in CATEGORIES or not entry.get('rationale', '').strip():
            failures.append('invalid assessment: %s %s %r' % (entry['file'], entry['kind'], entry['text']))
        if key(entry) in assessments:
            failures.append('duplicate assessment: %s %s %r' % (entry['file'], entry['kind'], entry['text']))
        assessments[key(entry)] = entry
    found = {key(c) for c in candidates}
    unassessed = [c for c in candidates if key(c) not in assessments]
    for c in unassessed:
        changed = any(a[:3] == key(c)[:3] for a in assessments)
        failures.append('%s: %s:%d %s %r (context %s)' % ('context changed, reassess' if changed else 'unassessed', c['file'], c['line'], c['kind'], c['text'], c['context']))
    stale = [a for k, a in assessments.items() if k not in found]
    for a in stale:
        failures.append('stale assessment without candidate: %s %s %r (context %s)' % (a['file'], a['kind'], a['text'], a['context']))
    if failures:
        for failure in failures:
            print('FAIL ' + failure)
        if draft:
            json.dump([{'file': c['file'], 'kind': c['kind'], 'text': c['text'], 'context': c['context'], 'classification': '', 'rationale': ''}
                       for c in {key(c): c for c in unassessed}.values()], sys.stdout, indent=2, ensure_ascii=False)
            print()
        print('FAIL hard-coded text review: %d candidates, %d unassessed, %d stale' % (len(candidates), len(unassessed), len(stale)))
        sys.exit(1)
    rows = []
    for identifier, c in enumerate(candidates, 1):
        a = assessments[key(c)]
        visible = a['classification'] == 'visible_translatable'
        rows.append({'id': identifier, **c, 'classification': a['classification'], 'rationale': a['rationale'],
                     'priority': ('P3' if c['file'].startswith('install/') else 'P2') if visible else 'review_only'})
    output = {'scope': 'Every hard-coded text candidate of the current audit.py scan, each individually reviewed',
              'review_sha256': hashlib.sha256(REVIEW.read_bytes()).hexdigest(), 'source_sha256': scan['source_sha256'],
              'categories': CATEGORIES, 'counts': dict(Counter(row['classification'] for row in rows)), 'candidates': rows}
    if export:
        json.dump(output, sys.stdout, indent=2, ensure_ascii=False)
        print()
        return
    print('PASS hard-coded text review: %d candidates, %d assessments (%s)' % (len(candidates), len(assessments), ', '.join('%s %d' % item for item in sorted(output['counts'].items()))))


if __name__ == '__main__':
    main()
