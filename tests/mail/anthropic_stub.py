"""Local stand-in for the Messages API and the model metadata, only for tests/mail/ai_api.py inside its own network namespace.

It listens on 127.0.0.1:443 with a certificate of a disposable test CA, answers each request with the next scripted
answer from <dir>/queue.json (default: a valid result) and appends every request (method, path, headers and body, all
synthetic) to <dir>/requests.jsonl, so the test can count requests and inspect exactly what was sent. A message analysis
(POST /v1/messages) and a model query (GET /v1/models/<id>) are told apart by method and path. Nothing is forwarded.
"""
import json
import ssl
import sys
import time
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

directory = Path(sys.argv[1])
cert = sys.argv[2]
RESULT = {'category': 'Angebotsanfrage', 'priority': 'normal', 'reply': 'ja', 'reply_kind': ['schriftlich'], 'summary': 'Der Absender bittet um Preis und Lieferzeit für zwei Pumpen.',
          'next_step': 'Angebot vorbereiten', 'deadline': ''}


def next_answer():
    queue = directory/'queue.json'
    items = json.loads(queue.read_text()) if queue.exists() else []
    if not items:
        return {'kind': 'ok'}
    queue.write_text(json.dumps(items[1:]))
    return items[0]


def message(model, text, stop='end_turn', blocks=None):
    content = blocks if blocks is not None else [{'type': 'thinking', 'thinking': '', 'signature': 'c3R1Yg=='}, {'type': 'text', 'text': text}]
    return {'id': 'msg_stub', 'type': 'message', 'role': 'assistant', 'model': model, 'content': content, 'stop_reason': stop, 'stop_sequence': None,
            'usage': {'input_tokens': 812, 'output_tokens': 95}}


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *args):
        pass

    def record(self, body, request):
        with (directory/'requests.jsonl').open('a') as log:
            log.write(json.dumps({'method': self.command, 'path': self.path, 'headers': {k.lower(): v for k, v in self.headers.items()}, 'body': request, 'raw': len(body)}) + '\n')

    def do_GET(self):
        body = self.rfile.read(int(self.headers.get('content-length') or 0))
        self.record(body, None)
        if not self.path.startswith('/v1/models/'):
            return self.reply(404, {'type': 'error'})
        answer = next_answer()
        kind, model = answer['kind'], self.path.rsplit('/', 1)[1]
        info = {'type': 'model', 'id': model, 'display_name': 'Stub model', 'created_at': '2026-01-01T00:00:00Z'}
        if kind == 'ok':
            self.reply(200, info)
        elif kind == 'status':
            self.reply(answer['status'], {'type': 'error', 'error': {'type': 'stub', 'message': 'stub'}}, answer.get('headers', {}))
        elif kind == 'redirect':
            self.reply(307, {'type': 'error'}, {'location': 'https://api.anthropic.com/v1/other'})
        elif kind == 'oversize':
            self.reply(200, dict(info, padding='x' * 20000))
        elif kind == 'wrongmodel':
            self.reply(200, dict(info, id='claude-other-model'))
        elif kind == 'badjson':
            self.reply(200, ['model', model])
        elif kind == 'slow':
            time.sleep(answer.get('seconds', 1))
            self.reply(200, info)

    def do_POST(self):
        length = int(self.headers.get('content-length') or 0)
        body = self.rfile.read(length)
        try:
            request = json.loads(body)
        except ValueError:
            request = None
        self.record(body, request)
        answer = next_answer()
        kind, model = answer['kind'], (request or {}).get('model', '')
        if kind == 'ok':
            self.reply(200, message(model, json.dumps(answer.get('data', RESULT), ensure_ascii=False)))
        elif kind == 'status':
            self.reply(answer['status'], {'type': 'error', 'error': {'type': 'stub', 'message': 'stub'}}, answer.get('headers', {}))
        elif kind == 'redirect':
            self.reply(307, {'type': 'error'}, {'location': 'https://api.anthropic.com/v1/other'})
        elif kind == 'oversize':
            self.reply(200, message(model, 'x' * 70000))
        elif kind == 'refusal':
            self.reply(200, message(model, '', 'refusal', []))
        elif kind == 'max_tokens':
            self.reply(200, message(model, '{"category": "Serv', 'max_tokens'))
        elif kind == 'badjson':
            self.reply(200, message(model, 'Kategorie: Service'))
        elif kind == 'wrongmodel':
            self.reply(200, message('claude-other-model', json.dumps(RESULT)))
        elif kind == 'tool':
            self.reply(200, message(model, '', 'end_turn', [{'type': 'tool_use', 'id': 't', 'name': 'x', 'input': {}}]))
        elif kind == 'close':
            # The request was received completely; no answer arrives.
            self.close_connection = True
            self.connection.close()
        elif kind == 'slow':
            time.sleep(answer.get('seconds', 1))
            self.reply(200, message(model, json.dumps(RESULT, ensure_ascii=False)))

    def reply(self, status, payload, headers=None):
        data = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header('content-type', 'application/json')
        self.send_header('content-length', str(len(data)))
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(data)


server = HTTPServer(('127.0.0.1', 443), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(cert + '.pem', cert + '.key')
server.socket = context.wrap_socket(server.socket, server_side=True)
(directory/'stub.ready').write_text('ok')
server.serve_forever()
