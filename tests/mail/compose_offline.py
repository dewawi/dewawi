"""Losing the connection in the email editor (E3, js/mail.js) in headless Chromium over the DevTools protocol, on the
fixture of compose_flow.py (writer 2701, shared mailbox "Vertrieb Flow"): offline before the first save and sending
refused until the connection is back, a save the server stored but whose answer was lost (new and existing draft), an
upload interrupted before and after the server attached the file, sending while a save is running, a second window,
late requests after sending and discarding, the sender switch that locks assignments (5.2) and drafts whose original was
withdrawn (membership, folder share): list, direct call, own text taken over, discarded. German and English at 1280 and
390 pixels with screenshots. Synthetic data only; nothing leaves the loopback fixture."""
from pathlib import Path
import asyncio
import base64
import email
import email.policy
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request

import websockets

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
smtp = json.loads((work/'smtp-fixture.json').read_text())
flow = json.loads((work/'compose-flow.json').read_text())
BOX, REQUEST = flow['box'], flow['request']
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


def received():
    with socket.create_connection(('127.0.0.1', smtp['control']), timeout=10) as connection:
        connection.sendall(b'{"op": "state"}\n')
        return [base64.b64decode(message['data']) for message in json.loads(connection.makefile().readline())['messages']]


def text(raw):
    """The plain text and the file names of a received message."""
    message = email.message_from_bytes(raw, policy=email.policy.default)
    return message.get_body(('plain',)).get_content(), [part.get_filename() for part in message.iter_attachments()]


def drafts(source):
    return php(f"echo json_encode($db->fetchAll('SELECT id, revision, state, kind, sourceid, subject, recipients, body, token FROM maildraft WHERE clientid = 1 AND userid = 2701 AND sourceid = ? ORDER BY id', [{int(source)}]));")


def draft(id):
    return php(f"echo json_encode($db->fetchRow('SELECT id, revision, state, kind, sourceid, subject, recipients, body FROM maildraft WHERE id = ?', [{int(id)}]) + ['files' => $db->fetchCol('SELECT filename FROM maildraftfile WHERE draftid = ? ORDER BY id', [{int(id)}])]);")


# Requests of the editor to answer, each a copy of the request of compose_flow.py; L lies in a folder shared by setting.
sources = php(f'''
$row = $db->fetchRow('SELECT * FROM mailmessage WHERE id = {REQUEST}');
unset($row['id']);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => {BOX}, 'name' => 'Projekte', 'syncenabled' => 1, 'created' => gmdate('Y-m-d H:i:s')]);
$ids = [];
foreach (['A', 'B', 'F', 'G', 'J', 'K', 'L', 'S1', 'S2', 'S3', 'S4'] as $name) {{
	$db->insert('mailmessage', array_replace($row, ['sourcekey' => hash('sha256', 'composeoffline-' . $name), 'messageid' => 'offline-' . strtolower($name) . '@flow-kaelte.test', 'subject' => 'Offline ' . $name,
		'folder' => $name === 'L' ? 'Projekte' : $row['folder']]));
	$ids[$name] = (int)$db->lastInsertId();
}}
// The original of the forward carries a file of its own.
$db->insert('mailattachment', ['clientid' => 1, 'mailmessageid' => $ids['K'], 'ordering' => 1, 'filename' => 'Preisliste-Original.pdf', 'contenttype' => 'application/pdf', 'disposition' => 'attachment', 'size' => 10, 'sha256' => str_repeat('a', 64)]);
echo json_encode($ids + ['attachment' => (int)$db->lastInsertId()]);
''')
pdf = work/'offline-notiz.pdf'
pdf.write_bytes(b'%PDF-1.4\n% offline\n%%EOF\n')
second = work/'offline-anlage-2.pdf'
second.write_bytes(b'%PDF-1.4\n% offline 2\n%%EOF\n')
quoted = 'bitte ein Angebot'
check(quoted in php(f"echo json_encode($db->fetchOne('SELECT bodytext FROM mailmessage WHERE id = {REQUEST}'));"), 'The quoted original carries a recognizable text')


