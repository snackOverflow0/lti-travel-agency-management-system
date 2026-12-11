import json, requests, copy, subprocess, time, re
B='http://127.0.0.1:8099/api'
def login(email='owner@test.local'):
    s=requests.Session(); s.post(B+'/auth/login',json={'email':email,'password':'TestPassword123!'}); s.headers['X-CSRF-Token']=s.get(B+'/auth/me').json()['csrf']; return s
sql=lambda q: [l.split('\t') for l in subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip().splitlines() if l]
one=lambda q: (sql(q) or [['']])[0][0]
R=[]; NOTES=[]
def check(n, ok, ev=''):
    R.append((n,bool(ok))); print(('PASS ' if ok else 'FAIL ')+n+('\n      evidence: '+(ev if isinstance(ev,str) else json.dumps(ev, default=str))[:500] if ev!='' else ''))
def done(): print(f'\n{sum(1 for _,x in R if x)}/{len(R)} passed')
def import_testrosa(s, bn='99992105', email='chloe+t53@example.com'):
    D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); D['bookingNumber']=bn
    for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,email
    sql("update trips set deleted_at=now() where deleted_at is null and (name like '%Testrosa%' or name like '%Delarosa%' or name like '%Heart Of Normandy%' or id in (select trip_id from bookings where confirmation_number='"+bn+"'))"); sql("delete from idempotency_keys")
    j=s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':True,'automationConfirmed':True}},headers={'Idempotency-Key':'t53-%s-%d'%(bn,time.time())}).json()
    return j, D
def hold_jobs(tid): sql(f"update scheduled_jobs j join emails e on j.dedupe_key=concat('email:',e.id) set j.status='cancelled' where e.trip_id={tid} and j.status='pending'")
def reset_finance(bns=('99992105','99992106')):
    """Test copy only: remove invoices, payments and commission receipts left on the TEST bookings by earlier runs."""
    ids=[r[0] for r in sql("select id from bookings where confirmation_number in (%s)"%','.join("'%s'"%b for b in bns))]
    if not ids: return
    il=','.join(ids)
    sql(f"delete p from payments p join invoices i on i.id=p.invoice_id where i.booking_id in ({il})"); sql(f"delete from payments where booking_id in ({il})")
    sql(f"delete from document_lines where invoice_id in (select id from invoices where booking_id in ({il}))"); sql(f"delete from invoices where booking_id in ({il})")
    sql(f"update commission_statement_lines set receipt_id=NULL where booking_id in ({il})")
    sql(f"delete r from commission_receipts r join commissions c on c.id=r.commission_id where c.booking_id in ({il})"); sql(f"delete from commission_statement_lines where booking_id in ({il})")
    for (cid,) in sql(f"select id from commissions where booking_id in ({il})"): subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; \\LTI\\Controllers\\CommissionController::refresh(%s);"%cid],capture_output=True)
