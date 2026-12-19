"""Resume expired public multi-step inquiry forms in real Chromium against the isolated inquiry HTTP router.

Session expiry is simulated without waiting (/test/expire clears the whole session, only the CSRF tokens or only the
open drafts). Called from tests/security/shop-inquiry-quote.py with its running server and state reader.
"""
import html
import json
import secrets
import subprocess
import urllib.error
import urllib.parse
import urllib.request

SCRIPT = r'''
(async function() {
  const result = document.getElementById('result');
  const alerts = [];
  let phase = 'start';
  function check(ok, message) { if(!ok) throw Error(message); }
  function sleep(ms) { return new Promise(resolve => setTimeout(resolve, ms)); }
  function wait(test, label) { return new Promise((resolve, reject) => {
    let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {}
      if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout at ' + phase + ' / ' + label + ' / ' + alerts.join(' | ') + ' / ' + [...document.querySelectorAll('iframe')].map(x => x.name + ': ' + x.contentDocument.body.textContent.replace(/\s+/g, ' ').slice(0, 300)).join(' || '))); } }, 50);
  }); }
  const server = (path) => fetch(path, {credentials: 'same-origin'}).then(r => r.json());
  async function open(name, url) {
    const frame = document.createElement('iframe'); frame.name = name; document.body.appendChild(frame);
    await load(frame, url);
    return frame;
  }
  async function load(frame, url) {
    await new Promise(resolve => { frame.onload = resolve; frame.src = url; });
    frame.contentWindow.alert = text => alerts.push(text); const showNotice = frame.contentWindow.showInquiryNotice; frame.contentWindow.showInquiryNotice = (text, failed) => { if (failed) alerts.push(text); return showNotice(text, failed); };
    await wait(() => frame.contentWindow.jQuery && frame.contentDocument.querySelector('#inquiry-form'), 'load ' + url);
  }
  const form = f => f.contentDocument.querySelector('#inquiry-form');
  const step = f => form(f) && form(f).getAttribute('data-current-step');
  const field = (f, name) => f.contentDocument.querySelector('#inquiry-form [name="' + name + '"]:not([type=hidden])');
  const notice = f => f.contentDocument.querySelector('#inquiry-form [data-inquiry-notice]');
  const draftKey = f => 'dewawi-inquiry:' + f.contentWindow.location.pathname + f.contentWindow.location.search;
  const draft = f => JSON.parse(f.contentWindow.sessionStorage.getItem(draftKey(f)) || 'null');
  function fill(f, values) {
    const $ = f.contentWindow.jQuery;
    Object.keys(values).forEach(name => {
      const element = field(f, name);
      check(element, 'Missing field ' + name + ' in step ' + step(f));
      if(element.type === 'checkbox') element.checked = values[name] === '1'; else element.value = values[name];
      $(element).trigger('change');
    });
  }
  async function next(f, expected) {
    const before = form(f);
    form(f).requestSubmit();
    await wait(() => form(f) !== before && step(f) === expected, 'step ' + expected);
  }
  async function submit(f) {
    form(f).requestSubmit();
    await wait(() => !form(f) && f.contentDocument.body.textContent.includes('gespeichert'), 'stored confirmation');
    check(draft(f) === null, 'Draft kept after successful submission');
  }
  function fits(f) { check(f.contentDocument.documentElement.scrollWidth <= f.contentWindow.innerWidth, 'Horizontal overflow at ' + phase); }
  function plain(element) { check(element && !/[A-Z]{2,}_[A-Z_]+|csrf|token|session id/i.test(element.textContent), 'Technical wording shown to customer: ' + (element ? element.textContent : 'none')); }
  const requirements = {einsatzbereich: '0', aufstellung: 'unbekannt', medium: '1', glykol_typ: '2', glykol_typ_sonstiges: 'Test fluid', glykol_anteil: '30.5', glykol_bezugsart: 'volumen', glykol_bezugstemperatur: '0', kuehlleistung: '12.5', vorlauf_temp: '0'};
  const equipment = {pumpe: 'unbekannt', tank: 'unbekannt', netzspannung: '400', netzfrequenz: '50', freitext_optionen: 'Retained equipment wish'};
  const contact = email => ({firma: 'Resume GmbH', ansprechpartner: 'Test Person', adresse: 'Billing Street', plz: '12345', stadt: 'Billing City', country: 'DE', lieferadresse_abweichend: 'nein', email: email, privacy: '1'});
  const mail = name => 'resume-' + name + '-' + IP + '@example.test';
  async function toContact(f, power) {
    fill(f, Object.assign({}, requirements, power ? {kuehlleistung: power} : {})); await next(f, '2');
    fill(f, equipment); await next(f, '3');
  }
  try {
    if(SHOT === 'banner' || SHOT === 'notice') {
      const f = await open('shot', '/?id=865&s=shot-' + IP);
      fill(f, requirements); await next(f, '2'); fill(f, equipment); await next(f, '3'); fill(f, contact(mail('shot')));
      if(SHOT === 'banner') { await sleep(400); await load(f, f.contentWindow.location.href); await wait(() => !f.contentDocument.querySelector('[data-inquiry-resume]').hidden, 'banner'); }
      else { await server('/test/expire?mode=all'); form(f).requestSubmit(); await wait(() => notice(f), 'notice'); }
      f.style.height = '900px'; document.getElementById('result').remove();
      return;
    }

    phase = '1 normal inquiry';
    let f = await open('normal', '/?id=865&s=normal');
    check(f.contentDocument.querySelector('[data-inquiry-resume]').hidden, 'Resume offer shown without entries');
    await toContact(f);
    fill(f, contact(mail('normal')));
    await sleep(400);
    check(draft(f) && draft(f).steps['3'].values.email === mail('normal') && !JSON.stringify(draft(f)).includes(f.contentDocument.querySelector('[name=csrf_token]').value), 'Draft missing or holds the CSRF token');
    await submit(f); f.remove();

    phase = '4/5 fully expired session with unsent step input';
    f = await open('expire', '/?id=865&s=expire');
    fill(f, requirements); await next(f, '2');
    fill(f, equipment); fill(f, {freitext_optionen: 'Unsent equipment wish'});
    await server('/test/expire?mode=all');
    await next(f, '3');
    check(!notice(f) && !alerts.length, 'Silent continuation showed an error');
    f.contentDocument.querySelector('[data-inquiry-back]').click();
    await wait(() => step(f) === '2', 'back after resume');
    check(field(f, 'freitext_optionen').value === 'Unsent equipment wish' && field(f, 'netzspannung').value === '400', 'Unsent step input lost');
    await next(f, '3');

    phase = '2 expired CSRF on the final step';
    fill(f, contact(mail('expire')));
    await server('/test/expire?mode=csrf');
    form(f).requestSubmit();
    await wait(() => notice(f) && !f.contentWindow.jQuery('#inquiry-form').data('submitting'), 'expired notice');
    check(step(f) === '3' && field(f, 'email').value === mail('expire') && field(f, 'privacy').checked && field(f, 'firma').value === 'Resume GmbH', 'Final step not restored');
    check(notice(f).textContent.includes('fortfahren') && f.contentDocument.activeElement === notice(f), 'Expired notice missing or not focused');
    plain(notice(f)); fits(f);
    check(!alerts.length, 'Alert instead of resume: ' + alerts.join());
    await submit(f); f.remove();

    phase = '3 expired inquiry token';
    f = await open('drafts', '/?id=865&s=drafts');
    fill(f, requirements); await next(f, '2');
    await server('/test/expire?mode=drafts');
    fill(f, equipment); await next(f, '3');
    check(field(f, 'email').value === '' && !alerts.length, 'Inquiry token expiry not recovered');
    fill(f, contact(mail('drafts')));
    await submit(f); f.remove();

    phase = '11 repeated clicking';
    f = await open('double', '/?id=865&s=double');
    await toContact(f); fill(f, contact(mail('double')));
    const button = form(f).querySelector('[type=submit]');
    button.click(); button.click(); form(f).requestSubmit();
    await wait(() => !form(f) && f.contentDocument.body.textContent.includes('gespeichert'), 'double click');
    f.remove();

    phase = '12 stored inquiry with lost response';
    f = await open('lost', '/?id=865&s=lost');
    await toContact(f); fill(f, contact(mail('lost')));
    await sleep(300);
    const saved = f.contentWindow.sessionStorage.getItem(draftKey(f));
    await submit(f);
    f.contentWindow.sessionStorage.setItem(draftKey(f), saved);
    await load(f, f.contentWindow.location.href);
    const offer = f.contentDocument.querySelector('[data-inquiry-resume]');
    check(!offer.hidden && offer.textContent.includes('Weiter mit meinen Angaben') && offer.textContent.includes('Neu beginnen'), 'Resume offer missing');
    plain(offer); fits(f);
    offer.querySelector('[data-inquiry-resume-continue]').click();
    await wait(() => notice(f), 'already stored notice');
    check(notice(f).textContent.includes('bereits gespeichert') && form(f).querySelector('[type=submit]').disabled && draft(f) === null, 'Stored inquiry offered for a second submission');
    plain(notice(f)); f.remove();

    phase = '9/10 two tabs of one form and two forms at once';
    const a = await open('tab-a', '/?id=865&s=tab-a'), b = await open('tab-b', '/?id=865&s=tab-b'), c = await open('catalog', '/?id=900&s=catalog');
    fill(a, requirements); fill(b, Object.assign({}, requirements, {kuehlleistung: '40'}));
    await next(a, '2'); await next(b, '2');
    fill(c, {demand: '12.5', material: '0'}); await next(c, 'contact');
    const choice = c.contentDocument.querySelector('.select-catalog-suggestion[data-itemid="1001"]');
    check(choice, 'Catalog suggestion missing'); choice.click();
    fill(c, {email: mail('catalog'), privacy: '1'});
    fill(a, equipment); fill(b, Object.assign({}, equipment, {freitext_optionen: 'Tab B wish'}));
    await next(b, '3'); await next(a, '3');
    fill(a, contact(mail('tab-a'))); fill(b, contact(mail('tab-b')));
    await server('/test/expire?mode=all');
    form(c).requestSubmit();
    await wait(() => notice(c), 'catalog resume');
    check(c.contentDocument.querySelector('[name=itemid]').value === '1001' && c.contentDocument.querySelector('.select-catalog-suggestion[data-itemid="1001"]').getAttribute('aria-pressed') === 'true' && field(c, 'email').value === mail('catalog'), 'Valid catalog choice not kept');
    await submit(c);
    for(const [tab, name, wish] of [[b, 'tab-b', 'Tab B wish'], [a, 'tab-a', 'Retained equipment wish']]) {
      form(tab).requestSubmit();
      await wait(() => notice(tab), name + ' final resume');
      check(field(tab, 'email').value === mail(name), name + ' draft overwritten');
      await submit(tab);
    }
    [a, b, c].forEach(x => x.remove());

    phase = '6/7 product choice no longer available';
    f = await open('retire', '/?id=900&s=retire');
    fill(f, {demand: '12.5', material: '0'}); await next(f, 'contact');
    f.contentDocument.querySelector('.select-catalog-suggestion[data-itemid="1001"]').click();
    fill(f, {email: mail('retire'), privacy: '1'});
    await server('/test/fixture?change=catalog-retire');
    await server('/test/expire?mode=all');
    form(f).requestSubmit();
    await wait(() => notice(f), 'choice changed notice');
    await server('/test/fixture?change=catalog-restore');
    check(notice(f).textContent.includes('nicht mehr angeboten') && f.contentDocument.querySelector('[name=itemid]').value === '' && !f.contentDocument.querySelector('.select-catalog-suggestion[data-itemid="1001"]'), 'Withdrawn choice kept');
    check(field(f, 'email').value === mail('retire') && ['sku', 'titel'].every(name => !field(f, name) || field(f, name).value === ''), 'Contact lost or stale article data kept');
    plain(notice(f)); fits(f); f.remove();

    phase = '8 changed form definition and consent wording';
    f = await open('consent', '/?id=865&s=consent');
    await toContact(f); fill(f, contact(mail('consent')));
    await server('/test/fixture?change=privacy-label');
    await server('/test/expire?mode=all');
    form(f).requestSubmit();
    await wait(() => notice(f), 'consent resume');
    await server('/test/fixture?change=privacy-restore');
    check(!field(f, 'privacy').checked && field(f, 'email').value === mail('consent') && field(f, 'firma').value === 'Resume GmbH', 'Changed consent restored or contact lost');
    f.remove();

    phase = '16 deliberate restart';
    f = await open('restart', '/?id=865&s=restart');
    fill(f, {einsatzbereich: '0', kuehlleistung: '22'});
    await sleep(400);
    await load(f, f.contentWindow.location.href);
    check(!f.contentDocument.querySelector('[data-inquiry-resume]').hidden, 'Resume offer missing after reload');
    f.contentDocument.querySelector('[data-inquiry-resume-restart]').click();
    check(!f.contentDocument.querySelector('[data-inquiry-resume]') && draft(f) === null && field(f, 'kuehlleistung').value === '', 'Restart kept the draft');
    await load(f, f.contentWindow.location.href);
    check(f.contentDocument.querySelector('[data-inquiry-resume]').hidden, 'Discarded draft offered again');
    f.remove();

    check(!alerts.length, 'Unexpected alerts: ' + alerts.join(' | '));
    result.textContent = 'PASS: normal inquiry, silent continuation after expired session/CSRF/inquiry token with unsent input, final-step restore without submission, repeated clicks, lost response, parallel tabs and forms, kept and withdrawn choices, changed consent, restart and responsive notices';
  } catch(e) { result.textContent = 'FAIL: ' + e.message; }
})();
'''


