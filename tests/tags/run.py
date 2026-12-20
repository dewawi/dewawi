"""Run internal tag regressions only against disposable local services."""
from pathlib import Path
import os
import signal
import subprocess
import tempfile
import time
import json
import socket
import urllib.request
import urllib.parse
import urllib.error
import http.cookiejar
import re
import sys

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

integrity_only = "--integrity-only" in sys.argv

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dewawi-tags-') as name:
    work = Path(name)
    (work/'cache').mkdir()
    server = None
    try:
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+name+'/data', '--tmpdir='+name, '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+name+'/data', '--socket='+name+'/mysql.sock', '--tmpdir='+name, '--skip-networking', '--pid-file='+name+'/pid', '--log-error='+name+'/log', '--innodb-buffer-pool-size=32M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        client = ['mariadb','--no-defaults','--socket='+name+'/mysql.sock','-uroot']
        for _ in range(100):
            if subprocess.run(client+['-e','SELECT 1'], capture_output=True).returncode == 0:
                break
            if server.poll() is not None:
                raise RuntimeError((work/'log').read_text())
            time.sleep(.1)
        else:
            raise RuntimeError('Isolated tag database did not start')
        subprocess.run(client+['-e','CREATE DATABASE dewawi_tags'],check=True)
        subprocess.run(client+['dewawi_tags'],input=(ROOT/'install/config/structure.sql').read_bytes(),check=True)
        env=dict(os.environ,DEWAWI_TAG_TEST=name)
        subprocess.run(['php',str(ROOT/'tests/tags/core.php')],check=True,env=env)

        def sql(query):
            return subprocess.check_output(client+['-N','dewawi_tags','-e',query],text=True).strip()

        legacy_zero=sql('SELECT COUNT(*) FROM tagentity WHERE tagid=0')

        def race(name, first, second, value_from_first=False):
            a=subprocess.Popen(['php',str(ROOT/'tests/tags/worker.php'),*map(str,first),name],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
            marker=work/('ready-'+name)
            for _ in range(200):
                if marker.exists(): break
                if a.poll() is not None: raise RuntimeError(a.communicate())
                time.sleep(.02)
            else: raise RuntimeError('No lock marker: '+name)
            if value_from_first: second=(*second[:2],str(json.loads(marker.read_text())['tagid']))
            b=subprocess.Popen(['php',str(ROOT/'tests/tags/worker.php'),*map(str,second)],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
            time.sleep(.2)
            assert b.poll() is None, (name,'contender did not wait',b.communicate())
            (work/('release-'+name)).touch()
            results=[]
            for process in [a,b]:
                output,error=process.communicate(timeout=15)
                assert process.returncode==0,(name,output,error)
                results.append(json.loads(output))
            assert results[0]['ok'],(name,results)
            print('PASS: real MariaDB lock serialization',name)
            return results

        if not integrity_only:
            tag_id=int(sql("SELECT id FROM tag WHERE title='Concurrent' AND module='contacts'"))
            item_tag=int(sql("SELECT id FROM tag WHERE title='Item concurrent' AND module='items'"))
            results=race('create-create',('create',13,'Race NFC é'),('create',13,'RACE NFC e\u0301'))
            assert results[1]['ok'] and results[0]['result']['tagid']==results[1]['result']['tagid']
            results=race('assign-assign',('assign',14,tag_id),('assign',14,tag_id))
            assert results[1]['ok'] and results[0]['result']['id']==results[1]['result']['id']
            assert race('create-bulk',('create',15,'Created before bulk'),('bulk',15,0),True)[1]['ok']
            assert race('assign-import',('assign',16,tag_id),('import',16,tag_id))[1]['ok']
            assert race('remove-assign',('remove',14,tag_id),('assign',14,tag_id))[1]['ok']
            result=race('parentdelete-assign',('delete',17,tag_id),('assign',17,tag_id))
            assert not result[1]['ok'] and result[1]['message']=='MESSAGES_TAG_PARENT_INVALID',result
            assert race('assign-parentdelete',('assign',18,tag_id),('delete',18,tag_id))[1]['ok']
            assert sql("SELECT COUNT(*) FROM tagentity WHERE entityid IN (17,18) AND module='contacts' AND deleted=0")=='0'
            assert race('item-assign-delete',('item-assign',19,item_tag),('item-delete',19,item_tag))[1]['ok']
            assert sql("SELECT COUNT(*) FROM tagentity WHERE entityid=19 AND module='items' AND deleted=0")=='0'
            assert sql("SELECT COUNT(*) FROM (SELECT entityid,tagid,module,controller,clientid FROM tagentity WHERE deleted=0 AND tagid>0 GROUP BY entityid,tagid,module,controller,clientid HAVING COUNT(*)>1) d")=='0'
            for _ in range(2):
                subprocess.run(['php',str(ROOT/'tests/tags/worker.php'),'create','20','Unknown HTTP outcome'],env=env,check=True,stdout=subprocess.PIPE)
            assert sql("SELECT COUNT(*) FROM tag WHERE title='Unknown HTTP outcome' AND deleted=0")=='1'
            assert sql("SELECT COUNT(*) FROM tagentity WHERE entityid=20 AND module='contacts' AND deleted=0")=='1'
            assert sql("SELECT COUNT(*) FROM tagentity WHERE tagid=0")==legacy_zero
            print('PASS: concurrency uniqueness, parent cascades and repeated unknown-outcome requests')
        with socket.socket() as listener:
            listener.bind(('127.0.0.1',0))
            port=listener.getsockname()[1]
        address='http://127.0.0.1:'+str(port)
        with (work/'http.log').open('w') as log:
            web=subprocess.Popen(['php','-S','127.0.0.1:'+str(port),str(ROOT/'tests/tags/http.php')],env=env,stdout=log,stderr=log)
            try:
                time.sleep(.3)
                if not integrity_only:
                    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
                    def request(path,data=None,expected=200):
                        body=None if data is None else urllib.parse.urlencode(data,doseq=True).encode()
                        try: response=opener.open(urllib.request.Request(address+path,data=body,headers={'X-Requested-With':'XMLHttpRequest'}))
                        except urllib.error.HTTPError as error: response=error
                        result=response.read().decode()
                        assert response.status==expected,(path,response.status,result,(work/'http.log').read_text()[-3500:])
                        return result
                    def token(module='contacts',actor=''):
                        html=request('/form/'+module+actor)
                        assert 'data-tag-picker' in html and 'data-tag-search' in html
                        return re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',html)[1]
                    for module in ['contacts','items']:
                        csrf=token(module)
                        request('/'+module+'/tag/add',{'parentid':11,'tagid':tag_id},403)
                        request('/'+module+'/tag/add',expected=405)
                        request('/'+module+'/tag/add',{'parentid':99,'tagid':tag_id,'_csrf':csrf},404)
                        request('/'+module+'/tag/add',{'parentid':11,'tagid':tag_id,'clientid':3,'_csrf':csrf},400)
                        request('/'+module+'/tag/add',{'parentid':11,'title':'Unconfirmed','_csrf':csrf},400)
                        request('/'+module+'/tag/edit/id/31',{'tag':'Legacy automatic','_csrf':csrf},400)
                        request('/'+module+'/tag/add?denied=1',{'parentid':11,'tagid':tag_id,'_csrf':csrf},403)
                        csrf=token(module)
                        result=json.loads(request('/'+module+'/tag/add',{'parentid':11,'title':'HTTP '+module,'confirm':'1','_csrf':csrf}))
                        assert result['ok'] and result['tagid']>0
                        repeat=json.loads(request('/'+module+'/tag/add',{'parentid':11,'title':'HTTP '+module,'confirm':'1','_csrf':csrf}))
                        assert result['id']==repeat['id'] and result['tagid']==repeat['tagid']
                        shared=token(module,'?tenant=2')
                        assert json.loads(request('/'+module+'/tag/add?tenant=2',{'parentid':12,'tagid':result['tagid'],'_csrf':shared}))['ok']
                        request('/'+module+'/tag/add?tenant=2',{'parentid':12,'title':'Shared forbidden','confirm':'1','_csrf':shared},400)
                        foreign=token(module,'?tenant=3')
                        request('/'+module+'/tag/add?tenant=3',{'parentid':11,'tagid':result['tagid'],'_csrf':foreign},404)
                        csrf=token(module)
                        search=json.loads(request('/'+module+'/tag/get?parentid=11&q=HTTP'))
                        assert search['ok'] and any(t['id']==result['tagid'] for t in search['tags'])
                    csrf=token()
                    bulk_id=int(sql("SELECT id FROM tag WHERE title='HTTP contacts' AND module='contacts'"))
                    for operation,changed,unchanged in [('add',0,2),('remove',2,0),('remove',0,2),('add',2,0)]:
                        result=json.loads(request('/contacts/contact/tags',{'ids[]':[11,12],'tagid':bulk_id,'operation':operation,'_csrf':csrf}))
                        assert result['ok'] and result['changed']==changed and result['unchanged']==unchanged and result['operation']==operation and result['message']
                    before=sql('SELECT COUNT(*) FROM tagentity')
                    request('/contacts/contact/tags',{'ids[]':[11]*101,'tagid':bulk_id,'operation':'add','_csrf':csrf})
                    assert sql('SELECT COUNT(*) FROM tagentity')==before
                    print('PASS: actual tag HTTP ACL, CSRF, tenant/parent boundaries, confirmed creation, legacy rejection, shared read/assign and bulk contract')
                    subprocess.run(['python3','-B',str(ROOT/'tests/tags/browser.py'),address],check=True,env=env)
                    subprocess.run(['php',str(ROOT/'tests/tags/management.php')],check=True,env=env)
                    subprocess.run(['python3','-B',str(ROOT/'tests/tags/management.py'),address],check=True,env=env)
                subprocess.run(['php',str(ROOT/'tests/tags/integrity.php')],check=True,env=env)
                subprocess.run(['python3','-B',str(ROOT/'tests/tags/integrity.py'),address],check=True,env=env)
            except Exception:
                print('\n'.join(line for line in (work/'http.log').read_text().splitlines() if 'Accepted' not in line and 'Closing' not in line)[-6000:])
                raise
            finally:
                web.terminate()
                web.wait(timeout=10)
    finally:
        if server is not None:
            server.terminate()
            server.wait(timeout=20)
