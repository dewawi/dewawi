"""Websites of deleted tenants through the real front controller.

Run with: python3 -B tests/site/deleted-tenant-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A website whose tenant is deleted is no longer served: its address answers like an unknown host, without a server error
and without its content, also for its preview path. Its address stays reserved, so no other tenant can take it over while
the tenant could be restored. Websites of other tenants keep their pages, redirects, canonical addresses and sitemap."""
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


opener = urllib.request.build_opener(NoRedirect)


def fetch(path, host):
    """Status, Location and body of one public request, without following redirects."""
    request = urllib.request.Request(site.public + path, headers={'Host': host})
    try:
        with opener.open(request, timeout=30) as response:
            return response.status, response.headers.get('Location', ''), response.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as error:
        return error.code, error.headers.get('Location', ''), error.read().decode('utf-8', 'replace')


def snapshot(host):
    """What the website of the active tenant answers: status, redirect target, canonical address and sitemap."""
    result = {}
    for path in ['/', '/about-us', '/old-about', '/sitemap.xml', '/robots.txt']:
        status, location, body = fetch(path, host)
        canonical = re.search(r'<link rel="canonical" href="([^"]*)"', body)
        result[path] = (status, location, canonical.group(1) if canonical else None, body if path in ('/sitemap.xml', '/robots.txt') else None)
    return result


site = Site()
try:
    own = 'localhost:%d' % site.port
    other = 'tenant-two.test:%d' % site.port
    site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Second tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://{own}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1),
  (2, 'Second tenant site', 'http://{other}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 1),
  (3, 'Prepared own site', 'http://{other}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 0, 0);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Own start</p>', 1, 1, 1), (2, 1, 0, '', 'About us', '<p>Own about</p>', 2, 1, 1),
  (7, 2, 0, 'home', 'Tenant two start', '<p>Second tenant content</p>', 1, 2, 1), (8, 2, 0, '', 'Second about', '<p>Second tenant about</p>', 2, 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'about-us', 1, 0), (2, 0, 'shops', 'page', 8, 'second-about', 2, 0);
INSERT INTO slugredirect (shopid, path, pathhash, status, module, controller, entityid, clientid) VALUES
  (1, 'old-about', SHA2('old-about', 256), 'redirect', 'shops', 'page', 2, 1);
""")
    before = snapshot(own)
    check(before['/'][0] == 200 and before['/about-us'][0] == 200 and before['/old-about'][0] == 301 and before['/old-about'][1].endswith('/about-us'), 'Active website not served as expected: %s' % {k: v[:3] for k, v in before.items()})
    check('/about-us' in before['/sitemap.xml'][3], 'Sitemap of the active website incomplete')
    status, _, body = fetch('/', other)
    check(status == 200 and 'Second tenant content' in body, 'Website of the second tenant not served before deletion: %d' % status)
    unknown = fetch('/', 'unknown.test:%d' % site.port)[:2]

    # The second tenant is deleted: its website answers like an unknown host, without its content and without errors.
    site.sql('UPDATE client SET deleted = 1 WHERE id = 2')
    for path in ['/', '/second-about', '/sitemap.xml', '/robots.txt', '/_preview/8', '/search?q=Second']:
        status, location, body = fetch(path, other)
        check(status < 500, 'Deleted tenant website answered %d on %s' % (status, path))
        check(not any(text in body for text in ['Second tenant', 'Tenant two', 'Second about', 'second-about']), 'Deleted tenant content served on %s' % path)
        check('tenant-two.test' not in location, 'Deleted tenant website redirects within itself on %s: %s' % (path, location))
    check(fetch('/', other)[:2] == unknown, 'Deleted tenant address does not answer like an unknown host')

    # Everything of the active tenant stays as it was.
    check(snapshot(own) == before, 'Active website changed after another tenant was deleted')

    # The address stays reserved: the own tenant cannot activate a website there while the deleted tenant could be restored.
    admin = Client(site)
    status, result = admin.save('shop', 3, {'activated': '1'})
    check(result.get('ok') is False and result.get('message') == 'MESSAGES_SITE_URL_CONFLICT' and site.value('SELECT activated FROM shop WHERE id = 3') == '0',
          'Address of a deleted tenant taken over: %s' % result)

    # Restoring the tenant serves its website again.
    site.sql('UPDATE client SET deleted = 0 WHERE id = 2')
    status, _, body = fetch('/', other)
    check(status == 200 and 'Second tenant content' in body, 'Restored tenant website not served: %d' % status)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d deleted tenant website checks' % checks)
finally:
    site.close()
