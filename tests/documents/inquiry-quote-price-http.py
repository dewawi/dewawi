"""Start price of quote drafts created from inquiries, from a temporary installation.

Run with: python3 -B tests/documents/inquiry-quote-price-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
Without a documented public price the machine position of a quote draft created from an inquiry starts like a position a
user adds by hand: a special price valid today that is cheaper than the list price with the customer's rule becomes the
position price without a rule; otherwise the list price applies with the customer's rule once as the position rule
"Kundenrabatt", counted in the totals. An expired, not yet valid or not cheaper special price, a tie with the customer
rule, a customer without a rule and a fixed discount of at least the list price leave the list price, the last two
without a rule; an article without a price gets none and stays flagged. Creating the draft again adds nothing, later
changes of the article or the customer change no existing draft, and a contact of another client yields no draft."""
import datetime
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


today = datetime.date.today()
past, soon = (today - datetime.timedelta(days=2)).isoformat(), (today + datetime.timedelta(days=2)).isoformat()
site = Site()
try:
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, priceruleamount, priceruleaction, clientid, deleted) VALUES
  (70, 7000, 0, 'Rabattkunde', 10, 'bypercent', 1, 0),
  (71, 7001, 0, 'Ohne Regel', NULL, NULL, 1, 0),
  (72, 7002, 0, 'Betrag gleich Listenpreis', 1000, 'byfixed', 1, 0),
  (73, 7100, 0, 'Fremder Kunde', 50, 'bypercent', 2, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, specialprice, specialpricefrom, specialpriceuntil, currency, clientid) VALUES
  (41, 0, 0, 'Sonderpreis gültig', 'S-1', 1000, 800, '%(past)s', '%(soon)s', 'EUR', 1),
  (42, 0, 0, 'Sonderpreis abgelaufen', 'S-2', 1000, 800, NULL, '%(past)s', 'EUR', 1),
  (43, 0, 0, 'Sonderpreis künftig', 'S-3', 1000, 800, '%(soon)s', NULL, 'EUR', 1),
  (44, 0, 0, 'Sonderpreis über Kundenpreis', 'S-4', 1000, 950, NULL, NULL, 'EUR', 1),
  (45, 0, 0, 'Sonderpreis über Listenpreis', 'S-5', 1000, 1200, NULL, NULL, 'EUR', 1),
  (46, 0, 0, 'Sonderpreis gleich Kundenpreis', 'S-6', 1000, 900, NULL, NULL, 'EUR', 1),
  (47, 0, 0, 'Ohne Preis', 'S-7', NULL, NULL, NULL, NULL, 'EUR', 1);
INSERT INTO shopinquirydata (id, formid, shopid, token, data, contactid, clientid) VALUES
  (81, 0, 0, 't-81', '{"sku":"S-1","subject":"Gültig"}', 70, 1),
  (82, 0, 0, 't-82', '{"sku":"S-2","subject":"Abgelaufen","quantity":"2"}', 70, 1),
  (83, 0, 0, 't-83', '{"sku":"S-3","subject":"Künftig"}', 70, 1),
  (84, 0, 0, 't-84', '{"sku":"S-4","subject":"Nicht günstiger"}', 70, 1),
  (85, 0, 0, 't-85', '{"sku":"S-5","subject":"Über Listenpreis"}', 70, 1),
  (86, 0, 0, 't-86', '{"sku":"S-6","subject":"Gleichstand"}', 70, 1),
  (87, 0, 0, 't-87', '{"sku":"S-1","subject":"Ohne Regel gültig"}', 71, 1),
  (88, 0, 0, 't-88', '{"sku":"S-2","subject":"Ohne Regel"}', 71, 1),
  (89, 0, 0, 't-89', '{"sku":"S-2","subject":"Fester Betrag"}', 72, 1),
  (90, 0, 0, 't-90', '{"sku":"S-2","subject":"Fremder Mandant"}', 73, 1),
  (91, 0, 0, 't-91', '{"sku":"S-7","subject":"Ohne Preis"}', 70, 1);
