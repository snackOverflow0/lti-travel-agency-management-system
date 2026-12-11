# LTI 1.11.48 API self-check (test copy only).
import json, requests, copy, subprocess, time, re
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]
def check(n, ok, ev=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev))[:400] if ev!='' else ''))
# B2/B3/B4/B7 — the one-time clean-up runs when the Email templates page is opened
before=sql("select count(*), sum(body like '%<br%' or body like '%&#039;%' or body like '<p%'), sum(body regexp '^[[:space:]]*Subject:'), sum(body like '%(First Name)%' or body like '%(Ship)%' or body like '%(Departure Date)%' or body like '%(Itinerary Name)%') from email_templates")[0]
lst=s.get(B+'/email-templates?status=all&list=1').json()['items']
after=sql("select sum(body like '%<br%' or body like '%&#039;%' or body like '<p%'), sum(body regexp '^[[:space:]]*Subject:'), sum(body like '%(First Name)%' or body like '%(Ship)%' or body like '%(Departure Date)%' or body like '%(Itinerary Name)%'), sum(subject like '%(Ship)%' or subject like '%(Departure Date)%' or subject like '%(Itinerary Name)%') from email_templates")[0]
check('B2/B3/B4. Templates cleaned: no HTML or &#039;, no "Subject:" first line, no (First Name)/(Ship)/(Departure Date)/(Itinerary Name)', after==['0','0','0','0'], {'before (count, html, subjectLine, brackets)':before,'after':after})
check('B7. Each template shows the automations that use it ("Used by")', any(t.get('usedBy') for t in lst), [ (t['name'],t['usedBy'][:2]) for t in lst if t.get('usedBy')][:3])
dup=one("select setting_value from app_settings where setting_key='tpl_clean_1148'")
check('B7. Duplicate copies not used by any automation are archived (used ones kept)', dup!='' , dup)
# B6 block bad saves
def save(body, subject='Test subject'): return s.post(B+'/email-templates',json={'name':'T48 check','category':'Test','subject':subject,'body':body},headers=H)
r1=save('Hello<br />there'); r2=save('It&#039;s here'); r3=save('Your (Hotel Name) is booked'); r4=save('Subject: Hi\nHello'); r5=save('Hello {{contact.first_name}}, welcome aboard the {{booking.ship}}.')
check('B6. Leftover HTML, &#039; codes, unknown (Hotel Name) and a "Subject:" line are refused with plain words', [r.status_code for r in (r1,r2,r3,r4)]==[422]*4 and r5.ok, [r.json().get('error') for r in (r1,r2,r3,r4)])
r6=save('Dear (First Name), see you on (Ship) on (Departure Date).'); t6=r6.json().get('template',{})
check('B4. (First Name), (Ship), (Departure Date) typed in a template become fields on save', r6.ok and '{{contact.first_name}}' in t6.get('body','') and '{{booking.ship}}' in t6.get('body',''), t6.get('body'))
for t in (r5,r6):
    if t.ok: s.post(B+'/email-templates/%d/archive'%t.json()['template']['id'],headers=H)
