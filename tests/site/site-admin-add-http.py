"""Add buttons of the website administration (pages, menus, menu items, page blocks) through the real front controller.

Run with: python3 -B tests/site/site-admin-add-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The buttons are links that create a record, so they must be sent as POST with the CSRF token (data-method="post",
global.js); a plain GET stays refused with 405. Creating needs the administration, works only inside the own tenant,
and a new block of a published page goes into its draft, never onto the website."""
import html
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import PASSWORD, Client, Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def add_links(body):
    """The add buttons of the child lists on a page: (href, carries data-method="post")."""
    links = []
    for tag in re.findall(r'<a\b[^>]*>', body):
        href = re.search(r'href="([^"]*/add/[^"]*)"', tag)
        if href and 'dw-btn' in tag:
            links.append((html.unescape(href.group(1)), 'data-method="post"' in tag))
    return links


def post(client, path):
    return client.request(path, {'_csrf': client.token})


def count(table, where='1'):
    return int(site.value('SELECT COUNT(*) FROM `%s` WHERE %s' % (table, where)))


site = Site()
try:
    hashed = site.sql("SELECT password FROM user WHERE id = 1").strip()
    site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 1, 0, '', 'About us', '<p>Live</p>', 2, 1, 1),
  (3, 1, 0, '', 'Prepared', '<p>Prepared</p>', 3, 1, 0), (7, 2, 0, '', 'Foreign page', '', 1, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'about-us', 1, 0), (1, 0, 'shops', 'page', 3, 'prepared', 1, 0);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (51, 0, 2, 'hero', '{{"title":"Live hero"}}', 1, 1, 1), (52, 0, 2, 'cards', '{{"title":"Live cards"}}', 2, 1, 1),
  (62, 0, 3, 'cards', '{{"title":"Prepared cards"}}', 1, 1, 1), (71, 0, 7, 'hero', '{{"title":"Foreign hero"}}', 1, 2, 1);
INSERT INTO menu (id, shopid, title, position, ordering, clientid, activated) VALUES
  (1, 1, 'Main', 'header', 1, 1, 1), (9, 2, 'Foreign main', 'header', 1, 2, 1);