def check_resume_browser(work, address, state, request, inputs, check, shots=None):
    before = state()['resume_inquiries']
    check(not before, 'Resume fixtures already stored')
    for width, ip in [(390, 'mobile'), (1280, 'desktop')]:
        page = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:700px;border:0;display:block}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><script>' + SCRIPT.replace('IP', json.dumps(ip)).replace('SHOT', '""') + '</script>'
        (work / 'resume-browser.html').write_text(page)
        result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-resume-' + ip)), '--window-size=' + str(width) + ',900', '--virtual-time-budget=240000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=300)
        marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
        print('resume ' + str(width) + 'px: ' + marker)
        check(result.returncode == 0 and marker.startswith('PASS:'), 'Inquiry resume browser workflow failed')
        stored = {}
        for row in state()['resume_inquiries']:
            if row['email'].endswith('-' + ip + '@example.test'): stored.setdefault(row['email'], []).append(row)
        expected = {'normal': 865, 'expire': 865, 'drafts': 865, 'double': 865, 'lost': 865, 'tab-a': 865, 'tab-b': 865, 'catalog': 900}
        check(sorted(stored) == sorted('resume-' + name + '-' + ip + '@example.test' for name in expected), 'Unexpected stored resume inquiries: ' + ', '.join(sorted(stored)))
        for name, form in expected.items():
            rows = stored['resume-' + name + '-' + ip + '@example.test']
            check(len(rows) == 1 and rows[0]['formid'] == form, 'Inquiry ' + name + ' stored ' + str(len(rows)) + ' times or for the wrong form')
        row = lambda name: stored['resume-' + name + '-' + ip + '@example.test'][0]
        check(row('expire')['freitext_optionen'] == 'Unsent equipment wish' and float(row('expire')['glykol_anteil']) == 30.5 and row('expire')['glykol_typ_sonstiges'] == 'Test fluid', 'Restored values not stored')
        check(float(row('tab-a')['kuehlleistung']) == 12.5 and float(row('tab-b')['kuehlleistung']) == 40 and row('tab-b')['freitext_optionen'] == 'Tab B wish' and row('tab-a')['freitext_optionen'] == 'Retained equipment wish', 'Parallel tabs mixed their drafts')
        check(row('catalog')['_selection']['selected']['itemid'] == 1001, 'Kept catalog choice not stored')
    print('PASS: stored exactly once per completed browser draft, restored values revalidated and stored, parallel tabs/forms isolated')

    # HTTP level: lost response after expiry, foreign and manipulated tokens, cross-tenant forms and plain (non-AJAX) posts.
    status, page = request('/?id=865')
    tokens = {name: inputs(page).values[name] for name in ['csrf_token', 'inquiry_token']}
    steps = [{'step': '1', 'einsatzbereich': '0', 'aufstellung': 'unbekannt', 'medium': '0', 'kuehlleistung': '12,5'}, {'step': '2', 'pumpe': 'unbekannt', 'tank': 'unbekannt'}, {'step': '3', 'email': 'resume-http@example.test', 'privacy': '1', 'firma': 'Resume HTTP GmbH', 'ansprechpartner': 'Test Person', 'adresse': 'Street', 'plz': '12345', 'stadt': 'City', 'country': 'DE', 'lieferadresse_abweichend': 'nein'}]
    for values in steps:
        status, body = request('/', dict(tokens, **values))
        check(status == 200 and json.loads(body)['status'] == 'ok', 'HTTP resume fixture step failed: ' + body)
    count = len(state()['resume_inquiries'])
    request('/test/expire?mode=all')
    status, body = request('/', dict(tokens, **steps[2]))
    check(status == 409 and json.loads(body) == {'status': 'submitted', 'message': json.loads(body)['message']} and 'resume-http' not in body and len(state()['resume_inquiries']) == count, 'Replay after expiry was not recognised as stored: ' + body)
    status, page = request('/?id=865')
    fresh = {name: inputs(page).values[name] for name in ['csrf_token', 'inquiry_token']}
    check(fresh['inquiry_token'] != tokens['inquiry_token'] and fresh['csrf_token'] != tokens['csrf_token'], 'Expired tokens were reissued')
    status, body = request('/', dict(fresh, resume_token=tokens['inquiry_token'], **steps[0]))
    check(status == 409 and json.loads(body)['status'] == 'submitted' and 'resume-http' not in body, 'Restored draft of a stored inquiry was continued')
    status, other = request('/?id=900')
    catalog = {name: inputs(other).values[name] for name in ['csrf_token', 'inquiry_token']}
    status, body = request('/?id=900', dict(catalog, step='requirements', demand='12,5', material='0', resume_token=tokens['inquiry_token']))
    check(status == 200 and json.loads(body)['status'] == 'ok', 'Token of another form blocked or matched a foreign inquiry')
    for forged in [dict(fresh, inquiry_token=secrets.token_hex(16)), dict(fresh, inquiry_token=catalog['inquiry_token']), dict(fresh, csrf_token='0' * 64)]:
        status, body = request('/', dict(forged, **steps[0]))
        check(status == 409 and json.loads(body)['status'] == 'expired' and 'formHtml' not in body, 'Manipulated or cross-form token accepted: ' + body)
    status, body = request('/', dict(fresh, inquiry_token='not a token', **steps[0]))
    check(status == 400 and json.loads(body)['status'] == 'error', 'Malformed token not rejected')
    for form_id in [866, 867]:
        check(request('/?id=' + str(form_id), dict(fresh, resume_token=tokens['inquiry_token'], **steps[0]))[0] == 404, 'Foreign shop or tenant form restorable')
    plain = urllib.request.Request(address + '/', data=urllib.parse.urlencode(dict(tokens, **steps[2])).encode())
    try:
        urllib.request.urlopen(plain, timeout=10)
        check(False, 'Plain post without session accepted')
    except urllib.error.HTTPError as error:
        check(error.code == 400, 'Plain post without session not rejected')
    check(len(state()['resume_inquiries']) == count, 'Token checks stored an inquiry')
    log = (work / 'http.log').read_text()
    check('PHP Warning' not in log and 'PHP Fatal' not in log and 'PHP Notice' not in log, 'PHP errors in the inquiry HTTP path')
    print('PASS: HTTP replay after expiry, restored stored draft, foreign-form/tenant tokens, manipulated CSRF/inquiry tokens and plain posts')
    if shots:
        for width, ip in [(390, 'mobile'), (1280, 'desktop')]:
            for shot in ['banner', 'notice']:
                page = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:700px;border:0;display:block}</style><pre id="result"></pre><script>' + SCRIPT.replace('IP', json.dumps(ip + '-' + shot)).replace('SHOT', json.dumps(shot)) + '</script>'
                (work / 'resume-browser.html').write_text(page)
                subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--hide-scrollbars', '--user-data-dir=' + str(work / ('chrome-shot-' + ip + shot)), '--window-size=' + str(width) + ',900', '--virtual-time-budget=60000', '--screenshot=' + str(shots / ('resume-' + shot + '-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=120)
