"""Product results of the website search through the real front controller.

Run with: python3 -B tests/site/search-results-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A product result shows its picture and the price of the product list (list price with tax, special price, on request);
pages and categories stay plain. Products that are not public appear neither as result nor with a picture or price.
Attributes and options count as product text only in titled groups, as on the product page. The marker attribute of the
technical selection is internal everywhere on the website, whatever its group or spelling."""
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def results(body):
    return {re.search(r'<h2><a [^>]*>([^<]*)</a></h2>', article).group(1): article
            for article in re.findall(r'<article class="dw-search-result[^"]*">.*?</article>', body, re.S)}


site = Site()
try:
    image = site.work / 'm' / 'media' / '1' / '0' / '1' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 1, 0, '', 'Chiller service', '<p>Maintenance of every chiller.</p>', 2, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'service', 1, 0), (1, 0, 'shops', 'category', 11, 'chillers', 1, 0),
  (1, 11, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 11, 'shops', 'item', 22, 'chiller-9', 1, 0), (1, 11, 'shops', 'item', 23, 'chiller-12', 1, 0),
  (1, 11, 'shops', 'item', 24, 'chiller-hidden', 1, 0);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, specialprice, currency, taxid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1000, 0, 'EUR', 1, 1, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 0, 0, 'EUR', 1, 1, 1),
  (23, 0, 1, 11, 'Chiller 12 kW', 'CH-12', 2000, 1500, 'EUR', 1, 1, 1), (24, 0, 1, 11, 'Chiller hidden', 'CH-X', 999, 0, 'EUR', 1, 0, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (24, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES (41, 21, 'Leistung', 1, 1), (42, 21, '', 2, 1), (44, 21, 'Maschinenaufbau', 3, 1);
INSERT INTO itematr (parentid, atrsetid, title, description, ordering, clientid) VALUES
  (21, 41, 'Kältemittel', 'R290 Propan', 1, 1), (21, 42, 'Lagerplatz', 'Regal Zebra', 1, 1),
  (21, 44, 'Auslegungsverfahren', 'bergcold', 1, 1), (21, 44, 'Bauform', 'Kompakt Okapi', 2, 1), (21, 41, ' auslegungsVERFAHREN ', 'Tapir', 2, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid, visibility) VALUES (45, 21, 'Wartungsplan', 4, 1, 'internal'), (46, 21, 'Hydraulik', 5, 1, 'documents'),
  (47, 21, 'Geräuschwerte', 6, 1, NULL);
INSERT INTO itematr (parentid, atrsetid, title, description, ordering, clientid, visibility) VALUES
  (21, 41, 'Garantie', 'Zusage Wombat', 3, 1, 'documents'), (21, 41, 'Einkauf', 'Lieferant Gnu', 4, 1, 'internal'), (21, 41, 'Leistungsstufe', 'Stufe Ibis', 5, 1, 'public'),
  (21, 45, 'Intervall', 'Dienst Lemur', 1, 1, 'public'), (21, 46, 'Anschluss', 'Flansch Dingo', 1, 1, NULL), (21, 47, 'Schallpegel', 'Messung Koala', 1, 1, 'internal');
INSERT INTO itemoptset (id, parentid, title, ordering, clientid) VALUES (43, 21, '', 1, 1);
INSERT INTO itemopt (parentid, optsetid, title, description, ordering, clientid) VALUES (21, 43, 'Kalibrierung', 'Werkskalibrierung Quokka', 1, 1);
""")

    status, body = public(site, '/search?q=chiller')
    found = results(body)
    check(status == 200 and {'Chiller 5 kW', 'Chiller 9 kW', 'Chiller 12 kW', 'Chillers', 'Chiller service'} <= set(found), 'Results missing: %s %s' % (status, list(found)))
    check('Chiller hidden' not in body and 'CH-X' not in body and '999' not in body, 'A product that is not public is shown')

    product = found['Chiller 5 kW']
    check('dw-search-result--product' in product and re.search(r'<img[^>]*src="[^"]*chiller\.png"', product), 'Product picture missing: %s' % product)
    check('Listenpreis: 1.000,00' in product and '1.190,00' in product and '19 % MwSt.' in product, 'List price missing: %s' % product)
    check('Auf Anfrage' in found['Chiller 9 kW'] and '<img' not in found['Chiller 9 kW'], 'Price on request or picture wrong: %s' % found['Chiller 9 kW'])
    check('1.500,00' in found['Chiller 12 kW'] and '-25%' in found['Chiller 12 kW'], 'Special price missing: %s' % found['Chiller 12 kW'])
    for title in ['Chillers', 'Chiller service']:
        check('dw-search-result--product' not in found[title] and 'Listenpreis' not in found[title] and '<img' not in found[title], 'Plain result shows product data: %s' % title)

    # The picture repeats the link of the name for pointing devices only; screen readers hear each product once.
    link = re.search(r'<a class="dw-search-result__media" href="([^"]*)" tabindex="-1" aria-hidden="true">', product)
    check(link and link.group(1) == '/chillers/chiller-5', 'Picture link: %s' % (link.group(0) if link else product))

    # Text of untitled groups is hidden on the product page, so it neither finds the product nor shows in the excerpt.
    found = results(public(site, '/search?q=propan')[1])
    check('R290 Propan' in found.get('Chiller 5 kW', ''), 'Attribute of a titled group not searchable: %s' % list(found))
    for term in ['zebra', 'quokka', 'lagerplatz', 'kalibrierung']:
        body = public(site, '/search?q=' + term)[1]
        check('Chiller 5 kW' not in body and 'Zebra' not in body and 'Quokka' not in body, 'Untitled group text public in the search for %s' % term)
    page = public(site, '/chillers/chiller-5')[1]
    check('R290 Propan' in page and 'Regal Zebra' not in page and 'Quokka' not in page, 'Product page shows other attribute groups than the search')

    # The selection marker stays internal on the product page, the product list and in the search; its group stays public.
    listing = public(site, '/chillers')[1]
    for body in [page, listing]:
        check('Kompakt Okapi' in body and 'bergcold' not in body and 'Tapir' not in body and 'uslegungsverfahren' not in body.lower(), 'Selection marker shown on the website')
    check('Kompakt Okapi' in results(public(site, '/search?q=okapi')[1]).get('Chiller 5 kW', ''), 'Public attribute of the marker group not searchable')
    for term in ['bergcold', 'tapir', 'auslegungsverfahren']:
        body = public(site, '/search?q=' + term)[1]
        check('Chiller 5 kW' not in body and 'Tapir' not in body, 'Selection marker public in the search for %s' % term)

    # Levels (PD-02 P1): only public attributes of groups that are not restricted appear on the page, in the list and the
    # search; a group whose attributes are all hidden shows no heading and is not found by its title.
    check('Stufe Ibis' in page and 'Stufe Ibis' in results(public(site, '/search?q=ibis')[1]).get('Chiller 5 kW', ''), 'A public attribute is missing')
    for body in [page, listing]:
        for text in ['Wombat', 'Gnu', 'Lemur', 'Dingo', 'Koala', 'Wartungsplan', 'Hydraulik', 'Geräuschwerte', 'Garantie', 'Einkauf']:
            check(text not in body, 'A documents or internal attribute or its group shows on the website: %s' % text)
    for term, text in [('wombat', 'Zusage Wombat'), ('gnu', 'Lieferant Gnu'), ('lemur', 'Dienst Lemur'), ('dingo', 'Flansch Dingo'), ('koala', 'Messung Koala'),
                       ('wartungsplan', 'Intervall'), ('hydraulik', 'Flansch'), ('ger%C3%A4uschwerte', 'Schallpegel')]:
        body = public(site, '/search?q=' + term)[1]
        check('Chiller 5 kW' not in body and text not in body, 'A documents or internal attribute or group is public in the search for %s' % term)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d search result checks' % checks)
finally:
    site.close()
