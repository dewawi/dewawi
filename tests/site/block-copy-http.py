"""Copying a block to another page through the real administration and the public website.

Run with: python3 -B tests/site/block-copy-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A block of the top level is copied with its child blocks to the end of another page of the same website: to an unpublished
page directly, to a published page into its draft, so the copy is edited first and public only after publishing. Other
websites, other tenants, the own page, child blocks, GET and requests without CSRF token are refused; copying in place is unchanged."""
import re
import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def fixture(query):
    try:
        site.sql(query)
    except subprocess.CalledProcessError as error:
        raise AssertionError('Fixture failed: %s' % error.stderr) from None


def tree(table, page):
    return site.rows(f'SELECT id, parentid, type, data, activated FROM {table} WHERE pageid = {page} AND deleted = 0 ORDER BY parentid, ordering, id')


def shape(rows):
    """Types and data of a block tree, with child blocks below their parent, independent of ids."""
    ids = {row[0]: index for index, row in enumerate(rows)}
    return [(ids.get(row[1], -1) if row[1] != '0' else -1, row[2], row[3], row[4]) for row in rows]


site = Site()
try:
    fixture(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 0),
  (3, 'Second site', 'https://second.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 0, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 1, 0, '', 'Quelle', '', 2, 1, 1),
  (3, 1, 0, '', 'Ziel unveroeffentlicht', '', 3, 1, 0), (4, 1, 0, '', 'Ziel veroeffentlicht', '', 4, 1, 1),
  (5, 3, 0, '', 'Andere Website', '', 1, 1, 0), (7, 2, 0, '', 'Foreign page', '', 1, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'quelle', 1, 0), (1, 0, 'shops', 'page', 4, 'ziel', 1, 0), (2, 0, 'shops', 'page', 7, 'foreign', 2, 0);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (51, 0, 2, 'cards', '{{"title":"Quellkacheln"}}', 1, 1, 1), (52, 51, 2, 'card', '{{"title":"Kachel A"}}', 1, 1, 1),
  (53, 51, 2, 'card', '{{"title":"Kachel B"}}', 2, 1, 0), (54, 0, 2, 'hero', '{{"title":"Quelltitel"}}', 2, 1, 1),
  (81, 0, 4, 'text', '{{"title":"Zieltext"}}', 1, 1, 1), (71, 0, 7, 'hero', '{{"title":"Foreign hero"}}', 1, 2, 1);
""")
    admin = Client(site)
    source_live = tree('pageblock', 2)
    target_live = tree('pageblock', 4)

    # The published source page is edited in its draft; the block editor offers the other pages of the website only.
    admin.get('/admin/page/edit/id/2')
    cards = int(site.value('SELECT id FROM pagedraftblock WHERE pageid = 2 AND liveid = 51'))
    card = int(site.value('SELECT id FROM pagedraftblock WHERE pageid = 2 AND liveid = 52'))
    status, body = admin.get('/admin/pagedraftblock/edit/id/%d' % cards)
    form = re.search(r'<form class="dw-pageblock-copy" method="post" action="([^"]+)">(.*?)</form>', body, re.S)
    check(status == 200 and form and form.group(1).endswith('/admin/pagedraftblock/copy/id/%d' % cards), 'Block editor offers no copy to another page')
    options = dict(re.findall(r'<option value="(\d+)">([^<]+)</option>', form.group(2)))
    check(options == {'1': 'Start', '3': 'Ziel unveroeffentlicht (nicht veröffentlicht)', '4': 'Ziel veroeffentlicht'}, f'Copy targets: {options}')
    check('Auf andere Seite kopieren' in form.group(2) and 'Änderungen veröffentlichen' in form.group(2), 'Copy form is not explained')
    status, body = admin.get('/admin/pagedraftblock/edit/id/%d' % card)
    check('dw-pageblock-copy' not in body, 'A child block offers a copy to another page')

    # To an unpublished page: the block tree goes to the page itself, at its end, and opens for editing.
    status, result = admin.ajax('/admin/pagedraftblock/copy/id/%d' % cards, {'pageid': 3})
    copied = tree('pageblock', 3)
    check(result.get('ok') is True and len(copied) == 3, f'Copy to an unpublished page failed: {result} {copied}')
    check(shape(copied) == shape([row for row in source_live if row[0] in ('51', '52', '53')]), f'Copied tree differs: {copied}')
    check(result.get('url', '').endswith('/admin/pageblock/edit/id/%s' % copied[0][0]), f'Copy does not open for editing: {result}')
    status, body = admin.get(result['url'])
    check(status == 200 and 'Ziel unveroeffentlicht' in body and 'Quellkacheln' in body, 'Copied block cannot be edited')

    # To a published page: into its draft; the website shows the copy only after publishing.
    status, result = admin.ajax('/admin/pageblock/copy/id/51', {'pageid': 4})
    draft = site.value('SELECT id FROM pagedraft WHERE pageid = 4')
    drafted = tree('pagedraftblock', 4)
    check(result.get('ok') is True and draft and result.get('url', '').startswith('/admin/pagedraftblock/edit/id/'), f'Copy to a published page failed: {result}')
    new = [row for row in drafted if row[3] in ('{"title":"Quellkacheln"}', '{"title":"Kachel A"}', '{"title":"Kachel B"}')]
    check(len(new) == 3 and site.value(f"SELECT COUNT(*) FROM pagedraftblock WHERE pageid = 4 AND draftid = {draft} AND liveid = 0") == '3',
          f'Copy did not go into the draft as new blocks: {drafted}')
    check(tree('pageblock', 4) == target_live, 'Copy changed the published blocks of the target page')
    status, body = public(site, '/ziel')
    check(status == 200 and 'Zieltext' in body and 'Quellkacheln' not in body, 'A copy into a draft is public at once')
    check(int(site.value(f"SELECT MAX(ordering) FROM pagedraftblock WHERE pageid = 4 AND draftid = {draft} AND parentid = 0")) ==
          int(site.value(f"SELECT ordering FROM pagedraftblock WHERE pageid = 4 AND parentid = 0 AND data = '{{\"title\":\"Quellkacheln\"}}'")),
          'Copy is not at the end of the target page')
    status, body = admin.get('/admin/page/edit/id/4')
    token = re.search(r'action="[^"]*/admin/page/publish/id/4"[^>]*>\s*<input type="hidden" name="_csrf" value="([^"]+)"', body)
    admin.request('/admin/page/publish/id/4', {'_csrf': token.group(1) if token else admin.token})
    status, body = public(site, '/ziel')
    check('Zieltext' in body and 'Quellkacheln' in body and 'Kachel A' in body and 'Kachel B' not in body, 'Published copy is not on the website as edited')

    # Refused: another website of the tenant, another tenant, a child block, a page that does not exist, its own page; nothing is written.
    before = site.value('SELECT (SELECT COUNT(*) FROM pageblock) + (SELECT COUNT(*) FROM pagedraftblock)')
    for block, page, case in ((cards, 5, 'another website'), (cards, 7, 'another tenant'), (card, 3, 'a child block'), (cards, 999, 'a missing page'), (cards, 2, 'its own page')):
        status, result = admin.ajax('/admin/pagedraftblock/copy/id/%d' % block, {'pageid': page})
        check(result.get('ok') is False and result.get('message') == 'MESSAGES_PAGEBLOCK_COPY_TARGET', f'Copy to {case} not refused: {result}')
    status, result = admin.ajax('/admin/pageblock/copy/id/71', {'pageid': 3})
    check(result.get('ok') is not True, f'A foreign block was copied: {result}')
    check(site.value('SELECT (SELECT COUNT(*) FROM pageblock) + (SELECT COUNT(*) FROM pagedraftblock)') == before, 'A refused copy wrote blocks')
    status, body = admin.request('/admin/pagedraftblock/copy/id/%d' % cards, {'pageid': 3})
    check(status == 403, f'Copy without CSRF token answered {status}')
    status, body = admin.get('/admin/pagedraftblock/copy/id/%d/pageid/3' % cards)
    check(status == 405, f'Copy by GET answered {status}')

    # The form of the block editor: a refused target comes back to the editor with an explanation, a valid one opens the copy.
    admin.get('/admin/pagedraftblock/edit/id/%d' % cards)
    status, body = admin.request('/admin/pagedraftblock/copy/id/%d' % cards, {'_csrf': admin.token, 'pageid': 5})
    check(status == 200 and 'Die gewählte Seite gibt es auf dieser Website nicht mehr' in body and 'dw-pageblock-copy' in body, 'Refused form copy is not explained')
    status, body = admin.request('/admin/pagedraftblock/copy/id/%d' % cards, {'_csrf': admin.token, 'pageid': 3})
    check(status == 200 and len(tree('pageblock', 3)) == 6 and 'Ziel unveroeffentlicht' in body, 'Form copy does not open the copy')

    # Copying in place is unchanged, and the source page and the website stay as they were.
    status, result = admin.ajax('/admin/pagedraftblock/copy/id/%d' % cards, {})
    check(result.get('ok') is True and site.value("SELECT COUNT(*) FROM pagedraftblock WHERE pageid = 2 AND data = '{\"title\":\"Quellkacheln\"}' AND deleted = 0") == '2',
          f'Copy in place failed: {result}')
    check(tree('pageblock', 2) == source_live, 'Copying changed the published source blocks')
    status, body = public(site, '/quelle')
    check(status == 200 and body.count('Quellkacheln') == 1, 'Copying changed the public source page')
    print(f'PASS: {checks} block copy checks')
finally:
    site.close()
