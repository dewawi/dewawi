"""Website tags in the administration through the real front controller and the public website.

Run with: python3 -B tests/site/tag-admin-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The tag editor opens with the fields its public page shows, saves them and the address, and adding, copying and deleting
go through the shared actions: POST with token only, the own tenant and website only, a tag in use is kept."""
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


def count(where='1'):
    return int(site.value('SELECT COUNT(*) FROM tag WHERE deleted = 0 AND %s' % where))


def post(client, path):
    return client.request(path, {'_csrf': client.token})


site = Site()
try:
    try:
        site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, description, ordering, clientid, activated) VALUES (11, 0, 1, 'Kühlräume', 'shop', '<p>Text</p>', 1, 1, 1);
INSERT INTO tag (id, shopid, title, module, controller, description, header, footer, ordering, clientid) VALUES
  (1, 1, 'Supermarkt', 'shops', 'category', '<p>Alt</p>', '', '', 1, 1), (2, 1, 'Ungenutzt', 'shops', 'category', '', '', '', 2, 1),
  (9, 2, 'Foreign tag', 'shops', 'category', '', '', '', 1, 2);
INSERT INTO tagentity (tagid, entityid, module, controller, clientid) VALUES (1, 11, 'shops', 'category', 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'kuehlraeume', 1, 0), (1, 0, 'shops', 'tag', 1, 'supermarkt', 1, 0),
  (1, 0, 'shops', 'tag', 2, 'ungenutzt', 1, 0), (2, 0, 'shops', 'tag', 9, 'foreign', 2, 0);
