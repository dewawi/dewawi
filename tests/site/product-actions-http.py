"""Product actions of the public catalogue through the real front controller.

Run with: python3 -B tests/site/product-actions-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Without inquiries, a product page leads to the published page of the own website that carries an active contact form;
unpublished pages, inactive blocks, block drafts and other tenants' pages are never offered. In the product list the
picture leads to the product like its name, and the expander names the product for screen readers. A picture title that
only repeats the product name is no caption. Unpublished draft titles stay out of the page, search and sitemap. A product
name with markup or comment openers neither ends nor swallows the page through its structured data."""
import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site, public  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def contact_links(body):
    return re.findall(r'<a class="btn btn-outline-primary btn-lg" href="([^"]*)">Frage zum Produkt stellen</a>', body)


def product():
    status, body = public(site, '/chiller-5')
    check(status == 200, 'Product page not reachable: %s' % status)
    return body


site = Site()
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 2, 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 1, 0, '', 'Kontakt', '<p>Schreiben Sie uns</p>', 5, 1, 1),
  (3, 1, 0, '', 'Vorbereitet', '', 2, 1, 0), (4, 1, 0, '', 'Service', '', 3, 1, 1), (7, 2, 0, '', 'Foreign contact', '', 1, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'kontakt', 1, 0), (1, 0, 'shops', 'page', 3, 'vorbereitet', 1, 0), (1, 0, 'shops', 'page', 4, 'service', 1, 0),
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0),
  (2, 0, 'shops', 'page', 7, 'foreign-contact', 2, 0);
-- Earlier in the menu order than the contact page, but unpublished, inactive or another tenant's.
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (31, 0, 3, 'contact', '{{}}', 1, 1, 1), (41, 0, 4, 'contact', '{{}}', 1, 1, 0), (71, 0, 7, 'contact', '{{}}', 1, 2, 1),
  (21, 0, 2, 'contact', '{{}}', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, shopenabled, clientid) VALUES (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
""")

    # Catalogue with contact form, without inquiries: the product page offers the published contact page.
    body = product()
    check(contact_links(body) == ['/kontakt'], 'Contact link not offered: %s' % contact_links(body))
    check('/vorbereitet' not in body and '/service' not in body and 'foreign' not in body, 'Unpublished, inactive or foreign page linked')

    # Product list: the picture leads to the product, the expander is named after it.
    status, body = public(site, '/chillers')
    check('youtube' not in body.lower() and 'id="video"' not in body, 'Category page carries leftover video markup')
    check(status == 200, 'Category not reachable: %s' % status)
    thumbnail = re.search(r'<a href="([^"]*)" tabindex="-1" aria-hidden="true">', body)
    check(thumbnail and thumbnail.group(1) == '/chiller-5', 'Picture does not lead to the product: %s' % (thumbnail and thumbnail.group(1)))
    check('<span class="visually-hidden">Kurzinfo zu Chiller 5 kW ein- oder ausblenden</span>' in body, 'Expander without product name')
    check('/media/images/chiller.png" tabindex' not in body, 'Picture still leads to the raw image')

    # A contact form on the start page leads there.
    site.sql('UPDATE pageblock SET pageid = 1 WHERE id = 21')
    check(contact_links(product()) == ['/'], 'Start page with contact form not offered')

    # Inactive, deleted or only drafted contact forms are not offered.
    site.sql('UPDATE pageblock SET pageid = 2, activated = 0 WHERE id = 21')
    check(contact_links(product()) == [], 'Inactive contact block offered')
    site.sql('UPDATE pageblock SET activated = 1, deleted = 1 WHERE id = 21')
    check(contact_links(product()) == [], 'Deleted contact block offered')
    site.sql('UPDATE pageblock SET deleted = 0 WHERE id = 21; UPDATE page SET activated = 0 WHERE id = 2')
    check(contact_links(product()) == [], 'Unpublished contact page offered')
    site.sql('UPDATE page SET activated = 1 WHERE id = 2; UPDATE pageblock SET deleted = 1 WHERE id = 21')
    site.sql("""INSERT INTO pagedraft (id, pageid, data, basehash, clientid) VALUES (5, 4, '{}', '', 1);
INSERT INTO pagedraftblock (draftid, liveid, parentid, pageid, type, data, ordering, clientid, activated) VALUES (5, 0, 0, 4, 'contact', '{}', 2, 1, 1);""")
    check(contact_links(product()) == [], 'Drafted contact block offered')
    site.sql('UPDATE pageblock SET deleted = 0 WHERE id = 21')
    check(contact_links(product()) == ['/kontakt'], 'Contact page not offered again')

    # Inquiries take the place of the contact link; without the contact form there is no link.
    site.sql('UPDATE shop SET inquiryenabled = 1 WHERE id = 1')
    body = product()
    check(contact_links(body) == [] and 'data-show-section="inquiry"' in body, 'Inquiry button not used instead')
    site.sql('UPDATE shop SET inquiryenabled = 0, contactenabled = 0 WHERE id = 1')
    check(contact_links(product()) == [], 'Contact link without the contact form')
    site.sql('UPDATE shop SET contactenabled = 1 WHERE id = 1')

    # A picture title is a caption only when it says more than the product name (no repetition below the picture).
    for title, caption in [('Chiller 5 kW', None), ('  chiller 5  KW ', None), ('Front view with service panel', 'Front view with service panel')]:
        site.sql("UPDATE media SET title = '%s' WHERE parentid = 21" % title)
        captions = re.findall(r'<span class="imagetitle">([^<]*)</span>', product())
        check(captions == ([caption] if caption else []), 'Picture caption for %r: %s' % (title, captions))
    site.sql("UPDATE media SET title = '' WHERE parentid = 21")

    # A draft title of a published page stays internal: page, search and sitemap show the published title.
    admin = Client(site)
    status, result = admin.save('page', 2, {'title': 'Geheimer Entwurfstitel'})
    check(status == 200 and result.get('ok') is True, 'Draft not saved: %s' % result)
    check(site.value('SELECT title FROM page WHERE id = 2') == 'Kontakt', 'Draft title went live')
    for path in ['/kontakt', '/search?q=Geheimer', '/search?q=Kontakt', '/sitemap.xml']:
        status, body = public(site, path)
        check(status == 200 and 'Geheimer Entwurfstitel' not in body, 'Draft title public on %s (%s)' % (path, status))
    check('/kontakt' in public(site, '/sitemap.xml')[1], 'Published page missing from the sitemap')

    # Structured data is data: a hostile product name leaves the rest of the page intact and stays readable JSON.
    hostile = 'Chiller </script><!--<script> ]]> & Co'
    site.sql("UPDATE item SET title = '%s' WHERE id = 21" % hostile.replace("'", "''"))
    body = product()
    blocks = re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)
    names = [data.get('name') for data in map(json.loads, blocks) if data.get('@type') == 'Product']
    check(names == [hostile] and not any(re.search(r'[<>&]', block) for block in blocks), 'Structured data altered or unescaped: %s' % blocks)
    check(body.rstrip().endswith('</html>') and '<footer' in body.split(blocks[-1], 1)[1], 'Product page content swallowed after the structured data')
    check('<h1>Chiller &lt;/script&gt;&lt;!--&lt;script&gt; ]]&gt; &amp; Co</h1>' in body, 'Product name not escaped in the heading')
    site.sql("UPDATE item SET title = 'Chiller 5 kW' WHERE id = 21")

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d product action checks' % checks)
finally:
    site.close()
