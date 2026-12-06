"""Phase 4A HTTP, writer races and actual administration UI on disposable services."""
from pathlib import Path
import base64
import http.cookiejar
import importlib.util
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

root = Path(__file__).resolve().parents[2]
work = Path(os.environ['DEWAWI_TAG_TEST'])
assert str(work).startswith('/tmp/dewawi-tags-')
address = sys.argv[1]
client = ['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', '-N', 'dewawi_tags']
def sql(query):
    return subprocess.check_output(client+['-e',query],text=True).strip()
def reference(module='contacts', tag=0, parent=350002, ordering=0):
    controller = 'contact' if module == 'contacts' else 'item'
    return int(sql(f"INSERT INTO tagentity(tagid,entityid,module,controller,clientid,ordering) VALUES({tag},{parent},'{module}','{controller}',100,{ordering}); SELECT LAST_INSERT_ID()"))
def snapshot():
    return sql('SELECT id,tagid,entityid,module,controller,clientid,ordering,deleted,modified FROM tagentity ORDER BY id')
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(path, data=None, expected=200, tenant=100, admin=True):
    headers={'X-Requested-With':'XMLHttpRequest','X-Tag-Test-Admin':'1' if admin else '0','X-Tag-Test-Tenant':str(tenant)}
    body=None if data is None else urllib.parse.urlencode(data,doseq=True).encode()
    try: response=opener.open(urllib.request.Request(address+path,data=body,headers=headers))
    except urllib.error.HTTPError as error: response=error
    text=response.read().decode()
    assert response.status==expected,(path,response.status,text[-2400:])
    return text
kinds=['empty','duplicates','deleted_parents']
def preview(module='contacts', selected=None, expected=200):
    return json.loads(request('/admin/internaltag/preview?'+urllib.parse.urlencode({'catalog':module,'operation':'cleanup','kinds[]':kinds if selected is None else selected},doseq=True),expected=expected))
def apply(module,token,csrf,expected=200,**kwargs):
    if kwargs.get('admin',True):
        page=request('/admin/internaltag/index?catalog='+module,tenant=kwargs.get('tenant',100))
        csrf=re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',page)[1]
    return json.loads(request('/admin/internaltag/apply?catalog='+module,{'token':token,'confirm':'1','_csrf':csrf},expected,**kwargs))

for module in ['contacts','items']:
    path='/admin/internaltag/index?catalog='+module
    page=request(path)
    assert 'data-tag-integrity' in page and 'TAGINTEGRITY_' not in page
    csrf=re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',page)[1]
    request(path,expected=403,admin=False)
    request(path,expected=403,tenant=101)
    request('/admin/internaltag/index?catalog=shops',expected=404)
    page=request(path)
    csrf=re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',page)[1]
    empty=reference(module)
    before=snapshot()
    p=preview(module)
    assert snapshot()==before and p['preview']['summary']['cleanup_rows']==1
    assert not {'fingerprint','candidate_ids','missing'} & p['preview'].keys()
    for suffix in ['&where=1','&candidate_ids[]=1','&ids[]=1','&shopid=1','&clientid=200','&kinds=empty','&kinds[]=unknown']:
        request('/admin/internaltag/preview?catalog='+module+'&operation=cleanup&kinds[]=empty'+suffix,expected=400)
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'1'},403)
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'0','_csrf':csrf},400)
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'1','candidate_ids[]':empty,'_csrf':csrf},400)
    apply(module,p['token'],csrf,409,tenant=200)
    apply('items' if module=='contacts' else 'contacts',p['token'],csrf,409)
    apply(module,p['token'],csrf,403,admin=False)
    assert snapshot()==before
    sql(f'UPDATE tagentity SET deleted=1 WHERE id={empty}')
    replacement=reference(module)
    apply(module,p['token'],csrf,409)
    fresh=preview(module)
    result=apply(module,fresh['token'],csrf)
    assert result['ok'] and result['summary']['cleanup_rows']==1
    after=snapshot()
    assert apply(module,fresh['token'],csrf)==result and snapshot()==after
    assert sql(f'SELECT deleted FROM tagentity WHERE id={replacement}')=='1'
    # Both a missing reference at preview and a conflict added after preview block changes.
    bad=reference(module,999999)
    assert not preview(module,expected=409)['ok']
    sql(f'UPDATE tagentity SET deleted=1 WHERE id={bad}')
    empty=reference(module)
    p=preview(module)
    bad=reference(module,999999)
    before=snapshot()
    apply(module,p['token'],csrf,409)
    assert snapshot()==before
    sql(f'UPDATE tagentity SET deleted=1 WHERE id IN ({empty},{bad})')
print('PASS: cleanup HTTP ACL, owner/child isolation, CSRF, request injection, preview read-only, equal-count stale state, conflict, catalog/actor binding and saved receipts')

