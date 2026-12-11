# 1.11.53 Next Voyage: picked ideas in the body everywhere (test copy only, no client email)
import json, requests, copy, subprocess, time
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev))[:300] if ev!='' else ''))
LBL='[Next Voyage Ideas: your advisor'; TOK='§IDEAS§'
bad=lambda b: (LBL in b) or (TOK in b)
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); BN='9999%04d'%(int(time.time())%10000); D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,'chloe+nv53@example.com'
sql("update trips set deleted_at=now() where name like '%Testrosa%' or name like '%Delarosa%' or name like '%Heart Of Normandy%'"); sql("delete from idempotency_keys")
j=s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'nv53-%s'%BN}).json(); tid=j['tripId']
nv=s.get(B+f'/trips/{tid}/next-voyage').json(); eid=nv['email']['id']
t1,t2=[int(x[0]) for x in sql("select id from content_templates where kind='itinerary' and status='active' order by id limit 2")]
n1=one(f"select title from content_templates where id={t1}"); n2=one(f"select title from content_templates where id={t2}")
p=s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':t1,'dates':'May 2028'}]},headers=H); check('Save and schedule OK', p.ok, p.text[:200])
db=one(f"select body from emails where id={eid}")
check('Stored body has the idea (name, dates, photo/link), no placeholder', not bad(db) and n1[:20] in db and 'May 2028' in db, db[:200])
g=s.get(B+f'/emails/{eid}').json()['email']
check('Email dialog / preview shows the idea, no placeholder', not bad(g['body']) and n1[:20] in g['body'], g['body'][:200])
d=s.post(B+f'/emails/{eid}/duplicate',headers=H).json()['email']; dbody=one(f"select body from emails where id={d['id']}")
check('Resend copy carries the idea, no placeholder', not bad(dbody) and n1[:20] in dbody, dbody[:200])
q=s.post(B+f"/emails/{d['id']}/queue",headers=H)
check('Queue for sending the Resend copy works (no "Replace the Next Voyage Ideas")', q.ok, q.text[:250])
sql(f"update scheduled_jobs set status='cancelled' where dedupe_key='email:{d['id']}' and status='pending'"); sql(f"update emails set status='cancelled' where id={d['id']}")
p2=s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':t2}]},headers=H); db2=one(f"select body from emails where id={eid}"); g2=s.get(B+f'/emails/{eid}').json()['email']['body']
check('Changing the picks rewrites the body (new idea in, old idea out) in DB and dialog', p2.ok and n2[:20] in db2 and n1[:20] not in db2 and n2[:20] in g2 and n1[:20] not in g2, {'db':db2[:150]})
# copy made before the fix (still has the token) gets filled on save/queue
cid=int(sql(f"insert into emails (direction,status,to_addr,subject,body,trip_id,created_by,created_at,updated_at,version) values ('outbound','draft','chloe+nv53@example.com','Next Voyage Ideas (old copy)','Hi\\n\\n§IDEAS§\\n\\nBye',{tid},1,now(),now(),1); select last_insert_id()")[0][0]) if False else None
sql(f"insert into emails (direction,status,to_addr,subject,body,trip_id,created_by,created_at,updated_at,version) values ('outbound','draft','chloe+nv53@example.com','Next Voyage Ideas (old copy)','Hi §IDEAS§ Bye',{tid},1,now(),now(),1)")
oc=int(one(f"select max(id) from emails where trip_id={tid} and subject like '%(old copy)%'"))
q2=s.post(B+f'/emails/{oc}/queue',headers=H); ob=one(f"select body from emails where id={oc}")
check('An older Resend copy with the placeholder is filled when queued', q2.ok and not bad(ob) and n2[:20] in ob, q2.text[:200])
sql(f"update scheduled_jobs set status='cancelled' where dedupe_key='email:{oc}' and status='pending'"); sql(f"update emails set status='cancelled' where id={oc}")
# picks saved before 1.11.53 (no saved blocks) are rebuilt
k=f'nextvoyage:t{tid}'; st=json.loads(one(f"select setting_value from app_settings where setting_key='{k}'")); st.pop('blocks',None)
sql("update app_settings set setting_value='%s' where setting_key='%s'"%(json.dumps(st).replace("'","''").replace('\\','\\\\'),k))
g3=s.get(B+f'/emails/{eid}').json()['email']['body']
check('Picks saved before this release still fill the email (rebuilt from the Library)', not bad(g3) and n2[:20] in g3, g3[:150])
sql(f"update scheduled_jobs set status='cancelled' where dedupe_key='email:{eid}' and status='pending'"); sql(f"update trips set deleted_at=now() where id={tid}")
print(f'\n{sum(R)}/{len(R)} passed')
