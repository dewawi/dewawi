"""S1: copying websites and CMS pages, site addresses and the start page through the real administration.

Run with: python3 -B tests/shops/site-copy-http.py (temporary MariaDB, loopback PHP server, synthetic data only)."""
import json
import re
import subprocess
import sys
import threading
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from site_fixture import Client, Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    port = site.port
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, emailsender, smtphost, smtpuser, smtpcredential, analytics, contactenabled, catalogenabled,
  albisenabled, paymentconfigured, clientid, activated, indexable) VALUES
  (1, 'Fixture Original', 'http://localhost:{port}', 'de_DE', 'Europe/Berlin', 'default', 'site@example.invalid', 'smtp.example.invalid', 'fixture',
   'v2:fixture-secret-never-copied', '', 1, 1, 0, 1, 1, 1, 1),
  (2, 'Foreign tenant site', 'http://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', NULL, NULL, NULL, NULL, '', 0, 0, 0, 0, 2, 1, 0);
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Fixture Start', '<p>Original start page</p>', 1, 1, 1),
  (2, 1, 0, '', 'About fixture', '<p>About</p>', 2, 1, 1),
  (3, 1, 0, 'legacy-role', 'Legacy role page', '', 3, 1, 1),
  (4, 2, 0, '', 'Foreign page', '', 1, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid) VALUES
  (1, 0, 'shops', 'page', 2, 'about-fixture', 1), (1, 0, 'shops', 'page', 3, 'legacy-role', 1);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (10, 0, 2, 'hero', '{{"title":"Hero fixture"}}', 1, 1, 1), (11, 0, 2, 'cards', '{{"title":"Cards fixture"}}', 2, 1, 1),
  (12, 11, 2, 'card', '{{"title":"Card A"}}', 1, 1, 1), (13, 11, 2, 'card', '{{"title":"Card B"}}', 2, 1, 0),
  (14, 0, 2, 'text', '{{"title":"Deleted block"}}', 3, 1, 1);