worker_env=dict(os.environ,DEWAWI_TAG_WORKER_TENANT='100')
def management(spec, hold=''):
    return ['php',str(root/'tests/tags/management-worker.php'),json.dumps(spec),hold]
def writer(mode,parent,tag,hold=''):
    return ['php',str(root/'tests/tags/worker.php'),mode,str(parent),str(tag),hold]
def run(command):
    return json.loads(subprocess.check_output(command,env=worker_env,text=True))
def race(name, first, second):
    a=subprocess.Popen(first,env=worker_env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    marker=work/('ready-'+name)
    for _ in range(250):
        if marker.exists(): break
        if a.poll() is not None: raise AssertionError((name,a.communicate()))
        time.sleep(.02)
    else: raise AssertionError('No lock marker: '+name)
    b=subprocess.Popen(second,env=worker_env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    time.sleep(.2)
    assert b.poll() is None,(name,'contender bypassed owner lock',b.communicate())
    (work/('release-'+name)).touch()
    results=[]
    for process in [a,b]:
        output,error=process.communicate(timeout=20)
        assert process.returncode==0,(name,output,error)
        results.append(json.loads(output))
    assert results[0]['ok'],(name,results)
    print('PASS: real cleanup owner-lock race',name,results[1]['ok'])
    return results
for offset, mode in enumerate(['assign','bulk','import','merge','delete']):
    parent=350100+offset
    # Clone a complete synthetic contact without assuming nullable/default schema columns.
    columns=sql('SHOW COLUMNS FROM contact').splitlines()
    names=[line.split('\t')[0] for line in columns]
    sql('INSERT INTO contact ('+','.join('`'+n+'`' for n in names)+') SELECT '+','.join(str(parent) if n=='id' else '`'+n+'`' for n in names)+' FROM contact WHERE id=350001')
    tag=run(management({'operation':'create','title':'Integrity race '+mode}))['result']['tagid']
    reference(tag=tag,parent=parent,ordering=2)
    keeper=reference(tag=tag,parent=parent,ordering=1)
    reference(parent=parent)
    name='integrity-'+mode
    cleanup={'operation':'cleanup','kinds':kinds}
    if mode=='merge':
        target=run(management({'operation':'create','title':'Integrity race target'}))['result']['tagid']
        second=management({'operation':'merge','ids':[tag],'targetid':target})
    else:
        second=writer(mode,parent,tag)
    results=race(name,management(cleanup,name),second)
    if mode=='merge':
        assert not results[1]['ok'] and results[1]['message']=='MESSAGES_TAG_PREVIEW_STALE'
        assert run(second)['ok']
        assert sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={target} AND entityid={parent} AND deleted=0')=='1'
    elif mode=='delete':
        assert results[1]['ok'] and sql(f'SELECT deleted FROM contact WHERE id={parent}')=='1'
        assert sql(f'SELECT COUNT(*) FROM tagentity WHERE entityid={parent} AND deleted=0')=='0'
    else:
        assert results[1]['ok'] and sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={tag} AND entityid={parent} AND deleted=0')=='1'
        assert sql(f'SELECT deleted FROM tagentity WHERE id={keeper}')=='0'
# Reverse order: an earlier preview must notice a committed assignment/deletion after waiting.
for offset,mode in enumerate(['assign','delete']):
    parent=350102 if mode=='assign' else 350101
    reference(parent=350002)
    tag=int(sql("SELECT id FROM tag WHERE clientid=100 AND title='Café' AND module='contacts' AND deleted=0 LIMIT 1"))
    saved=run(management({'operation':'cleanup','kinds':kinds,'preview_only':True}))['result']
    name='integrity-reverse-'+mode
    results=race(name,writer(mode,parent,tag,name),management({'preview':saved}))
    assert not results[1]['ok'] and results[1]['message']=='MESSAGES_TAG_PREVIEW_STALE',results
    assert run(management({'operation':'cleanup','kinds':kinds}))['ok']

subprocess.run(['php',str(root/'tests/tags/integrity-performance.php')],env=os.environ,check=True)

spec=importlib.util.spec_from_file_location('integrity_browser',root/'tests/site/accessibility-http.py')
base=importlib.util.module_from_spec(spec); spec.loader.exec_module(base)
driver=base.WebDriver()
try:
    driver.command('POST','/goog/cdp/execute',{'cmd':'Network.enable','params':{}})
    driver.command('POST','/goog/cdp/execute',{'cmd':'Network.setExtraHTTPHeaders','params':{'headers':{'X-Tag-Test-Admin':'1','X-Tag-Test-Tenant':'100'}}})
    driver.command('POST','/goog/cdp/execute',{'cmd':'Page.addScriptToEvaluateOnNewDocument','params':{'source':"window.integrityErrors=[];addEventListener('error',e=>integrityErrors.push(e.message));"}})
    def ready_preview():
        driver.wait("return !$('#internalTagDialog').data('dw-modal-pending') && !!$('#internalTagDialog').data('token')")
    for width in [1280,390]:
        driver.emulate_viewport(width,1000)
        for module in ['contacts','items']:
            parent_table='contact' if module=='contacts' else 'item'
            tag=int(sql(f"SELECT id FROM tag WHERE clientid=100 AND module='{module}' AND deleted=0 ORDER BY id LIMIT 1"))
            empty=reference(module)
            duplicate=reference(module,tag,350001,20)
            dead=reference(module,tag,350005)
            reference(module,0,350005)
            before=snapshot()
            driver.navigate(address+'/admin/internaltag/index?catalog='+module)
            driver.wait("return typeof modalWindow==='function' && !!document.querySelector('[data-tag-integrity]')")
            driver.click('[data-tag-integrity] summary')
            assert driver.execute("return Number(document.querySelector('[data-integrity-count=empty]').textContent)>=2")
            assert driver.execute("return document.documentElement.scrollWidth<=innerWidth"),'Integrity page overflows viewport'
            driver.click('[data-tag-admin-operation=cleanup]')
            driver.wait("return $('#internalTagDialog').is(':visible')")
            driver.click('[name=cleanup-kinds][value=duplicates]')
            driver.click('[name=cleanup-kinds][value=deleted_parents]')
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            assert driver.execute("return document.querySelector('[data-tag-admin-metric=cleanup_rows] dd').textContent.trim()==='2'")
            assert snapshot()==before,'Cleanup preview wrote in browser'
            driver.keys('escape')
            driver.wait("return !$('#internalTagDialog').is(':visible')")
            assert snapshot()==before,'Escape changed database'
            driver.click('[data-tag-admin-operation=cleanup]')
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            assert driver.execute("return document.querySelector('[data-tag-admin-metric=cleanup_rows] dd').textContent.trim()==='4'")
            assert driver.execute("return document.querySelector('[data-tag-admin-metric=overlap_rows] dd').textContent.trim()==='1'")
            driver.execute("document.querySelector('[name=cleanup-kinds]').click()")
            assert not driver.execute("return !!$('#internalTagDialog').data('token')"),'Category change kept stale confirmation'
            driver.click('[data-tag-admin-cancel]')
            driver.click('[data-tag-admin-operation=cleanup]')
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            # A same-count change while the dialog is open must display the server error.
            sql(f'UPDATE tagentity SET ordering=21 WHERE id={duplicate}')
            driver.click('[data-tag-admin-confirm]')
            driver.wait("return !$('#internalTagDialog').data('dw-modal-pending') && !!document.querySelector('[data-modal-messages]').textContent.trim()")
            assert driver.execute("return $('#internalTagDialog').is(':visible')")
            driver.keys('escape')
            driver.click('[data-tag-admin-operation=cleanup]')
            driver.execute("window.integrityAjax=$.ajax;$.ajax=function(){return $.Deferred().resolve({ok:true}).promise();}")
            driver.click('button[data-tag-admin-preview="1"]')
            driver.wait("return !!document.querySelector('[data-modal-messages]').textContent.trim()")
            assert not driver.execute("return !!$('#internalTagDialog').data('token')")
            driver.execute('$.ajax=window.integrityAjax')
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            image=driver.command('GET','/screenshot')
            Path(f'/tmp/dewawi-tag-integrity-{module}-{width}.png').write_bytes(base64.b64decode(image))
            driver.execute("var b=document.querySelector('[data-tag-admin-confirm]');b.click();b.click();")
            driver.wait("return !$('#internalTagDialog').is(':visible') && !!document.querySelector('[data-tag-integrity]')")
            assert sql(f'SELECT deleted FROM tagentity WHERE id IN ({empty},{duplicate},{dead}) ORDER BY id').splitlines()==['1','1','1']
            driver.click('[data-tag-integrity] summary')
            assert driver.execute("return ['empty','duplicates','deleted_parents'].every(k=>Number(document.querySelector('[data-integrity-count='+k+']').textContent)===0)")
            assert driver.execute('return window.integrityErrors')==[]
            assert driver.execute("return document.documentElement.scrollWidth<=innerWidth")
            if width==390:
                driver.click('[data-tag-integrity] [data-tag-admin-operation=rename]')
                driver.execute("var i=document.querySelector('#internalTagDialog [name=title]');i.value='Reviewed invalid name';i.dispatchEvent(new Event('input',{bubbles:true}));")
                driver.click('button[data-tag-admin-preview="1"]')
                ready_preview()
                driver.click('[data-tag-admin-confirm]')
                driver.wait("return !$('#internalTagDialog').is(':visible') && !!document.querySelector('[data-tag-integrity]')")
                assert driver.execute("return Number(document.querySelector('[data-integrity-count=invalid_names]').textContent)===0"),'Invalid-name diagnosis did not reuse rename'
            print('PASS: cleanup Chromium',module,width,'diagnosis, category selection, overlap, preview, Escape, stale/malformed errors and double confirmation')
finally:
    driver.close()
