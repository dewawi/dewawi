"""HTTP, concurrency and browser checks against the disposable tag test services."""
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
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(path, data=None, expected=200, admin=True, headers=None):
    request_headers={'X-Requested-With':'XMLHttpRequest','X-Tag-Test-Admin':'1' if admin else '0'}
    request_headers.update(headers or {})
    body=None if data is None else (data if isinstance(data,bytes) else urllib.parse.urlencode(data,doseq=True).encode())
    try: response=opener.open(urllib.request.Request(address+path,data=body,headers=request_headers))
    except urllib.error.HTTPError as error: response=error
    text=response.read().decode()
    assert response.status==expected,(path,response.status,text[-2500:])
    return text
def preview(module,operation,ids=(),title='',target=0):
    return json.loads(request('/admin/internaltag/preview?'+urllib.parse.urlencode({'catalog':module,'operation':operation,'ids[]':list(ids),'title':title,'targetid':target},doseq=True)))
def apply(module,token,csrf):
    return json.loads(request('/admin/internaltag/apply?catalog='+module,{'token':token,'confirm':'1','_csrf':csrf}))

for module in ['contacts','items']:
    path='/admin/internaltag/index?catalog='+module
    request(path,expected=403,admin=False)
    request(path+'&tenant=2',expected=403)
    request('/admin/internaltag/index?catalog=shops',expected=404)
    page=request(path)
    assert 'data-tag-admin' in page and 'TAGADMIN_' not in page and 'name="dewawi-csrf-token"' in page
    csrf=re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',page)[1]
    assert 'data-tag-admin' not in request(path+'&guest=1'),'Guest reached catalog'
    page=request(path)
    csrf=re.search(r'name="dewawi-csrf-token" content="([a-f0-9]+)"',page)[1]
    request('/admin/internaltag/apply?catalog='+module,{'token':'bad','confirm':'1'},403)
    request('/admin/internaltag/apply?catalog='+module,expected=405)
    for action in ['add','edit','copy','delete','sort','export','select','search']:
        request('/admin/internaltag/'+action+'?catalog='+module,{'_csrf':csrf},404)
    request('/admin/internaltag/preview?catalog='+module+'&operation=create&title=Test&clientid=3',expected=400)
    request('/admin/internaltag/preview?catalog='+module+'&operation=delete&ids[]=0',expected=400)
    snapshot=sql('SELECT COUNT(*) FROM tag')
    p=preview(module,'create',title='HTTP management '+module)
    assert snapshot==sql('SELECT COUNT(*) FROM tag'),'Preview wrote a definition'
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'0','_csrf':csrf},400)
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'1','clientid':3,'_csrf':csrf},400)
    result=apply(module,p['token'],csrf)
    assert result['ok'] and result['tagid']>0
    assert apply(module,p['token'],csrf)==result,'Confirmed request repeat lacks saved receipt'
    tag_id=result['tagid']
    request('/admin/internaltag/apply?catalog='+module,{'token':'0'*48,'confirm':'1','_csrf':csrf},409)
    p=preview(module,'rename',[tag_id],title='HTTP renamed '+module)
    sql(f"UPDATE tag SET title='Concurrent change' WHERE id={tag_id}")
    request('/admin/internaltag/apply?catalog='+module,{'token':p['token'],'confirm':'1','_csrf':csrf},409)
    result=apply(module,preview(module,'rename',[tag_id],title='HTTP renamed '+module)['token'],csrf)
    assert result['tagid']==tag_id
    other='items' if module=='contacts' else 'contacts'
    request('/admin/internaltag/preview?catalog='+other+'&operation=delete&ids[]='+str(tag_id),expected=400)
    # Legacy inherited delete/copy and edit cannot change internal definitions.
    before=sql(f'SELECT title,deleted FROM tag WHERE id={tag_id}')
    for action in ['delete','copy','edit','sort']:
        text=request('/admin/tag/'+action+'/id/'+str(tag_id),{'ids[]':tag_id,'title':'Legacy forbidden','_csrf':csrf},200)
        assert action!='edit' or '"not_found"' in text,'Website tag editor opened an internal tag'
    assert sql(f'SELECT title,deleted FROM tag WHERE id={tag_id}')==before,'Legacy admin changed internal tag'
    for controller,status in [('tag',200),('internaltag',404)]:
        result=json.loads(request('/default/trash/add',json.dumps({'module':'admin','controller':controller,'id':[tag_id]}).encode(),status,headers={'Content-Type':'application/json','X-DEWAWI-CSRF':csrf}))
        assert not result['ok'] and sql(f'SELECT title,deleted FROM tag WHERE id={tag_id}')==before,'Trash compatibility bypassed preview'
    assert 'HTTP renamed '+module in request(path+'&q=HTTP+renamed&usage=unused&order=uses&sort=DESC')
