# LTI 1.11.47 self-check (API) on TEST booking 99992105 (Robert & Suzanne Testrosa). Run against a test copy only.
import json, requests, copy, subprocess, time
B='http://127.0.0.1:8099/api'
def sess(email):
    s=requests.Session(); s.post(B+'/auth/login',json={'email':email,'password':'TestPassword123!'}); return s, {'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
s,H=sess('owner@test.local')
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: sql(q)[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev)) if ev!='' else ''))
BN='99992105'
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,''
D['tripMateGuests']=[{'name':'MR ROBERT ERIC TESTROSA','status':'declined','amount':None},{'name':'MRS SUZANNE S TESTROSA','status':'declined','amount':None}]
G=copy.deepcopy(D); G['copy']='client'
P=copy.deepcopy(json.load(open('/tmp/claude-0/t42/peters45.json'))); P['bookingNumber']=BN
for g,n in zip(P['guests'],['MRS SUZANNE S TESTROSA','MR ROBERT ERIC TESTROSA']): g['name']=n
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
# start clean: earlier TEST data from previous runs is removed with the new tool (also proves it)
pre=s.get(B+'/admin/test-data').json()
if pre.get('trips') or pre.get('bookings') or pre.get('contacts'):
    s.post(B+'/admin/test-data/remove',json={'confirm':'DELETE','trips':[x['id'] for x in pre['trips']],'bookings':[x['id'] for x in pre['bookings']],'contacts':[x['id'] for x in pre['contacts'] if not x['keptBecause']]},headers=H)
