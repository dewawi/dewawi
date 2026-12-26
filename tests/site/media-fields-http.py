"""Website media fields (hero, picture with text, card, logo, icon, preview picture of a page) through the real administration and the public website.

Run with: python3 -B tests/site/media-fields-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The fields use the media selection; the server accepts only public pictures of the own tenant, stores the short reference,
keeps the previous choice on refusal, understands older references and never uses a file name as alternative text."""
import base64
import re
import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site, public  # noqa: E402

PNG = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=')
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


def block(block_id):
    return site.value(f'SELECT data FROM pageblock WHERE id = {block_id}')


site = Site()
try:
    media = site.work / 'm' / 'media'
    for path, data in {'1/0/1/website/hero.png': PNG, '1/0/1/website/manual.pdf': b'%PDF-1.4\n%fixture\n', '1/0/1/header/logo.png': PNG, '1/0/1/website/icon.svg': b'<svg xmlns="http://www.w3.org/2000/svg"/>',
                       '2/0/2/website/foreign.png': PNG}.items():
        (media / path).parent.mkdir(parents=True, exist_ok=True)
        (media / path).write_bytes(data)
    fixture(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable, logo) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1, '');
INSERT INTO page (id, shopid, parentid, type, title, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', 1, 1, 0), (3, 1, 0, '', 'Prepared', 2, 1, 0);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (61, 0, 3, 'hero', '{{"title":"Hero","image":"/media/images/legacy-hero.png"}}', 1, 1, 1),
  (62, 0, 3, 'image_text', '{{"title":"Picture","imagealt":"Cooling unit on a roof"}}', 2, 1, 1),
  (63, 0, 3, 'cards', '{{"title":"Cards"}}', 3, 1, 1), (64, 63, 3, 'card', '{{"title":"Card"}}', 1, 1, 1);
""")
    admin = Client(site)

    # The editor uses the media selection on every picture field, no legacy file manager.
    status, body = admin.get('/admin/pageblock/edit/id/62')
    field = re.search(r'<input[^>]*name="image"[^>]*>', body)
    check(status == 200 and 'media-picker.js' in body and field and 'data-media-picker="image"' in field.group(0) and 'data-filemanager' not in field.group(0),
          'Block editor without media selection: %s %s' % (status, field.group(0) if field else body[:300]))
    check('value="/media/images/legacy-hero.png"' in admin.get('/admin/pageblock/edit/id/61')[1], 'Older picture reference not shown')

    # Accepted: own public pictures, also in their older spelling; stored in the short form.
    for block_id, value in [(61, '/media/website/hero.png'), (62, '/media/1/0/1/website/hero.png'), (64, '/media/website/hero.png')]:
        status, result = admin.save('pageblock', block_id, {'image': value})
        check(result.get('ok') is True and '"image":"/media/website/hero.png"' in block(block_id), 'Own picture refused for %d: %s %s' % (block_id, result, block(block_id)))

    # Refused, the previous choice stays: missing, foreign, other host, not a picture, path tricks.
    for value in ['/media/website/missing.png', '/media/2/0/2/website/foreign.png', 'https://example.invalid/x.png', '//example.invalid/x.png',
                  '/media/website/manual.pdf', '/media/website/../header/logo.png', '/files/library/1/secret.png']:
        status, result = admin.save('pageblock', 62, {'image': value})
        check(result.get('ok') is False and result.get('message') == 'MESSAGES_MEDIA_UNAVAILABLE' and '"image":"/media/website/hero.png"' in block(62),
              'Picture accepted or previous choice lost for %s: %s %s' % (value, result, block(62)))

    # The public page shows the pictures with the entered alternative text, never the file name.
    fixture('UPDATE page SET activated = 1 WHERE id = 3; INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES (1, 0, \'shops\', \'page\', 3, \'prepared\', 1, 0);')
    status, body = public(site, '/prepared')
    images = re.findall(r'<img[^>]*>', body)
    hero = [tag for tag in images if 'hero.png' in tag]
    check(status == 200 and len(hero) == 3, 'Public pictures missing: %s %s' % (status, images))
    check(any('alt="Cooling unit on a roof"' in tag for tag in hero) and not any(re.search(r'alt="[^"]*hero', tag) for tag in hero), 'File name used as alternative text: %s' % hero)

    # The short references are delivered by the website: pictures and downloads offered by the link choice.
    src = re.search(r'src="([^"]*hero\.png)"', hero[0]).group(1)
    for path in [src, '/media/website/manual.pdf']:
        status, content = public(site, path)
        check(status == 200, 'Public media not delivered: %s %s' % (path, status))

    # Removing a picture; blocks of a published page change only through its draft (tests/site/page-drafts-http.py).
    fixture('UPDATE page SET activated = 0 WHERE id = 3')
    status, result = admin.save('pageblock', 64, {'image': ''})
    check(result.get('ok') is True and '"image":""' in block(64), 'Picture not removed: %s' % result)

    # Website logo: a picture of the header folder, stored as file name; refused values keep the logo.
    status, body = admin.get('/admin/shop/edit/id/1')
    field = re.search(r'<input[^>]*name="logo"[^>]*>', body)
    check('media-picker.js' in body and field and 'data-media-base="header"' in field.group(0), 'Logo field without media selection: %s' % (field.group(0) if field else ''))
    status, result = admin.save('shop', 1, {'logo': 'logo.png'})
    check(result.get('ok') is True and site.value('SELECT logo FROM shop WHERE id = 1') == 'logo.png', 'Logo refused: %s' % result)
    for value in ['missing.png', '../website/hero.png', '/media/header/logo.png', 'https://example.invalid/logo.png']:
        status, result = admin.save('shop', 1, {'logo': value})
        check(result.get('ok') is False and result.get('message') == 'MESSAGES_MEDIA_UNAVAILABLE' and site.value('SELECT logo FROM shop WHERE id = 1') == 'logo.png',
              'Logo accepted or lost for %s: %s' % (value, result))
    status, body = public(site, '/prepared')
    check(re.search(r'<img[^>]*src="[^"]*logo\.png"[^>]*alt="Fixture site"', body) is not None, 'Public logo missing or without the site name')

    # Preview picture of a page: the same media selection and checks; the public page offers it to link previews (og:image).
    fixture('UPDATE page SET activated = 0 WHERE id = 3')
    status, body = admin.get('/admin/page/edit/id/3')
    field = re.search(r'<input[^>]*name="image"[^>]*>', body)
    check(status == 200 and 'media-picker.js' in body and field and 'data-media-picker="image"' in field.group(0), 'Page picture without media selection: %s' % (field.group(0) if field else body[:300]))
    status, result = admin.save('page', 3, {'image': '/media/1/0/1/website/hero.png'})
    check(result.get('ok') is True and site.value('SELECT image FROM page WHERE id = 3') == '/media/website/hero.png', 'Page picture refused: %s' % result)
    for value in ['/media/website/missing.png', '/media/2/0/2/website/foreign.png', 'https://example.invalid/x.png', '/media/website/manual.pdf']:
        status, result = admin.save('page', 3, {'image': value})
        check(result.get('ok') is False and result.get('message') == 'MESSAGES_MEDIA_UNAVAILABLE' and site.value('SELECT image FROM page WHERE id = 3') == '/media/website/hero.png',
              'Page picture accepted or lost for %s: %s' % (value, result))
    fixture('UPDATE page SET activated = 1 WHERE id = 3')
    status, body = public(site, '/prepared')
    og = re.search(r'<meta[^>]*property="og:image"[^>]*content="([^"]*)"', body)
    check(status == 200 and og and og.group(1) == f'http://localhost:{site.port}/media/website/hero.png', 'Page picture not offered as og:image: %s' % (og.group(0) if og else ''))
    # Older values that are no published picture of the tenant are left out, never offered as a foreign or invented address.
    for value in ['legacy.png', '/media/2/0/2/website/foreign.png', 'https://example.invalid/x.png']:
        fixture("UPDATE page SET image = '%s' WHERE id = 3" % value)
        status, body = public(site, '/prepared')
        check(status == 200 and 'og:image' not in body, 'Unchecked page picture offered for %s' % value)

    # Website icon: without one the page names no icon (browser default); a public raster picture of the own tenant only.
    status, body = public(site, '/prepared')
    check('rel="icon"' not in body, 'Icon link without a chosen icon')
    status, result = admin.save('shop', 1, {'favicon': '/media/1/0/1/website/hero.png'})
    check(result.get('ok') is True and site.value('SELECT favicon FROM shop WHERE id = 1') == '/media/website/hero.png', 'Icon refused: %s' % result)
    for value, message in [('/media/website/icon.svg', 'MESSAGES_SITE_FAVICON_FORMAT'), ('/media/website/missing.png', 'MESSAGES_MEDIA_UNAVAILABLE'),
                           ('/media/2/0/2/website/foreign.png', 'MESSAGES_MEDIA_UNAVAILABLE'), ('https://example.invalid/icon.png', 'MESSAGES_MEDIA_UNAVAILABLE')]:
        status, result = admin.save('shop', 1, {'favicon': value})
        check(result.get('ok') is False and result.get('message') == message and site.value('SELECT favicon FROM shop WHERE id = 1') == '/media/website/hero.png',
              'Icon accepted or lost for %s: %s' % (value, result))
    status, body = public(site, '/prepared')
    icon = re.search(r'<link rel="icon" href="([^"]*)">', body)
    check(icon and icon.group(1).endswith('/media/website/hero.png'), 'Icon link missing: %s' % (icon.group(0) if icon else ''))
    for value in ['/media/website/icon.svg', '/media/2/0/2/website/foreign.png', 'https://example.invalid/icon.png']:
        fixture("UPDATE shop SET favicon = '%s' WHERE id = 1" % value)
        check('rel="icon"' not in public(site, '/prepared')[1], 'Unchecked icon linked for %s' % value)
    status, result = admin.save('shop', 1, {'favicon': ''})
    check(result.get('ok') is True and site.value('SELECT favicon FROM shop WHERE id = 1') == '' and 'rel="icon"' not in public(site, '/prepared')[1], 'Icon not removed: %s' % result)

    # Condition of the website's products in the feed: one of the known values or none (NULL); anything else is refused.
    status, body = admin.get('/admin/shop/edit/id/1')
    field = re.search(r'<select[^>]*name="feedcondition".*?</select>', body, re.S)
    check(status == 200 and field and re.findall(r'<option value="([^"]*)"', field.group(0)) == ['', 'new', 'refurbished', 'used'] and 'ADMIN_FEED_CONDITION' not in body,
          'Feed condition choice missing or untranslated: %s' % (field.group(0) if field else body[:300]))
    status, result = admin.save('shop', 1, {'feedcondition': 'refurbished'})
    check(result.get('ok') is True and site.value('SELECT feedcondition FROM shop WHERE id = 1') == 'refurbished', 'Feed condition refused: %s' % result)
    for value in ['broken', 'NEW', 'used<']:
        status, result = admin.save('shop', 1, {'feedcondition': value})
        check(result.get('ok') is False and site.value('SELECT feedcondition FROM shop WHERE id = 1') == 'refurbished', 'Unknown feed condition accepted or value lost: %r %s' % (value, result))
    status, result = admin.save('shop', 1, {'feedcondition': ''})
    check(result.get('ok') is True and site.value('SELECT COALESCE(feedcondition, \'n\') FROM shop WHERE id = 1') == 'n', 'Feed condition not removed: %s' % result)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d media field checks' % checks)
finally:
    site.close()
