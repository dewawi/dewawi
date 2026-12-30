"""The link target of a slide picture, through the real front controller with a temporary database.

Run with: python3 -B tests/admin/slide-target-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
Saving accepts only targets the shop can show as a link (DEEC_HtmlSanitizer::href()): web, mail and phone addresses and
paths of the website. Any other address, also written with mixed case, control characters or character references, is
refused with a message the edit page knows, and the stored target stays as it was. An empty target removes the link."""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

REFUSED = {'ok': False, 'message': 'MESSAGES_SLIDE_TARGET_INVALID'}
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    site.sql("INSERT INTO slide (id, shopid, target, title, clientid, activated, deleted) VALUES (201, 1, '/angebote', 'Frühjahr', 1, 1, 0)")
    admin = Client(site)

    def target():
        return site.value('SELECT target FROM slide WHERE id = 201')

    # The edit page knows the message, so the field shows it in words.
    status, page = admin.get('/admin/slide/edit/id/201')
    check(status == 200 and 'name="target"' in page, 'Slide edit page did not open: %s' % status)
    known = re.search(r'"MESSAGES_SLIDE_TARGET_INVALID":"([^"]*)"', page)
    check(known and 'Linkziel' in json.loads('"%s"' % known.group(1)), 'The edit page lacks the message of a refused target')

    for value in ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'java\tscript:alert(1)', ' javascript:alert(1)', '&#106;avascript:alert(1)',
                  'javascript&colon;alert(1)', '%6Aavascript:alert(1)', 'vbscript:msgbox(1)', 'data:text/html,<b>x</b>', 'file:///etc/passwd',
                  '#', '/files/vertrag.pdf', '../admin', 'ftp://example.com/x']:
        status, answer = admin.save('slide', 201, {'target': value})
        check(status == 200 and answer == REFUSED, 'Target %r was not refused: %s %s' % (value, status, answer))
        check(target() == '/angebote', 'A refused target %r changed the stored one: %r' % (value, target()))

    for value in ['https://www.example.com/aktion?x=1', 'http://example.com', 'mailto:info@example.com', 'tel:+49301234567', '/kontakt', 'kontakt', '//example.com/a']:
        status, answer = admin.save('slide', 201, {'target': value})
        check(status == 200 and answer.get('ok') is True and target() == value, 'Target %r was not saved: %s %s %r' % (value, status, answer, target()))

    # Other fields save as before, without the target; an empty target removes the link.
    status, answer = admin.save('slide', 201, {'title': 'Sommer'})
    check(answer.get('ok') is True and site.value('SELECT title FROM slide WHERE id = 201') == 'Sommer' and target() == '//example.com/a', 'The title was not saved: %s' % answer)
    status, answer = admin.save('slide', 201, {'target': ''})
    check(answer.get('ok') is True and target() in ('', None, 'NULL'), 'An empty target was not saved: %s %r' % (answer, target()))

    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d slide target checks' % checks)
finally:
    site.close()
