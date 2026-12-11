# LTI 1.11.60 server checks on the LOCAL TEST COPY only (MySQL + php -S on :8099). TEST data, no email is sent (no mail transport).
import json, requests, subprocess, time, re, sys
B='http://127.0.0.1:8099/api'
def login():
    s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); s.headers['X-CSRF-Token']=s.get(B+'/auth/me').json()['csrf']; return s
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev, default=str))[:400] if ev!='' else ''))
s=login()
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Paid L60%'")
sup=one("select id from suppliers where name='TEST Micato Safaris'") or s.post(B+'/suppliers',json={'name':'TEST Micato Safaris','category':'cruise'}).json()['supplier']['id']
cid=one("select id from contacts where email='chloe+t60@example.com' and deleted_at is null order by id desc limit 1") or s.post(B+'/contacts',json={'firstName':'Test','lastName':'Paid L60','email':'chloe+t60@example.com'}).json()['contact']['id']
t=s.post(B+'/trips',json={'name':'TEST Paid L60 Kenya','primaryContactId':int(cid),'status':'Planning','tags':['RIVERS'],'startDate':'2028-06-10','endDate':'2028-06-20'}).json()['trip']; tid=t['id']
bk=s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-PAID-L60','startDate':'2028-06-10','endDate':'2028-06-20','amount':'4000.00','commissionRate':'10','status':'confirmed','finalPaymentDate':'2028-03-10'}).json()['booking']; bid=bk['id']
s.post(B+f'/trips/{tid}/automation/schedule',json={})
auto=lambda: s.get(B+f'/trips/{tid}/automation').json()
fp=lambda a: [m for m in a['emails'] if re.search('final payment', m['subject'], re.I)]
ins=lambda a: [m for m in a['emails'] if re.search('insurance|travel protection', m['subject'], re.I)]
a=auto(); check('Setup: final payment and insurance reminders are scheduled', len([m for m in fp(a) if m['status']=='queued'])>=2 and len([m for m in ins(a) if m['status']=='queued'])>=2, [(m['subject'][:40],m['status']) for m in fp(a)+ins(a)])
# 1. balance to $0 (client invoice + payment) -> final payment reminders Skipped, with the reason; tasks closed
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check (TEST)'}})
iid=s.post(B+'/invoices',json={'tripId':tid,'contactId':int(cid),'bookingId':bid,'currency':'USD','dueDate':'2027-12-15','lines':[{'description':'TEST full payment','quantity':'1','unitPrice':'4000.00'}]}).json()['invoice']['id']
s.post(B+f'/invoices/{iid}/issue',json={'dueDate':'2027-12-15'})
p=s.post(B+'/payments',json={'invoiceId':iid,'amount':'4000.00','method':'check','reference':'TEST L60'},headers={'Idempotency-Key':'l60-%d'%time.time()})
bal=s.get(B+f'/bookings/{bid}').json()['booking']['balanceDue']; a=auto()
check('1. Payment brings the balance to $0', p.ok and bal==0, {'pay':p.status_code,'balanceDue':bal})
check('1. Every final payment reminder is now Skipped ("Paid in full"), none still scheduled', fp(a) and all(m['status']=='cancelled' and (m.get('error') or '').startswith('Skipped: Paid in full') for m in fp(a)), [(m['subject'][:40],m['status'],m.get('error')) for m in fp(a)])
check('1. Insurance reminders untouched (TripMate not bought)', all(m['status']=='queued' for m in ins(a)), [(m['subject'][:30],m['status']) for m in ins(a)])
check('1. No "Review and send" / step tasks left open for the skipped reminders', one(f"select count(*) from tasks where trip_id={tid} and completed_at is null and status not in ('completed','archived') and lower(title) like '%final payment%'")=='0')
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); a=auto()
check('1. "Schedule again" does not bring them back while the balance is $0', all(m['status']=='cancelled' for m in fp(a)), r.json().get('result'))
# 2. payment reversed -> reminders come back
pid=p.json()['payment']['id']; rv=s.post(B+f'/payments/{pid}/reverse',json={'reason':'TEST'}); a=auto()
check('2. Payment reversed: the final payment reminders are scheduled again', rv.ok and fp(a) and all(m['status']=='queued' for m in fp(a)), [(m['subject'][:40],m['status']) for m in fp(a)])
# 3. TripMate bought (Edit booking) -> insurance reminders Skipped; "Schedule again" keeps them skipped
x=s.get(B+f'/bookings/{bid}').json()['booking']; ex=x.get('extras') or {}; ex['tripMate']='bought'
u=s.put(B+f'/bookings/{bid}',json={'extras':ex,'version':x['version']}); a=auto()
check('3. TripMate bought: every insurance reminder is Skipped with the reason', u.ok and ins(a) and all(m['status']=='cancelled' and 'travel protection was bought' in (m.get('error') or '').lower() for m in ins(a)), [(m['subject'][:40],m['status'],m.get('error')) for m in ins(a)])
s.post(B+f'/trips/{tid}/automation/schedule',json={}); a=auto()
check('3. "Schedule again" keeps them skipped', all(m['status']=='cancelled' for m in ins(a)))
# 4. Edit a scheduled email before it is sent
q=[m for m in a['emails'] if m['status']=='queued' and not m['subject'].startswith('New task')][0]
e0=s.get(B+f"/emails/{q['id']}").json()['email']
r=s.put(B+f"/emails/{q['id']}",json={'subject':e0['subject']+' - TEST edit','body':'Dear Test,\n\nTEST edited text before sending.\n\nSincerely,','version':e0['version']})
e1=s.get(B+f"/emails/{q['id']}").json()['email']; job=one(f"select count(*) from scheduled_jobs where dedupe_key='email:{q['id']}' and status='pending'")
check('4. A scheduled email can be edited: saved, still Scheduled for the same date, send job kept', r.ok and e1['status']=='queued' and 'TEST edited text' in e1['body'] and e1['subject'].endswith('- TEST edit') and job=='1', {'status':e1['status'],'job':job,'resp':r.text[:150]})
s.post(B+f'/trips/{tid}/automation/schedule',json={}); e2=s.get(B+f"/emails/{q['id']}").json()['email']
check('4. The automation keeps the edited text (Schedule again does not overwrite it)', 'TEST edited text' in e2['body'], e2['body'][:120])
r=s.put(B+f"/emails/{q['id']}",json={'subject':e1['subject'],'body':'Dear (First Name), see you on (Ship).','version':e2['version']})
check('4. An edit that leaves a blank or a field the trip has no value for is refused, naming it', r.status_code==422 and ('(Ship)' in r.text or 'Ship' in r.text), r.text[:200])
sql(f"update emails set status='accepted' where id={q['id']}"); r=s.put(B+f"/emails/{q['id']}",json={'subject':'x','body':'y'})
check('4. An email already sent can no longer be edited', r.status_code==409, r.text[:150])
s.post(B+f'/trips/{tid}/automation/stop',json={}); sql(f"update scheduled_jobs j join emails e on j.dedupe_key=concat('email:',e.id) set j.status='cancelled' where e.trip_id={tid} and j.status='pending'"); sql(f"update trips set deleted_at=now() where id={tid}")
print(f'\n{sum(R)}/{len(R)} passed')
