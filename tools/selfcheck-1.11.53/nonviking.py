# 1.11.53 self-check: a non-Viking trip entered by hand (+ Trip, + Booking). TEST data only; nothing is sent (no mail transport in the test copy, TEST address).
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login()
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Azamara%'")
sup=one("select id from suppliers where name='TEST Azamara Club Cruises'")
if not sup: s.post(B+'/suppliers',json={'name':'TEST Azamara Club Cruises','category':'cruise'}); sup=one("select id from suppliers where name='TEST Azamara Club Cruises'")
cid=int(one("select id from contacts where last_name='Testrosa' and first_name='Robert' and deleted_at is null order by id limit 1")); sql(f"update contacts set email='chloe+t53@example.com' where id={cid}")
t=s.post(B+'/trips',json={'name':'TEST Azamara Greek Isles - Robert Testrosa','startDate':'2027-09-10','endDate':'2027-09-20','primaryContactId':cid,'status':'Planning'}).json()['trip']; tid=t['id']
b=s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'cruise','confirmationNumber':'TEST-AZ-1001','startDate':'2027-09-10','endDate':'2027-09-20','amount':'8000.00','status':'confirmed'})
check('+ Trip and + Booking with another supplier (TEST Azamara)', b.ok, b.text[:200])
a=s.get(B+f'/trips/{tid}/automation').json()
check('No automation emails until a folder is chosen', not a.get('folder') and not one(f"select count(*) from emails where trip_id={tid}").strip('0'), {'folder':a.get('folder')})
r=s.post(B+f'/trips/{tid}/automation/schedule',json={})
check('Scheduling without a folder explains what to choose', r.status_code==422 and 'Rivers, Oceans or Expeditions' in r.text, r.text[:200])
tr=s.get(B+f'/trips/{tid}').json()['trip']; u=s.put(B+f'/trips/{tid}',json={'tags':(tr.get('tags') or [])+['OCEANS'],'version':tr['version']})
a=s.get(B+f'/trips/{tid}/automation').json()
check('Folder choice: Oceans picked for the trip', u.ok and a.get('folder')=='OCEANS', {'put':u.status_code,'folder':a.get('folder')})
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); res=r.json().get('result',{})
check('Schedule Oceans emails', r.ok, r.text[:200])
rows=sql(f"select id, status, replace(replace(subject,'\\t',' '),'\\n',' '), replace(replace(body,'\\t',' '),'\\n','\\\\n') from emails where trip_id={tid} and deleted_at is null")
php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True).stdout
viking=[r[2] for r in rows if re.search(r'viking', r[2]+r[3], re.I)]
check('No Viking-only emails or Viking text in any email (%d emails)'%len(rows), rows and not viking, viking[:5])
bl={}
for r in rows:
    body=r[3].replace('\\n','\n'); g=json.loads(php("echo json_encode(\\LTI\\Template::blanks(%s));"%json.dumps(r[2]+"\n"+body).replace('$','\\$')) or '[]')
    if g or re.search(r'\{\{|\[\w[^\]]*\]', r[2]+body): bl[r[2]]=g
check('Every email renders with no blanks ([…], (…), {{…}})', not bl, bl)
drafts=[(r[2],r[1]) for r in rows if not r[2].startswith('New task:') and (r[1] not in ('queued','draft') or (r[1]=='draft' and 'Next Voyage' not in r[2]))]
check('Emails are scheduled (Queued), none waiting as drafts for missing data (Next Voyage waits for picks)', not drafts, drafts[:6])
bc=[r for r in rows if re.search(r'officially booked', r[2], re.I)]
att=sql(f"select d.title from email_attachments a join documents d on d.id=a.document_id where a.email_id={bc[0][0]}") if bc else []
check('Booking confirmation: no Viking terms / statement attached', bc and not any('viking' in x[0].lower() for x in att), {'attachments':att})
check('No double "$" in any email', not any('$$' in r[3] for r in rows), '')
s.post(B+f'/trips/{tid}/automation/stop',json={}); hold_jobs(tid)
json.dump({'tid':tid}, open('/tmp/claude-0/t53/nv_state.json','w'))
done()
