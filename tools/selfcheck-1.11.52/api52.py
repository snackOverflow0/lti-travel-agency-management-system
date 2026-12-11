# LTI 1.11.52: a Cancelled Next Voyage Ideas email is not "sent"; picking itineraries schedules it again (test copy only).
import json, requests, copy, subprocess, time
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev))[:400] if ev!='' else ''))
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); BN='9999%04d'%(int(time.time())%10000); D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,'chloe+nv52@example.com'
sql("update trips set deleted_at=now() where name like '%Testrosa%' or name like '%Delarosa%' or name like '%Heart Of Normandy%'"); sql("delete from idempotency_keys")
j=s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'nv52-%s'%BN}).json(); tid=j['tripId']
nv=s.get(B+f'/trips/{tid}/next-voyage').json(); eid=nv['email']['id']
tpl=int(one("select id from content_templates where kind='itinerary' and status='active' order by id limit 1"))
# stop it the way Cancel / Stop automation does
r=s.post(B+f'/emails/{eid}/cancel',headers=H); st=one(f"select status from emails where id={eid}")
if st!='cancelled': sql(f"update emails set status='cancelled', error='Stopped: test' where id={eid}"); st=one(f"select status from emails where id={eid}")
check('Setup: the Next Voyage Ideas email is Cancelled (never sent)', st=='cancelled', {'cancel': r.status_code, 'status': st})
g=s.get(B+f'/trips/{tid}/next-voyage').json()
check('The trip still finds the cancelled email (banner can offer Pick itineraries)', g['email'] and g['email']['id']==eid and g['email']['status']=='cancelled', g['email'])
p=s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':tpl}]},headers=H)
row=sql(f"select status, scheduled_at, ifnull(error,''), body like '%§IDEAS§%' from emails where id={eid}")[0]
job=one(f"select count(*) from scheduled_jobs where dedupe_key='email:{eid}' and status='pending'")
check('Pick itineraries → Save and schedule works on a cancelled email (no "already been sent")', p.ok, p.json() if not p.ok else p.json()['email'])
check('It is scheduled again: Queued, with a send job, error cleared, ideas filled in', row[0]=='queued' and job=='1' and row[2]=='' and row[3]=='0', {'row':row,'jobs':job})
act=one(f"select count(*) from activity_events where entity_type='trip' and entity_id={tid} and summary like 'Next Voyage Ideas scheduled again%'") 
check('Trip activity says it was scheduled again', act=='1', act)
# a sent one is still refused
sql(f"update emails set status='accepted', sent_at=UTC_TIMESTAMP() where id={eid}")
p2=s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':tpl}]},headers=H)
check('A sent email is still refused with "already been sent"', p2.status_code==409 and 'already been sent' in p2.json().get('error',''), p2.json())
# cancelled on an archived trip: clear message, nothing queued
sql(f"update emails set status='cancelled', sent_at=NULL where id={eid}"); sql(f"update trips set archived_at=UTC_TIMESTAMP() where id={tid}")
p3=s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':tpl}]},headers=H)
check('Archived trip: refused with "Reopen the trip first", stays Cancelled', p3.status_code==409 and 'Reopen the trip' in p3.json().get('error','') and one(f"select status from emails where id={eid}")=='cancelled', p3.json())
sql(f"update trips set deleted_at=now() where id={tid}"); sql(f"update scheduled_jobs set status='cancelled' where dedupe_key='email:{eid}' and status='pending'")
print(f'\n{sum(R)}/{len(R)} passed')