""")
    except subprocess.CalledProcessError as error:
        raise AssertionError('Fixture failed: %s' % error.stderr) from None
    admin = Client(site)

    # The editor opens with the fields of the public tag page and its address.
    status, body = admin.get('/admin/tag/edit/id/1')
    fields = set(re.findall(r'<(?:input|textarea|select)[^>]* name="([a-z]+)"', body))
    check(status == 200 and {'title', 'slug', 'description', 'header', 'footer'} <= fields, 'Tag editor does not open: %d %s' % (status, sorted(fields)))
    check(not fields & {'image', 'shortdescription', 'minidescription', 'parentid', 'type', 'language', 'clientid'}, 'Tag editor shows fields without effect: %s' % sorted(fields))
    check(re.search(r'name="slug"[^>]* value="supermarkt"', body) and re.search(r'<label[^>]*>\s*Kopftext', body) and re.search(r'<label[^>]*>\s*Fußtext', body) and 'CREDIT_NOTES' not in body, 'Tag editor shows a wrong address or label')
    check(not site.errors(), 'PHP errors on the tag editor: %s' % site.errors()[:2])
    status, body = admin.get('/admin/tag/index/type/shop')
    check(status == 200 and 'Supermarkt' in body and 'Foreign tag' not in body, 'Tag list does not show the own tags only')

    # Auto-save writes the text fields and the address; the public tag page shows them at the new address.
    status, result = admin.save('tag', 1, {'description': '<p>Lösungen für den Lebensmittelhandel</p>'})
    check(status == 200 and result.get('ok') is True and site.value('SELECT description FROM tag WHERE id = 1') == '<p>Lösungen für den Lebensmittelhandel</p>', 'Description not saved: %s' % result)
    status, result = admin.save('tag', 1, {'slug': 'lebensmittelhandel'})
    check(status == 200 and result.get('ok') is True and site.value("SELECT slug FROM slug WHERE controller = 'tag' AND entityid = 1 AND deleted = 0") == 'lebensmittelhandel', 'Address not saved: %s' % result)
    status, page = public(site, '/lebensmittelhandel')
    check(status == 200 and 'Lösungen für den Lebensmittelhandel' in page and '/kuehlraeume' in page and 'Relevante Produkte und Lösungen (Supermarkt)' in page, 'Public tag page does not show the saved tag')
    status, result = admin.save('tag', 2, {'shopid': '2'})
    check(result.get('ok') is not True and site.value('SELECT shopid FROM tag WHERE id = 2') == '1', 'A tag was moved to a foreign website: %s' % result)
    status, result = admin.save('tag', 9, {'title': 'Taken over'})
    check(result.get('ok') is not True and site.value('SELECT title FROM tag WHERE id = 9') == 'Foreign tag', 'A foreign tag was saved')
    status, body = admin.get('/admin/tag/edit/id/9')
    check('Foreign tag' not in body, 'A foreign tag opens in the editor')

    # Adding: POST with token only, in the own website, with an address, and the new tag opens.
    before = count()
    status, _ = admin.get('/admin/tag/add/type/shop/shopid/1')
    check(status == 405 and count() == before, 'GET add answered %d or created a tag' % status)
    admin.get('/admin/tag/index/type/shop')
    status, _ = admin.request('/admin/tag/add/type/shop/shopid/1', {})
    check(status == 403 and count() == before, 'Add without token answered %d or created a tag' % status)
    status, body = post(admin, '/admin/tag/add/type/shop/shopid/1')
    new = int(site.value('SELECT MAX(id) FROM tag'))
    check(status == 200 and site.rows('SELECT shopid, clientid, module, controller, ordering FROM tag WHERE id = %d' % new) == [['1', '1', 'shops', 'category', '3']], 'Tag not added to the own website')
    check(site.value("SELECT COUNT(*) FROM slug WHERE controller = 'tag' AND entityid = %d AND shopid = 1 AND deleted = 0" % new) == '1', 'New tag has no address')
    check(re.search(r'name="title"[^>]* value="Neuer Tag"', body), 'New tag does not open in the editor')
    # From the list without a chosen website, the only website of the tenant is used.
    admin.get('/admin/tag/index/type/shop')
    status, body = post(admin, '/admin/tag/add/type/shop')
    single = int(site.value('SELECT MAX(id) FROM tag'))
    check(single > new and site.value('SELECT shopid FROM tag WHERE id = %d' % single) == '1', 'Tag added from the list has no website')
    check(re.search(r'<select[^>]* name="shopid"[^>]*>.*?<option value="1" selected', body, re.S), 'Tag editor does not show the website')
    foreign = site.rows('SELECT * FROM tag WHERE clientid = 2 OR shopid = 2 ORDER BY id'), site.rows('SELECT * FROM slug WHERE shopid = 2 ORDER BY id')
    # A foreign or invalid website is not taken over: the tag goes to the only own website.
    for shop in ('2', '-1'):
        admin.get('/admin/tag/index/type/shop')
        status, body = post(admin, '/admin/tag/add/type/shop/shopid/' + shop)
        added = int(site.value('SELECT MAX(id) FROM tag'))
        check(status == 200 and added > single and site.rows('SELECT shopid, clientid FROM tag WHERE id = %d' % added) == [['1', '1']] and re.search(r'name="title"[^>]* value="Neuer Tag"', body), 'Tag for website %s not added to the own website: %d' % (shop, status))
        check(site.value("SELECT COUNT(*) FROM slug WHERE controller = 'tag' AND entityid = %d AND shopid = 1 AND deleted = 0" % added) == '1', 'Tag for website %s has no own address' % shop)
        single = added
    check((site.rows('SELECT * FROM tag WHERE clientid = 2 OR shopid = 2 ORDER BY id'), site.rows('SELECT * FROM slug WHERE shopid = 2 ORDER BY id')) == foreign, 'A tag was added to a foreign website')

    # Copying keeps the website and gives the copy its own address; a tag in use is not deleted, an unused one is.
    admin.get('/admin/tag/index/type/shop')
    status, result = admin.ajax('/admin/tag/copy/id/1', {})
    copy = int(result.get('id', 0))
    check(copy > single and site.rows('SELECT shopid, clientid, title FROM tag WHERE id = %d' % copy) == [['1', '1', 'Supermarkt 2']], 'Tag not copied: %s %s' % (result, site.rows('SELECT id, shopid, clientid, title, deleted FROM tag WHERE id >= %d' % single)))
    check(site.value("SELECT COUNT(*) FROM slug WHERE controller = 'tag' AND entityid = %d AND deleted = 0" % copy) == '1', 'Copied tag has no address')
    check(public(site, '/lebensmittelhandel')[0] == 200, 'Copying changed the address of the original tag')
    admin.get('/admin/tag/index/type/shop')
    admin.ajax('/admin/tag/delete/id/1', {})
    check(count('id = 1') == 1, 'A tag in use was deleted')
    admin.get('/admin/tag/index/type/shop')
    admin.ajax('/admin/tag/delete/id/2', {})
    check(count('id = 2') == 0 and public(site, '/ungenutzt')[0] == 404, 'An unused tag was not deleted with its address')
    admin.get('/admin/tag/index/type/shop')
    admin.ajax('/admin/tag/delete/id/9', {})
    check(site.value('SELECT deleted FROM tag WHERE id = 9') == '0', 'A foreign tag was deleted')
    check(not site.errors(), 'PHP errors: %s' % site.errors()[:2])
    print('PASS: %d website tag administration checks' % checks)
finally:
    site.close()
