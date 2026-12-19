"""CMS drafts through the real administration and the public website.

Run with: python3 -B tests/site/page-drafts-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A published page is edited in its draft (page fields and blocks), which the website never shows; publishing writes the
draft in one transaction and keeps block ids, address, publication and the website state; a changed published page stops
publishing; discarding restores the published version. Unpublished pages are still edited directly."""
import json
import re
import subprocess
import sys
import urllib.request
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


def form_post(client, path):
    """Submits a POST form of the page last read, as the browser does (the CSRF plugin adds _csrf to the form)."""
    status, body = client.get('/admin/page/edit/id/2')
    token = re.search(r'<form method="post"[^>]*action="[^"]*%s"[^>]*>\s*<input type="hidden" name="_csrf" value="([^"]+)"' % re.escape(path), body)
    return client.request(path, {'_csrf': token.group(1) if token else client.token})


def draft_blocks():
    return {int(r[0]): r[1:] for r in site.rows('SELECT id, liveid, parentid, type, data, deleted FROM pagedraftblock WHERE pageid = 2 ORDER BY id')}


site = Site()
try:
    fixture(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, metatitle, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', '', 1, 1, 1), (2, 1, 0, '', 'About us', '<p>Live content</p>', 'Live meta', 2, 1, 1),
  (3, 1, 0, '', 'Prepared', '<p>Prepared</p>', '', 3, 1, 0), (7, 2, 0, '', 'Foreign page', '', '', 1, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'about-us', 1, 0), (1, 0, 'shops', 'page', 3, 'prepared', 1, 0), (2, 0, 'shops', 'page', 7, 'foreign', 2, 0);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (51, 0, 2, 'hero', '{{"title":"Live hero"}}', 1, 1, 1), (52, 0, 2, 'cards', '{{"title":"Live cards"}}', 2, 1, 1),
  (53, 52, 2, 'card', '{{"title":"Live card A"}}', 1, 1, 1), (54, 52, 2, 'card', '{{"title":"Live card B"}}', 2, 1, 1),
  (61, 0, 3, 'text', '{{"title":"Prepared text"}}', 1, 1, 1), (71, 0, 7, 'hero', '{{"title":"Foreign hero"}}', 1, 2, 1);
""")
    admin = Client(site)
    status, body = public(site, '/about-us')
    check(status == 200 and 'Live hero' in body and 'Live card B' in body, 'Fixture page not public: %s' % status)

    # Opening a published page starts its draft: a copy of fields and block tree, without unpublished changes.
    status, body = admin.get('/admin/page/edit/id/2')
    check(status == 200 and site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 2') == '1', 'No draft for the published page')
    copied = draft_blocks()
    check(sorted(r[0] for r in copied.values()) == ['51', '52', '53', '54'], 'Draft blocks do not mirror the published blocks: %s' % copied)
    check('/admin/page/publish/id/2' not in body and 'Veröffentlicht.' in body, 'Unchanged draft shown as unpublished changes')
    check('/admin/pagedraftblock/edit/id/' in body and '/admin/pageblock/edit/id/5' not in body, 'Block list does not lead into the draft')

    # Page fields and blocks are auto-saved into the draft; the website and the published rows stay unchanged.
    status, result = admin.save('page', 2, {'title': 'About us (new)', 'metatitle': 'Draft meta'})
    check(result.get('ok') is True and 'title' not in result.get('values', {}), 'Page field save failed: %s' % result)
    check(site.rows('SELECT title, metatitle FROM page WHERE id = 2') == [['About us', 'Live meta']], 'Draft field reached the published page')
    hero = next(i for i, r in copied.items() if r[0] == '51')
    card_b = next(i for i, r in copied.items() if r[0] == '54')
    status, result = admin.save('pagedraftblock', hero, {'title': 'Draft hero'})
    check(result.get('ok') is True and 'Draft hero' in site.value(f'SELECT data FROM pagedraftblock WHERE id = {hero}'), 'Draft block save failed: %s' % result)
    check(site.value('SELECT data FROM pageblock WHERE id = 51') == '{"title":"Live hero"}', 'Draft block reached the published block')
    status, body = public(site, '/about-us')
    check('Live hero' in body and 'Draft hero' not in body and 'Draft meta' not in body, 'Website shows the draft')
    status, body = admin.get('/admin/page/edit/id/2')
    check('Unveröffentlichte Änderungen' in body and '/admin/page/publish/id/2' in body and 'value="About us (new)"' in body, 'Editor does not show the changed draft')

    # A draft card leads back to its draft parent, never to a published block with the same number.
    card_a = next(i for i, r in copied.items() if r[0] == '53')
    cards = next(i for i, r in copied.items() if r[0] == '52')
    status, body = admin.get('/admin/pagedraftblock/edit/id/%d' % card_a)
    check(status == 200 and 'href="/admin/pagedraftblock/edit/id/%d"' % cards in body and 'href="/admin/page/edit/id/2"' in body, 'Draft block breadcrumbs lead elsewhere')

    # Old links to published blocks lead into the draft and never change the published block.
    request = urllib.request.Request(site.erp + '/admin/pageblock/edit/id/51')
    with admin.opener.open(request, timeout=30) as response:
        check('/admin/pagedraftblock/edit/id/%d' % hero in response.geturl(), 'Old block link not redirected: %s' % response.geturl())
    status, result = admin.ajax('/admin/pageblock/edit/id/51', {'title': 'Sneaked'})
    check(result.get('ok') is False and result.get('message') == 'MESSAGES_PAGE_DRAFT_REQUIRED', 'Published block saved directly: %s' % result)
    check(site.value('SELECT data FROM pageblock WHERE id = 51') == '{"title":"Live hero"}', 'Published block changed through an old link')

    # Older list actions on published blocks (copy, move, delete) act on their draft blocks; published rows stay as they are.
    live = site.rows('SELECT id, parentid, data, ordering, deleted FROM pageblock WHERE pageid = 2 ORDER BY id')
    status, result = admin.ajax('/admin/pageblock/copy/id/51', {})
    check(result.get('ok') is True and site.value('SELECT CONCAT(liveid, pageid) FROM pagedraftblock WHERE id = %d' % int(result.get('id', 0))) == '02', 'Published block not copied in the draft: %s' % result)
    legacy_copy = int(result['id'])
    status, result = admin.ajax('/admin/pageblock/sort/id/54', {'direction': 'up'})
    check(result.get('ok') is True and site.value(f'SELECT ordering FROM pagedraftblock WHERE id = {card_b}') == '1', 'Published block not moved in the draft: %s' % result)
    request = urllib.request.Request(site.erp + '/admin/pageblock/delete/', data=json.dumps({'id': [54]}).encode(),
                                     headers={'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
    with admin.opener.open(request, timeout=30) as response:
        result = json.loads(response.read())
    check(result.get('deletedIds') == [card_b] and site.value(f'SELECT deleted FROM pagedraftblock WHERE id = {card_b}') == '1', 'Published block not deleted in the draft: %s' % result)
    # A block the draft no longer holds is refused, and blocks of other tenants stay unknown.
    with admin.opener.open(urllib.request.Request(request.full_url, data=request.data, headers=dict(request.header_items())), timeout=30) as response:
        result = json.loads(response.read())
    check(result.get('deletedIds') == [] and result.get('blockedReasons') == {'54': 'MESSAGES_PAGE_DRAFT_REQUIRED'}, 'Block deleted in the draft not refused: %s' % result)
    status, result = admin.ajax('/admin/pageblock/copy/id/54', {})
    check(result.get('ok') is False and result.get('message') == 'MESSAGES_PAGE_DRAFT_REQUIRED', 'Copy of a block deleted in the draft not refused: %s' % result)
    status, result = admin.ajax('/admin/pageblock/copy/id/71', {})
    check(result.get('ok') is False and site.value('SELECT COUNT(*) FROM pageblock WHERE pageid = 7') == '1' and site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 7') == '0', 'Foreign block copied: %s' % result)
    check(site.rows('SELECT id, parentid, data, ordering, deleted FROM pageblock WHERE pageid = 2 ORDER BY id') == live, 'Older list actions changed published blocks')
    status, body = public(site, '/about-us')
    check('Live card B' in body and body.count('Live hero') == 1, 'Website shows list actions of the draft')

    # New, copied and deleted draft blocks: the add link of the published editor leads into the draft as well.
    status, body = admin.request('/admin/pageblock/add/pageid/2/type/text', {}, {'X-DEWAWI-CSRF': admin.token})
    new = site.value("SELECT IFNULL(MAX(id), 0) FROM pagedraftblock WHERE pageid = 2 AND type = 'text'")
    check(new != '0', 'Add link did not create a draft block: %s %s %s' % (status, body[:300], (site.work / 'web.log').read_text(errors='replace')[-3000:]))
    new = int(new)
    check(site.value(f'SELECT liveid FROM pagedraftblock WHERE id = {new}') == '0' and site.value("SELECT COUNT(*) FROM pageblock WHERE pageid = 2 AND type = 'text'") == '0', 'New block not created in the draft')
    admin.save('pagedraftblock', new, {'title': 'Draft text', 'activated': '1'})
    admin.get('/admin/page/edit/id/2')
    status, result = admin.ajax('/admin/pagedraftblock/copy/id/%d' % hero, {})
    check(result.get('ok') is True and site.value('SELECT liveid FROM pagedraftblock WHERE id = %d' % int(result['id'])) == '0', 'Draft copy kept the published id: %s' % result)
    copy = int(result['id'])
    request = urllib.request.Request(site.erp + '/admin/pagedraftblock/delete/', data=json.dumps({'id': [legacy_copy, copy]}).encode(),
                                     headers={'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
    with admin.opener.open(request, timeout=30) as response:
        result = json.loads(response.read())
    check(sorted(result.get('deletedIds', [])) == sorted([legacy_copy, copy]), 'Draft blocks not deleted: %s' % result)
    check(site.value('SELECT deleted FROM pageblock WHERE id = 54') == '0', 'Deleting a draft block deleted the published block')

    # A publication that fails midway is rolled back: published rows and draft stay, the editor explains it.
    live = site.rows('SELECT id, parentid, data, ordering, deleted FROM pageblock WHERE pageid = 2 ORDER BY id')
    draft = site.rows('SELECT id, liveid, parentid, data, ordering, deleted FROM pagedraftblock WHERE pageid = 2 ORDER BY id')
    fixture(f"INSERT INTO pagedraftblock (id, draftid, liveid, parentid, pageid, type, data, ordering, clientid, activated) SELECT 999, id, 0, 998, 2, 'card', '{{}}', 9, 1, 1 FROM pagedraft WHERE pageid = 2")
    status, body = form_post(admin, '/admin/page/publish/id/2')
    check(status == 200 and 'konnten nicht übernommen werden' in body, 'Failed publication not explained: %s %s' % (status, body[:300]))
    fixture('DELETE FROM pagedraftblock WHERE id = 999')
    check(site.rows('SELECT id, parentid, data, ordering, deleted FROM pageblock WHERE pageid = 2 ORDER BY id') == live and site.rows('SELECT title FROM page WHERE id = 2') == [['About us']]
          and site.rows('SELECT id, liveid, parentid, data, ordering, deleted FROM pagedraftblock WHERE pageid = 2 ORDER BY id') == draft, 'Failed publication changed published rows or the draft')

    # A published page changed in another way stops publishing; nothing changes and the draft stays.
    fixture('UPDATE pageblock SET data = \'{"title":"Changed elsewhere"}\' WHERE id = 53')
    status, body = form_post(admin, '/admin/page/publish/id/2')
    check(site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 2') == '1' and site.value('SELECT title FROM page WHERE id = 2') == 'About us', 'Conflicting draft published')
    check('anderem Weg geändert' in admin.get('/admin/page/edit/id/2')[1] or 'anderem Weg geändert' in body, 'Conflict not explained')
    fixture('UPDATE pageblock SET data = \'{"title":"Live card A"}\' WHERE id = 53')

    # Publishing: one transaction, published ids kept, removed blocks soft-deleted, address, publication and website unchanged.
    draft_id = site.value('SELECT id FROM pagedraft WHERE pageid = 2')
    status, body = form_post(admin, '/admin/page/publish/id/2')
    messages = re.search(r'<div id="messages">.*?</div>', body, re.S)
    # The editor opened after publishing starts a new, unchanged draft from the published state.
    check(site.value(f'SELECT COUNT(*) FROM pagedraft WHERE id = {draft_id}') == '0' and 'dw-alert--success' in (messages.group(0) if messages else '')
          and 'Unveröffentlichte Änderungen' not in body, 'Draft kept after publishing: %s %s %s' % (status, messages.group(0) if messages else body[:500], site.errors()[:5]))
    check(site.rows('SELECT title, metatitle, activated FROM page WHERE id = 2') == [['About us (new)', 'Draft meta', '1']], 'Page fields not published')
    check(site.value('SELECT data FROM pageblock WHERE id = 51') == '{"title":"Draft hero"}' and site.value('SELECT deleted FROM pageblock WHERE id = 54') == '1', 'Blocks not published in place')
    check(site.value("SELECT COUNT(*) FROM pageblock WHERE pageid = 2 AND type = 'text' AND activated = 1 AND deleted = 0") == '1', 'New block not published')
    check(site.value("SELECT slug FROM slug WHERE controller = 'page' AND entityid = 2 AND deleted = 0") == 'about-us' and site.value('SELECT activated FROM shop WHERE id = 1') == '1', 'Publishing changed address or website')
    status, body = public(site, '/about-us')
    check(status == 200 and 'Draft hero' in body and 'Draft text' in body and 'Live card A' in body and 'Live card B' not in body, 'Website does not show the published draft')

    # Discarding: the draft goes, the published version stays.
    admin.get('/admin/page/edit/id/2')
    admin.save('page', 2, {'content': '<p>Discard me</p>'})
    draft_id = site.value('SELECT id FROM pagedraft WHERE pageid = 2')
    status, body = form_post(admin, '/admin/page/discard/id/2')
    check(site.value(f'SELECT COUNT(*) FROM pagedraft WHERE id = {draft_id}') == '0' and 'Discard me' not in body and 'Discard me' not in site.value('SELECT content FROM page WHERE id = 2'), 'Discard failed')

    # An unchanged draft follows newer published content instead of hiding it.
    admin.get('/admin/page/edit/id/2')
    fixture('UPDATE page SET content = \'<p>Newer published</p>\' WHERE id = 2')
    status, body = admin.get('/admin/page/edit/id/2')
    check('Newer published' in body and 'Unveröffentlichte Änderungen' not in body, 'Stale unchanged draft hides published content')

    # Unpublished pages are edited directly, without draft; publishing a page never activates the website.
    status, result = admin.save('page', 3, {'title': 'Prepared (edited)'})
    check(site.value('SELECT title FROM page WHERE id = 3') == 'Prepared (edited)' and site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 3') == '0', 'Unpublished page not edited directly')
    status, body = admin.get('/admin/pageblock/edit/id/61')
    check(status == 200 and 'Prepared text' in body and 'im Entwurf der Seite gespeichert' not in body, 'Unpublished page block not edited directly')
    status, result = admin.ajax('/admin/pageblock/copy/id/61', {})
    check(result.get('ok') is True and site.value('SELECT COUNT(*) FROM pageblock WHERE pageid = 3 AND deleted = 0') == '2' and site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 3') == '0', 'Unpublished page block not copied directly: %s' % result)

    # Other tenants, GET requests and draft blocks of others change nothing.
    for path in ['/admin/page/publish/id/7', '/admin/page/discard/id/7']:
        form_post(admin, path)
    check(site.value('SELECT COUNT(*) FROM pagedraft') == '1' and site.value('SELECT title FROM page WHERE id = 7') == 'Foreign page', 'Foreign page changed')
    status, body = admin.get('/admin/page/publish/id/2')
    check(status == 405, 'Publishing over GET: %s' % status)
    status, body = admin.get('/admin/page/edit/id/7')
    check(site.value('SELECT COUNT(*) FROM pagedraft WHERE pageid = 7') == '0', 'Draft created for a foreign page')

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d page draft checks' % checks)
finally:
    site.close()
