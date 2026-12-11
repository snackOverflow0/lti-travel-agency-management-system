# LTI 1.11.59 server checks on the LOCAL TEST COPY (MySQL + php -S on :8099). Never run against the live site.
# python3 tools/selfcheck-1.11.59/server.py   (DB user lti/lti, owner@test.local / TestPassword123!)
import json, requests, subprocess, time, re, threading, sys
B='http://127.0.0.1:8099/api'
def login():
    s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); s.headers['X-CSRF-Token']=s.get(B+'/auth/me').json()['csrf']; return s
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev, default=str))[:400] if ev!='' else ''))
s=login()
# ---------- A. second commission invoice (TEST booking, test copy) ----------
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Commission L59%'")
sup=one("select id from suppliers where name='TEST Micato Safaris'") or s.post(B+'/suppliers',json={'name':'TEST Micato Safaris','category':'cruise'}).json()['supplier']['id']
t=s.post(B+'/trips',json={'name':'TEST Commission L59','status':'Planning','startDate':'2028-05-01','endDate':'2028-05-10'}).json()['trip']
bk=s.post(B+'/bookings',json={'tripId':t['id'],'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-COM-L59','startDate':'2028-05-01','endDate':'2028-05-10','amount':'4000.00','commissionRate':'10','status':'confirmed'}).json()['booking']; bid=bk['id']
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check (TEST)'}}); s.put(B+'/invoicing/commission-invoicing',json={'enabled':True})
r1=s.post(B+'/commission-invoices',json={'bookingId':bid,'amount':'400.00'})
check('A1. First commission invoice for the full $400 owed is issued', r1.ok and r1.json()['invoice']['status']=='issued', r1.text[:200])
msg=lambda r: json.dumps(r.json())
for label,body in [('issued',{'bookingId':bid,'amount':'400.00'}),('draft',{'bookingId':bid,'amount':'400.00','issue':False}),('no amount',{'bookingId':bid})]:
    r=s.post(B+'/commission-invoices',json=body)
    check(f'A2. Second one ({label}) is refused: "Nothing is owed" / "Only $X is still owed"', r.status_code==422 and ('Nothing is owed' in msg(r) or 'still owed' in msg(r)), r.text[:200])
# void the first, then send two at the same moment: only one may pass
iid=r1.json()['invoice']['id']; s.post(B+f'/invoices/{iid}/void',json={'reason':'TEST'})
res=[]; 
def go(): ss=login(); res.append(ss.post(B+'/commission-invoices',json={'bookingId':bid,'amount':'400.00','issue':False}))
th=[threading.Thread(target=go) for _ in range(2)]; [x.start() for x in th]; [x.join() for x in th]
codes=sorted(r.status_code for r in res)
check('A3. Two requests for the full amount at the same moment: one is saved, the other refused', codes==[200,422] or codes==[201,422], [(r.status_code, r.text[:120]) for r in res])
n=one(f"select count(*) from invoices where booking_id={bid} and kind='commission' and status<>'void'")
check('A3. Only one open commission invoice on the booking', n=='1', n)
# ---------- B. template Delete ----------
used=sql("select t.id, t.name from email_templates t where t.status='active' and exists (select 1 from workflows w where w.status='active' and w.actions_json like concat('%\"templateId\":', t.id, '}%')) limit 1")
if not used:  # make one: an active TEST automation that sends a TEST template
    tp=s.post(B+'/email-templates',json={'name':'TEST L59 used','category':'Test','subject':'TEST subject','body':'Hello {{contact.first_name}}'}).json()['template']['id']
    sql(f"insert into workflows (name, status, trigger_type, trigger_config_json, conditions_json, actions_json, delay_minutes, version, created_at, updated_at, activated_at) values ('TEST L59 automation','active','trip.created','{{}}','[]','[{{\"type\":\"queue_email\",\"params\":{{\"templateId\":{tp}}}}}]',0,1,now(),now(),now())")
    used=[[str(tp),'TEST L59 used']]
uid=int(used[0][0]); r=s.delete(B+f'/email-templates/{uid}')
check('B1. Deleting a template sent by an active automation is refused with the reason', r.status_code==409 and 'automation' in r.text.lower(), r.text[:200])
check('B1. …and the template is still there', one(f"select count(*) from email_templates where id={uid}")=='1')
setid=one("select id from email_templates where source_key like 'tern:email:%' limit 1")
if setid:
    r=s.delete(B+f'/email-templates/{setid}'); check('B2. Deleting a template of an email set (Rivers / Oceans / Expeditions) is refused', r.status_code==409 and ('email set' in r.text or 'automation' in r.text.lower()), r.text[:200])
    check('B2. …and it is still there', one(f"select count(*) from email_templates where id={setid}")=='1')