UPDATE pageblock SET deleted = 1 WHERE id = 14;
""")
    admin = Client(site)
    status, body = public(site)
    check(status == 200 and 'Original start page' in body, 'Fixture site not public: %s' % status)

    # Website copy: settings without address, publication, indexing or password; own start page and menus.
    admin.get('/admin/shop')
    status, result = admin.ajax('/admin/shop/copy/id/1', {})
    check(status == 200 and result.get('ok') is True, 'Website copy failed: %s %s' % (status, result))
    copy = int(result['id'])
    row = site.rows(f"SELECT title, IFNULL(url, 'NULL'), activated, indexable, IFNULL(smtpcredential, ''), smtphost, emailsender, language, contactenabled, catalogenabled, paymentconfigured FROM shop WHERE id = {copy}")[0]
    check(row[:5] == ['Fixture Original 2', 'NULL', '0', '0', ''], 'Copy took over address, publication, indexing or password: %s' % row)
    check(row[5:] == ['smtp.example.invalid', 'site@example.invalid', 'de_DE', '1', '1', '1'], 'Copy lost ordinary settings: %s' % row)
    check(site.rows(f"SELECT type, activated FROM page WHERE shopid = {copy}") == [['home', '1']], 'Copy has no own start page')
    check(sorted(r[0] for r in site.rows(f"SELECT position FROM menu WHERE shopid = {copy}")) == ['footer', 'header', 'header-actions'], 'Copy has no menus')
    check(site.value("SELECT COUNT(*) FROM page WHERE shopid = 1") == '3' and site.value("SELECT COUNT(*) FROM config") == '1', 'Copy changed the original or its configuration')
    status, body = public(site)
    check(status == 200 and 'Original start page' in body, 'Original site not reachable after copy')
    status, result = admin.ajax('/admin/shop/copy/id/2', {})
    check(result.get('ok') is not True and site.value("SELECT COUNT(*) FROM shop WHERE clientid = 2") == '1', 'Foreign tenant website copied')

    # Addresses: completion, conflict with another active site, legitimate own base path, invalid input.
    status, result = admin.save('shop', copy, {'url': f'localhost:{port}'})
    check(result.get('ok') is True and result['fields']['url']['value'] == f'https://localhost:{port}', 'Address not completed and returned: %s' % result)
    status, result = admin.save('shop', copy, {'activated': '1'})
    check(result.get('ok') is False and result.get('message') == 'MESSAGES_SITE_URL_CONFLICT', 'Conflicting activation accepted: %s' % result)
    check(site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Conflicting activation stored')
    status, body = public(site)
    check(status == 200 and 'Original start page' in body, 'Original site lost after rejected conflict')
    status, result = admin.save('shop', copy, {'url': f'http://localhost:{port}/en/', 'activated': '1'})
    check(result.get('ok') is True and site.value(f"SELECT CONCAT(url, ' ', activated) FROM shop WHERE id = {copy}") == f'http://localhost:{port}/en 1', 'Own base path rejected: %s' % result)
    status, body = public(site)
    check(status == 200 and 'Original start page' in body, 'Base path copy blocked the original site')
    status, result = admin.save('shop', copy, {'url': f'http://localhost:{port}'})
    check(result.get('message') == 'MESSAGES_SITE_URL_CONFLICT', 'Active copy moved onto the original address')
    status, result = admin.save('shop', 1, {'url': f'http://localhost:{port}/en'})
    check(result.get('message') == 'MESSAGES_SITE_URL_CONFLICT', 'Original moved onto the active copy address')
    status, result = admin.save('shop', copy, {'url': 'not a site address'})
    check(result.get('message') == 'MESSAGES_SITE_URL_INVALID' and site.value(f"SELECT url FROM shop WHERE id = {copy}") == f'http://localhost:{port}/en', 'Invalid address stored')
    status, result = admin.save('shop', copy, {'activated': '0'})
    status, result = admin.save('shop', copy, {'url': f'http://localhost:{port}'})
    check(result.get('ok') is True, 'Inactive copy cannot keep a prepared address')
    status, result = admin.save('shop', copy, {'url': ''})
    check(result.get('ok') is True and site.value(f"SELECT IFNULL(url, 'NULL') FROM shop WHERE id = {copy}") == 'NULL', 'Address cannot be removed')

    # The administration's own address: a site there or on one of its paths would hide administration pages.
    for url in [f'http://127.0.0.1:{port}', f'http://127.0.0.1:{port}/sales', f'http://127.0.0.1:{port}/documents', f'http://127.0.0.1:{port}/media/x']:
        status, result = admin.save('shop', copy, {'url': url, 'activated': '1'})
        check(result.get('message') == 'MESSAGES_SITE_URL_ADMINISTRATION' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Site over the administration accepted: ' + url)
    check(admin.get('/admin/shop/index')[0] == 200, 'Administration lost after a rejected address')
    status, result = admin.save('shop', copy, {'url': f'http://127.0.0.1:{port}/web', 'activated': '1'})
    check(result.get('ok') is True and admin.get('/admin/shop/index')[0] == 200, 'Own path beside the administration rejected or harmful: %s' % result)
    admin.save('shop', copy, {'activated': '0'})
    admin.save('shop', copy, {'url': ''})

    # Forwarding headers never name the administration; with the operator file a chosen Host header no longer hides it.
    def forged(values, headers):
        admin.get(f'/admin/shop/edit/id/{copy}')
        status, text = admin.request(f'/admin/shop/edit/id/{copy}', values, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token, **headers})
        return json.loads(text) if text.startswith('{') else {'raw': text[:300]}
    erp_address = f'http://127.0.0.1:{port}'
    for headers in [{'X-Forwarded-Host': 'proxy.invalid'}, {'Forwarded': 'host=proxy.invalid;proto=https'}, {'X-Forwarded-Host': 'proxy.invalid', 'X-Forwarded-Port': '443', 'X-Forwarded-Proto': 'https'}]:
        result = forged({'url': erp_address, 'activated': '1'}, headers)
        check(result.get('message') == 'MESSAGES_SITE_URL_ADMINISTRATION' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Forwarding header hid the administration: %s %s' % (headers, result))
    operator_file = site.work / 'm' / 'configs' / 'site.ini'
    operator_file.write_text(f'[administration]\nurl[] = "{erp_address}"\nurl[] = "http://erp-alias.invalid/dewawi"\n')
    for url, host in [(erp_address, 'forged.invalid'), (erp_address + '/sales', 'forged.invalid'), ('http://erp-alias.invalid/dewawi', f'127.0.0.1:{port}'), ('http://erp-alias.invalid', 'forged.invalid')]:
        result = forged({'url': url, 'activated': '1'}, {'Host': host})
        check(result.get('message') == 'MESSAGES_SITE_URL_ADMINISTRATION' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Chosen Host header bypassed the configured administration: %s %s' % (url, result))
    status, result = admin.save('shop', copy, {'url': 'http://erp-alias.invalid/web', 'activated': '1'})
    check(result.get('ok') is True, 'Path beside a configured administration address rejected: %s' % result)
    admin.save('shop', copy, {'activated': '0'})
    operator_file.write_text('[administration]\nurl[] = "not an address"\n')
    status, result = admin.save('shop', copy, {'url': 'http://unrelated.invalid', 'activated': '1'})
    check(result.get('message') == 'MESSAGES_SITE_URL_ADMINISTRATION_INVALID' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Unclear operator file did not stop the operator: %s' % result)
    # A tenant administrator (not the operator) is told whom to ask, with an unclear file and without one.
    site.sql('UPDATE user SET systemoperator = 0 WHERE id = 1')
    for present in [True, False]:
        if not present: operator_file.unlink()
        status, result = admin.save('shop', copy, {'url': 'http://unrelated.invalid', 'activated': '1'})
        check(result.get('message') == 'MESSAGES_SITE_URL_ADMINISTRATION_UNKNOWN' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Tenant administrator activated an address without known administration addresses: %s' % result)
    site.sql('UPDATE user SET systemoperator = 1 WHERE id = 1')
    operator_file.write_text('[administration]\nurl[] = "not an address"\n')
    status, result = admin.save('shop', copy, {'url': 'http://prepared.invalid'})
    check(result.get('ok') is True, 'Unclear operator file blocked preparing an inactive website: %s' % result)
    operator_file.unlink()
    check(public(site)[0] == 200 and admin.get('/admin/shop/index')[0] == 200, 'Operator file changes affected the running websites or the administration')
    admin.save('shop', copy, {'url': ''})

    # Concurrent activation of the same address by two administrators: exactly one wins, the other sees the conflict.
    status, result = admin.ajax('/admin/shop/copy/id/1', {})
    second = int(result['id'])
    for record in [copy, second]: admin.save('shop', record, {'url': f'http://localhost:{port}/race'})
    sessions = [Client(site), Client(site)]
    for session, record in zip(sessions, [copy, second]): session.get(f'/admin/shop/edit/id/{record}')
    results = [None, None]
    def activate(index, record):
        results[index] = sessions[index].ajax(f'/admin/shop/edit/id/{record}', {'activated': '1'})[1]
    threads = [threading.Thread(target=activate, args=(index, record)) for index, record in enumerate([copy, second])]
    for thread in threads: thread.start()
    for thread in threads: thread.join()
    check(sorted(str(result.get('ok')) + str(result.get('message', '')) for result in results) == ['FalseMESSAGES_SITE_URL_CONFLICT', 'True'], 'Concurrent activation: %s' % results)
    check(site.value(f"SELECT COUNT(*) FROM shop WHERE url = 'http://localhost:{port}/race' AND activated = 1") == '1', 'Both concurrent activations stored')
    # While another save holds the address lock, a save waits and then reports that it can be retried (from an inactive
    # site, whichever save won above).
    admin.save('shop', copy, {'activated': '0'})
    holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket=' + site.socket, '-uroot', '-e', "SELECT GET_LOCK('dewawi_site_address', 0); SELECT SLEEP(13);"], stdout=subprocess.DEVNULL)
    time.sleep(1)
    status, result = admin.save('shop', copy, {'url': f'http://localhost:{port}/waiting', 'activated': '1'})
    holder.wait(timeout=30)
    check(result.get('message') == 'MESSAGES_SITE_URL_BUSY' and site.value(f"SELECT activated FROM shop WHERE id = {copy}") == '0', 'Save ignored a held address lock: %s' % result)
    status, result = admin.save('shop', copy, {'url': f'http://localhost:{port}/waiting', 'activated': '1'})
    check(result.get('ok') is True, 'Save after the lock was released failed: %s' % result)
    for record in [copy, second]:
        admin.save('shop', record, {'activated': '0'})
        admin.save('shop', record, {'url': ''})
    # A new address while another save activates the site: both wait for the lock and decide on the current row, so the
    # site never becomes active at an address that was not checked (here the original site's address).
    admin.save('shop', copy, {'url': f'http://localhost:{port}/checked'})
    sessions = [Client(site), Client(site)]
    for session in sessions: session.get(f'/admin/shop/edit/id/{copy}')
    holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket=' + site.socket, '-uroot', '-e', "SELECT GET_LOCK('dewawi_site_address', 0); SELECT SLEEP(4);"], stdout=subprocess.DEVNULL)
    time.sleep(1)
    results = [None, None]
    def change(index, values):
        results[index] = sessions[index].ajax(f'/admin/shop/edit/id/{copy}', values)[1]
    threads = [threading.Thread(target=change, args=(0, {'activated': '1'})), threading.Thread(target=change, args=(1, {'url': f'http://localhost:{port}'}))]
    threads[0].start()
    time.sleep(.5)
    threads[1].start()
    for thread in threads: thread.join()
    holder.wait(timeout=30)
    state = site.rows(f"SELECT url, activated FROM shop WHERE id = {copy}")[0]
    check(state != [f'http://localhost:{port}', '1'] and any(r.get('message') == 'MESSAGES_SITE_URL_CONFLICT' for r in results), 'Concurrent address change activated an unchecked address: %s %s' % (state, results))
    check(public(site)[0] == 200 and 'Original start page' in public(site)[1], 'Original site lost after concurrent address change')
    admin.save('shop', copy, {'activated': '0'})
    admin.save('shop', copy, {'url': ''})

    # Page copy: unpublished draft with its own address and all blocks, nesting and states; never a second start page.
    admin.get('/admin/page')
    status, result = admin.ajax('/admin/page/copy/id/2', {})
    check(result.get('ok') is True, 'Page copy failed: %s' % result)
    page = int(result['id'])
    check(site.rows(f"SELECT shopid, type, title, activated FROM page WHERE id = {page}") == [['1', '', 'About fixture 2', '0']], 'Page copy not a draft of the same site')
    check(site.value(f"SELECT slug FROM slug WHERE controller = 'page' AND entityid = {page} AND deleted = 0") == str(page), 'Page copy has no own address')
    blocks = site.rows(f"SELECT id, parentid, type, data, activated FROM pageblock WHERE pageid = {page} AND deleted = 0 ORDER BY id")
    check([b[2:] for b in blocks] == [['hero', '{"title":"Hero fixture"}', '1'], ['cards', '{"title":"Cards fixture"}', '1'], ['card', '{"title":"Card A"}', '1'], ['card', '{"title":"Card B"}', '0']], 'Blocks not copied: %s' % blocks)
    check(blocks[0][1] == '0' and blocks[2][1] == blocks[1][0] and blocks[3][1] == blocks[1][0], 'Block nesting not copied')
    check(site.value("SELECT COUNT(*) FROM pageblock WHERE pageid = 2 AND deleted = 0") == '4', 'Original blocks changed')
    status, result = admin.ajax('/admin/page/copy/id/1', {})
    home_copy = int(result['id'])
    check(site.rows(f"SELECT type, activated FROM page WHERE id = {home_copy}") == [['', '0']], 'Copy of the start page became a second start page')
    status, body = public(site)
    check('Original start page' in body, 'Start page changed by copy')
    status, result = admin.ajax('/admin/page/copy/id/4', {})
    check(result.get('ok') is not True and site.value("SELECT COUNT(*) FROM page WHERE clientid = 2") == '1', 'Foreign tenant page copied')

    # Start page: a draft start page waits; publishing it turns the previous one into a content page with an address.
    status, body = admin.get(f'/admin/page/edit/id/{page}')
    check('value="home"' in body and 'value="shipping"' in body, 'Page type choice missing')
    status, result = admin.save('page', page, {'type': 'home'})
    check(result.get('ok') is True and site.rows("SELECT id FROM page WHERE shopid = 1 AND type = 'home' AND activated = 1") == [['1']], 'Draft start page replaced the published one')
    status, body = public(site)
    check('Original start page' in body, 'Site lost its start page while the new one is a draft')
    status, result = admin.save('page', page, {'activated': '1'})
    check(result.get('ok') is True and site.rows("SELECT id FROM page WHERE shopid = 1 AND type = 'home'") == [[str(page)]], 'Published start page did not take over')
    check(site.value("SELECT slug FROM slug WHERE controller = 'page' AND entityid = 1 AND deleted = 0") == '1', 'Previous start page has no address')
    status, body = public(site)
    check(status == 200 and 'Hero fixture' in body, 'New start page not public')
    check(public(site, '/1')[0] == 200 and 'Original start page' in public(site, '/1')[1], 'Previous start page not reachable')
    status, body = admin.get('/admin/page/edit/id/3')
    check('value="legacy-role" selected' in body, 'Stored legacy page type not kept in the choice')
    status, result = admin.save('page', 3, {'title': 'Legacy role page'})
    check(site.value("SELECT type FROM page WHERE id = 3") == 'legacy-role', 'Legacy page type changed on save')

    # Administration: status summary and a go-live check that follows the switched-on functions.
    status, body = admin.get('/admin/shop/edit/id/1')
    check(status == 200 and 'data-site-status="online"' in body and f'href="http://localhost:{port}/"' in body, 'Website status summary missing')
    check(all(f'href="#tab{tab}"' in body for tab in ['overview', 'pages', 'menus', 'products', 'design', 'inquiries', 'settings', 'golive']), 'Website sections missing')
    check(not re.search(r'>\s*(ADMIN|MESSAGES|TABS)_[A-Z_]+\s*<', body), 'Untranslated labels: %s' % re.findall(r'>\s*((?:ADMIN|MESSAGES|TABS)_[A-Z_]+)\s*<', body)[:5])
    check(re.search(r'data-check="checkout" data-status="ready"', body) and 'data-check="payment_methods"' not in body and 'data-check="freight"' not in body, 'Website without checkout asked for payment or shipping')
    check(re.search(r'data-check="notifications" data-status="blocked">.*?href="#tabsettings" data-document-validation-target data-field="emailsender"', body, re.S), 'Blocking check has no direct fix link')
    status, result = admin.save('shop', 1, {'checkoutenabled': '1'})
    status, body = admin.get('/admin/shop/edit/id/1')
    check(re.search(r'data-check="payment_[a-z]+" data-status="blocked">[^<]*<strong[^>]*>[^<]*</strong>\s*<span[^>]*>[^<]*</span>\s*<a class="shop-readiness-fix" href="/admin/shoppayment/index/shopid/1"', body), 'Shop checkout without payment check or fix link')
    admin.save('shop', 1, {'checkoutenabled': '0'})

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
finally:
    site.close()
print(f"PASS: {checks} website copy, address, page copy, start page and administration cases")
