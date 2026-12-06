"""Exercise the actual DEEC contact/item forms with real Chromium input."""
from pathlib import Path
import importlib.util
import json
import sys
import time
import urllib.request
import base64

root=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('tag_browser_base',root/'tests/site/accessibility-http.py')
base=importlib.util.module_from_spec(spec)
spec.loader.exec_module(base)
address=sys.argv[1]
driver=base.WebDriver()
try:
    def counts(): return json.loads(urllib.request.urlopen(address+'/counts').read())
    def text(selector,value):
        driver.click(selector)
        driver.command('POST','/element/'+driver.element(selector)+'/value',{'text':value})
    def results(selector):
        driver.wait("var p=$('[data-tag-picker]'), r=p.data('tag-search-request'); return !p.data('tag-timer') && (!r || r.readyState===4) && !!document.querySelector("+json.dumps(selector)+")",timeout=8)
    for width in [1280,390]:
        driver.emulate_viewport(width)
        for module in ['contacts','items']:
            driver.navigate(address+'/form/'+module)
            driver.wait("return typeof Dewawi === 'object' && document.querySelector('[data-tag-search]')")
            driver.execute("window.tagResponses=[]; $(document).on('ajaxComplete.tagProbe',function(e,x,o){window.tagResponses.push({url:o.url,status:x.status,body:x.responseText});});")
            before=counts()
            name='Browser '+module+' '+str(width)
            text('[data-tag-search]',name)
            results('[data-tag-create]')
            assert counts()==before,'Typing wrote data'
            driver.keys('tab')
            assert counts()==before,'Blur wrote data'
            driver.click('[data-tag-search]')
            driver.keys('enter')
            assert counts()==before and '/form/' in driver.execute('return location.pathname'),'Unselected Enter submitted form'
            driver.keys('escape')
            assert driver.execute("return document.querySelector('[data-tag-search]').value === ''")
            assert counts()==before,'Escape wrote data'
            text('[data-tag-search]',name)
            results('[data-tag-create]')
            driver.click('[data-tag-cancel]')
            assert counts()==before,'Cancel wrote data'
            text('[data-tag-search]',name)
            results('[data-tag-create]')
            # Editing the query invalidates a previous keyboard selection immediately.
            assert driver.execute("var i=document.querySelector('[data-tag-search]'); i.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true})); var selected=i.hasAttribute('aria-activedescendant'); i.value+=' changed'; i.dispatchEvent(new Event('input',{bubbles:true})); i.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true})); return selected && !i.hasAttribute('aria-activedescendant') && !$('[data-tag-picker]').data('tag-writing');"),'Changed query executed a stale selected action'
            driver.keys('escape')
            assert counts()==before,'Changed query created a stale tag'
            text('[data-tag-search]',name)
            results('[data-tag-create]')
            # Only deliberate keyboard selection may make Enter create a definition.
            driver.command('POST','/actions',{'actions':[{'type':'key','id':'keyboard','actions':[{'type':'keyDown','value':'\ue015'},{'type':'keyUp','value':'\ue015'}]}]})
            driver.command('DELETE','/actions')
            driver.keys('enter')
            try:
                driver.wait("return Array.from(document.querySelectorAll('[data-tag-assigned] [data-tag-id]')).some(x=>x.textContent.includes("+json.dumps(name)+"))")
            except Exception:
                print('TAG UI STATE:',driver.execute("return {picker:document.querySelector('[data-tag-picker]').outerHTML,focus:document.activeElement.outerHTML,responses:window.tagResponses}"))
                raise
            after=counts()
            assert after['tags']==before['tags']+1 and after['assignments']==before['assignments']+1 and after['zero']==before['zero']
            chip=driver.execute("return Array.from(document.querySelectorAll('[data-tag-id]')).find(x=>x.textContent.includes("+json.dumps(name)+")).getAttribute('data-tag-id')")
            driver.click('[data-tag-id="'+chip+'"] [data-tag-remove]')
            try:
                driver.wait("return !document.querySelector('[data-tag-id=\""+chip+"\"]')")
            except Exception:
                print('TAG REMOVE STATE:',driver.execute("return {status:document.querySelector('[data-tag-status]').textContent,responses:window.tagResponses}"))
                raise
            assert counts()['tags']==after['tags'],'Remove deleted definition'
            text('[data-tag-search]',name)
            results('[data-tag-select="'+chip+'"]')
            assert not driver.execute("return !!document.querySelector('[data-tag-create]')"),'Existing name offered create'
            driver.click('[data-tag-select="'+chip+'"]')
            driver.wait("return !!document.querySelector('[data-tag-id=\""+chip+"\"]')")
            assert counts()['tags']==after['tags'],'Selection created definition'

            before_double=counts()
            double_name=name+' double'
            text('[data-tag-search]',double_name)
            results('[data-tag-create]')
            driver.execute("var b=document.querySelector('[data-tag-create]'); b.click(); b.click();")
            driver.wait("return Array.from(document.querySelectorAll('[data-tag-id]')).some(x=>x.textContent.includes("+json.dumps(double_name)+"))")
            assert counts()['tags']==before_double['tags']+1 and counts()['assignments']==before_double['assignments']+1,'Double confirmation duplicated writes'
            # A malformed success must not create a chip or announce success.
            driver.execute("window.realTagAjax=$.ajax; $.ajax=function(o){if(o.url.indexOf('/tag/add')>=0)return $.Deferred().resolve({ok:true}).promise();return window.realTagAjax.apply(this,arguments);}")
            text('[data-tag-search]',name+' failure')
            results('[data-tag-create]')
            driver.click('[data-tag-create]')
            driver.wait("return document.querySelector('[data-tag-status]').textContent.length>0")
            assert not driver.execute("return Array.from(document.querySelectorAll('[data-tag-id]')).some(x=>x.textContent.includes('failure'))")
            driver.execute('$.ajax=window.realTagAjax')
            driver.click('[data-tag-cancel]')
            assert not driver.execute("return document.querySelector('[data-tag-search]').hasAttribute('data-autosave-unsaved')"),'Tag input entered autosave'
            assert driver.execute('return document.documentElement.scrollWidth <= innerWidth+1'),'Responsive form overflow'

            driver.click('[data-tag-filter] summary')
            text('[data-tag-filter-search]',name)
            assert driver.execute("return Array.from(document.querySelectorAll('[data-tag-filter] li:not([hidden])')).every(x=>x.textContent.includes("+json.dumps(name)+"))"),'Sidebar search did not filter'
            text('[data-tag-search]',name)
            results('[data-tag-results] button')
            Path('/tmp/dewawi-tags-preview-'+module+'-'+str(width)+'.png').write_bytes(base64.b64decode(driver.command('GET','/screenshot')))
            driver.navigate(address+'/form/'+module+'?readonly=1')
            assert not driver.execute("return !!document.querySelector('[data-tag-search], [data-tag-remove]')"),'Readonly writes exposed'
            print('PASS: Chromium actual',module,'form, typing/blur/Enter/Escape/cancel, explicit create/select/remove, malformed response, readonly at',width,'px')

        driver.navigate(address+'/contacts/contact/index')
        driver.wait("return document.querySelector('[data-action=tags]') && typeof DewawiToolbar !== 'undefined'")
        driver.execute("window.confirm=function(){return true;};")
        for operation in ['remove','add']:
            driver.execute("document.querySelectorAll('input.check-id, input.position-check').forEach(x=>x.checked=false);")
            driver.click('input.check-id[value="11"]')
            driver.click('input.check-id[value="12"]')
            driver.click('[data-action="tags"]')
            driver.wait("return $('#contactTags').is(':visible')")
            driver.execute("var s=document.querySelector('[name=bulk-tagid]'); s.value=Array.from(s.options).find(x=>x.text==='HTTP contacts').value;")
            driver.click('[data-contact-tag-operation="'+operation+'"]')
            driver.wait("return !$('#contactTags').is(':visible') && document.querySelector('#messages').textContent.includes('2')")
        print('PASS: Chromium existing bulk dialog add/remove, selection and AJAX refresh at',width,'px')
finally:
    driver.close()
