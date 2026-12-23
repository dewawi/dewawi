#!/usr/bin/env python3
"""Exercise the real public checkout against a temporary database, sessions and mail fixture."""
from html.parser import HTMLParser
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
work = Path(sys.argv[1]).resolve()
if not str(work).startswith('/tmp/dewawi-shop-checkout-db-') or not (work / 'mysql.sock').exists():
    raise SystemExit('Isolated fixture directory and socket required')
fixture = ROOT / 'tests/security/fixtures/shop-checkout-flow.php'
checks = 0

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)

def cli(action='state', *values):
    result = subprocess.check_output(['php', str(fixture), str(work / 'mysql.sock'), action, *map(str, values)], text=True)
    return json.loads(result) if action == 'state' else None

class Inputs(HTMLParser):
    def __init__(self, content):
        super().__init__()
        self.values = {}
        self.feed(content)
    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'input' and attrs.get('name'):
            self.values[attrs['name']] = attrs.get('value', '')

class Client:
    def __init__(self, origin):
        self.origin = origin
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(self, path, values=None, xhr=False, headers=None, timeout=10):
        headers = dict(headers or {})
        if xhr:
            headers['X-Requested-With'] = 'XMLHttpRequest'
        request = urllib.request.Request(self.origin + path, data=urllib.parse.urlencode(values).encode() if values is not None else None, headers=headers)
        try:
            with self.opener.open(request, timeout=timeout) as response:
                return response.status, response.read().decode(), response.geturl()
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode(), error.geturl()
    def checkout(self, item=103, quantity='2.5'):
        status, content, _ = self.request('/a/cart')
        check(status == 200, 'Cart GET failed: ' + content[-1500:])
        config = json.loads(re.search(r'data-config="([^"]+)"', content)[1].replace('&quot;', '"').replace('&amp;', '&'))
        status, body, _ = self.request('/a/cart/add', {'id': item, 'quantity': quantity, 'csrf_token': config['token'], 'revision': config['revision']}, True)
        check(status == 200 and json.loads(body)['success'], 'Cart setup failed: ' + body)
        status, content, _ = self.request('/a/checkout')
        check(status == 200 and 'name="cart_revision"' in content, 'Checkout form missing: ' + content[-2000:])
        values = Inputs(content).values
        values.update({'billingname': 'Alice <script>alert(1)</script>', 'billingcompany': 'Example GmbH', 'billingdepartment': '', 'billingstreet': 'Testweg 1', 'billingpostcode': '10115', 'billingcity': 'Berlin', 'billingcountry': 'DE', 'billingphone': '+49 30 111', 'email': 'alice@example.com', 'message': 'Bitte vorher anrufen', 'differentshippingaddress': '0', 'privacy': '1', 'checkout_stage': 'preview'})
        return values, content
    def preview(self, values):
        status, body, _ = self.request('/a/checkout/send', values, True)
        check(status == 200 and json.loads(body).get('success'), 'Preview failed: ' + body)
        response = json.loads(body)
        html = response['reviewHtml']
        values = dict(values, csrf_token=response['csrfToken'])
        values = dict(values, checkout_stage='confirm', review_token=Inputs(html).values['review_token'])
        return values, html