tp=s.post(B+'/email-templates',json={'name':'TEST L59 unused','category':'Test','subject':'TEST subject','body':'Hello {{contact.first_name}}'}).json()['template']['id']
r=s.delete(B+f'/email-templates/{tp}')
check('B3. Deleting an unused TEST template works', r.ok and one(f"select count(*) from email_templates where id={tp}")=='0', r.text[:200])
# ---------- C. a Micato tour trip with RIVERS scheduled: no cruise word in any email (subject or body) ----------
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Micato C59%'")
cid=one("select id from contacts where email='chloe+t59@example.com' and deleted_at is null order by id desc limit 1") or s.post(B+'/contacts',json={'firstName':'Test','lastName':'Micato C59','email':'chloe+t59@example.com'}).json()['contact']['id']
t2=s.post(B+'/trips',json={'name':'TEST Micato C59 Kenya','primaryContactId':int(cid),'status':'Planning','tags':['RIVERS'],'startDate':'2028-06-10','endDate':'2028-06-20'}).json()['trip']
s.post(B+'/bookings',json={'tripId':t2['id'],'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-MIC-C59','startDate':'2028-06-10','endDate':'2028-06-20','amount':'4000.00','commissionRate':'10','status':'confirmed','finalPaymentDate':'2028-03-10'})
s.post(B+f"/trips/{t2['id']}/automation/schedule",json={})
rows=[(e['subject'], e['body']) for e in (s.get(B+f"/emails/{m['id']}").json()['email'] for m in s.get(B+f"/trips/{t2['id']}/automation").json()['emails'] if not m['subject'].startswith('New task'))]
W=re.compile(r'\b(aboard|onboard|ashore|port|ports|embark|disembark|sailing|sail|staterooms?|cabins?|ships?|voyages?|cruises?)\b', re.I)
hits=[(sj[:60], W.findall(re.sub(r'https?://\S+','',sj+' '+bd))) for sj,bd in rows if W.search(re.sub(r'https?://\S+','',sj+' '+bd))]
check('C1. TEST Micato tour trip, RIVERS: %d emails, no cruise word in any subject or body' % len(rows), len(rows)>=15 and not hits, hits[:5])
tw=[bd for sj,bd in rows if sj.startswith('Two Weeks Out')]
check('C2. "Two Weeks Out" says "…currency and tipping guide for your destinations"', tw and 'currency and tipping guide for your destinations' in tw[0], (tw or [''])[0][-400:])
s.post(B+f"/trips/{t2['id']}/automation/stop",json={}); sql(f"update trips set deleted_at=now() where id={t2['id']}")
# ---------- D. Remove test data: "Possible test data" (listed, never ticked for you) ----------
# test copy setup like the live records: contact "2Test Smith"; trip "Grand European Tour - Viking River" with cancelled booking 1234567890 ($1,000,000)
two=one("select id from contacts where first_name='2Test' and last_name='Smith' and deleted_at is null") or s.post(B+'/contacts',json={'firstName':'2Test','lastName':'Smith','email':'andy+t59@example.com'}).json()['contact']['id']
for nm in [('Michael','Testa'),('Testimonials','2027')]:
    if not one(f"select id from contacts where first_name='{nm[0]}' and last_name='{nm[1]}' and deleted_at is null"): s.post(B+'/contacts',json={'firstName':nm[0],'lastName':nm[1]})
gt=one("select t.id from trips t join bookings b on b.trip_id=t.id where b.confirmation_number='1234567890' and t.deleted_at is null limit 1")
was=sql(f"select id, status from bookings where trip_id={gt}") if gt else []
if gt: sql(f"update bookings set status='cancelled' where trip_id={gt}")
L=s.get(B+'/admin/test-data').json()
pc=[x for x in L['contacts'] if x.get('possible')]; pt=[x for x in L['trips'] if x.get('possible')]; pbk=[x for x in L['bookings'] if x.get('possible')]
check('D1. "2Test Smith" is listed under Possible test data, not ticked', any(x['name']=='2Test Smith' and not x['suggested'] for x in pc), pc[:4])
check('D2. The trip whose only booking is the cancelled 1234567890 / $1,000,000 is listed, not ticked', gt and any(x['id']==int(gt) and not x['suggested'] for x in pt), pt[:3])
check('D3. That booking is listed, not ticked', any(x['number']=='1234567890' and not x['suggested'] for x in pbk), pbk[:3])
allc=L['contacts']; tick=lambda n: [x for x in allc if x['name']==n and x['suggested']]
check('D4. "Michael Testa" and "Testimonials 2027" are never ticked', not tick('Michael Testa') and not tick('Testimonials 2027'), [x for x in allc if x['name'] in ('Michael Testa','Testimonials 2027')])
check('D5. Nothing auto-ticked changed: possible items are all unticked', all(not x['suggested'] for k in ('trips','bookings','contacts') for x in L[k] if x.get('possible')))
for b0,st0 in was: sql(f"update bookings set status='{st0}' where id={b0}")
# clean up
sql("delete from workflows where name='TEST L59 automation'"); sql("update email_templates set status='archived' where name like 'TEST L59%'")
sql(f"update trips set deleted_at=now() where id={t['id']}")
print(f'\n{sum(R)}/{len(R)} passed')
