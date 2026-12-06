"""Serialize administration against the actual Phase 2 worker/controller paths."""
from pathlib import Path
import json
import os
import subprocess
import time

root=Path(__file__).resolve().parents[2]
work=Path(os.environ['DEWAWI_TAG_TEST'])
assert str(work).startswith('/tmp/dewawi-tags-')
client=['mariadb','--no-defaults','--socket='+str(work/'mysql.sock'),'-uroot','-N','dewawi_tags']
def sql(query): return subprocess.check_output(client+['-e',query],text=True).strip()
def tag(name):
    sql("INSERT INTO tag(title,module,controller,clientid) VALUES('MG race "+name+"','contacts','contact',1)")
    return int(sql("SELECT id FROM tag WHERE title='MG race "+name+"' AND deleted=0"))
def assigned(tag_id,parent=13): sql(f"INSERT INTO tagentity(tagid,entityid,module,controller,clientid) VALUES({tag_id},{parent},'contacts','contact',1)")
def command(spec,hold=''):
    if isinstance(spec,dict): return ['php',str(root/'tests/tags/management-worker.php'),json.dumps(spec)]+([hold] if hold else [])
    return ['php',str(root/'tests/tags/worker.php'),*map(str,spec)]+([hold] if hold else [])
def race(name,first,second):
    marker='management-'+name
    a=subprocess.Popen(command(first,marker),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    b=None
    try:
        for _ in range(200):
            if (work/('ready-'+marker)).exists(): break
            if a.poll() is not None: raise RuntimeError(a.communicate())
            time.sleep(.02)
        else: raise RuntimeError('No owner lock marker: '+name)
        b=subprocess.Popen(command(second),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
        time.sleep(.2)
        assert b.poll() is None,(name,'contender did not wait',b.communicate())
        (work/('release-'+marker)).touch()
        results=[]
        for process in [a,b]:
            output,error=process.communicate(timeout=15)
            assert process.returncode==0,(name,output,error)
            results.append(json.loads(output))
        assert results[0]['ok'],(name,results)
        print('PASS: real MariaDB administration serialization',name)
        return results[1]
    finally:
        for process in [a,b]:
            if process and process.poll() is None: process.terminate(); process.wait(timeout=10)

source=tag('rename-create')
r=race('rename-create',{'operation':'rename','ids':[source],'title':'MG race renamed'},('create',14,'MG race renamed'))
assert r['ok'] and int(r['result']['tagid'])==source,r
for name,second in [('merge-assign',('assign',14,0)),('merge-bulk',('bulk',14,0)),('merge-parentdelete',('delete',10006,0))]:
    source=tag(name); target=tag(name+' target'); assigned(source,10006 if name=='merge-parentdelete' else 13)
    second=(*second[:2],target if name=='merge-bulk' else source)
    r=race(name,{'operation':'merge','ids':[source],'targetid':target},second)
    assert r['ok']==(name!='merge-assign'),r
    assert sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={source} AND deleted=0')=='0'
source=tag('clear-import'); assigned(source)
assert race('clear-import',{'operation':'clear','ids':[source]},('import',20,source))['ok']
assert sql(f'SELECT COUNT(*) FROM tagentity WHERE tagid={source} AND deleted=0')=='1'
source=tag('delete-assign'); assigned(source)
assert not race('delete-assign',{'operation':'delete','ids':[source]},('assign',14,source))['ok']
source=tag('admin-admin')
r=race('admin-admin',{'operation':'rename','ids':[source],'title':'MG race admin one'},{'operation':'rename','ids':[source],'title':'MG race admin two'})
assert not r['ok'] and r['message']=='MESSAGES_TAG_PREVIEW_STALE',r
source=tag('assign-merge'); target=tag('assign-merge target'); assigned(source)
r=race('assign-merge',('assign',14,source),{'operation':'merge','ids':[source],'targetid':target})
assert not r['ok'] and r['message']=='MESSAGES_TAG_PREVIEW_STALE',r
print('PASS: eight admin races, stale preview after an uncommitted assignment and preserved source/target invariants')
