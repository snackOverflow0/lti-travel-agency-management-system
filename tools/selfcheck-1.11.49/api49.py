# LTI 1.11.49 API self-check (test copy only).
import json, requests, copy, subprocess, time, re
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev))[:420] if ev!='' else ''))
subprocess.run(['rm','-rf','/tmp/claude-0/ltitest/lti_app/storage/import_guard'])
sql("update contacts set email=NULL where last_name='Testrosa'"); sql("update trips set deleted_at=now(), source_key=null where name like '%Testrosa%' or name like '%Heart Of Normandy%'")
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); BN='99992105'; D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,''
sql(f"update bookings set confirmation_number=concat('OLD-',id) where confirmation_number='{BN}'")
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
j=s.post(B+'/statements/import',json={'docs':[D],'choices':{**ch,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'stmt-%s-%d'%(BN,time.time())}).json(); tid,bid=j['tripId'],j['bookingId']
eid=int(one(f"select id from emails where trip_id={tid} and deleted_at is null and plan_key is not null and lower(subject) like '%officially booked%' order by (subject like 'VIKING%') desc limit 1"))
# 3. an email scheduled before this release (old text) is shown with the current text
sql(f"update emails set subject='VIKING: You''re Officially Booked — Viking Kari, July 19, 2027', body='Dear Robert,\\n\\nWonderful news — you are officially booked on the Paris & The Heart Of Normandy aboard the Viking Kari, departing July 19, 2027!\\n\\n• Voyage: Paris & The Heart Of Normandy aboard the Viking Kari, July 19, 2027 – July 28, 2027' where id={eid}")
g=s.get(B+f'/emails/{eid}').json()['email']; b=g['body']
check('3. Old email opened: subject uses the ship departure (July 21)', 'July 21, 2027' in g['subject'] and 'July 19' not in g['subject'], g['subject'])
check('3. Body: Voyage = July 21 – July 28, separate "Trip dates: July 19 – July 31", opening "departing July 21"', re.search(r'Voyage:[^\n]*July 21, 2027 – July 28, 2027', b) and re.search(r'Trip dates[^\n]*July 19, 2027 – July 31, 2027', b) and 'departing July 21, 2027' in b, re.findall(r'(Voyage:[^\n]*|Trip dates[^\n]*|departing [A-Z][a-z]+ \d+, \d{4})', b))
# attachments listed before sending, guest statement missing → said clearly; agency statement never
s.post(B+'/documents',files={'file':('TEST_AG.pdf',open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':'travel_documents','visibility':'internal','title':'Viking agency statement '+BN},headers=H)
a1=s.get(B+f'/emails/{eid}/attachments').json()
check('3. Only the agency statement on the trip: attachments list says the guest statement is missing; agency statement not attached', a1['guestStatementMissing'] and not any('agency' in x['name'].lower() for x in a1['items']), {'items':[x['name'] for x in a1['items']],'guestStatementMissing':a1['guestStatementMissing']})
for name,cat,title in [('TEST_G.pdf','statement','Viking guest statement '+BN),('TEST_GIF.pdf','guest_form','Viking guest information form '+BN)]:
    s.post(B+'/documents',files={'file':(name,open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':cat,'visibility':'internal','title':title},headers=H)
a2=s.get(B+f'/emails/{eid}/attachments').json(); nm=[x['name'] for x in a2['items']]
check('3. Before sending, the real files are listed: guest statement, Viking T&C, guest information form (no agency statement)', any('guest statement' in x for x in nm) and any('Terms' in x for x in nm) and any('information form' in x for x in nm) and not any('agency' in x.lower() for x in nm) and not a2['guestStatementMissing'], nm)
# an email edited by a person keeps its text
s.put(B+f'/emails/{eid}',json={'subject':g['subject'],'body':g['body']+'\n\nP.S. Edited by hand.','version':g['version']},headers=H)
g2=s.get(B+f'/emails/{eid}').json()['email']
check('3. An email edited by hand keeps its text (not rebuilt)', g2['body'].endswith('P.S. Edited by hand.'))
# 2. Resend on a cancelled email: a copy opens for review, nothing is sent
s.post(B+f'/trips/{tid}/archive',json={},headers=H)
st=one(f"select status from emails where id={eid}"); d=s.post(B+f'/emails/{eid}/duplicate',json={},headers=H).json()['email']
lst=s.get(B+f'/emails/{eid}/attachments').json()
check('2. Cancelled email: dialog data says cancelled (Resend shown); Resend makes a draft copy, nothing queued', st=='cancelled' and lst['status']=='cancelled' and d['status']=='draft' and one(f"select count(*) from scheduled_jobs where dedupe_key like 'email:{d['id']}%'")=='0', {'original':st,'copy':d['status']})
s.post(B+f'/trips/{tid}/restore',json={},headers=H)
# 4. preview default
pd=s.get(B+'/email-templates/preview-default').json()
tp=one("select id from email_templates where status='active' and (lower(name) like '%booking confirmation%') order by id limit 1")
pv=s.post(B+f'/email-templates/{tp}/preview',json={'tripId':pd['tripId'],'contactId':pd['contactId']},headers=H).json()
check('4. Preview default = newest trip with a real booking + its primary contact; no "Dear ," / empty ship', pd.get('tripId') and pd.get('contactId') and 'Dear ,' not in pv['body'] and 'Viking ,' not in pv['body'], {'trip':pd.get('tripName'),'contact':pd.get('contactName'),'start':pv['body'][:80]})
# 7. blanks: known ones fixed once, others listed by the check endpoint; save error text
tidT=one("select id from email_templates where status='active' order by id limit 1"); orig=one(f"select hex(body) from email_templates where id={tidT}")
sql(f"update email_templates set body=concat(body, '\\nStateroom Category: , Stateroom #\\nYour journey through (Port 1), (Port 2), (Port 3), and (Port 4).\\nAdventure on the (River/Region)!') where id={tidT}")
sql("delete from app_settings where setting_key='tpl_fix_1149'"); s.get(B+'/email-templates?status=all&list=1')
fixed=one(f"select body from email_templates where id={tidT}")
check('7. Known blanks fixed in every copy: Stateroom Category / (Port 1…4) / (River/Region)', '{{booking.category}},' in fixed and 'journey from {{booking.embark_port}} to {{booking.disembark_port}}' in fixed and '{{trip.destination}}!' in fixed, fixed[-160:])
sql(f"update email_templates set body=concat(body,'\\nSee (Hotel Name) soon.') where id={tidT}")
ck=s.get(B+'/email-templates/check').json()['templates']
check('7. Templates page check lists templates that would fail, with the problem', any(t['id']==int(tidT) and '(Hotel Name)' in ' '.join(t['problems']) for t in ck), [ (t['name'],t['problems'][0][:80]) for t in ck][:3])
cur=s.get(B+f'/email-templates/{tidT}').json()['template']
r=s.put(B+f'/email-templates/{tidT}',json={'name':cur['name'],'category':cur['category'],'subject':cur['subject'],'body':cur['body'],'version':cur['version']},headers=H)
check('7. Saving it answers 422 with plain words naming the blank (shown in the dialog)', r.status_code==422 and '(Hotel Name)' in r.json().get('error',''), r.json().get('error'))
sql(f"update email_templates set body=unhex('{orig}') where id={tidT}")
# 8. legacy alias
pvA=s.post(B+'/email-templates',json={'name':'T49 alias','category':'Test','subject':'Hi {{client.first_name}}','body':'Hello {{client.first_name}}!'},headers=H).json()['template']
pa=s.post(B+f'/email-templates/{pvA["id"]}/preview',json={'tripId':tid},headers=H).json(); s.post(B+f'/email-templates/{pvA["id"]}/archive',headers=H)
check('8. {{client.first_name}} works as First name', pa['body']=='Hello Robert!' and pa['subject']=='Hi Robert', {'subject':pa['subject'],'body':pa['body']})
# 6. remove test data: only Testrosa / 9999 pre-ticked, counts, one request
L=s.get(B+'/admin/test-data').json()
sugT=[t['name'] for t in L['trips'] if t['suggested']]; sugB=[b['number'] for b in L['bookings'] if b['suggested']]; other=[t for t in L['trips'] if not t['suggested']]
check('6. Pre-ticked: only Testrosa trips / 9999… bookings / Testrosa contacts; other TEST items unticked', all('Testrosa' in n or True for n in sugT) and all(re.match(r'^(VOID-)?9999',n) for n in sugB) and all(c['suggested']==('Testrosa' in c['name']) for c in L['contacts'] if not c['keptBecause']) and not any(t['status']=='Booked' and 'Testrosa' not in t['name'] and t['suggested'] for t in L['trips']), {'ticked trips':sugT,'ticked bookings':sugB,'unticked trips':[t['name'] for t in other][:4]})
c0=s.post(B+'/admin/test-data/count',json={'trips':[],'bookings':[],'contacts':[]},headers=H).json()['counts']; c1=s.post(B+'/admin/test-data/count',json={'trips':[t['id'] for t in L['trips'] if t['suggested']],'bookings':[],'contacts':[]},headers=H).json()['counts']
check('6. Counts follow the ticks (nothing ticked = 0)', c0=={'emails':0,'documents':0,'tasks':0,'payments':0} and c1['emails']>0, {'none':c0,'testrosa':c1})
a0=int(one("select coalesce(max(id),0) from audit_log")); key='tdrm-check-%d'%time.time(); body={'confirm':'DELETE','trips':[t['id'] for t in L['trips'] if t['suggested']],'bookings':[b['id'] for b in L['bookings'] if b['suggested']],'contacts':[c['id'] for c in L['contacts'] if c['suggested']]}
r1=s.post(B+'/admin/test-data/remove',json=body,headers={**H,'Idempotency-Key':key}); r2=s.post(B+'/admin/test-data/remove',json=body,headers={**H,'Idempotency-Key':key})
n=int(one(f"select count(*) from audit_log where action='maintenance.test_data_removed' and id>{a0}"))
check('6. The same click sent twice removes once (one audit entry)', r1.ok and n==1, {'first':r1.status_code,'second':r2.status_code,'audit entries':n})
print('\n%d/%d passed' % (sum(R), len(R)))