print('PASS: internal admin HTTP ownership/ACL/CSRF, context, previews, replay, stale state and legacy write boundaries')

subprocess.run(['python3','-B',str(root/'tests/tags/management-races.py')],check=True)
subprocess.run(['php',str(root/'tests/tags/performance.php')],check=True)

spec=importlib.util.spec_from_file_location('tag_management_browser',root/'tests/site/accessibility-http.py')
base=importlib.util.module_from_spec(spec); spec.loader.exec_module(base)
driver=base.WebDriver()
try:
    driver.command('POST','/goog/cdp/execute',{'cmd':'Network.enable','params':{}})
    driver.command('POST','/goog/cdp/execute',{'cmd':'Network.setExtraHTTPHeaders','params':{'headers':{'X-Tag-Test-Admin':'1'}}})
    driver.command('POST','/goog/cdp/execute',{'cmd':'Page.addScriptToEvaluateOnNewDocument','params':{'source':"window.adminErrors=[];addEventListener('error',e=>adminErrors.push(e.message));"}})
    def ready_preview():
        driver.wait("return !$('#internalTagDialog').data('dw-modal-pending') && !!$('#internalTagDialog').data('token')")
        assert driver.execute("return document.querySelector('[data-tag-admin-impact]').textContent.length>20"),'Preview lacks operation notice'
    def confirm():
        driver.click('[data-tag-admin-confirm]')
        driver.wait("return !$('#internalTagDialog').is(':visible') && !!document.querySelector('[data-tag-admin]')")
    def row_action(operation,tag_id):
        driver.click('[data-tag-admin-operation="'+operation+'"][data-id="'+str(tag_id)+'"]')
        driver.click('button[data-tag-admin-preview="1"]')
        ready_preview()
    for width in [1280,390]:
        driver.emulate_viewport(width,1000)
        for module in ['contacts','items']:
            driver.navigate(address+'/admin/internaltag/index?catalog='+module)
            driver.wait("return typeof modalWindow==='function' && !!document.querySelector('[data-tag-admin]')")
            driver.click('[data-tag-admin-operation="create"]')
            driver.wait("return $('#internalTagDialog').is(':visible')")
            name='Browser admin '+module+' '+str(width)
            field='#internalTagDialog [name="title"]'
            driver.command('POST','/element/'+driver.element(field)+'/value',{'text':name})
            before=sql('SELECT COUNT(*) FROM tag')
            driver.keys('tab'); driver.keys('escape')
            assert sql('SELECT COUNT(*) FROM tag')==before,'Typing/blur/Escape wrote admin tag'
            driver.click('[data-tag-admin-operation="create"]')
            driver.command('POST','/element/'+driver.element(field)+'/value',{'text':name})
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            assert sql('SELECT COUNT(*) FROM tag')==before,'Admin preview wrote'
            driver.execute("var b=document.querySelector('[data-tag-admin-confirm]');b.click();b.click();")
            driver.wait("return !$('#internalTagDialog').is(':visible') && document.body.textContent.includes("+json.dumps(name)+")")
            tag_id=int(sql("SELECT id FROM tag WHERE title='"+name+"' AND deleted=0"))
            assert int(sql('SELECT COUNT(*) FROM tag'))==int(before)+1,'Double confirmation duplicated admin create'
            rename='[data-tag-admin-operation="rename"][data-id="'+str(tag_id)+'"]'
            driver.click(rename)
            assert driver.execute('return document.querySelector('+json.dumps(field)+').value')==name,'Rename did not load literal label'
            driver.execute('var i=document.querySelector('+json.dumps(field)+');i.value='+json.dumps(name+' renamed')+';i.dispatchEvent(new Event("input",{bubbles:true}));')
            driver.click('button[data-tag-admin-preview="1"]')
            ready_preview()
            driver.click('[data-tag-admin-confirm]')
            driver.wait("return !$('#internalTagDialog').is(':visible') && document.body.textContent.includes("+json.dumps(name+' renamed')+")")
            assert sql(f'SELECT title FROM tag WHERE id={tag_id}')==name+' renamed'
            # A malformed reply must leave the dialog open and report an error.
            driver.click(rename)
            driver.execute("window.realAdminAjax=$.ajax; $.ajax=function(o){return $.Deferred().resolve({ok:true}).promise();}")
            driver.click('button[data-tag-admin-preview="1"]')
            driver.wait("return !!document.querySelector('[data-modal-messages]').textContent.trim()")
            assert not driver.execute("return !!$('#internalTagDialog').data('token')"),'Malformed admin response offered confirmation'
            driver.execute('$.ajax=window.realAdminAjax')
            driver.keys('escape')
            parent='contact' if module=='contacts' else 'item'
            sources=[]
            for suffix,parents in [(' source A',[11]),(' source B',[11,12])]:
                title=name+suffix
                sql("INSERT INTO tag(title,module,controller,clientid) VALUES('"+title+"','"+module+"','"+parent+"',1)")
                source=int(sql("SELECT id FROM tag WHERE title='"+title+"' AND deleted=0")); sources.append(source)
                for entity_id in parents: sql(f"INSERT INTO tagentity(tagid,entityid,module,controller,clientid) VALUES({source},{entity_id},'{module}','{parent}',1)")
            driver.navigate(address+'/admin/internaltag/index?catalog='+module+'&q='+urllib.parse.quote(name))
            for source in sources: driver.click('input[data-select-id="'+str(source)+'"]')
            driver.click('[data-tag-admin-operation="merge"]')
            driver.execute("var s=document.querySelector('#internalTagDialog [name=targetid]');s.value="+json.dumps(str(tag_id))+";s.dispatchEvent(new Event('change',{bubbles:true}));")
            driver.click('button[data-tag-admin-preview="1"]'); ready_preview()
            assert driver.execute("return document.querySelector('[data-tag-admin-metric=new_target] dd').textContent")=='2'
            Path('/tmp/dewawi-tag-admin-preview-'+module+'-'+str(width)+'.png').write_bytes(base64.b64decode(driver.command('GET','/screenshot')))
            driver.execute("window.realAdminAjax=$.ajax;$.ajax=function(o){return $.Deferred().resolve({ok:true,operation:'merge',summary:{}}).promise();}")
            driver.click('[data-tag-admin-confirm]')
            driver.wait("return !!document.querySelector('[data-modal-messages]').textContent.trim()")
            assert driver.execute("return $('#internalTagDialog').is(':visible')"),'Malformed apply reply closed dialog'
            assert sql(f'SELECT deleted FROM tag WHERE id={sources[0]}')=='0','Malformed reply test wrote data'
            driver.execute('$.ajax=window.realAdminAjax'); confirm()
            assert driver.execute("return document.querySelector('[data-tag-admin-merged]').href.includes('tagid/"+str(tag_id)+"')"),'Merge lacks target link'
            assert sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={tag_id} AND deleted=0')=='2'
            row_action('clear',tag_id); confirm()
            assert sql(f'SELECT deleted FROM tag WHERE id={tag_id}')=='0' and sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={tag_id} AND deleted=0')=='0'
            row_action('delete',tag_id); confirm()
            assert sql(f'SELECT deleted FROM tag WHERE id={tag_id}')=='1'
            empty=[]
            for suffix in [' unused A',' unused B']:
                title=name+suffix
                sql("INSERT INTO tag(title,module,controller,clientid) VALUES('"+title+"','"+module+"','"+parent+"',1)")
                empty.append(int(sql("SELECT id FROM tag WHERE title='"+title+"' AND deleted=0")))
            driver.navigate(address+'/admin/internaltag/index?catalog='+module+'&usage=unused&q='+urllib.parse.quote(name))
            for source in empty: driver.click('input[data-select-id="'+str(source)+'"]')
            driver.click('[data-tag-admin-operation="deleteunused"]'); driver.click('button[data-tag-admin-preview="1"]'); ready_preview(); confirm()
            assert sql('SELECT COUNT(*) FROM tag WHERE id IN ('+','.join(map(str,empty))+') AND deleted=0')=='0'
            assert driver.execute('return document.documentElement.scrollWidth <= innerWidth+1'),'Admin page overflows'
            assert not driver.execute('return adminErrors'),'Admin browser error'
            Path('/tmp/dewawi-tag-admin-'+module+'-'+str(width)+'.png').write_bytes(base64.b64decode(driver.command('GET','/screenshot')))
            print('PASS: actual admin',module,'create/rename/multi-source merge/clear/delete/unused batch, preview/confirm/cancel, keyboard, malformed replies and layout at',width,'px')
finally:
    driver.close()