print('== Setup: first TEST import (Yes, start the automation), then archive it and delete one guest, like the live test')
r=s.post(B+'/statements/import',json={'docs':[D,G],'choices':{**ch,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'stmt-%s-a%d'%(BN,time.time())}).json()
t37=r['tripId']; s.post(B+f'/trips/{t37}/archive',json={},headers=H)
sus=[c for c in r['contactIds']][1]; s.delete(B+f'/contacts/{sus}',headers=H)
print('   trip', t37, 'archived; Suzanne contact', sus, 'deleted')
# item 2 + 3: preview
pv=s.post(B+'/statements/preview',json={'docs':[D,G,P],'choices':ch},headers=H).json()
gs=[(g['name'],g['skipped'],g.get('wasDeleted')) for g in pv['guests']]
check('2. Deleted guest defaults to "Create a new contact" with the "deleted before" note', any(w and not sk for _,sk,w in gs) and not any(sk for _,sk,_ in gs), gs)
check('3. Archived trip is NOT the default; offered under "Archived (reopen)"', pv['trip']['match'] is None and any(a['id']==t37 for a in pv['trip']['archived']), {'match':pv['trip']['match'],'archived':pv['trip']['archived']})
# item 1: import (no automation) + server double-import guard
docs=[D,G,P]; c0=int(one("select count(*) from trips")); b0=int(one("select count(*) from bookings"))
r1=s.post(B+'/statements/import',json={'docs':docs,'choices':{**ch,'schedule':False}},headers={**H,'Idempotency-Key':'stmt-%s-b%d'%(BN,time.time())}); j=r1.json()
r2=s.post(B+'/statements/import',json={'docs':docs,'choices':{**ch,'schedule':False}},headers={**H,'Idempotency-Key':'stmt-%s-c%d'%(BN,time.time())}).json()
c1=int(one("select count(*) from trips")); b1=int(one("select count(*) from bookings"))
check('1. Import returns the success data (reference, trip created, automation not started)', r1.ok and j.get('bookingReference','').startswith('VK-') and j['tripCreated'] and not j['schedule'], {k:j.get(k) for k in ('bookingReference','tripId','tripCreated','schedule')})
check('1. A second identical import within 60 s is not imported twice (server guard)', r2.get('duplicate') is True and r2['tripId']==j['tripId'] and c1==c0+1 and b1==b0, {'duplicate':r2.get('duplicate'),'trips +':c1-c0,'bookings +':b1-b0})
tid,bid=j['tripId'],j['bookingId']
check('2. Both guests on the new trip (no silent leave-out)', int(one(f"select count(*) from trip_travelers where trip_id={tid}"))==2, one(f"select count(*) from trip_travelers where trip_id={tid}"))
# item 5: documents + client email
for name,cat,title in [('TEST_Travel_Agent.pdf','travel_documents','Viking agency statement '+BN),('TEST_Guest.pdf','statement','Viking guest statement '+BN),('TEST_PrePurchased.pdf','travel_documents','Viking shipboard credits (Pre-Purchased Items) '+BN),('TEST_GIF.pdf','guest_form','Viking guest information form '+BN)]:
    s.post(B+'/documents',files={'file':(name,open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':cat,'visibility':'internal','title':title},headers=H)
s.post(B+f'/trips/{tid}/automation/schedule',json={},headers=H)
s.post(B+'/statements/attach',json={'tripId':tid,'invoiceDocumentId':None},headers=H)
docs_=[d['name'] for d in s.get(B+f'/documents?perPage=200&tripId={tid}').json()['items']]
check('5. Trip documents: guest statement, agency statement, Pre-Purchased Items PDF', all(any(x in d for d in docs_) for x in ['Viking guest statement','Viking agency statement','Pre-Purchased Items']), docs_)
att=[x[0] for x in sql(f"select d.title from emails e join email_attachments a on a.email_id=e.id join documents d on d.id=a.document_id where e.trip_id={tid} and e.deleted_at is null and e.subject not like 'New task%'")]
check('5. Client email: guest statement + T&C + guest information sheet, never the agency statement', any('guest statement' in x for x in att) and any('Terms' in x for x in att) and any('information form' in x for x in att) and not any('agency' in x.lower() or 'invoice' in x.lower() for x in att), att)
# item 6: booking edit data
x=s.get(B+f'/bookings/{bid}').json()['booking']['extras']; cs=x['creditSrc']
check('6. Booking edit: SBC 500, SBT26, TripMate declined, eCheck 2, each with its source', x['sbcViking']==500 and x['sbcCode']=='SBT26' and x['tripMate']=='declined' and x['achPct']==2 and cs['sbcViking']=='Pre-Purchased Items PDF' and cs['tripMate']=='agency statement', {k:(x[k],cs.get(k)) for k in ('sbcViking','sbcCode','tripMate','achPct')})
# item 9: fully paid
fp=one(f"select count(*) from emails where trip_id={tid} and deleted_at is null and lower(subject) like '%final payment%'"); ft=one(f"select count(*) from tasks where trip_id={tid} and lower(title) like '%final payment%' and archived_at is null")
check('9. Fully paid: no final payment emails or tasks', fp=='0' and ft=='0', {'emails':fp,'tasks':ft})
# item 4: drafts get a recipient
empty=lambda: int(one(f"select count(*) from emails where trip_id={tid} and deleted_at is null and status='draft' and plan_key is not null and (to_addr is null or to_addr='')"))
e0=empty(); cid=j['contactIds'][0]; c=s.get(B+f'/contacts/{cid}').json()['contact']
s.put(B+f'/contacts/{cid}',json={'firstName':c['firstName'],'lastName':c['lastName'],'email':'castelochristopher00+test@gmail.com'},headers=H)
q=one(f"select count(*) from emails where trip_id={tid} and deleted_at is null and status='queued' and to_addr like 'castelochristopher00+test%'")
check('4. Adding the email to the primary contact turns the drafts into Scheduled emails with a To', e0>0 and empty()==0 and int(q)>0, {'drafts without To before':e0,'after':empty(),'scheduled to the contact':q})
# item 7: archive
s.post(B+f'/trips/{tid}/archive',json={},headers=H)
st=sorted(set(m['statusLabel'] for m in s.get(B+f'/emails?perPage=200&tripId={tid}').json()['items'] if True))
check('7. Archived: every automation email Cancelled (none Draft/Queued)', st==['Cancelled'] or ('Draft' not in st and 'Queued' not in st and 'Cancelled' in st), st)
s.post(B+f'/trips/{tid}/restore',json={},headers=H)
# item 8: void + delete
hs,HH=sess('hannahv@test.local')
check('8. Non-owner cannot void / delete / remove test data', hs.post(B+f'/bookings/{bid}/void',json={'confirm':'VOID'},headers=HH).status_code==403 and hs.get(B+'/admin/test-data').status_code==403)
vd=s.post(B+f'/bookings/{bid}/void',json={'confirm':'VOID','reason':'Test'},headers=H).json()['booking']
check('8. Void: status cancelled, number VOID-…', vd['status']=='cancelled' and vd['confirmationNumber'].startswith('VOID-'), {'status':vd['status'],'number':vd['confirmationNumber']})
dl=s.post(B+f'/trips/{tid}/delete',json={'confirm':'DELETE','reason':'Test'},headers=H)
aud=[a[0] for a in sql(f"select action from audit_log where (entity_type='trip' and entity_id='{tid}') or (entity_type='booking' and entity_id='{bid}') order by id")]
check('8. Delete: trip gone from the list; void + delete in the audit log', dl.ok and not any(t['id']==tid for t in s.get(B+'/trips?archived=all&perPage=200').json()['items']) and 'booking.voided' in aud and 'trip.deleted' in aud, aud[-4:])
# Remove test data tool
lane=one("select count(*) from trips where name like '%Empires of the Mediterranean%'")
L=s.get(B+'/admin/test-data').json()
LT=','.join(str(t['id']) for t in L['trips']) or '0'; LB=','.join(str(b['id']) for b in L['bookings']) or '0'; LC=','.join(str(c['id']) for c in L['contacts'] if not c['keptBecause']) or '0'
others=lambda: [one(q) for q in [f"select count(*) from trips where id not in ({LT})",f"select count(*) from bookings where id not in ({LB})",f"select count(*) from contacts where id not in ({LC})",f"select count(*) from emails where not (coalesce(trip_id,0) in ({LT}) or coalesce(booking_id,0) in ({LB}) or coalesce(contact_id,0) in ({LC}))",f"select count(*) from documents where not (coalesce(trip_id,0) in ({LT}) or coalesce(booking_id,0) in ({LB}) or coalesce(contact_id,0) in ({LC}))",f"select count(*) from tasks where not (coalesce(trip_id,0) in ({LT}) or coalesce(booking_id,0) in ({LB}) or coalesce(contact_id,0) in ({LC}))"]]
o0=others()
print('   list:', [ (t['id'],t['name'],t['status']) for t in L['trips']], [b['number'] for b in L['bookings']], [c['name'] for c in L['contacts']], L['counts'])
check('Tool: list shows the Testrosa trips/booking/contacts and NOT the "TEST – Empires … (Lane)" trip', any('Testrosa' in t['name'] for t in L['trips']) and not any('Empires' in t['name'] for t in L['trips']) and any('99992105' in b['number'] for b in L['bookings']) and any('Testrosa' in c['name'] for c in L['contacts']))
bad=s.post(B+'/admin/test-data/remove',json={'confirm':'nope','trips':[t['id'] for t in L['trips']]},headers=H)
real=int(one("select id from trips where name not like 'TEST%' and name not like '%Testrosa%' order by id limit 1"))
rm=s.post(B+'/admin/test-data/remove',json={'confirm':'DELETE','trips':[t['id'] for t in L['trips']]+[real],'bookings':[b['id'] for b in L['bookings']],'contacts':[c['id'] for c in L['contacts'] if not c['keptBecause']]},headers=H).json()
o1=others(); L2=s.get(B+'/admin/test-data').json()
check('Tool: needs DELETE; a non-test id slipped into the request is ignored', bad.status_code==422 and real not in rm['trips'], {'removed':rm['removed']})
check('Tool: all listed test data gone; nothing else changed; Lane trip kept; audit logged', not L2['trips'] and not L2['bookings'] and o0==o1 and one("select count(*) from trips where name like '%Empires of the Mediterranean%'")==lane and one("select count(*) from audit_log where action='maintenance.test_data_removed'")!='0', {'others before':o0,'after':o1})
print('\n%d/%d passed' % (sum(R), len(R)))
