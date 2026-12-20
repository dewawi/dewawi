"""Check native byte downloads through an isolated PHP HTTP server."""
from pathlib import Path
import http.client
import json
import signal
import socket
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
checks = 0
with tempfile.TemporaryDirectory(prefix='dewawi-native-output-') as name:
    work = Path(name)
    router = work/'router.php'
    router.write_text('''<?php
require ROOT.'/library/DEEC/Pdf/Renderer.php';
require ROOT.'/library/DEEC/Pdf.php';
try {
    $pdf = new DEEC_Pdf_Renderer();
    $pdf->fragment('Native output ä Ω €');
    DEEC_Pdf::sendPdfBytes(str_contains($_SERVER['REQUEST_URI'],'invalid') ? 'incomplete' : $pdf->bytes(),($_GET['name'] ?? '') === '0' ? '0' : 'fixture ä.pdf');
} catch (Throwable $error) {
    http_response_code(500); header('Content-Type: application/json'); echo '{"ok":false}';
}
'''.replace('ROOT',"'"+str(root).replace("'","\\'")+"'"))
    with socket.socket() as listener:
        listener.bind(('127.0.0.1',0))
        port = listener.getsockname()[1]
    with (work/'http.log').open('w') as log:
        server = subprocess.Popen(['php','-S','127.0.0.1:'+str(port),str(router)],stdout=log,stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1): break
                except OSError: time.sleep(.03)
            else: raise RuntimeError('Private native HTTP fixture did not start')
            for prefix in ['', '/erp']:
                for filename in ['fixture%20%C3%A4.pdf','0']:
                    connection = http.client.HTTPConnection('127.0.0.1',port,timeout=10)
                    connection.request('GET',prefix+'/download'+('?name=0' if filename=='0' else ''),headers={'Accept-Encoding':''})
                    response = connection.getresponse(); data = response.read()
                    assert response.status == 200 and response.getheader('Content-Type') == 'application/pdf'
                    assert 'private' in response.getheader('Cache-Control')
                    assert response.getheader('Content-Disposition') == 'attachment; filename="'+filename+'"; filename*=UTF-8\'\''+filename
                    assert int(response.getheader('Content-Length')) == len(data)
                    assert data.startswith(b'%PDF-') and data.rstrip().endswith(b'%%EOF')
                    parsed = subprocess.run(['pdftotext','-','-'],input=data,capture_output=True,check=True).stdout.decode()
                    assert 'Native output ä Ω €' in parsed
                    checks += 6
                    connection.close()
                connection = http.client.HTTPConnection('127.0.0.1',port,timeout=10)
                connection.request('GET',prefix+'/invalid')
                response = connection.getresponse(); data = response.read()
                assert response.status == 500 and response.getheader('Content-Type').startswith('application/json') and json.loads(data) == {'ok':False}
                checks += 1
                connection.close()
        finally:
            server.terminate(); server.wait(timeout=10)
print(f'PASS: {checks} native HTTP PDF byte/header/filename/private-cache checks in root and subdirectory')
