# 1.11.53 self-check: invoices + payments on the TEST booking 99992105 / Testrosa (test copy only; nothing is emailed)
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login()
def fixture_unpaid(D): D['paid']=5000.00; D['balance']=6462.08
import common
orig=common.import_testrosa
def imp(s):
    D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); bn='99992105'; D['bookingNumber']=bn; fixture_unpaid(D)
    for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,'chloe+t53@example.com'
    sql("update trips set deleted_at=now() where deleted_at is null and (name like '%Testrosa%' or name like '%Heart Of Normandy%' or id in (select trip_id from bookings where confirmation_number='"+bn+"'))"); sql("delete from idempotency_keys")
    return s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':True,'automationConfirmed':True}},headers={'Idempotency-Key':'t53f-%d'%time.time()}).json()
for (old,) in sql("select id from invoices where notes='TEST invoice' and status<>'void'"): s.post(B+f'/invoices/{old}/void',json={'reason':'TEST clean-up'})
j=imp(s); tid,bid=j['tripId'],j['bookingId']; hold_jobs(tid); cid=int(one(f"select primary_contact_id from trips where id={tid}"))
sm0=s.get(B+f'/trips/{tid}/summary').json(); bk0=s.get(B+f'/bookings/{bid}').json()['booking']
check('Setup: TEST booking 99992105 imported unpaid (paid 5,000 of 11,462.08)', abs(float(sm0['paid'])-5000)<0.01 and abs(bk0['balanceDue']-6462.08)<0.01, {'summary':{k:sm0[k] for k in ('value','paid','balance')},'booking':{k:bk0[k] for k in ('paid','balanceDue')}})
# payment instructions so invoices can be issued (test copy setting)
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check to Luxury Travel Institute (TEST)'}})
# create
r=s.post(B+'/invoices',json={'tripId':tid,'contactId':cid,'bookingId':bid,'currency':'USD','dueDate':'2027-01-15','lines':[{'description':'Final payment — Viking 99992105','quantity':'1','unitPrice':'6000.00'}]})
inv=r.json().get('invoice',{}); iid=inv.get('id')
check('Invoice: create a draft linked to the trip and booking', r.ok and inv.get('status')=='draft' and float(inv.get('total',0))==6000, r.text[:300])
r=s.put(B+f'/invoices/{iid}',json={'version':inv.get('version'),'lines':[{'description':'Final payment — Viking 99992105','quantity':'1','unitPrice':'6462.08'}],'notes':'TEST invoice'})
inv=r.json().get('invoice',{})
check('Invoice: edit the draft (amount 6,462.08)', r.ok and abs(float(inv.get('total',0))-6462.08)<0.01, r.text[:300])
r=s.post(B+f'/invoices/{iid}/issue',json={'issueDate':time.strftime('%Y-%m-%d'),'dueDate':'2027-01-15'}); inv=r.json().get('invoice',{}); num=inv.get('number','')
check('Invoice: issue it (gets a real number)', r.ok and inv.get('status')=='issued' and not num.startswith('DRAFT'), r.text[:300])
pv=s.get(B+f'/invoices/{iid}/print')
check('Invoice: printable page / PDF opens with the number, line and total, no "$$"', pv.ok and num in pv.text and '6,462.08' in pv.text or ('6462.08' in pv.text), pv.text[:0] or {'status':pv.status_code,'has_num':num in pv.text,'dd':'$$' in pv.text})
check('Invoice: printable page has no "$$" / "USD $"', '$$' not in pv.text and 'USD $' not in pv.text, re.findall(r'.{20}\$\$.{20}|.{20}USD \$.{20}', pv.text)[:3])
il=s.get(B+f'/invoices?tripId={tid}').json().get('items',[])
check('Trip: invoice listed with its balance', any(x['id']==iid and abs(float(x.get('balance',0))-6462.08)<0.01 for x in il), [(x.get('number'),x.get('balance')) for x in il])
# templates: [Invoice number], [Invoice balance] (email linked to the invoice, and an email on the trip only)
def render(body, inv=None):
    e=s.post(B+'/emails',json={'to':'chloe+t53@example.com','subject':'TEST render','body':body,'tripId':tid,'contactId':cid,**({'invoiceId':inv} if inv else {})}).json()['email']
    pv=s.get(B+f"/emails/{e['id']}/preview").json() if False else None
    return e
import importlib
php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True).stdout
out=php(f"$c=\\LTI\\Template::context({cid},{tid},{bid},{iid}); [$t,$m]=\\LTI\\Template::render('Invoice {{{{invoice.number}}}} balance {{{{invoice.balance}}}} / due {{{{booking.balance}}}}', $c); echo json_encode([$t,$m]);")
t,miss=json.loads(out)
check('Template with the invoice: [Invoice number] and [Invoice balance] render, no "$$"', num in t and '6,462.08' in t and not miss and '$$' not in t and 'USD $' not in t, t)
out=php(f"$c=\\LTI\\Template::context({cid},{tid},{bid},null); [$t,$m]=\\LTI\\Template::render('Invoice {{{{invoice.number}}}} balance {{{{invoice.balance}}}}', $c); echo json_encode([$t,$m]);")
t2,miss2=json.loads(out)
check('Template on the trip (no invoice picked): uses the trip\'s open invoice', num in t2 and not miss2, {'text':t2,'missing':miss2})
# payment
r=s.post(B+'/payments',json={'invoiceId':iid,'amount':'2000.00','method':'check','receivedOn':time.strftime('%Y-%m-%d'),'reference':'TEST 1001'},headers={'Idempotency-Key':'t53p-%d'%time.time()})
check('Payment: record 2,000 against the invoice', r.ok, r.text[:300])
inv=s.get(B+f'/invoices/{iid}').json()['invoice']; sm=s.get(B+f'/trips/{tid}/summary').json(); bk=s.get(B+f'/bookings/{bid}').json()['booking']
check('Invoice balance drops to 4,462.08, status Partially paid', abs(float(inv['balance'])-4462.08)<0.01 and inv['status']=='partially_paid', {'bal':inv['balance'],'st':inv['status']})
check('Booking balance due drops by the payment (6,462.08 → 4,462.08)', abs(bk['balanceDue']-4462.08)<0.01, {k:bk[k] for k in ('paid','balanceDue','paidSource')})
check('Trip "Paid" goes up by the payment (5,000 → 7,000) and balance follows', abs(float(sm['paid'])-7000)<0.01 and abs(float(sm['balance'])-4462.08)<0.01, {k:sm[k] for k in ('value','paid','balance')})
out=php(f"$c=\\LTI\\Template::context({cid},{tid},{bid},null); [$t,$m]=\\LTI\\Template::render('Final Payment Due: ${{{{booking.balance}}}}. Invoice balance: {{{{invoice.balance}}}}.', $c); echo json_encode([$t,$m]);")
t3,_=json.loads(out)
check('[Balance due] and [Invoice balance] show the new balance (4,462.08), one "$" only', '4,462.08' in t3 and t3.count('4,462.08')==2 and '$$' not in t3 and 'USD $' not in t3, t3)
# money formats in outputs
blob=json.dumps([inv, sm, bk]); check('No double "$" in invoice / trip / booking data', '$$' not in blob, '')
json.dump({'tid':tid,'bid':bid,'iid':iid,'cid':cid,'num':num}, open('/tmp/claude-0/t53/state.json','w'))
done()