INSERT INTO menuitem (id, menuid, pageid, parentid, title, ordering, clientid, activated) VALUES (91, 9, 7, 0, 'Foreign item', 1, 2, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Own category', 'shop', 1, 1), (81, 0, 2, 'Foreign category', 'shop', 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES (2, 0, 'shops', 'menuitem', 91, 'foreign-item', 2, 0);
INSERT INTO user (id, username, password, name, admin, systemoperator, clientid, activated, deleted) VALUES
  (2, 'editor', '{hashed}', 'Editor', 0, 0, 1, 1, 0);
""")
    admin = Client(site)

    # Every add button of the website administration is sent as POST.
    pages = [('/admin/shop/edit/id/1', ['/admin/page/add/shopid/1', '/admin/menu/add/shopid/1']),
             ('/admin/menu/edit/id/1', ['/admin/menuitem/add/menuid/1']),
             ('/admin/page/edit/id/2', ['/admin/pagedraftblock/add/pageid/2/type/text']),
             ('/admin/page/edit/id/3', ['/admin/pageblock/add/pageid/3/type/text'])]
    for page, expected in pages:
        status, body = admin.get(page)
        links = add_links(body)
        check(status == 200 and links, 'No add buttons on %s' % page)
        check(all(method for _, method in links), 'Add button without POST on %s: %s' % (page, [h for h, m in links if not m]))
        for path in expected:
            check(any(href == path for href, _ in links), 'Missing add button %s on %s' % (path, page))
    status, body = admin.get('/admin/pageblock/edit/id/62')
    check(any('/parentid/62' in href and method for href, method in add_links(body)), 'Nested block add button without POST')

    # A plain GET of an add link changes nothing.
    before = [count('page'), count('menu'), count('menuitem'), count('pageblock'), count('pagedraftblock')]
    for path in ['/admin/page/add/shopid/1', '/admin/menu/add/shopid/1', '/admin/menuitem/add/menuid/1', '/admin/pageblock/add/pageid/3/type/text']:
        status, _ = admin.get(path)
        check(status == 405, 'GET %s answered %d instead of 405' % (path, status))
    check([count('page'), count('menu'), count('menuitem'), count('pageblock'), count('pagedraftblock')] == before, 'GET created a record')

    # The new contact button of the shop order view posts the same way to the contact form (shops/order/view.phtml).
    contacts = count('contact')
    status, _ = admin.get('/contacts/contact/add')
    check(status == 405 and count('contact') == contacts, 'GET contact add answered %d or created a contact' % status)
    admin.get('/admin/shop/edit/id/1')
    status, body = post(admin, '/contacts/contact/add')
    check(status == 200 and count('contact', 'clientid = 1') == contacts + 1, 'POST contact add did not create a contact of the own tenant: %d' % status)

    # POST with the token creates the record in the own website and opens it.
    admin.get('/admin/shop/edit/id/1')
    status, body = post(admin, '/admin/page/add/shopid/1')
    page = int(site.value('SELECT MAX(id) FROM page'))
    check(status == 200 and site.rows('SELECT shopid, clientid, activated FROM page WHERE id = %d' % page) == [['1', '1', '0']], 'Page not created unpublished in the own site')
    status, body = post(admin, '/admin/menu/add/shopid/1')
    menu = int(site.value('SELECT MAX(id) FROM menu'))
    check(status == 200 and site.rows('SELECT shopid, clientid FROM menu WHERE id = %d' % menu) == [['1', '1']], 'Menu not created in the own site')
    admin.get('/admin/menu/edit/id/1')
    status, body = post(admin, '/admin/menuitem/add/menuid/1')
    check(status == 200 and site.value('SELECT COUNT(*) FROM menuitem WHERE menuid = 1 AND clientid = 1') == '1', 'Menu item not created')
    item = int(site.value('SELECT id FROM menuitem WHERE menuid = 1'))
    status, body = admin.get('/admin/menu/edit/id/1')
    child = re.search(r'<a class="dw-menuitem-add-child"( data-method="post")? href="([^"]*)"', body)
    check(child and child.group(1) and html.unescape(child.group(2)) == '/admin/menuitem/add/menuid/1/parentid/%d' % item, 'Submenu item link without POST: %s' % (child and child.group(0)))
    status, body = post(admin, '/admin/menuitem/add/menuid/1/parentid/%d' % item)
    check(status == 200 and site.value('SELECT COUNT(*) FROM menuitem WHERE menuid = 1 AND parentid = %d AND clientid = 1' % item) == '1', 'Submenu item not created')
    admin.get('/admin/page/edit/id/3')
    status, body = post(admin, '/admin/pageblock/add/pageid/3/type/text')
    check(status == 200 and site.value('SELECT COUNT(*) FROM pageblock WHERE pageid = 3 AND type = "text"') == '1', 'Block of an unpublished page not created')
    # New blocks start active: they are not public before their page or draft is published, and they show in the preview.
    check(site.value('SELECT activated FROM pageblock WHERE pageid = 3 AND type = "text"') == '1', 'New block of an unpublished page starts inactive')

    # A block added to a published page lands in its draft only.
    live = site.rows('SELECT id, data, activated FROM pageblock WHERE pageid = 2 ORDER BY id')
    published = public(site, '/about-us')
    admin.get('/admin/page/edit/id/2')
    status, body = post(admin, '/admin/pagedraftblock/add/pageid/2/type/text')
    check(status == 200 and site.value('SELECT COUNT(*) FROM pagedraftblock WHERE pageid = 2 AND type = "text" AND COALESCE(liveid, 0) = 0 AND activated = 1') == '1', 'Draft block not created active')
    check(site.rows('SELECT id, data, activated FROM pageblock WHERE pageid = 2 ORDER BY id') == live, 'Adding a block changed the published blocks')
    check(public(site, '/about-us') == published and published[0] == 200, 'Published page changed by a new draft block')

    # Foreign tenants: no block in a foreign page, nothing in the foreign website.
    foreign = [count('page', 'shopid = 2'), count('menu', 'shopid = 2'), count('menuitem', 'menuid = 9'), count('pageblock', 'pageid = 7'), count('pagedraftblock', 'pageid = 7')]
    own = count('menuitem')
    foreign_slugs = site.rows('SELECT * FROM slug WHERE shopid = 2 ORDER BY id')
    for path in ['/admin/pageblock/add/pageid/7/type/text', '/admin/pagedraftblock/add/pageid/7/type/text', '/admin/menuitem/add/menuid/9',
                 '/admin/menuitem/add/menuid/1/parentid/91', '/admin/menuitem/add/menuid/1/pageid/7']:
        admin.get('/admin/shop/edit/id/1')
        post(admin, path)
    check([count('page', 'shopid = 2'), count('menu', 'shopid = 2'), count('menuitem', 'menuid = 9'), count('pageblock', 'pageid = 7'), count('pagedraftblock', 'pageid = 7')] == foreign,
          'A foreign page or menu received a record')
    check(count('menuitem') == own, 'Menu item created below a foreign item or for a foreign page')

    # Saving a menu item keeps its menu and accepts only pages and categories of its website and items outside its own branch.
    sub = int(site.value('SELECT id FROM menuitem WHERE parentid = %d' % item))
    fields = 'SELECT menuid, pageid, categoryid, parentid, ordering FROM menuitem WHERE id IN (%d, %d) ORDER BY id' % (item, sub)
    stored = site.rows(fields)
    for record, values in [(item, {'parentid': '91'}), (item, {'pageid': '7'}), (item, {'categoryid': '81'}), (item, {'menuid': '9'}),
                           (item, {'parentid': str(sub)}), (item, {'parentid': str(item)}), (sub, {'parentid': '424242'})]:
        status, result = admin.save('menuitem', record, values)
        check(result.get('ok') is False and result.get('message') == 'save_failed', 'Menu item %d saved with %s: %s' % (record, values, result))
    check(site.rows(fields) == stored, 'Refused menu item changes were written')
    status, body = admin.get('/admin/menuitem/edit/id/%d' % item)
    parents = re.search(r'<select[^>]*name="parentid"[^>]*>(.*?)</select>', body, re.S)
    check(parents and 'value="%d"' % sub not in parents.group(1) and 'Foreign item' not in body and 'Foreign category' not in body, 'Own branch or foreign records offered')
    for values, column, expected in [({'pageid': '2'}, 'pageid', '2'), ({'categoryid': '11'}, 'categoryid', '11'), ({'parentid': '0'}, 'parentid', '0')]:
        status, result = admin.save('menuitem', sub, values)
        check(result.get('ok') is True and site.value('SELECT %s FROM menuitem WHERE id = %d' % (column, sub)) == expected, 'Own choice %s not saved: %s' % (values, result))
    check(site.rows('SELECT * FROM slug WHERE shopid = 2 ORDER BY id') == foreign_slugs, 'Slugs of the foreign website changed')
    check(site.value("SELECT COUNT(*) FROM slug WHERE controller = 'menuitem' AND shopid = 1 AND entityid = %d" % sub) == '1', 'Slug of the own menu item missing')
    check(site.value("SELECT COUNT(*) FROM page WHERE clientid = 2") == '1' and site.value("SELECT COUNT(*) FROM menu WHERE clientid = 2") == '1', 'Foreign tenant data changed')
    status, body = admin.get('/admin/menu/edit/id/9')
    check(status in (403, 404) or 'Foreign main' not in body, 'Foreign menu opened')

    # Without the administration right nothing is created.
    editor = Client(site, 'editor', PASSWORD)
    status, _ = editor.get('/admin/shop/edit/id/1')
    check(status in (302, 403) or 'Fixture site' not in _, 'Editor without administration opened the website administration')
    before = [count('page'), count('menu'), count('menuitem'), count('pageblock'), count('pagedraftblock')]
    for path in ['/admin/page/add/shopid/1', '/admin/menu/add/shopid/1', '/admin/menuitem/add/menuid/1', '/admin/pageblock/add/pageid/3/type/text', '/admin/pagedraftblock/add/pageid/2/type/text']:
        editor.get('/index/index')
        status, _ = editor.request(path, {'_csrf': editor.token})
        check(status in (302, 403), 'Editor without administration got %d for %s' % (status, path))
    check([count('page'), count('menu'), count('menuitem'), count('pageblock'), count('pagedraftblock')] == before, 'Editor without administration created a record')

    errors = site.errors()
    check(not errors, 'PHP errors: %s' % errors[:3])
    print('PASS: website administration add buttons as POST, GET refused, own tenant only, drafts for published pages, administration right; %d checks' % checks)
finally:
    site.close()