UPDATE permission SET contacts = JSON_SET(contacts, '$.inquiry', JSON_ARRAY('add', 'edit', 'view')) WHERE userid = 1;
""" % {'past': past, 'soon': soon})
    admin = Client(site)

    def create(inquiry):
        admin.get('/contacts/inquiry/edit/id/%d' % inquiry)
        status, page = admin.request('/contacts/inquiry/createquote/id/%d' % inquiry, {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
        return status, page, int(site.value('SELECT IFNULL(quoteid, 0) FROM shopinquirydata WHERE id = %d' % inquiry))

    def state(quote):
        position = site.rows('SELECT id, price, quantity FROM quotepos WHERE parentid = %d AND deleted = 0' % quote)
        rules = site.rows("SELECT IFNULL(title, '-'), amount, action FROM pricerulepos WHERE module = 'sales' AND controller = 'quotepos' AND parentid IN (SELECT id FROM quotepos WHERE parentid = %d) AND deleted = 0" % quote)
        return position, rules, site.value('SELECT subtotal FROM quote WHERE id = %d' % quote)

    rule = [['Kundenrabatt', '10.0000', 'bypercent']]
    quotes = {}
    for inquiry, price, quantity, rules, subtotal in [
            (81, '800.0000', '1.0000', [], '800.0000'),
            (82, '1000.0000', '2.0000', rule, '1800.0000'),
            (83, '1000.0000', '1.0000', rule, '900.0000'),
            (84, '1000.0000', '1.0000', rule, '900.0000'),
            (85, '1000.0000', '1.0000', rule, '900.0000'),
            (86, '1000.0000', '1.0000', rule, '900.0000'),
            (87, '800.0000', '1.0000', [], '800.0000'),
            (88, '1000.0000', '1.0000', [], '1000.0000'),
            (89, '1000.0000', '1.0000', [], '1000.0000')]:
        status, _, quote = create(inquiry)
        check(status == 200 and quote > 0, 'Inquiry %d: no quote draft created: %s' % (inquiry, status))
        position, stored, total = state(quote)
        check(len(position) == 1 and position[0][1:] == [price, quantity], 'Inquiry %d: wrong start price: %s' % (inquiry, position))
        check([[re.sub(r'(\.\d{4})\d*$', r'\1', value) for value in row] for row in stored] == rules, 'Inquiry %d: wrong customer rule: %s' % (inquiry, stored))
        check(total == subtotal, 'Inquiry %d: rule not counted in the totals: %s' % (inquiry, total))
        quotes[inquiry] = quote

    # The special price is named in the draft like on a position added by hand.
    status, page = admin.request('/sales/position/index/parent/quote/type/pos/parentid/%d' % quotes[81], {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
    check(status == 200 and 'Sonderpreis' in page, 'Special price not named in the draft: %s' % status)

    # An article without a price gets no rule and stays flagged for review.
    status, page, quote = create(91)
    position, stored, _ = state(quote)
    check(status == 200 and quote > 0 and len(position) == 1 and float(position[0][1]) == 0 and stored == [], 'Article without price got a price or rule: %s %s' % (position, stored))
    check('kein Preis gepflegt' in site.value('SELECT notes FROM quote WHERE id = %d' % quote), 'Missing price not flagged')

    # A contact of another client is no customer of the inquiry: no draft and no rule.
    before = site.sql('SELECT COUNT(*) FROM quote; SELECT COUNT(*) FROM pricerulepos')
    status, _, quote = create(90)
    check(quote == 0 and site.sql('SELECT COUNT(*) FROM quote; SELECT COUNT(*) FROM pricerulepos') == before, 'Contact of another client used: %s %s' % (status, quote))

    # Creating the draft again adds nothing; later changes of article or customer change no existing draft.
    snapshot = state(quotes[82])
    status, _, quote = create(82)
    check(quote == quotes[82] and state(quote) == snapshot, 'Repeated creation changed the draft: %s' % (state(quote),))
    site.sql("UPDATE item SET price = 2000, specialprice = 500, specialpricefrom = NULL, specialpriceuntil = NULL WHERE id = 42; UPDATE contact SET priceruleamount = 30 WHERE id = 70")
    check(state(quotes[82]) == snapshot, 'Existing draft changed with article or customer')

    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d inquiry quote start price checks' % checks)
finally:
    site.close()
