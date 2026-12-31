"""The AI statistics (VM-195) over loopback HTTP and in headless Chromium, on the data of tests/mail/ai_statistics.php:
admin/ai shows the company first (open), the shared mailboxes by name and the personal ones as one row without names,
each with the reasons of missing suggestions; the mailbox page shows its members the hints and only their own suggestions,
folded, without reasons. Past the time of the request (a hosting limit of 6 seconds while another connection holds the
suggestions) both pages show a notice to try again later, no numbers, and the request ready again. Only administrators reach admin/ai and only members the mailbox page. German and English at
1280/390 px: no horizontal overflow, the tables inside the page, keyboard-reachable summaries; screenshots (also into
DEWAWI_STATISTICS_SHOTS when it names a directory)."""
from pathlib import Path
import atexit
import html
import http.cookiejar
import json
import os
import re
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.request

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def get(path, actor, tenant=191, locale='de_DE'):
    opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    try:
        response = opener.open(address + path + ('&' if '?' in path else '?') + f'actor={actor}&tenant={tenant}&locale={locale}', timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.read().decode()


# The data of tests/mail/ai_statistics.php with the access of tenant 191 and its log as it left them aside, switched on
# for these pages only. Later suites start without an own access of any tenant, as tests/mail/ai_api.py leaves them: it
# is removed at the end, and also when a check fails on the way.
REMOVE_ACCESS = "$db->delete('mailaiaccesslog', ['clientid = ?' => 191]); $db->delete('mailaiaccess', ['clientid = ?' => 191]); echo 'null';"
atexit.register(php, REMOVE_ACCESS)
php('$saved = json_decode(file_get_contents(' + json.dumps(str(work/'ai-statistics-access.json')) + '), true, 512, JSON_THROW_ON_ERROR);'
    " foreach ($saved['access'] as $row) $db->insert('mailaiaccess', $row); foreach ($saved['log'] as $row) $db->insert('mailaiaccesslog', $row);"
    " $db->update('mailaiaccess', ['enabled' => 1], ['clientid = ?' => 191]); echo 'null';")
sales = php("echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailbox WHERE clientid = 191 AND name = 'Vertrieb'\"));")
check(sales > 0, 'The data of tests/mail/ai_statistics.php is there')
view = f'/mail/mailbox/view/id/{sales}'

# Over HTTP: who sees what. Counted only on request (statistics=1); without it the pages offer the request and count nothing.
status, page = get('/admin/ai/index', 19106)
check(status == 200 and 'data-ai-statistics-request' in page and 'data-ai-statistics-row=' not in page and 'data-ai-statistics-counted' not in page, f'admin/ai: the request, nothing counted ({status})')
status, page = get('/admin/ai/index?statistics=1', 19106)
check(status == 200 and 'data-ai-statistics-counted' in page and 'data-ai-statistics' in page and page.count('data-ai-statistics-row=') == 4 and 'Privat 19105' not in page and 'Persönliche Postfächer (1)' in page
      and 'data-ai-statistic="reason:pending"' in page and 'data-ai-reason="unrecorded"' in page, f'Administrator: the company, two shared mailboxes, the personal ones together, reasons ({status})')
check(get('/admin/ai/index?statistics=1', 19101)[0] == 403 and get('/admin/ai/index?statistics=1', 19201, 192)[0] in (200, 403) and 'Vertrieb' not in get('/admin/ai/index?statistics=1', 19201, 192)[1],
      'Not for members; another company sees nothing of this one')
status, page = get(view, 19101)
check(status == 200 and 'data-ai-statistics-request' in page and 'data-mail-ai-statistics' not in page, f'Mailbox page: the request, nothing counted ({status})')
status, page = get(view + '?statistics=1', 19101)
check(status == 200 and 'data-ai-statistics-counted' in page and 'data-mail-ai-statistics' in page and 'data-ai-statistic="reason:' not in page and 'data-ai-statistic="expected"' not in page
      and 'data-ai-statistic="prepared:ready"' in page, f'Editor: the mailbox page with the own suggestions, no reasons ({status})')
# Not a member: the owner of a personal mailbox, the administrator (may open the settings of a shared mailbox) and another
# company; whatever the page shows them, never the statistics.
others = {user: get(view + '?statistics=1', user, client) for user, client in [(19105, 191), (19106, 191), (19201, 192)]}
check(all('data-mail-ai-statistics' not in page and 'data-ai-statistic=' not in page for _, page in others.values()),
      'Statistics on the mailbox page only for members: ' + json.dumps({user: status for user, (status, _) in others.items()}))

chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
extra = Path(os.environ['DEWAWI_STATISTICS_SHOTS']) if os.environ.get('DEWAWI_STATISTICS_SHOTS') else None
script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  const loaded=name=>new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error(name)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)}});
  let next=loaded('load');frame.src=T.url;await next;
  // Before the request nothing is counted; while the page is prepared the button is disabled with a status.
  const form=frame.contentDocument.querySelector('[data-ai-statistics-request]');
  check(typeof frame.contentWindow.setButtonLoading==='function','global.js runs');
  check(form&&!frame.contentDocument.querySelector('[data-ai-statistics-row],[data-mail-ai-statistics]'),'Nothing counted before the request');
  const button=form.querySelector('button[type="submit"]');const status=form.querySelector('[data-pending-status]');
  check(status.hidden&&!button.disabled,'The request ready');
  next=loaded('load after the request');button.click();
  check(button.disabled&&button.getAttribute('aria-busy')==='true'&&!status.hidden&&status.textContent===form.dataset.pending&&form.getAttribute('aria-busy')==='true','While counting: the button disabled, the status shown');
  button.click();
  await next;
  check(new URL(frame.contentWindow.location.href).searchParams.get('statistics')==='1','Counted on request');
  if(T.timeout){
   const doc=frame.contentDocument;const again=doc.querySelector('[data-ai-statistics-request]');const notice=doc.querySelector('[data-ai-statistics-timeout]');
   check(notice&&notice.checkVisibility()&&notice.textContent===T.timeout,'Past the time: the notice to try again later');
   check(!doc.querySelector('[data-ai-statistics-counted],[data-ai-statistics-row],[data-mail-ai-statistics],[data-ai-statistics-empty]'),'No numbers and no time of counting');
   const retry=again.querySelector('button[type="submit"]');
   check(!retry.disabled&&retry.getAttribute('aria-busy')!=='true'&&again.querySelector('[data-pending-status]').hidden&&again.getAttribute('aria-busy')!=='true','The request ready again');
   check(doc.documentElement.scrollWidth<=frame.clientWidth+1,'No horizontal overflow: '+doc.documentElement.scrollWidth);
   check(!/MAIL_AI_STATISTICS/.test(doc.body.textContent),'No raw text keys');
   result.textContent='PASS';return;
  }
  const doc=frame.contentDocument;const width=frame.clientWidth;
  const counted=doc.querySelector('[data-ai-statistics-counted]').textContent;
  check(counted.includes(T.asof)&&new RegExp(T.when).test(counted)&&!counted.includes('UTC'),'The time of counting in the format and time zone of the person: '+counted);
  const inside=element=>element.getBoundingClientRect().right<=width+1;
  if(T.kind==='admin'){
   const rows=[...doc.querySelectorAll('[data-ai-statistics-row]')];
   check(rows.length===4&&rows[0].dataset.aiStatisticsRow==='total'&&rows[0].open&&rows.slice(1).every(row=>!row.open),'The company first and open, the mailboxes folded');
   check(rows[0].querySelector('summary').textContent.includes(T.total),'The company named');
   const personal=rows.find(row=>row.dataset.aiStatisticsRow==='personal');check(personal&&!personal.textContent.includes('Privat 19105'),'Personal mailboxes without names');
   const sales=rows.find(row=>row.querySelector('summary').textContent.includes('Vertrieb'));sales.querySelector('summary').click();
   check(sales.open&&sales.querySelector('[data-ai-statistic="reason:pending"]').checkVisibility(),'A mailbox opens with its reasons');
   check(sales.querySelector('[data-ai-statistic-reasons-help]').textContent.includes(T.help),'What is not counted is named');
   check([...doc.querySelectorAll('[data-ai-statistics] .dw-table-wrap')].every(inside),'Tables inside the page');
  } else {
   const box=doc.querySelector('[data-mail-ai-statistics]');check(box&&box.open,'Open once asked for');
   check(box.querySelector('[data-ai-statistic="prepared:ready"]').checkVisibility()&&!box.querySelector('[data-ai-statistic^="reason:"]'),'Own suggestions, no reasons');
   check(box.textContent.includes(T.own)&&inside(box.querySelector('.dw-table-wrap')),'Own suggestions named, the table inside the page');
  }
  // Group heads and subtotals bold, rows in normal weight, sub rows indented (no dashes); the numbers right-aligned in a
  // narrow column; the table no wider than 40rem; labels hyphenated, not cut anywhere.
  const table=doc.querySelector(T.kind==='admin'?'[data-ai-statistics-row="total"] .dw-ai-statistics table':'[data-mail-ai-statistics] .dw-ai-statistics table');
  const style=element=>getComputedStyle(element);const weight=element=>parseInt(style(element).fontWeight,10);
  const head=table.querySelector('th[scope="rowgroup"]');const item=table.querySelector('[data-ai-statistic="new"] th');const sub=table.querySelector('.dw-ai-statistics__sub th');
  check(weight(head)>=600&&weight(item)===400&&sub&&weight(sub)===400&&parseFloat(style(sub).paddingInlineStart)>parseFloat(style(item).paddingInlineStart),'Group heads bold, rows normal, sub rows indented');
  check(T.kind!=='admin'||weight(table.querySelector('.dw-ai-statistics__total th'))>=600,'Subtotals bold');
  check(!/(^|\s)– /.test(table.textContent)&&style(item).hyphens==='auto','No dashes, labels hyphenated');
  const cell=table.querySelector('[data-ai-statistic="new"] td');
  check(['right','end'].includes(style(cell).textAlign)&&style(cell).fontVariantNumeric.includes('tabular-nums')&&cell.getBoundingClientRect().width<table.getBoundingClientRect().width*0.3,'Numbers right-aligned in a narrow column');
  check(table.getBoundingClientRect().width<=40*parseFloat(style(doc.documentElement).fontSize)+1,'The table at most 40rem wide: '+table.getBoundingClientRect().width);
  // The same room under the table on both pages (VM-210b), and the new hints by cause worded for any count.
  const wrap=table.closest('.dw-ai-statistics');const below=wrap.nextElementSibling;const room=below.getBoundingClientRect().top-wrap.getBoundingClientRect().bottom;
  check(room>=13&&room<=15,'Room under the table as on admin/ai: '+room);
  const origins=wrap.parentElement.querySelector('[data-ai-statistic-origins]').textContent;const parts=origins.slice(origins.indexOf(':')+1).split(' · ').map(part=>part.trim());
  check(parts.length&&parts.every(part=>new RegExp('^\\d+ ('+T.origins+')$').test(part))&&(T.kind!=='admin'||parts.includes(T.bulk)),'New hints by cause worded for any count: '+origins);
  if(T.kind==='admin'){
   // The whole page in the format and time zone of the person; UTC only for the counting day of the daily limit, there
   // with the time it changes at for the person.
   check(doc.querySelector('[data-ai-remaining]').textContent.includes('00:00 UTC')&&new RegExp(T.midnight).test(doc.querySelector('[data-ai-remaining]').textContent),'The day of the daily limit with its local change');
   check(!/\d{4}-\d\d(?!\d)/.test(doc.body.textContent),'No ISO dates or months on the page');
   check(!/UTC/.test(doc.body.textContent.replace(/00:00 UTC|, UTC\)|UTC-Tag|UTC day/g,'')),'UTC only for the day of the daily limit');
  }
  check(doc.documentElement.scrollWidth<=width+1,'No horizontal overflow: '+doc.documentElement.scrollWidth+' > '+width);
  const summaries=[...doc.querySelectorAll('[data-ai-statistics-row] summary,[data-mail-ai-statistics] summary')];
  check(summaries.length&&summaries.every(s=>s.tabIndex>=0&&s.getBoundingClientRect().height>=24),'Summaries reachable by keyboard and large enough');
  check(!/MAIL_AI_STATISTICS|ADMIN_AI_STATISTICS|ADMIN_AI_REASON_UNRECORDED/.test(doc.body.textContent),'No raw text keys');
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
"""
# The fixture's time zone is Europe/Berlin (tests/mail/bootstrap.php): 00:00 UTC is 01:00 there, 02:00 in summer.
texts = {'de_DE': {'total': 'Unternehmen gesamt', 'help': 'Tageslimit', 'own': 'Ihre Antwortvorschläge', 'asof': 'Stand:', 'when': r'\d\d\.\d\d\.\d{4}, \d\d:\d\d', 'midnight': r'bei Ihnen um 0[12]:00',
                    'origins': 'neu eingegangen|einzeln angefordert|ausgewählt|aus vorhandenen Nachrichten', 'bulk': '1 aus vorhandenen Nachrichten'},
         'en_US': {'total': 'Company total', 'help': 'daily limit', 'own': 'Your reply suggestions', 'asof': 'As of:', 'when': r'[A-Z][a-z]{2} \d{1,2}, \d{4}, \d{1,2}:\d\d\s[AP]M', 'midnight': r'\([12]:00\sAM your time\)',
                    'origins': 'on arrival|on request|selected|from existing messages', 'bulk': '1 from existing messages'}}
timeouts = {'de_DE': 'Die Auswertung dauerte zu lange und wurde abgebrochen, es werden keine Zahlen angezeigt. Bitte versuchen Sie es später noch einmal.',
            'en_US': 'Counting took too long and was stopped, so no figures are shown. Please try again later.'}


def browse(kind, locale, width, url, text, name):
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:2400px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                     % (width, script.replace('TEXT', json.dumps(dict(text, kind=kind, url=url)))))
    browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-{name}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1) == 'PASS', f'{name}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    # The statistics at the top of the screenshot: the page in a tall frame moved up (a page scrolled to an anchor stays
    # blank in a headless screenshot).
    (work/'shot.html').write_text('<!doctype html><meta charset="utf-8"><style>html,body{margin:0;overflow:hidden}iframe{position:absolute;left:0;top:0;width:100%%;height:20000px;border:0}</style>'
                                  '<iframe id="page" src="%s"></iframe><script>const page=document.getElementById("page");page.onload=()=>{const section=page.contentDocument.getElementById(%s);'
                                  'page.style.top=-Math.max(0,section.getBoundingClientRect().top-16)+"px"}</script>' % (html.escape(url + '&statistics=1'), json.dumps('dw-ai-statistics-title' if kind == 'admin' else 'dw-mail-ai-statistics')))
    target = shots/f'{name}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{2400 if width < 500 else 1600}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-shot-{name}'), address+'/shot.html'], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
    if extra and extra.is_dir():
        shutil.copy(target, extra/target.name)
    print(f'{name} PASS')


# Past the time of the request: another connection holds the suggestions (a long write, a slow server) while the hosting
# limits a request to 6 seconds, which leaves 1 second for the statistics. Nothing counted, the notice, the request again.
release = work/'statistics-release'
release.unlink(missing_ok=True)
holder = subprocess.Popen(['php'], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)))
holder.stdin.write('<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + "; $db = Mail_Model_Database::adapter(); $db->query('LOCK TABLES mailsuggest WRITE'); echo \"locked\\n\"; flush();"
                   + ' $until = time() + 300; while (!is_file(' + json.dumps(str(release)) + ') && time() < $until) usleep(100000); $db->query(\'UNLOCK TABLES\'); echo "free\\n";')
holder.stdin.close()
try:
    check(holder.stdout.readline().strip() == 'locked', 'The suggestions held: ' + holder.stderr.read() if holder.poll() is not None else 'held')
    for path, actor, marker in [('/admin/ai/index?statistics=1&timelimit=6', 19106, 'data-ai-statistics-row='), (view + '?statistics=1&timelimit=6', 19101, 'data-mail-ai-statistics')]:
        started = time.monotonic()
        status, page = get(path, actor)
        took = time.monotonic() - started
        check(status == 200 and 'data-ai-statistics-timeout' in page and timeouts['de_DE'] in page and marker not in page and 'data-ai-statistics-counted' not in page and 'data-ai-statistics-empty' not in page
              and 'data-ai-statistic=' not in page and took < 5, f'{path}: past the time the notice and no numbers ({status}, {took:.1f} s)')
    for kind, actor, path, locale, width in [('admin', 19106, '/admin/ai/index', 'de_DE', 1280), ('mailbox', 19101, view, 'en_US', 390)]:
        url = f'{path}?actor={actor}&tenant=191&locale={locale}&timelimit=6'
        browse(kind, locale, width, url, dict(texts[locale], timeout=timeouts[locale]), f'ai-statistics-timeout-{kind}-{locale[:2]}-{width}')
finally:
    release.touch()
    holder.wait(timeout=30)
check(holder.returncode == 0, 'The suggestions free again')

for kind, actor, path in [('admin', 19106, '/admin/ai/index'), ('mailbox', 19101, view)]:
    for locale, text in texts.items():
        url = f'{path}?actor={actor}&tenant=191&locale={locale}'
        for width in [1280, 390]:
            browse(kind, locale, width, url, text, f'ai-statistics-{kind}-{locale[:2]}-{width}')
php(REMOVE_ACCESS)
print(f'PASS: {checks} HTTP and Chromium checks of the AI statistics (admin/ai and the mailbox page, rights, past the time of the request, 1280/390 px, de/en)')