class Tab:
    """One page of the browser over its own DevTools connection: commands, paused requests and dialogs."""

    def __init__(self, url):
        self.url, self.counter, self.waiting, self.loads, self.rules = url, 0, {}, 0, []

    async def open(self):
        self.socket = await websockets.connect(self.url, max_size=None)
        self.reader = asyncio.create_task(self.read())
        await self.call('Page.enable')
        await self.call('Network.enable')
        return self

    async def read(self):
        try:
            await self.receive()
        except websockets.ConnectionClosed:
            pass

    async def receive(self):
        async for raw in self.socket:
            message = json.loads(raw)
            if 'id' in message:
                future = self.waiting.pop(message['id'], None)
                if future and not future.done():
                    future.set_result(message)
            elif message['method'] == 'Page.loadEventFired':
                self.loads += 1
            elif message['method'] == 'Page.javascriptDialogOpening':
                asyncio.create_task(self.call('Page.handleJavaScriptDialog', accept=True))
            elif message['method'] == 'Fetch.requestPaused':
                asyncio.create_task(self.paused(message['params']))

    async def call(self, method, **params):
        self.counter += 1
        future = asyncio.get_running_loop().create_future()
        self.waiting[self.counter] = future
        await self.socket.send(json.dumps({'id': self.counter, 'method': method, 'params': params}))
        message = await asyncio.wait_for(future, 60)
        if 'error' in message:
            raise RuntimeError(method + ': ' + json.dumps(message['error']))
        return message.get('result', {})

    async def paused(self, event):
        try:
            await self.decide(event)
        except RuntimeError as error:
            # A request the page cancelled meanwhile (it navigated away) cannot be continued any more.
            if 'Invalid InterceptionId' not in str(error):
                raise
        except websockets.ConnectionClosed:
            # The tab was closed while one of its requests waited.
            pass

    async def decide(self, event):
        stage = 'response' if 'responseStatusCode' in event or 'responseErrorReason' in event else 'request'
        for rule in self.rules:
            if rule['stage'] == stage and rule['count'] and re.search(rule['url'], event['request']['url']):
                rule['count'] -= 1
                if rule['action'] == 'hold':
                    rule['held'].append(event['requestId'])
                    return
                # The request never arrives (request stage) or the server answered and the answer is lost (response stage).
                return await self.call('Fetch.failRequest', requestId=event['requestId'], errorReason='ConnectionClosed')
        await self.call('Fetch.continueRequest', requestId=event['requestId'])

    async def intercept(self, url, stage, action='fail', count=1):
        rule = {'url': url, 'stage': stage, 'action': action, 'count': count, 'held': []}
        self.rules.append(rule)
        await self.call('Fetch.enable', patterns=[{'urlPattern': '*/mail/compose/*', 'requestStage': 'Request'}, {'urlPattern': '*/mail/compose/*', 'requestStage': 'Response'}])
        return rule

    async def release(self, rule):
        for request in rule['held']:
            await self.call('Fetch.continueRequest', requestId=request)
        rule['held'] = []

    async def js(self, expression):
        result = await self.call('Runtime.evaluate', expression=f'(async()=>{{return ({expression});}})()', awaitPromise=True, returnByValue=True)
        if 'exceptionDetails' in result:
            raise RuntimeError(json.dumps(result['exceptionDetails'])[:1500])
        return result['result'].get('value')

    async def until(self, expression, name, timeout=25):
        end = time.monotonic() + timeout
        while time.monotonic() < end:
            try:
                if await self.js(expression):
                    return
            except RuntimeError:
                pass
            await asyncio.sleep(.1)
        raise AssertionError(f'Timeout at {name}: ' + str(await self.js("document.location.pathname + ' ' + document.body.innerText.replace(/\\s+/g, ' ').slice(0, 400)")))

    async def loaded(self, before, name):
        end = time.monotonic() + 25
        while self.loads <= before and time.monotonic() < end:
            await asyncio.sleep(.05)
        check(self.loads > before, 'Page loaded: ' + name)
        await self.until("document.readyState === 'complete'", name)

    async def goto(self, path, name):
        before = self.loads
        await self.call('Page.navigate', url=address + path)
        await self.loaded(before, name)

    async def editor(self):
        await self.until("window.tinymce && tinymce.get('mail-body') && tinymce.get('mail-body').initialized", 'editor ready')

    async def type(self, text):
        await self.js("(() => { const ed = tinymce.get('mail-body'); ed.setContent('<p>' + " + json.dumps(text) + " + '</p>' + ed.getContent()); ed.fire('input'); return true; })()")

    async def state(self):
        return await self.js("document.querySelector('[data-mail-save-state]').textContent.trim()")

    async def offline(self, offline):
        await self.call('Network.emulateNetworkConditions', offline=offline, latency=0, downloadThroughput=-1, uploadThroughput=-1)

    async def files(self, path):
        node = await self.call('Runtime.evaluate', expression="document.getElementById('mail-file')")
        await self.call('DOM.setFileInputFiles', files=[str(path)], objectId=node['result']['objectId'])

    async def click(self, selector):
        return await self.js(f"(() => {{ document.querySelector({json.dumps(selector)}).click(); return true; }})()")

    async def shot(self, name, width):
        await self.call('Emulation.setDeviceMetricsOverride', width=width, height=1100 if width > 500 else 2000, deviceScaleFactor=1, mobile=width < 500)
        await asyncio.sleep(.3)
        check(await self.js('document.documentElement.scrollWidth <= window.innerWidth + 1'), f'No horizontal overflow: {name}')
        target = work/'screenshots'/f'{name}.png'
        target.write_bytes(base64.b64decode((await self.call('Page.captureScreenshot', format='png'))['data']))
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