cli('init')
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
origin = f'http://127.0.0.1:{port}'
env = dict(os.environ, DEWAWI_CHECKOUT_TEST_SOCKET=str(work / 'mysql.sock'))
log_path = work / 'checkout-flow-http.log'
with log_path.open('w') as log:
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(work), str(fixture)], env=env, stdout=log, stderr=log)
    try:
        client = Client(origin)
        for _ in range(100):
            try:
                status, content, _ = client.request('/a/checkout/success')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        check(status == 404 and 'Wir haben Ihre Bestellung erhalten' not in content, 'Direct success URL claims a saved order')
        legacy = Client(origin)
        legacy_values, _ = legacy.checkout()
        legacy_values, legacy_review = legacy.preview(legacy_values)
        check('data-checkout-confirm' not in legacy_review and 'name="checkout_quote"' not in legacy_review and 'mailto:shop@example.invalid' in legacy_review, 'Legacy freight without inquiry permits binding completion or lacks contact')
        before = cli()
        status, body, _ = legacy.request('/a/checkout/send', legacy_values, True)
        check(status == 409 and cli() == before, 'Unknown legacy freight stored a new order')
        legacy_values['csrf_token'] = json.loads(body)['csrfToken']
        cli('channels', 0, 1)
        legacy_values, legacy_review = legacy.preview(dict(legacy_values, checkout_stage='preview'))
        check('name="checkout_quote"' in legacy_review and 'data-checkout-confirm' not in legacy_review, 'Inquiry-only feature did not enable non-binding legacy inquiry')
        before = cli()
        status, body, _ = legacy.request('/a/checkout/send', dict(legacy_values, checkout_quote='1'), True)
        after = cli()
        check(status == 200 and len(after['orders']) == len(before['orders']) and len(after['inquiries']) == len(before['inquiries']) + 1, 'Legacy inquiry lost existing request workflow')
        check(float(json.loads(legacy.request('/a/cart/count', xhr=True)[1])['cartItemCount']) == 2.5, 'Legacy inquiry cleared the cart')
        initial_mails = cli()['mails']
        cli('shipping-init')
        cli('shipping-tariff', '0.00')
        cli('phase', 'base')
        values, page = client.checkout()
        check('Versandkosten netto' in page and '297,50' in page and '47,50' in page, 'Initial ERP gross/tax or explicit zero freight missing')
        check('<img src=x' not in page and '&lt;img src=x' in page, 'Initial article title is not escaped')
        check('for="checkout-billingstreet"' in page and 'autocomplete="billing street-address"' in page, 'Visible field labels or autocomplete missing')
        check(cli()['orders'] == [], 'GET checkout created an order')
        status, body, _ = client.request('/a/checkout/send', dict(values, csrf_token='invalid'), True)
        check(status == 403 and 'csrf_token' in json.loads(body)['errors'], 'Invalid CSRF accepted')
        values['csrf_token'] = Inputs(client.request('/a/checkout')[1]).values['csrf_token']
        status, body, _ = client.request('/a/checkout/send', dict(values, billingcity='', email='invalid', billingcountry='XX'), True)
        errors = json.loads(body)['errors']
        check(status == 422 and all(key in errors for key in ['billingcity', 'email', 'billingcountry']), 'Field errors not returned: ' + body)
        values['csrf_token'] = json.loads(body)['csrfToken']
        status, html, _ = client.request('/a/checkout/send', dict(values, billingcity=''))
        check(status == 422 and 'aria-invalid="true"' in html and 'Testweg 1' in html and 'dw-field__error' in html, 'Plain POST did not retain form and inline errors')
        # A rendered form rotates the CSRF hash, just as a browser opening the page does.
        values['csrf_token'] = Inputs(html).values['csrf_token']
        status, body, _ = client.request('/a/checkout/send', dict(values, differentshippingaddress='1'), True)
        check(status == 422 and 'shippingname' in json.loads(body)['errors'], 'Different address fields are not required')
        values['csrf_token'] = json.loads(body)['csrfToken']
        values['shippingcountry'] = 'XX'
        status, body, _ = client.request('/a/checkout/send', dict(values, checkout_stage='confirm'), True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and not cli()['orders'], 'Final submission bypassed the mandatory review')
        values['csrf_token'] = json.loads(body)['csrfToken']
        values, review = client.preview(values)
        check(review.count('Testweg 1') == 2 and '&lt;script&gt;' in review and '<script>' not in review, 'Same-address normalization or escaping failed')
        check('297,50' in review and '47,50' in review and 'keine Zahlung' in review and 'Zahlungspflichtig bestellen' in review, 'Review amounts, payment or existing order semantics missing')
        check(cli()['orders'] == [] and cli()['mails'] == initial_mails, 'Preview persisted or emailed an order')
        status, body, _ = client.request('/a/checkout/send', dict(values, billingstreet='Changed after preview'), True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED', 'Unreviewed address change accepted')
        values['csrf_token'] = json.loads(body)['csrfToken']
        cli('tax-change', 20)
        status, body, _ = client.request('/a/checkout/send', values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED', 'Unreviewed tax change accepted')
        values['csrf_token'] = json.loads(body)['csrfToken']
        cli('tax-change', 19)
        cli('price-change', 110)
        status, body, _ = client.request('/a/checkout/send', values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CART_CHANGED', 'Price revalidation bypassed')
        values['csrf_token'] = json.loads(body)['csrfToken']
        cli('price-change', 100)
        # Plain POST preview and final submission retain the existing redirect route.
        status, html, _ = client.request('/a/checkout/send', dict(values, checkout_stage='preview'))
        check(status == 200 and 'name="review_token"' in html and 'name="checkout_stage" value="confirm"' in html, 'Plain POST review missing')
        values.update({key: val for key, val in Inputs(html).values.items() if key in ['csrf_token', 'review_token', 'checkout_stage', 'checkout_token', 'cart_revision']})
        before = cli()
        status, receipt, location = client.request('/a/checkout/send', values, headers={'X-Fixture-Mail-Fail': 'exception'})
        after = cli()
        check(status == 200 and location.endswith('/a/checkout/success') and len(after['orders']) == len(before['orders']) + 1, 'Final submission did not store then redirect: ' + str(status) + ' ' + receipt[-2000:])
        number = after['orders'][-1]['orderid']
        check(str(number) in receipt and 'Ihre Bestellung wurde gespeichert' in receipt and 'keine Zahlung' in receipt, 'Stored order number, notification failure or no-payment message missing')
        check(after['mails'] == before['mails'] + 1 and after['positions'] == 1 and after['history'] == 1, 'Mail, positions or initial history duplicated')
        check(float(after['orders'][-1]['total']) == 250 and float(after['orders'][-1]['taxes']) == 47.5 and float(after['orders'][-1]['grosstotal']) == 297.5, 'Stored totals differ from review')
        status, legacy_receipt, _ = client.request('/a/checkout/success', headers={'X-Fixture-Legacy-Receipt': '1'})
        check(status == 200 and str(number) in legacy_receipt and 'Ihre Bestellung wurde gespeichert' in legacy_receipt, 'Existing C1 session receipt was lost')
        status, repeated, _ = client.request('/a/checkout/send', values)
        check(status == 200 and cli() == after and str(number) in repeated, 'Repeated POST duplicated order or notification')
        check(client.request('/a/checkout/success')[0] == 200 and cli() == after, 'Confirmation reload changed storage')
        stranger = Client(origin)
        status, body, _ = stranger.request('/a/checkout/send', values, True)
        check(status == 403 and not json.loads(body)['success'] and cli() == after, 'Another session reused checkout capabilities')
        status, foreign, _ = stranger.request('/a/checkout/success?orderid=' + str(number) + '&checkout_token=' + values['checkout_token'])
        check(status == 404 and 'Testweg 1' not in foreign, 'URL parameters exposed another session order')
        for prefix in ['/b', '/c']:
            status, foreign, _ = client.request(prefix + '/checkout/success')
            check(status == 404 and 'Testweg 1' not in foreign, 'Shop or tenant switch exposed receipt')
        status, body, _ = client.request('/a/checkout/send', dict(values, status_only='1'), True)
        check(status == 403 and not json.loads(body)['success'], 'Old checkout token survived a context switch')
        # An item without tax rate cannot be put into the cart.
        missing = Client(origin)
        status, content, _ = missing.request('/a/cart')
        config = json.loads(re.search(r'data-config="([^"]+)"', content)[1].replace('&quot;', '"').replace('&amp;', '&'))
        before = cli()
        status, body, _ = missing.request('/a/cart/add', {'id': 105, 'quantity': '1', 'csrf_token': config['token'], 'revision': config['revision']}, True)
        check(status == 400 and not json.loads(body)['success'] and not json.loads(body)['cart'] and cli() == before, 'Item without tax rate was added to the cart')
        # A numerical zero without exemption evidence cannot bind a new order.
        for item in [106]:
            tax_client = Client(origin)
            tax_values, tax_page = tax_client.checkout(item)
            tax_values, tax_review = tax_client.preview(tax_values)
            check('Nicht vollständig bekannt' in tax_review and 'data-checkout-confirm' not in tax_review, 'Unknown or unproven zero tax permitted a binding order')
            before = cli()
            status, body, _ = tax_client.request('/a/checkout/send', dict(tax_values, taxfree='1', vatin='DE123456789', vat_id_verified='1'), True)
            check(status == 409 and cli() == before, 'Browser tax claims bypassed unknown tax or stored an order')
        # A transaction failure leaves no positions, history or receipt for that attempt.
        failed = Client(origin)
        failed_values, _ = failed.checkout(104)
        failed_values, _ = failed.preview(failed_values)
        before = cli()
        status, body, _ = failed.request('/a/checkout/send', failed_values, True)
        check(status == 503 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_SAVE_UNCERTAIN' and cli() == before, 'Failed transaction claims success or leaves partial data')
        status, body, _ = failed.request('/a/checkout/send', dict(failed_values, status_only='1'), True)
        check(status == 200 and json.loads(body)['stored'] is False, 'Recovery invented a failed order')
        check(failed.request('/a/checkout/success')[0] == 404, 'Failed order has a success receipt')
        # Losing the response after commit must recover without creating or emailing again.
        interrupted = Client(origin)
        interrupted_values, _ = interrupted.checkout()
        interrupted_values, _ = interrupted.preview(interrupted_values)
        before = cli()
        try:
            interrupted.request('/a/checkout/send', interrupted_values, True, {'X-Fixture-Mail-Delay': '1'}, timeout=.1)
            raise AssertionError('Timeout fixture did not interrupt response')
        except (TimeoutError, socket.timeout):
            pass
        status, body, _ = interrupted.request('/a/checkout/send', dict(interrupted_values, status_only='1'), True)
        recovery = json.loads(body)
        after = cli()
        check(status == 200 and recovery['stored'] and recovery['redirect'] == '/a/checkout/success', 'Lost response did not recover committed order')
        check(len(after['orders']) == len(before['orders']) + 1 and after['mails'] == before['mails'] + 1, 'Recovery duplicated order or email')
        status, receipt, _ = interrupted.request(recovery['redirect'])
        check(status == 200 and str(after['orders'][-1]['orderid']) in receipt, 'Recovery receipt shows wrong order number')
        # A replay of the completed checkout must preserve a newly started cart.
        new_values, _ = interrupted.checkout()
        cart_before = interrupted.request('/a/cart/count', xhr=True)[1]
        interrupted.request('/a/checkout/send', dict(interrupted_values, status_only='1'), True)
        check(interrupted.request('/a/cart/count', xhr=True)[1] == cart_before, 'Receipt recovery cleared a newer cart')
        status, body, _ = interrupted.request('/a/checkout/send', dict(interrupted_values, checkout_token='a' * 32, status_only='1'), True)
        check(status == 403 and not json.loads(body)['success'], 'Recovery accepted unbound token')
        malformed = Client(origin)
        status, html, _ = malformed.request('/a/checkout/send', {'billingname[invalid]': 'nested'})
        check(status == 413 and 'Fatal error' not in html and 'Bestellformular' in html, 'Malformed plain POST did not recover safely')
        print(f'PASS: {checks} public checkout review, totals, field errors, mail failure, replay, timeout recovery and receipt isolation checks')
        # Browser tests reuse this isolated HTTP server and database.
        browser = subprocess.run(['python3', str(ROOT / 'tests/site/checkout-http.py'), origin], text=True, capture_output=True)
        print(browser.stdout)
        if browser.returncode:
            raise AssertionError(browser.stderr)

        cli('phase', 'shipping')
        cli('shipping-tariff', '12.00')
        shipping = Client(origin)
        values, page = shipping.checkout(quantity='2')
        check('value="pickup"' in page, 'Enabled pickup is not selectable')
        values, review = shipping.preview(dict(values, shipping_net='0', shipping_amount='0', shippingmethod='delivery'))
        check('252,28' in review and '40,28' in review and '12,00' in review and 'nicht enthalten' not in review, 'Shipping was forged, excluded or taxed incorrectly: ' + review)
        before = cli()
        cli('shipping-tariff', '15.00')
        status, body, _ = shipping.request('/a/checkout/send', values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and len(cli()['orders']) == len(before['orders']), 'Tariff change did not invalidate review')
        values['csrf_token'] = json.loads(body)['csrfToken']
        cli('shipping-tariff', '12.00')
        values, review = shipping.preview(dict(values, checkout_stage='preview'))
        status, body, _ = shipping.request('/a/checkout/send', values, True)
        check(status == 200 and json.loads(body)['redirect'].endswith('/checkout/success'), 'Shipping order failed: ' + str(status) + ' ' + body)
        stored = cli()['orders'][-1]
        freight = json.loads(stored['snapshot'])['freight']
        check(float(stored['grosstotal']) == 252.28 and freight['net'] == '12.00' and freight['taxes'] == '2.28' and freight['destination']['country'] == 'DE' and freight['configuration_hash'], 'Immutable shipping snapshot incomplete')
        status, receipt, _ = shipping.request('/a/checkout/success')
        check('252,28' in receipt and '12,00' in receipt and 'Versandkosten netto' in receipt, 'Shipping receipt differs from saved order')
        before = cli()
        shipping.request('/a/checkout/send', values, True)
        check(cli() == before, 'Shipping replay duplicated order or notification')

        pickup = Client(origin)
        pickup_values, _ = pickup.checkout(quantity='1')
        pickup_values, pickup_review = pickup.preview(dict(pickup_values, shippingmethod='pickup'))
        check('119,00' in pickup_review and 'Selbstabholung' in pickup_review and '0,00' in pickup_review, 'Explicit zero pickup was confused with unknown shipping')
        cli('pickup', 0)
        status, body, _ = pickup.request('/a/checkout/send', pickup_values, True)
        check(status == 422, 'Revoked pickup accepted by form')
        cli('pickup', 1)

        unavailable = Client(origin)
        unavailable_values, _ = unavailable.checkout(quantity='1')
        unavailable_values, unavailable_review = unavailable.preview(dict(unavailable_values, billingcountry='AT'))
        check('data-checkout-confirm' not in unavailable_review and 'nicht verfügbar' in unavailable_review, 'Unserved country offers binding checkout')
        status, body, _ = unavailable.request('/a/checkout/send', unavailable_values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_SHIPPING_UNAVAILABLE', 'Direct confirm bypassed unavailable shipping')

        cli('shipping-tariff', '0.00')
        free = Client(origin)
        free_values, _ = free.checkout(quantity='1')
        free_values, free_review = free.preview(free_values)
        check('data-checkout-confirm' in free_review and '119,00' in free_review and '0,00' in free_review, 'Explicit free shipping not orderable')
        before = cli()
        status, body, _ = free.request('/a/checkout/send', dict(free_values, checkout_quote='1'), True)
        check(status == 422 and json.loads(body)['code'] == 'SHOPS_FORM_INVALID' and cli() == before, 'Inquiry intent was interpreted as a binding order')
        cli('shipping-tariff', 'manual')
        quote = Client(origin)
        quote_values, _ = quote.checkout(quantity='1')
        quote_values, quote_review = quote.preview(quote_values)
        check('data-checkout-confirm' not in quote_review and 'name="checkout_quote"' in quote_review and '€' not in re.search(r'<dd data-checkout-shipping>(.*?)</dd>', quote_review)[1], 'Manual freight invented a fee or lacks inquiry action')
        status, body, _ = quote.request('/a/checkout/send', quote_values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_SHIPPING_QUOTE_REQUIRED', 'Quote-only shipping allowed an order')
        quote_values['csrf_token'] = json.loads(body)['csrfToken']
        before = cli()
        status, body, _ = quote.request('/a/checkout/send', dict(quote_values, checkout_quote='1'), True)
        after = cli()
        check(status == 200 and json.loads(body)['redirect'].endswith('/contact/success') and len(after['orders']) == len(before['orders']) and len(after['inquiries']) == len(before['inquiries']) + 1, 'Freight inquiry did not reuse inquiry storage')
        inquiry = json.loads(after['inquiries'][-1]['data'])
        check(inquiry['origin'] == 'shipping_quote' and 'ITEM-103' in inquiry['message'] and 'Testweg 1' in inquiry['message'] and inquiry['_shipping']['status'] == 'quote_required', 'Inquiry lost address, basket or server shipping result')
        quote.request('/a/checkout/send', dict(quote_values, checkout_quote='1'), True)
        check(cli() == after, 'Freight inquiry replay duplicated storage or mail')
        cli('shipping-tariff', '12.00')
        print(f'PASS: {checks} combined legacy and shipping HTTP checks')
        subprocess.run(['python3', str(ROOT / 'tests/site/checkout-shipping-http.py'), origin], check=True)
        tax_start = checks
        cli('phase', 'tax')
        cli('tax-init')
        mixed = Client(origin)
        mixed.checkout(quantity='1')
        tax_values, _ = mixed.checkout(107, '1')
        tax_values, tax_review = mixed.preview(dict(tax_values, taxes='0', taxfree='1', shipping_tax='0', shippingtaxpolicy='forged'))
        check('239,56' in tax_review and 'data-checkout-tax-rate="7"' in tax_review and 'data-checkout-tax-rate="19"' in tax_review, 'Mixed checkout lost ERP tax groups or trusted browser amounts')
        before = cli()
        cli('tax-change', 20)
        status, body, _ = mixed.request('/a/checkout/send', tax_values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and cli() == before, 'Item tax change did not invalidate mixed review')
        tax_values['csrf_token'] = json.loads(body)['csrfToken']
        cli('tax-change', 19)
        tax_values, _ = mixed.preview(dict(tax_values, checkout_stage='preview'))
        cli('tax-policy', 'none')
        status, body, _ = mixed.request('/a/checkout/send', dict(tax_values, shippingtaxpolicy='de_ancillary_net_v1'), True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and cli() == before, 'Revoked tax policy bypassed final review')
        tax_values['csrf_token'] = json.loads(body)['csrfToken']
        cli('tax-policy', 'approved')
        foreign_billing = dict(tax_values, checkout_stage='preview', billingcountry='AT', differentshippingaddress='1', shippingname='Receiver', shippingstreet='German road 1', shippingpostcode='10115', shippingcity='Berlin', shippingcountry='DE')
        tax_values, tax_review = mixed.preview(foreign_billing)
        check('239,56' in tax_review and 'data-checkout-confirm' in tax_review, 'Foreign billing address blocked approved ordinary DE delivery')
        status, body, _ = mixed.request('/a/checkout/send', dict(tax_values, taxfree='1', vatin='ATU12345678', vat_id_verified='1'), True)
        check(status == 200 and json.loads(body)['redirect'].endswith('/checkout/success'), 'Mixed foreign-billing domestic-delivery order failed')
        stored = cli()['orders'][-1]
        snapshot = json.loads(stored['snapshot'])
        check(snapshot['version'] == 4 and float(stored['grosstotal']) == 239.56 and snapshot['tax']['context']['billing_country'] == 'AT' and snapshot['tax']['context']['delivery_country'] == 'DE', 'Tax decision or immutable totals missing')
        check(snapshot['tax']['context']['exemption'] == 'not_applied' and snapshot['tax']['context']['vat_id_verified'] is False and [group['taxes'] for group in snapshot['tax']['groups']] == ['7.42', '20.14'], 'Unverified buyer information granted exemption or changed ERP group rounding')
        before = cli()
        mixed.request('/a/checkout/send', tax_values, True)
        check(cli() == before, 'Mixed tax replay duplicated order or notification')
        for country, company, vat in [('AT', '', ''), ('AT', 'Unverified company', 'ATU12345678'), ('CH', 'Export company', '')]:
            requester = Client(origin)
            request_values, _ = requester.checkout(quantity='1')
            request_values, review = requester.preview(dict(request_values, billingcountry=country, billingcompany=company, vatin=vat, taxfree='1'))
            check('data-checkout-confirm' not in review and 'name="checkout_quote"' in review and '12,00' in review and 'Nicht vollständig bekannt' in review, 'Unverified B2C/B2B/export case was taxed, lost known freight or lacks inquiry')
            before = cli()
            status, body, _ = requester.request('/a/checkout/send', request_values, True)
            check(status == 409 and cli() == before, 'Cross-border tax review accepted binding order')
            request_values['csrf_token'] = json.loads(body)['csrfToken']
            status, body, _ = requester.request('/a/checkout/send', dict(request_values, checkout_quote='1'), True)
            after = cli()
            check(status == 200 and len(after['orders']) == len(before['orders']) and len(after['inquiries']) == len(before['inquiries']) + 1, 'Tax inquiry failed to persist without order')
            inquiry = json.loads(after['inquiries'][-1]['data'])
            check(inquiry['_shipping']['net'] == '12.00' and json.loads(inquiry['_order']['snapshot'])['tax']['status'] == 'quote_required', 'Tax inquiry lost known freight or decision')
        print(f'PASS: {checks - tax_start} mixed-tax HTTP, country decisions, verified-context gates, tampering, review invalidation and replay checks')
        cli('phase', 'tax-browser')
        subprocess.run(['python3', '-B', str(ROOT / 'tests/site/checkout-tax-http.py'), origin], check=True)
        payment_start = checks
        cli('phase', 'payment')
        cli('payment-init')
        payer = Client(origin)
        payment_values, payment_form = payer.checkout(quantity='1')
        check('Invoice fixture' not in payment_form and 'Other shop method' not in payment_form, 'Guest payment options expose invoice or another shop')
        for forged in ['203', '204', '202', '999999']:
            before = cli()
            status, body, _ = payer.request('/a/checkout/send', dict(payment_values, paymentmethod=forged, contactid='801', customerid='1801', company='Known fixture company', invoiceapproved='1'), True)
            check(status == 422 and json.loads(body)['code'] == 'SHOPS_PAYMENT_UNAVAILABLE' and cli() == before, 'Known email, forged identity or unavailable method allowed invoice/delivery payment')
            payment_values['csrf_token'] = json.loads(body)['csrfToken']
        payment_values, payment_review = payer.preview(dict(payment_values, paymentmethod='201', iban='FORGED', due_days='999', payment_status='paid'))
        check('Bank transfer fixture' in payment_review and 'DE89370400440532013000' in payment_review and 'FORGED' not in payment_review and 'Zahlung nicht bestätigt' in payment_review, 'Payment review trusts posted bank details or claims payment')
        before = cli()
        cli('payment-active', 0)
        status, body, _ = payer.request('/a/checkout/send', payment_values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and cli() == before, 'Disabled payment bypasses review fingerprint')
        payment_values['csrf_token'] = json.loads(body)['csrfToken']
        cli('payment-active', 1)
        payment_values, _ = payer.preview(dict(payment_values, checkout_stage='preview'))
        cli('payment-terms', 'Changed transfer instructions')
        status, body, _ = payer.request('/a/checkout/send', payment_values, True)
        check(status == 409 and json.loads(body)['code'] == 'SHOPS_CHECKOUT_REVIEW_CHANGED' and cli() == before, 'Changed payment terms bypass final review')
        payment_values['csrf_token'] = json.loads(body)['csrfToken']
        cli('payment-terms', 'Stored transfer instructions')
        payment_values, _ = payer.preview(dict(payment_values, checkout_stage='preview'))
        status, body, _ = payer.request('/a/checkout/send', payment_values, True)
        check(status == 200 and json.loads(body)['success'], 'Prepayment order failed')
        stored = cli()['orders'][-1]
        payment_snapshot = json.loads(stored['snapshot'])
        check(payment_snapshot['version'] == 4 and payment_snapshot['payment']['selected']['id'] == 201 and payment_snapshot['payment']['identity'] is None and payment_snapshot['payment']['payment_status'] == 'unconfirmed', 'Known email created an identity, invoice or paid status')
        before = cli()
        payer.request('/a/checkout/send', payment_values, True)
        check(cli() == before, 'Payment replay duplicated order or mail')
        cli('payment-terms', 'Current changed instructions')
        status, receipt, _ = payer.request('/a/checkout/success')
        check(status == 200 and 'Stored transfer instructions' in receipt and 'Current changed instructions' not in receipt, 'Receipt recalculated current payment instructions')
        cli('payment-terms', 'Stored transfer instructions')
        collector = Client(origin)
        collection_values, _ = collector.checkout(quantity='1')
        collection_values, collection_review = collector.preview(dict(collection_values, shippingmethod='pickup', paymentmethod='202'))
        check('Collection fixture' in collection_review and '119,00' in collection_review, 'Collection payment lost pickup freight or taxes')
        status, body, _ = collector.request('/a/checkout/send', collection_values, True)
        check(status == 200 and json.loads(cli()['orders'][-1]['snapshot'])['payment']['selected']['kind'] == 'pickup', 'Valid collection payment failed')
        cli('payment-active', 0)
        blocked = Client(origin)
        blocked_values, _ = blocked.checkout(quantity='1')
        blocked_values, blocked_review = blocked.preview(blocked_values)
        check('data-checkout-confirm' not in blocked_review and 'Keine zulässige Zahlungsart' in blocked_review and 'mailto:' in blocked_review, 'No method permits binding order, hides explanation or loses contact')
        before = cli()
        status, body, _ = blocked.request('/a/checkout/send', blocked_values, True)
        check(status == 409 and cli() == before, 'No payment method stored order')
        cli('payment-active', 1)
        print(f'PASS: {checks - payment_start} payment HTTP identity, current eligibility, review, immutable receipt, replay and collection checks')
        cli('payment-terms', 'Stored transfer instructions ' + 'X' * 200)
        cli('phase', 'payment-browser')
        subprocess.run(['python3', '-B', str(ROOT / 'tests/site/checkout-payment-http.py'), origin], check=True)

    except Exception:
        print(log_path.read_text()[-10000:], file=sys.stderr)
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
