# 1.11.45 self-checks for items 9, 11, 12, 13 (API). Items 10, 11 (screen), 12 (screen) and 14 are in ui45.js.
import json, requests, copy, subprocess
B='http://127.0.0.1:8099/api'
def sess(email):
    s=requests.Session(); s.post(B+'/auth/login',json={'email':email,'password':'TestPassword123!'}); return s, {'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
s,H=sess('owner@test.local')
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
R=[]
def check(n, ok, info=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+(' | '+str(info) if info!='' else ''))
import random; BN='1017%04d' % random.randint(1000,9999)
D=json.load(open('/tmp/claude-0/t42/delarosa45.json')); D=copy.deepcopy(D); D['bookingNumber']=BN
nm=[('Zara','Nomail%s'%BN[-4:]),('Yuri','Nomail%s'%BN[-4:])]
for g,(f,l) in zip(D['guests'],nm): g['first'],g['last'],g['full'],g['email']=f,l,'MR '+f.upper()+' '+l.upper(),''
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
r=s.post(B+'/statements/import',json={'docs':[D],'choices':{**ch,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'stmt-%s-t45b'%BN}); j=r.json(); tid=j['tripId']; bid=j['bookingId']
print('import', r.status_code, 'trip', tid)
# 9. drafts get their recipient when the contact gets an email
empty=lambda: int(sql(f"select count(*) from emails where trip_id={tid} and deleted_at is null and status='draft' and plan_key is not null and (to_addr is null or to_addr='')")[0][0])
e0=empty(); check('9. Before: automation drafts with an empty To', e0>0, e0)
cid=j['contactIds'][0]; c=s.get(B+f'/contacts/{cid}').json()['contact']
u=s.put(B+f'/contacts/{cid}',json={'firstName':c['firstName'],'lastName':c['lastName'],'email':'chloe+%s@example.com'%BN},headers=H)
e1=empty(); q=int(sql(f"select count(*) from emails where trip_id={tid} and deleted_at is null and status='queued' and to_addr like 'chloe+%'")[0][0]); jobs=int(sql(f"select count(*) from scheduled_jobs j join emails e on j.dedupe_key=concat('email:',e.id) where e.trip_id={tid} and j.status='pending'")[0][0])
check('9. After adding the email to the contact: no draft without recipient, emails scheduled to it', u.ok and e1==0 and q>0, f'empty {e0}->{e1}, queued to chloe {q}, pending send jobs {jobs}, contact save {u.status_code}')
f=s.post(B+f'/trips/{tid}/automation/fill-recipients',json={},headers=H).json()
check('9. "Fill in recipients and schedule" button endpoint answers (nothing left to fill)', f.get('filled')==0, f)
# 12. guest statement saved on the trip next to the agency statement (role-based), attached to the client email
for name,cat,title in [('Travel_Agent_X.pdf','travel_documents','Viking agency statement '+BN),('Guest_X.pdf','statement','Viking guest statement '+BN)]:
    s.post(B+'/documents',files={'file':(name,open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':cat,'visibility':'internal','title':title},headers=H)
s.post(B+'/statements/attach',json={'tripId':tid,'invoiceDocumentId':None},headers=H)
docs=[(d['category'],d['name']) for d in s.get(B+f'/documents?perPage=200&tripId={tid}').json()['items']]
check('12. Trip documents: guest statement AND agency statement (same-size files kept, roles differ)', ('statement','Viking guest statement '+BN) in docs and ('travel_documents','Viking agency statement '+BN) in docs, docs)
att=sql(f"select d.title from emails e join email_attachments a on a.email_id=e.id join documents d on d.id=a.document_id where e.trip_id={tid} and e.deleted_at is null and e.subject not like 'New task%'")
t=[x[0] for x in att]; check('12. Client email carries the guest statement, never the agency statement', any('guest statement' in x for x in t) and not any('agency' in x.lower() or 'invoice' in x.lower() for x in t), t)
# 11. archive -> the API status of the emails is Cancelled
s.post(B+f'/trips/{tid}/archive',json={},headers=H)
st=sorted(set(m['statusLabel'] for m in s.get(B+f'/emails?perPage=200&tripId={tid}').json()['items']))
check('11. Archived trip: every automation email is Cancelled (Emails tab reads this)', 'Draft' not in st and 'Queued' not in st and 'Cancelled' in st, st)
# 13. Cancelled status, void, delete; owner only
s.post(B+f'/trips/{tid}/restore',json={},headers=H)
hs,HH=sess('hannahv@test.local')
v403=hs.post(B+f'/bookings/{bid}/void',json={'confirm':'VOID'},headers=HH); d403=hs.post(B+f'/trips/{tid}/delete',json={'confirm':'DELETE'},headers=HH)
check('13. Non-owner cannot void or delete', v403.status_code==403 and d403.status_code in (403,404), (v403.status_code,d403.status_code))
bad=s.post(B+f'/bookings/{bid}/void',json={'confirm':'nope'},headers=H); check('13. Void needs the word VOID', bad.status_code==422)
cx=s.post(B+f'/bookings/{bid}/cancel',json={'reason':'test'},headers=H); check('13. Pending/confirmed booking can be set to Cancelled', cx.ok and cx.json()['booking']['status']=='cancelled')
vd=s.post(B+f'/bookings/{bid}/void',json={'confirm':'VOID','reason':'test booking'},headers=H).json()['booking']
check('13. Void frees the confirmation number', vd['confirmationNumber'].startswith('VOID-'), vd['confirmationNumber'])
dl=s.post(B+f'/trips/{tid}/delete',json={'confirm':'DELETE','reason':'test trip'},headers=H)
gone=s.get(B+f'/trips/{tid}'); inlist=any(x['id']==tid for x in s.get(B+'/trips?archived=all&perPage=200').json()['items'])
aud=sql(f"select action from audit_log where entity_type='trip' and entity_id='{tid}' and action='trip.deleted'")
check('13. Delete trip: gone from the list and the API, audit log kept', dl.ok and gone.status_code==404 and not inlist and aud, (dl.status_code, gone.status_code, inlist, len(aud)))
print('\n%d/%d passed' % (sum(R), len(R)))