SAVED = 'Entwurf gespeichert'
OFFLINE = 'Keine Verbindung – Änderungen noch nicht gespeichert'
STEP_OFFLINE = 'Keine Verbindung – nichts gesendet oder geändert'
UPLOAD_OFFLINE = 'Keine Verbindung – die Datei ist noch nicht angehängt'


async def scenarios(browser):
    tab = await (await new_tab(browser)).open()
    await tab.call('Emulation.setDeviceMetricsOverride', width=1280, height=1100, deviceScaleFactor=1, mobile=False)
    await tab.goto('/mail/index?actor=2701&tenant=1&locale=de_DE', 'sign-in')

    # Offline before the first save: the text stays, the state says so, sending does nothing; back online the draft is saved
    # once and sent once.
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["A"]}', 'reply A')
    await tab.editor()
    await tab.offline(True)
    check(await tab.js('navigator.onLine') is False, 'The browser knows it is offline')
    await tab.type('Text A1 offline geschrieben')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(OFFLINE)})", 'offline state')
    check(drafts(sources['A']) == [] and 'Text A1' in await tab.js("tinymce.get('mail-body').getContent()"), 'Nothing stored, the text stays in the open editor')
    before = len(received())
    await tab.click('[data-mail-send]')
    await asyncio.sleep(1.5)
    check(await tab.js('location.pathname') == '/mail/compose/edit' and STEP_OFFLINE in await tab.state() and len(received()) == before and drafts(sources['A']) == [],
          'Sending offline: the editor stays, the state names it, nothing sent: ' + await tab.state())
    await tab.shot('compose-offline-de-1280', 1280)
    await tab.offline(False)
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'saved once back online')
    rows = drafts(sources['A'])
    check(len(rows) == 1 and rows[0]['revision'] == '1' and 'Text A1' in rows[0]['body'] and await tab.js('location.pathname') == f'/mail/compose/edit/id/{rows[0]["id"]}',
          'Back online the draft is saved once, without a click: ' + str([(row['id'], row['revision']) for row in rows]))
    before, loads = len(received()), tab.loads
    await tab.click('[data-mail-send]')
    await tab.loaded(loads, 'send A')
    sent = received()[before:]
    check(re.fullmatch(r'/mail/compose/view/id/\d+', await tab.js('location.pathname')) and len(sent) == 1 and 'Text A1' in text(sent[0])[0],
          'Sent once with the text written offline: ' + str((await tab.js('location.pathname'), len(sent))))

    # The server stored the first save of a new message but its answer was lost: the request goes again unchanged, the
    # next state follows; one draft, no conflict.
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["B"]}', 'reply B')
    await tab.editor()
    lost = await tab.intercept(r'/mail/compose/save', 'response')
    await tab.type('Text B1')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(OFFLINE)})", 'answer of the first save lost')
    rows = drafts(sources['B'])
    check(lost['count'] == 0 and len(rows) == 1 and rows[0]['revision'] == '1' and 'Text B1' in rows[0]['body'] and await tab.js("document.querySelector('[name=id]').value") == '0',
          'Stored by the server, unknown to the page')
    await tab.type('Text B2')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'B saved after the lost answer')
    rows = drafts(sources['B'])
    check(len(rows) == 1 and rows[0]['revision'] == '2' and 'Text B2' in rows[0]['body'] and await tab.js("document.querySelector('[data-mail-conflict]').hidden")
          and await tab.js("document.querySelector('[name=id]').value") == rows[0]['id'] and await tab.js("document.querySelector('[name=revision]').value") == '2',
          'One draft, the later state on top of it, no conflict: ' + str([(row['id'], row['revision']) for row in rows]))
    b = rows[0]

    # The same for a draft the page knows: the repeated request is answered with the revision holding it, nothing is
    # written again, and the page continues without a click.
    lost = await tab.intercept(r'/mail/compose/save', 'response')
    await tab.type('Text C1')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(OFFLINE)})", 'answer of a later save lost')
    check(draft(b['id'])['revision'] == '3', 'Stored as revision 3')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'repeated on its own', timeout=20)
    check(draft(b['id'])['revision'] == '3' and await tab.js("document.querySelector('[name=revision]').value") == '3' and await tab.js("document.querySelector('[data-mail-conflict]').hidden"),
          'The repeated save learns revision 3, writes nothing, shows no conflict')
    # Writing on after a lost answer: the lost state goes first, the new one on top of it, never a conflict with itself.
    lost = await tab.intercept(r'/mail/compose/save', 'response')
    await tab.type('Text C2')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(OFFLINE)})", 'answer lost again')
    await tab.type('Text C3')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'saved after writing on')
    stored = draft(b['id'])
    check(stored['revision'] == '5' and 'Text C3' in stored['body'] and await tab.js("document.querySelector('[data-mail-conflict]').hidden"), 'Written on after a lost answer: stored on top, no conflict: ' + stored['revision'])

    # Sending right after a failed save while the browser believes it is online: nothing is submitted, the state says so.
    failed = await tab.intercept(r'/mail/compose/save', 'request', count=2)
    await tab.type('Text E1')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(OFFLINE)})", 'save failed while online')
    before = len(received())
    await tab.click('[data-mail-send]')
    await tab.until('true', 'clicked')
    end = time.monotonic() + 10
    while failed['count'] and time.monotonic() < end:
        await asyncio.sleep(.1)
    await asyncio.sleep(1)
    check(failed['count'] == 0 and await tab.js('location.pathname') == f'/mail/compose/edit/id/{b["id"]}' and STEP_OFFLINE in await tab.state() and len(received()) == before
          and 'Text E1' in await tab.js("tinymce.get('mail-body').getContent()") and 'Text E1' not in draft(b['id'])['body'], 'Send after a failed save: nothing submitted, the text stays: ' + await tab.state())

    # Sending while a save is running waits for it; the message holds the latest state and leaves once.
    held = await tab.intercept(r'/mail/compose/save', 'request', 'hold')
    await tab.type('Text D1')
    await tab.until('true', 'typed')
    end = time.monotonic() + 10
    while not held['held'] and time.monotonic() < end:
        await asyncio.sleep(.1)
    check(len(held['held']) == 1, 'Autosave on its way')
    before, loads = len(received()), tab.loads
    await tab.click('[data-mail-send]')
    await asyncio.sleep(1.5)
    check(await tab.js('location.pathname') == f'/mail/compose/edit/id/{b["id"]}' and len(received()) == before, 'Send waits for the running save')
    await tab.release(held)
    await tab.loaded(loads, 'send B')
    sent = received()[before:]
    check(re.fullmatch(r'/mail/compose/view/id/\d+', await tab.js('location.pathname')) and len(sent) == 1 and all(value in text(sent[0])[0] for value in ['Text D1', 'Text E1', 'Text C3'])
          and draft(b['id'])['state'] == 'sent' and len(drafts(sources['B'])) == 1, 'Sent once after the save, with the latest state')

    # Late requests after sending: neither the known draft nor the editor's token brings the message back.
    late = await tab.js(f"""$.ajax({{url: '/mail/compose/save', type: 'POST', data: {{id: {b['id']}, revision: 2, kind: 'reply', sourceid: {sources['B']}, identity: 'mailbox:{BOX}', recipients: 'einkauf@flow-kaelte.test', subject: 'spät', body: '<p>Spät</p>'}}}})
        .then(() => 200, xhr => xhr.status)""")
    token = await tab.js(f"""$.ajax({{url: '/mail/compose/save', type: 'POST', data: {{id: 0, revision: 0, token: {json.dumps(b['token'])}, kind: 'reply', sourceid: {sources['B']}, identity: 'mailbox:{BOX}', recipients: 'einkauf@flow-kaelte.test', subject: 'spät', body: '<p>Spät</p>'}}}})
        .then(() => 200, xhr => xhr.status)""")
    check(late == 410 and token == 410 and len(drafts(sources['B'])) == 1 and draft(b['id'])['state'] == 'sent', f'Late saves after sending: {late}, {token}; no draft revived')

    # An upload that never reaches the server: the editor stays, nothing is sent while the file is not attached; then the
    # answer of an upload is lost after the server attached it: repeated, the file is attached once.
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["F"]}', 'reply F')
    await tab.editor()
    await tab.type('Text F1')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'F saved')
    f = drafts(sources['F'])[0]
    failed = await tab.intercept(r'/mail/compose/upload', 'request')
    await tab.files(pdf)
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(UPLOAD_OFFLINE)})", 'upload failed')
    check(failed['count'] == 0 and draft(f['id'])['files'] == [] and await tab.js("document.getElementById('mail-file').files.length") == 1 and 'Text F1' in await tab.js("tinymce.get('mail-body').getContent()"),
          'Upload lost on its way: nothing attached, file and text stay')
    before, loads = len(received()), tab.loads
    await tab.click('[data-mail-send]')
    await tab.loaded(loads, 'upload instead of sending')
    check(await tab.js('location.pathname + location.search') == f'/mail/compose/edit/id/{f["id"]}?notice=uploaded' and len(received()) == before and draft(f['id'])['files'] == [pdf.name],
          'Send with a file not attached attaches it first and sends nothing')
    await tab.editor()
    lost = await tab.intercept(r'/mail/compose/upload', 'response')
    loads = tab.loads
    await tab.files(second)
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(UPLOAD_OFFLINE)})", 'answer of the upload lost')
    check(draft(f['id'])['files'] == [pdf.name, second.name], 'Attached by the server, unknown to the page')
    await tab.loaded(loads, 'upload repeated on its own')
    check(draft(f['id'])['files'] == [pdf.name, second.name] and 'notice=uploaded' in await tab.js('location.search'), 'Repeated upload attaches the file once')
    await tab.editor()
    before, loads = len(received()), tab.loads
    await tab.click('[data-mail-send]')
    await tab.loaded(loads, 'send F')
    sent = received()[before:]
    check(len(sent) == 1 and text(sent[0])[1] == [pdf.name, second.name] and 'Text F1' in text(sent[0])[0], 'Sent once with both files: ' + str([text(raw)[1] for raw in sent]))

    # A second window of the same draft never overwrites the first one's state; its own text stays in its editor.
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["G"]}', 'reply G')
    await tab.editor()
    await tab.type('Text G1')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'G saved')
    g = drafts(sources['G'])[0]
    other = await (await new_tab(browser)).open()
    await other.goto(f'/mail/compose/edit/id/{g["id"]}', 'second window')
    await other.editor()
    await tab.type('Fenster eins')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'first window saved')
    await other.type('Fenster zwei')
    await other.until("!document.querySelector('[data-mail-conflict]').hidden", 'conflict in the second window')
    stored = draft(g['id'])
    check('Fenster eins' in stored['body'] and 'Fenster zwei' not in stored['body'] and 'Fenster zwei' in await other.js("tinymce.get('mail-body').getContent()"),
          'The second window overwrites nothing and keeps its text')
    await other.call('Page.close')

    # Discarding the saved draft: a late save afterwards does not bring it back.
    await tab.goto(f'/mail/compose/edit/id/{g["id"]}', 'draft G')
    await tab.editor()
    loads = tab.loads
    await tab.click('[data-mail-discard]')
    await tab.loaded(loads, 'discard G')
    late = await tab.js(f"""$.ajax({{url: '/mail/compose/save', type: 'POST', data: {{id: {g['id']}, revision: {int(draft(g['id'])['revision'])}, kind: 'reply', sourceid: {sources['G']}, identity: 'mailbox:{BOX}', recipients: 'einkauf@flow-kaelte.test', subject: 'spät', body: '<p>Spät</p>'}}}})
        .then(() => 200, xhr => xhr.status)""")
    check(await tab.js('location.pathname') == '/mail/compose' and late == 410 and draft(g['id'])['state'] == 'discarded' and len(drafts(sources['G'])) == 1, f'Discarded for good, a late save answered {late}')

    # 5.2: with the send permission alone (no edit permission) the shared sender locks the assignments; another sender unlocks them.
    php(f"$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2701]);")
    await tab.goto('/mail/compose/edit?origin=contact:2751', 'new message from the contact')
    await tab.editor()
    select = "document.getElementById('mail-identity')"
    check(await tab.js(f"[...{select}.options].map(o => o.value).filter(Boolean).sort().join()") == f'mailbox:{BOX},user', 'Two senders offered')
    async def choose(key):
        await tab.js(f"(() => {{ {select}.value = {json.dumps(key)}; {select}.dispatchEvent(new Event('change', {{bubbles: true}})); return true; }})()")
        return await tab.js("[document.querySelector('[name=\"targets[]\"]').disabled, !document.querySelector('[data-mail-targets-locked]').hidden]")
    check(await choose(f'mailbox:{BOX}') == [True, True] and await choose('user') == [False, False] and await choose(f'mailbox:{BOX}') == [True, True],
          'The assignment is locked with the shared sender and unlocked with the own one')
    php(f"$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2701]);")

    # Drafts whose original is withdrawn: a reply with an own file, a forward with the original's file, a reply in a folder.
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["J"]}', 'reply J')
    await tab.editor()
    await tab.type('Eigener Text J')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'J saved')
    loads = tab.loads
    await tab.files(pdf)
    await tab.loaded(loads, 'J file')
    await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["L"]}', 'reply L')
    await tab.editor()
    await tab.type('Eigener Text L')
    await tab.until(f"document.querySelector('[data-mail-save-state]').textContent === {json.dumps(SAVED)}", 'L saved')
    j, l = drafts(sources['J'])[0], drafts(sources['L'])[0]
    k = php(f'''
$body = '<p>Eigener Text K</p><div class="dw-signature"><p>-- </p><p>Vertrieb</p></div><p>-------- Weitergeleitete Nachricht --------<br>Von: einkauf@flow-kaelte.test<br>Betreff: Offline K</p><div class="dw-quote"><p>{quoted}</p></div>';
$db->insert('maildraft', ['clientid' => 1, 'userid' => 2701, 'mailboxid' => {BOX}, 'kind' => 'forward', 'sourceid' => {sources['K']}, 'sourceseen' => 0, 'state' => 'open', 'revision' => 1,
	'recipients' => 'partner@flow-kaelte.test', 'cc' => '', 'bcc' => '', 'subject' => 'WG: Offline K', 'body' => $body, 'created' => gmdate('Y-m-d H:i:s'), 'modified' => gmdate('Y-m-d H:i:s')]);
$id = (int)$db->lastInsertId();
$db->insert('maildraftfile', ['clientid' => 1, 'draftid' => $id, 'mailattachmentid' => {sources['attachment']}, 'filename' => 'Preisliste-Original.pdf', 'contenttype' => 'application/pdf', 'size' => 10, 'sha256' => str_repeat('a', 64), 'created' => gmdate('Y-m-d H:i:s')]);
echo json_encode($id);
''')
    secret = ['Offline J', 'Offline K', 'Offline L', 'einkauf@flow-kaelte.test', 'partner@flow-kaelte.test', quoted, 'Preisliste-Original.pdf', 'Weitergeleitete']

    async def page_text():
        return await tab.js('document.documentElement.outerHTML')

    # The folder share withdrawn: only the draft of that folder hides its original.
    php(f"$db->update('mailfolder', ['syncenabled' => 0], ['mailboxid = ?' => {BOX}, 'name = ?' => 'Projekte']);")
    await tab.goto('/mail/compose', 'drafts after the folder share ended')
    rows = await tab.js("[...document.querySelectorAll('.dw-mail-list tbody tr')].map(r => r.innerText.replace(/\\s+/g, ' '))")
    check(any('Original nicht mehr zugänglich' in row and 'flow-kaelte' not in row for row in rows) and any('Offline J' in row for row in rows) and not any('Offline L' in row for row in rows),
          'List: the withdrawn original hidden, the others unchanged')
    await tab.goto(f'/mail/compose/edit/id/{l["id"]}', 'direct call L')
    html = await page_text()
    check('Eigener Text L' in html and not any(value in html for value in secret) and 'name="body"' not in html, 'Direct call: only the own text, no subject, address or quote')

    # The membership ended: every draft of that mailbox; the forward shows neither the original's file nor its header.
    membership = php(f"echo json_encode($db->fetchRow('SELECT * FROM mailboxuser WHERE mailboxid = {BOX} AND userid = 2701')); $db->delete('mailboxuser', ['mailboxid = ?' => {BOX}, 'userid = ?' => 2701]);")
    await tab.goto('/mail/compose', 'drafts after the membership ended')
    rows = await tab.js("Object.fromEntries([...document.querySelectorAll('.dw-mail-list tbody tr')].map(r => [r.querySelector('a').getAttribute('href'), r.outerHTML]))")
    withdrawn = [rows.get(f'/mail/compose/edit/id/{id}', '') for id in [j['id'], k, l['id']]]
    check(all('Original nicht mehr zugänglich' in row and not any(value in row for value in secret) for row in withdrawn),
          'List after the membership ended: the three drafts without original data: ' + str([[value for value in secret if value in row] for row in withdrawn]))
    await tab.goto(f'/mail/compose/edit/id/{k}', 'direct call K')
    html = await page_text()
    check('Eigener Text K' in html and not any(value in html for value in secret), 'Forward: own text only, without the original file or header')
    for locale in ['de_DE', 'en_US']:
        await tab.goto(f'/mail/compose/edit/id/{j["id"]}?locale={locale}', 'orphan ' + locale)
        html = await page_text()
        check('Eigener Text J' in html and pdf.name in html and not any(value in html for value in secret), f'Reply {locale}: own text and own file only')
        for width in [1280, 390]:
            await tab.shot(f'compose-orphan-{locale[:2]}-{width}', width)
    await tab.call('Emulation.setDeviceMetricsOverride', width=1280, height=1100, deviceScaleFactor=1, mobile=False)
    await tab.goto(f'/mail/compose/edit/id/{j["id"]}?locale=de_DE', 'orphan J')
    loads = tab.loads
    await tab.click('form[data-mail-orphan] button.dw-btn--primary')
    await tab.loaded(loads, 'adopt J')
    await tab.editor()
    adopted, html = draft(j['id']), await page_text()
    check(adopted['kind'] == 'new' and adopted['sourceid'] is None and adopted['subject'] == '' and adopted['recipients'] == '' and 'Eigener Text J' in adopted['body']
          and quoted not in adopted['body'] and adopted['files'] == [pdf.name] and 'Ihr Text wurde als neue Nachricht übernommen' in html
          and 'Eigener Text J' in await tab.js("tinymce.get('mail-body').getContent()") and not any(value in html for value in secret),
          'Taken over as a new message: own text and own file, nothing of the original')
    await tab.goto(f'/mail/compose/edit/id/{k}', 'orphan K')
    loads = tab.loads
    await tab.click('form[data-mail-orphan] [data-mail-discard]')
    await tab.loaded(loads, 'discard K')
    check(draft(k)['state'] == 'discarded' and await tab.js('location.pathname') == '/mail/compose', 'The orphaned forward discarded after confirmation')
    php(f"$db->insert('mailboxuser', json_decode(base64_decode('{base64.b64encode(json.dumps(membership).encode()).decode()}'), true)); $db->update('mailfolder', ['syncenabled' => 1], ['mailboxid = ?' => {BOX}, 'name = ?' => 'Projekte']);")
    await tab.goto(f'/mail/compose/edit/id/{l["id"]}', 'L readable again')
    check('Offline L' in await page_text(), 'With the share restored the draft is complete again')

    # The offline state in both languages and widths.
    for index, (locale, width) in enumerate([('de_DE', 390), ('en_US', 1280), ('en_US', 390)]):
        await tab.call('Emulation.setDeviceMetricsOverride', width=width, height=1100 if width > 500 else 2000, deviceScaleFactor=1, mobile=width < 500)
        await tab.goto(f'/mail/compose/edit?kind=reply&source={sources["S" + str(index + 1)]}&locale={locale}', f'offline {locale} {width}')
        await tab.editor()
        await tab.offline(True)
        await tab.type('Offline ' + locale)
        expected = OFFLINE if locale == 'de_DE' else 'No connection – changes not saved yet'
        await tab.until(f"document.querySelector('[data-mail-save-state]').textContent.includes({json.dumps(expected)})", f'offline state {locale} {width}')
        await tab.shot(f'compose-offline-{locale[:2]}-{width}', width)
        await tab.offline(False)
        await tab.until("!document.querySelector('[data-mail-save-state]').textContent.includes('No connection') && !document.querySelector('[data-mail-save-state]').textContent.includes('Keine Verbindung')", 'online again')
    await tab.socket.close()


async def new_tab(browser):
    request = urllib.request.Request(browser + '/json/new?about:blank', method='PUT')
    return Tab(json.loads(urllib.request.urlopen(request, timeout=10).read())['webSocketDebuggerUrl'])


(work/'screenshots').mkdir(exist_ok=True)
profile = Path(tempfile.mkdtemp(prefix='chromium-offline-', dir=work))
chromium = subprocess.Popen(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--remote-debugging-address=127.0.0.1',
                             '--remote-debugging-port=0', '--user-data-dir=' + str(profile), 'about:blank'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    end = time.monotonic() + 30
    while not (profile/'DevToolsActivePort').exists() and time.monotonic() < end:
        time.sleep(.1)
    port = int((profile/'DevToolsActivePort').read_text().split()[0])
    asyncio.run(scenarios(f'http://127.0.0.1:{port}'))
finally:
    chromium.terminate()
    chromium.wait(timeout=20)
    shutil.rmtree(profile, ignore_errors=True)
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(work/'screenshots', export, dirs_exist_ok=True)
print(f'PASS: {checks} editor checks with lost connections, uploads, a second window, late requests and withdrawn originals in Chromium')
