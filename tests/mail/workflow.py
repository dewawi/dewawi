"""Real mail controller, ACL plugin, views and layout over loopback HTTP, then headless Chromium at 1280/390 px."""
from pathlib import Path
import http.cookiejar
import json
import re
import shutil
import subprocess
import sys
import urllib.error
import urllib.request

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
fixture = json.loads((work/'fixture.json').read_text())
ids = fixture['ids']
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def request(path, method='GET', data=None):
    opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    try:
        response = opener.open(urllib.request.Request(address + path, method=method, data=data), timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.read(), response.headers


def page(path):
    status, body, headers = request(path)
    return status, body.decode(), headers


def as_user(path, actor, tenant=1, locale='de_DE'):
    return page(path + ('&' if '?' in path else '?') + f'actor={actor}&tenant={tenant}&locale={locale}')


view = lambda message_id: f'/mail/index/message/id/{message_id}'
# Member list, menu, localization and caching.
status, body, headers = as_user('/mail/index', 1)
check(status == 200 and 'Posteingang' in body and 'Plain inquiry' in body and 'Grüße aus Köln 😀' in body, 'Member inbox list')
check(re.search(r'<a class="dw-nav-link is-active" href="[^"]*/mail[^"]*">E-Mail</a>', body), 'Active navigation entry for members')
check(not re.search(r'class="dw-nav-link[^"]*" href="(?:[a-z]+://[^/"]+)?/documents', body), 'A mailbox alone gives no documents entry')
check('private, no-store' in headers.get('Cache-Control', '') and 'nosniff' in headers.get('X-Content-Type-Options', ''), 'Private caching headers')
check('Alle Posteingänge' in body and 'Vertrieb' in body and 'Support' in body and 'Personal' not in body, 'Mailbox navigation limited to memberships')
check('Child tenant secret' not in body and 'Salary' not in body, 'Foreign messages absent from list')
status, body, _ = as_user(f"/mail/index/index/mailbox/{fixture['sales']}", 1, locale='en_US')
check(status == 200 and 'Inbox' in body and '>From<' in body and 'Received' in body and 'Dec' in body and '(no subject)' not in body, 'English list')
status, body, _ = as_user(f"/mail/index/index/mailbox/{fixture['hr']}", 1)
check(status == 404 and 'nicht vorhanden oder für Sie nicht freigegeben' in body and 'Salary' not in body, 'Unassigned mailbox filter')
check(as_user('/mail/index/index/mailbox/abc', 1)[0] == 404 and as_user('/mail/index/index/page/999', 1)[0] == 200, 'Invalid filter and page clamping')

# Detail views: escaped text, sandboxed HTML and attachment metadata.
status, body, _ = as_user(view(ids['plain.eml']), 1)
check(status == 200 and '&lt;script&gt;alert(1)&lt;/script&gt;' in body and '<script>alert(1)' not in body, 'Plain text escaped')
check('Doe, Jane' in body and 'jane@example.invalid' in body and 'Bob' in body and 'Vertrieb' in body, 'Recipients shown')
status, body, _ = as_user(view(ids['html.eml']), 1)
frame = re.search(r'<iframe class="dw-mail-frame"([^>]*)>', body)
check(status == 200 and frame and 'sandbox="allow-popups allow-popups-to-escape-sandbox"' in frame.group(1) and 'allow-scripts' not in body and 'allow-same-origin' not in body, 'Sandboxed message frame')
srcdoc = re.search(r'srcdoc="([^"]*)"', frame.group(1)).group(1)
for needle in ['script', 'onload', 'onerror', 'javascript', '/remote-', '/xss', 'track.gif', 'iframe', 'object', 'url(']:
    check(needle not in srcdoc.replace('default-src', '').lower() or needle == 'script' and srcdoc.lower().count('script') == 0, 'Frame content contains ' + needle)
check('Externe Bilder und aktive Inhalte wurden zum Schutz blockiert' in body and 'Nur Text' in body, 'Blocked content notice and text alternative')
status, body, _ = as_user(view(ids['html.eml']) + '/format/text', 1)
check(status == 200 and 'Schöne Grüße' in body and 'dw-mail-frame' not in body, 'Plain-text alternative')
status, body, _ = as_user(view(ids['attachments.eml']), 1)
check('Rechnung Ä.pdf' in body and '_script_evil.html' in body and 'Übersicht.xlsx' in body and 'nie automatisch geöffnet' in body and '[Logo]' in body, 'Attachment list')
check(f"/mail/index/attachment/id/{fixture['pdf']}" in body and body.count(' download>') == 3 and f"/mail/index/attachment/id/{fixture['evil']}" not in body, 'Download links only for verifiable attachments')
check(body.count('nicht nachweisbar unverändert bereitgestellt') == 2, 'Unverifiable attachments are explained')
status, body, _ = as_user(view(ids['truncated.eml']), 1, locale='en_US')
check(status == 200 and 'incomplete or malformed' in body and 'Visible part' in body, 'Partial message notice')
status, body, _ = as_user(view(ids['noid.eml']), 1)
check('Привет 世界' in body and '100 € – äöü' in body, 'International text')

# Attachments are always downloads of verified bytes.
status, data, headers = request(f"/mail/index/attachment/id/{fixture['pdf']}?actor=1&tenant=1")
check(status == 200 and data == b'%PDF-1.4\n% synthetic invoice\n%%EOF\n', 'PDF download content')
check(headers['Content-Type'] == 'application/octet-stream' and headers['Content-Disposition'].startswith('attachment;') and "filename*=UTF-8''Rechnung%20%C3%84.pdf" in headers['Content-Disposition'], 'Download headers: ' + str(headers))
check(headers['X-Content-Type-Options'] == 'nosniff' and 'no-store' in headers['Cache-Control'] and headers['X-Frame-Options'] == 'SAMEORIGIN', 'Download protection headers')
status, data, headers = request(f"/mail/index/attachment/id/{fixture['evil']}?actor=1&tenant=1")
check(status == 409 and b'<script>' not in data and 'Content-Disposition' not in headers and 'nicht nachweisbar unver'.encode() in data, 'Unverifiable (and HTML) attachment is neither delivered nor rendered')
status, data, headers = request(f"/mail/index/attachment/id/{fixture['pdf']}?actor=1&tenant=1", method='HEAD')
check(status == 200 and data == b'' and headers['Content-Length'] == '35', 'HEAD download')
# The fixture now runs the real CSRF plugin, which rejects a POST without session token before the controller (405 there).
check(request(f"/mail/index/attachment/id/{fixture['pdf']}?actor=1&tenant=1", method='POST', data=b'x=1')[0] == 403, 'POST download rejected')

# Unauthorized users, foreign tenants and generic routes.
# Outside its own tenant an account has no mail access at all (403); elsewhere foreign messages do not exist (404).
for actor, tenant, label, expected in [(2, 1, 'non-member', 404), (4, 1, 'tenant administrator', 404), (3, 2, 'child tenant member', 404), (1, 2, 'member in child tenant context', 403), (5, 3, 'other tenant', 404)]:
    for message_id in [ids['plain.eml'], ids['attachments.eml']]:
        status, body, _ = as_user(view(message_id), actor, tenant)
        check(status == expected and 'Plain inquiry' not in body and 'Invoice' not in body, f'{label} reads message: ' + str(status))
    status, data, _ = request(f"/mail/index/attachment/id/{fixture['pdf']}?actor={actor}&tenant={tenant}")
    check(status == expected and b'%PDF' not in data, f'{label} downloads attachment: ' + str(status))
status, body, _ = as_user('/mail/index', 2)
# The navigation entry of a module by the first segment of its path: /documents (a function of its own) is no email entry.
nav = lambda body, module: re.search(r'class="dw-nav-link[^"]*" href="(?:[a-z]+://[^/"]+)?/' + module + r'(?:[/?#][^"]*)?"', body)
check(status == 200 and 'Ihnen ist noch kein Postfach zugeordnet' in body and not nav(body, 'mail') and not nav(body, 'documents'), 'Non-member empty state without email entry, and no documents entry without that permission')
status, body, _ = as_user('/mail/index', 3, 2)
check('Child tenant secret' in body and 'Plain inquiry' not in body, 'Child tenant sees only its own mailbox')
check(as_user(view(fixture['hrMessage']), 1)[0] == 404 and as_user(f"/mail/index/attachment/id/{fixture['hrAttachment']}", 1)[0] == 404, 'Member cannot read another mailbox in the same tenant')
for path in ['/mail/index/view/id/1', '/mail/index/delete/id/1', '/mail/index/edit/id/1', '/mail/message/index', '/mail/index/raw/id/1']:
    check(as_user(path, 1)[0] == 403, 'ACL denies unsupported mail route ' + path)
check(as_user('/mail/index/message/id/abc', 1)[0] == 404 and as_user('/mail/index/message/id/99999999999', 1)[0] == 404, 'Invalid identifiers')
status, _, headers = request('/mail/index?guest=1')
check(status == 302 and 'login' in headers.get('Location', ''), 'Guests are redirected to login')
check(page('/leak-count')[1].strip() == '0', 'Server requests caused by HTML/HTTP checks')

# Headless Chromium: real layout, CSS and sandbox at desktop and mobile widths.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),10000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 try {
  await load(()=>frame.src='/mail/index?actor=1&tenant=1&locale=de_DE','list');
  check(doc().querySelectorAll('.dw-mail-list tbody tr[data-mail-row]').length===9,'List rows');
  check(!overflow(),'List overflows horizontally');
  const thead=getComputedStyle(doc().querySelector('.dw-mail-list thead')).display;
  check(WIDTH<768?thead==='none':thead!=='none','Responsive list layout');
  const link=[...doc().querySelectorAll('.dw-mail-list__subject a')].find(a=>a.textContent.includes('Köln'));
  check(link,'HTML message link');
  await load(()=>link.click(),'detail');
  const mail=doc().querySelector('iframe.dw-mail-frame');
  check(mail&&mail.contentDocument===null,'Message frame is not same-origin scriptable');
  check(mail.getBoundingClientRect().height>=300&&!overflow(),'Message frame layout');
  await new Promise(r=>setTimeout(r,1500));
  const leaks=await (await fetch('/leak-count')).text();
  check(leaks.trim()==='0','Untrusted HTML caused '+leaks+' requests');
  await load(()=>frame.src='/mail/index/message/id/ATTACHMENTS','attachments');
  check(doc().querySelectorAll('.dw-mail-attachments li a[download]').length===3&&doc().querySelectorAll('.dw-mail-attachments li').length===5&&!overflow(),'Attachment list layout');
  await load(()=>frame.src='/mail/index?actor=2&tenant=1','empty');
  check(doc().querySelector('.dw-alert--info')&&!doc().querySelector('.dw-mail-list'),'Empty state');
  result.textContent='PASS: browser list, detail, sandbox, no external requests, attachments and empty state';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
'''.replace('ATTACHMENTS', str(ids['attachments.eml']))
shots = work/'screenshots'
shots.mkdir()
for width in [1280, 390]:
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script.replace('WIDTH', str(width))))
    # Sandboxed srcdoc frames (the message frame) run out of process, where virtual time does not wait for their load (VM-208).
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--disable-features=IsolateSandboxedIframes', '--virtual-time-budget=30000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=90)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
    for name, path in [('list', '/mail/index?actor=1&tenant=1'), ('detail', view(ids['html.eml']) + '?actor=1&tenant=1'), ('attachments', view(ids['attachments.eml']) + '?actor=1&tenant=1&locale=en_US')]:
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=5000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(shots/f'{name}-{width}.png'), '--user-data-dir='+str(work/f'chromium-shot-{width}'), address+path], capture_output=True, timeout=60)
        check((shots/f'{name}-{width}.png').stat().st_size > 5000, 'Screenshot ' + name)
check(page('/leak-count')[1].strip() == '0', 'Server requests caused by untrusted content after browser checks')
export = __import__('os').environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} HTTP, ACL, download, tenant and browser checks')
