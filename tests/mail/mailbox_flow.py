"""Mailbox setup over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium at 1280/390 px."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import shutil
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
imap = json.loads((work/'imap-fixture.json').read_text())
secrets = [imap['marker']] + [account['password'] for account in imap['accounts'].values()]
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    """One browser-like session per actor: cookies persist, the CSRF token comes from the page."""
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.token = None
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode()
        check(not any(secret in body for secret in secrets), 'Response contains a secret: ' + path)
        return response.status, body, response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


setup = Session(7)
member = Session(1)
admin = Session(4)
outsider = Session(8)

# Overview, prefilled form and protection of every state change.
status, body, headers = setup.get('/mail/mailbox')
check(status == 200 and 'Persönliches Postfach einrichten' in body and 'Gemeinsames Postfach einrichten' not in body, 'Setup overview for a user with permission')
check('private, no-store' in headers.get('Cache-Control', ''), 'Private caching headers')
check(re.search(r'class="dw-nav-link[^"]*" href="[^"]*/mail', body), 'Navigation entry for users with setup permission')
status, body, _ = setup.get('/mail/mailbox/edit/type/personal')
check(status == 200 and 'value="setup@mail.test"' in body and 'name="password" type="password" autocomplete="new-password" maxlength="725" value=""' in body, 'Prefilled setup form, empty password')
check('OAuth2' in body and 'name="_csrf"' in body, 'Provider limits explained; form carries the CSRF token')
check(setup.post('/mail/mailbox/save', {'type': 'personal', 'address': 'client@mail.test'}, token=False)[0] == 403, 'POST without token rejected')
for path in ['/mail/mailbox/save', '/mail/mailbox/sync/id/1', '/mail/mailbox/pause/id/1', '/mail/mailbox/remove/id/1', '/mail/mailbox/member/id/1', '/mail/mailbox/discover']:
    check(setup.get(path)[0] == 405, 'State change through GET rejected: ' + path)
status, body, _ = setup.post('/mail/mailbox/discover', {'type': 'personal', 'address': 'someone@srv.test'})
found = json.loads(body)
check(status == 200 and found['found'] and found['imaphost'] == 'mail.test' and found['imapport'] == imap['ports']['main'] and found['reuse'] is False, 'Discovery over AJAX: ' + body)

# Failed connection test: the form comes back with the inputs, never with the password.
fields = {'type': 'personal', 'address': 'client@mail.test', 'name': 'Kundenpostfach', 'imaphost': 'mail.test', 'imapport': imap['ports']['main'], 'imapsecurity': 'tls', 'imapuser': 'client@mail.test', 'reuse': ''}
status, body, _ = setup.post('/mail/mailbox/save', dict(fields, password='Wrong-Password-123'))
check(status == 422 and 'Anmeldung abgelehnt' in body and 'Wrong-Password-123' not in body and 'value="Kundenpostfach"' in body, 'Rejected login shown in the form')
status, body, _ = setup.post('/mail/mailbox/save', dict(fields, imaphost='', password='Lang-' + 'ü' * 361))
check(status == 422 and 'Das Passwort ist zu lang' in body and 'Lang-' not in body and 'value="Kundenpostfach"' in body, 'Overlong password explained before the server search')
errors = {'de': body}
status, errors['en'], _ = Session(7, locale='en_US').post('/mail/mailbox/save', dict(fields, imaphost='', password='Lang-' + 'ü' * 361))
check(status == 422 and 'The password is too long' in errors['en'], 'Overlong password explained in English')
status, body, headers = setup.post('/mail/mailbox/save', dict(fields, password=imap['accounts']['client']['password']))
location = headers.get('Location', '')
check(status == 302 and '/mail/mailbox/view/id/' in location and 'notice/connected' in location, 'Saved after a successful connection test: ' + str(status) + location)
box = int(re.search(r'/id/([0-9]+)', location).group(1))
status, body, _ = setup.get(f'/mail/mailbox/view/id/{box}/notice/connected')
check(status == 200 and 'Verbindung erfolgreich' in body and 'Abruf ausstehend' in body and 'Jetzt abrufen' in body and 'Technische Details' in body, 'Status page after setup')
check('v1:' not in body and 'cron' not in body and str(work) not in body, 'No ciphertext, command or server path for users')
check('Abruf ausstehend – der automatische Abruf ist derzeit nicht aktiv.' in body, 'Inactive worker explained to the user')
status, body, _ = setup.get(f'/mail/mailbox/edit/id/{box}')
check(status == 200 and 'Leer lassen, um das gespeicherte Passwort beizubehalten.' in body and 'value=""' in body, 'Stored password is never sent back')
status, _, headers = setup.post(f'/mail/mailbox/sync/id/{box}', {})
check(status == 302 and 'notice/requested' in headers.get('Location', ''), 'Retrieve now through POST')

# Other users: indistinguishable from a missing mailbox; administrators see status and may pause only.
for session, label in [(member, 'member of other mailboxes'), (outsider, 'user without mailbox')]:
    check(session.get(f'/mail/mailbox/view/id/{box}')[0] in (403, 404) and session.get(f'/mail/mailbox/edit/id/{box}')[0] in (403, 404), label + ' opens a personal mailbox')
    check(session.post(f'/mail/mailbox/pause/id/{box}', {})[0] in (403, 404), label + ' pauses a personal mailbox')
check(outsider.get('/mail/mailbox')[0] == 403, 'Management page needs membership, permission or administration')
status, body, _ = admin.get(f'/mail/mailbox/view/id/{box}')
check(status == 200 and 'Setup user' in body and 'Abruf pausieren' in body and 'Einstellungen bearbeiten' not in body and 'Posteingang öffnen' not in body, 'Administrator view of a personal mailbox')
check('crontab' in body or '*/5 * * * * php' in body, 'System operator receives the worker command')
check(admin.get(f'/mail/mailbox/edit/id/{box}')[0] == 403 and admin.post(f'/mail/mailbox/remove/id/{box}', {'confirm': '1'})[0] == 403, 'Administrator cannot change a personal mailbox')
check(admin.post(f'/mail/mailbox/pause/id/{box}', {})[0] == 302, 'Administrator pauses')
status, body, _ = setup.get(f'/mail/mailbox/view/id/{box}')
check('Pausiert' in body and 'Abruf fortsetzen' in body and 'Abruf pausiert' in body, 'Owner sees the pause and its history')
check(setup.post(f'/mail/mailbox/resume/id/{box}', {})[0] == 302 and 'Pausiert' not in setup.get(f'/mail/mailbox/view/id/{box}')[1], 'Owner resumes')
status, body, _ = admin.get('/mail/mailbox/edit/type/shared')
check(status == 200 and 'name="type" value="shared"' in body, 'Shared setup for administrators')
check(member.get('/mail/mailbox/edit/type/shared')[0] == 403, 'Shared setup refused for members')
status, body, _ = Session(7, locale='en_US').get(f'/mail/mailbox/view/id/{box}')
check(status == 200 and 'Retrieve now' in body and 'Technical details' in body, 'English status page')

# A sending password that is no longer bound to its server: no confirmation offered, the next step is explained.
def sql(query):
    return subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work/'mysql.sock'), '-uroot', 'mail_test', '-N', '-e', query], check=True, capture_output=True, text=True).stdout
sql(f"UPDATE mailbox SET credentialsource = 'user_smtp', syncblocked = 1, syncstatus = 'authorization_required' WHERE id = {box}")
for locale, text, edit in [('de_DE', 'ohne erneute Eingabe des Passworts geändert', 'Einstellungen bearbeiten'), ('en_US', 'changed without entering the password again', 'Edit settings')]:
    status, body, _ = Session(7, locale=locale).get(f'/mail/mailbox/view/id/{box}')
    check(status == 200 and text in body and '/mail/mailbox/confirm/' not in body and re.search(r'class="dw-btn dw-btn--primary" href="[^"]*/mail/mailbox/edit/id/%d">%s<' % (box, edit), body), 'Unbound sending password explained: ' + locale)
sql(f"UPDATE mailbox SET credentialsource = 'imap', syncblocked = 0, syncstatus = NULL WHERE id = {box}")

# Headless Chromium: discovery through the page script, layout without horizontal overflow, screenshots.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const wait=async(test,ms)=>{for(let i=0;i<ms/100;i++){if(test())return true;await new Promise(r=>setTimeout(r,100))}return false};
 try {
  await load(()=>frame.src='/mail/mailbox?actor=7&tenant=1&locale=de_DE','overview');
  check(doc().querySelectorAll('.dw-mail-boxes tbody tr').length===1&&!overflow(),'Overview layout');
  await load(()=>frame.src='/mail/mailbox/edit/type/personal','form');
  check(!overflow(),'Form layout');
  const status=doc().querySelector('[data-mail-discovery]');
  check(await wait(()=>status.textContent!==''&&status.textContent!==status.dataset.busy,10000),'Initial discovery finished');
  check(doc().querySelector('[data-mail-server]').open&&doc().querySelector('[name=imaphost]').value==='','Unknown server: settings opened for manual entry');
  const address=doc().querySelector('[name=address]');address.value='person@srv.test';address.dispatchEvent(new Event('change',{bubbles:true}));
  check(await wait(()=>doc().querySelector('[name=imaphost]').value==='mail.test',12000),'Discovery fills the server');
  check(doc().querySelector('[name=imapport]').value==='PORT'&&doc().querySelector('[data-mail-discovery]').textContent.includes('mail.test'),'Discovery result shown');
  check(doc().querySelector('[data-mail-reuse]').hidden&&!doc().querySelector('[data-mail-password]').hidden,'Password field when the sending password cannot be reused');
  check(!overflow(),'Form overflows');
  await load(()=>frame.src='/mail/mailbox/view/id/BOX','view');
  check(doc().querySelector('.dw-mail-state')&&!overflow(),'Status layout');
  const details=doc().querySelector('details.dw-mail-details');check(details&&!details.open,'Technical details collapsed');
  result.textContent='PASS: setup overview, discovery, form and status layout';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
'''.replace('PORT', str(imap['ports']['main'])).replace('BOX', str(box))
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
# The rejected form as returned by the server (a POST result), rendered with the page styles.
for lang, page in errors.items():
    (work/f'setup-error-{lang}.html').write_text(page)
for width in [1280, 390]:
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-setup-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
    for name, path in [('mailboxes', '/mail/mailbox?actor=7&tenant=1&locale=de_DE'), ('setup', '/mail/mailbox/edit/type/personal?actor=7&tenant=1&locale=de_DE'),
                       ('status', f'/mail/mailbox/view/id/{box}?actor=7&tenant=1&locale=de_DE'), ('status-admin-en', f'/mail/mailbox/view/id/{box}?actor=4&tenant=1&locale=en_US'),
                       *[(f'setup-error-{lang}', f'/setup-error-{lang}.html') for lang in errors]]:
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}', '--screenshot='+str(shots/f'{name}-{width}.png'), '--user-data-dir='+str(work/f'chromium-setup-shot-{width}'), address+path], capture_output=True, timeout=60)
        check((shots/f'{name}-{width}.png').stat().st_size > 5000, 'Screenshot ' + name)
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} mailbox HTTP, CSRF, rights and browser checks')