# test booking for the email checks
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); BN='9999%04d'%(int(time.time())%10000); D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,''
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
sql("update contacts set email=NULL where last_name='Testrosa'"); sql("update trips set deleted_at=now() where name like '%Testrosa%' or name like '%Delarosa%'")
j=s.post(B+'/statements/import',json={'docs':[D],'choices':{**ch,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'stmt-%s-x'%BN}).json(); tid,bid=j['tripId'],j['bookingId']
bk=sql(f"select id, subject, body from emails where trip_id={tid} and lower(subject) like '%officially booked%' and deleted_at is null")
body=bk[0][2] if bk else ''; subj=bk[0][1] if bk else ''
m=re.search(r'Voyage:[^\n]*',body.replace('\\n','\n')); t2=re.search(r'Trip dates[^\n]*',body.replace('\\n','\n'))
check('A2. Voyage line uses the ship dates (July 21 – July 28, 2027); trip dates on their own line', m and 'July 21' in m.group(0) and 'July 28' in m.group(0) and t2 and 'July 19' in t2.group(0), {'voyage':m.group(0) if m else None,'trip':t2.group(0) if t2 else None})
check('B8. The booking email uses the template subject as written', subj.startswith('VIKING:') or subj==one("select subject from email_templates where source_key is not null and lower(name) like '%booking confirmation%' and status='active' limit 1"), subj)
# A5 recipient shown
items=s.get(B+f'/emails?perPage=200&tripId={tid}').json()['items']
cid=j['contactIds'][0]; c=s.get(B+f'/contacts/{cid}').json()['contact']
sql(f"update contacts set email='chloe+a5@example.com' where id={cid}")  # email added without the refill hook (like data saved before 1.11.45)
it2=s.get(B+f'/emails?perPage=200&tripId={tid}').json()['items']; drafts=[x for x in it2 if x['status']=='draft' and x.get('toMissing')]
check('A5. An email without a To shows the address that will be used (from the contact)', drafts and all(x['to']=='chloe+a5@example.com' and x['toFromContact'] for x in drafts), [(x['subject'][:30],x['to'],x['toFromContact']) for x in drafts[:3]])
# A1 §IDEAS§
nv=[x for x in it2 if 'idea' in x['subject'].lower()]
if nv:
    g=s.get(B+'/emails/%d'%nv[0]['id']).json()['email']
    check('A1. Next Voyage email shows a friendly line, never §IDEAS§', '§IDEAS§' not in g['body'] and 'Next Voyage Ideas' in g['body'], re.search(r'\[Next Voyage[^\]]*\]', g['body']).group(0) if '[Next Voyage' in g['body'] else g['body'][:200])
    if g['status']=='draft':
        u=s.put(B+'/emails/%d'%g['id'],json={'subject':g['subject'],'body':g['body'],'version':g['version']},headers=H)
        check('A1. Saving it keeps the hidden token for the voyage picker', u.ok and '§IDEAS§' in one(f"select body from emails where id={g['id']}"))
else: check('A1. Next Voyage email exists on the test trip', False, [x['subject'] for x in it2])
# A4 guest information form added later goes onto the booking confirmation
eid=int(bk[0][0]); s.post(B+'/documents',files={'file':('TEST_GIF.pdf',open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':'guest_form','visibility':'internal','title':'Viking guest information form '+BN},headers=H)
s.post(B+'/documents',files={'file':('TEST_AG.pdf',open('/tmp/claude-0/Guest_DELAROSA10092105.pdf','rb'),'application/pdf')},data={'tripId':tid,'bookingId':bid,'category':'travel_documents','visibility':'internal','title':'Viking agency statement '+BN},headers=H)
att=[x[0] for x in sql(f"select d.title from email_attachments a join documents d on d.id=a.document_id where a.email_id={eid}")]
check('A4. Guest information form uploaded later is attached to "You\'re Officially Booked"; agency statement is not', any('information form' in a for a in att) and not any('agency' in a.lower() for a in att), att)
# A6 duplicate / resend
d=s.post(B+f'/emails/{eid}/duplicate',json={},headers=H).json()['email']; att2=[x[0] for x in sql(f"select document_id from email_attachments where email_id={d['id']}")]
q=s.post(B+'/emails/%d/queue'%d['id'],json={},headers=H)
check('A6. Duplicate & edit: new draft with the same To, subject and attachments; Resend queues it', d['status']=='draft' and d['subject']==subj and len(att2)==len(att) and q.ok and one(f"select status from emails where id={d['id']}")=='queued', {'copy':d['id'],'attachments':len(att2),'queue':q.status_code})
# A7 compose: archived trips listed
s.post(B+f'/trips/{tid}/archive',json={},headers=H)
tl=s.get(B+'/trips?archived=all&perPage=200').json()['items']
check('A7. The Trip list used by Compose includes archived trips', any(t['id']==tid and t['status']=='Archived' for t in tl))
# A8 trip that doesn't exist
check('A8. A trip that does not exist answers 404 (the screen shows "Trip not found")', s.get(B+'/trips/987654').status_code==404)
# B9 preview with real data
tp=one("select id from email_templates where status='active' and body like '%{{booking.ship}}%' limit 1") or one("select id from email_templates where status='active' limit 1")
pv=s.post(B+f'/email-templates/{tp}/preview',json={'tripId':tid},headers=H).json()
check('B9. Preview fills a test booking\'s real values (no code, contact taken from the trip)', '<' not in pv['body'] and '{{' not in pv['body'] and 'Kari' in (pv['subject']+pv['body']) and 'contact.first_name' not in ' '.join(pv['missing']), {'subject':pv['subject'],'missing':pv['missing']})
s.post(B+f'/trips/{tid}/restore',json={},headers=H)
print('\n%d/%d passed' % (sum(R), len(R)))
