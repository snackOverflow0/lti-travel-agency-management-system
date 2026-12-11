# 1.11.54 self-check (test copy only; TEST addresses, nothing is sent: no mail transport)
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login(); php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True).stdout
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Micato%'")
sup=one("select id from suppliers where name='TEST Micato Safaris'")
if not sup: s.post(B+'/suppliers',json={'name':'TEST Micato Safaris','category':'cruise'}); sup=one("select id from suppliers where name='TEST Micato Safaris'")
r=s.post(B+'/contacts',json={'firstName':'Testrosa','lastName':'Micato','email':'chloe+t54@example.com'}); cid=(r.json().get('contact') or {}).get('id') or int(one("select id from contacts where email='chloe+t54@example.com' and deleted_at is null order by id desc limit 1"))
# a trip entered by hand WITHOUT dates (the booking has them), status Booked
t=s.post(B+'/trips',json={'name':'TEST Micato Kenya - Testrosa Micato','primaryContactId':cid,'status':'Planning'}).json()['trip']; tid=t['id']
s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-MIC-1','startDate':'2028-02-10','endDate':'2028-02-20','amount':'4000.00','commissionRate':'10','status':'confirmed'})
# the active folder workflow "1. BOOKING CONFIRMATION" (Rivers), as on the live site
sql("update workflows set status='active', activated_at=now() - interval 1 day where id=52")
tr=s.get(B+f'/trips/{tid}').json()['trip']; s.put(B+f'/trips/{tid}',json={'tags':['RIVERS'],'version':tr['version']})
tr=s.get(B+f'/trips/{tid}').json()['trip']; s.put(B+f'/trips/{tid}',json={'status':'Booked','version':tr['version']})
a=s.get(B+f'/trips/{tid}/automation').json()
runs=[(x['workflow'],x['status'],x['error']) for x in a['runs']]
check('2. Status Booked: the "1. BOOKING CONFIRMATION" workflow shows on the trip at once, with why it did not send (the Rivers email set sends it)', any('BOOKING CONFIRMATION' in w.upper() and st=='skipped' and 'email set' in (er or '') for w,st,er in runs), runs)
check('2. The Automation tab explains the workflow next to Workflow runs', any('BOOKING CONFIRMATION' in h['name'].upper() for h in a.get('handledBySchedule',[])), a.get('handledBySchedule'))
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); res=r.json().get('result',{})
mails=[m for m in s.get(B+f'/trips/{tid}/automation').json()['emails'] if not m['subject'].startswith('New task')]
up=[m for m in mails if m['status'] in ('queued','draft')]
check('1. Trip without its own dates (booking dates used), status Booked: the whole Rivers set is scheduled, not just Next Voyage', r.ok and len(up)>=12, {'result':res,'scheduled':len(up)})
check('1. No Viking text in the Micato emails', not [m['subject'] for m in mails if 'viking' in m['subject'].lower()] and not one(f"select count(*) from emails where trip_id={tid} and body like '%Viking%'").strip('0'), [m['subject'] for m in mails if 'viking' in m['subject'].lower()][:3])
# stop all, then pick Next Voyage ideas (it is rescheduled on its own), then Schedule again: everything comes back
s.post(B+f'/trips/{tid}/automation/stop',json={})
nv=s.get(B+f'/trips/{tid}/next-voyage').json(); tpl1=int(one("select id from content_templates where kind='itinerary' and status='active' order by id limit 1"))
s.post(B+f'/trips/{tid}/next-voyage',json={'ideas':[{'templateId':tpl1}]})
only=[m['subject'] for m in s.get(B+f'/trips/{tid}/automation').json()['emails'] if m['status'] in ('queued','draft') and not m['subject'].startswith('New task')]
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); res=r.json().get('result',{})
up2=[m for m in s.get(B+f'/trips/{tid}/automation').json()['emails'] if m['status'] in ('queued','draft') and not m['subject'].startswith('New task')]
check('1. After "Stop all" (only Next Voyage left), "Schedule again" restarts the stopped emails', only==['Next Voyage Ideas'] and len(up2)>=12 and res.get('restarted',0)>=11, {'before':only,'after':len(up2),'result':res})
eid1=up2[0]['id']; s.post(B+f'/trips/{tid}/automation/stop',json={'emailId':eid1}); r=s.post(B+f'/trips/{tid}/automation/schedule',json={})
st1=one(f"select status from emails where id={eid1}")
check('1. An email stopped on its own stays stopped when scheduling again (and the toast says so)', st1=='cancelled' and r.json()['result'].get('stoppedKept',0)>=1, {'status':st1,'result':r.json()['result']})
a=s.get(B+f'/trips/{tid}/automation').json(); ns=a.get('notScheduled',[])
check('1. "Not scheduled" lists each skipped step with the reason', ns and all(x['reason'] for x in ns), ns[:3])
# 3. dashboard commission card
d=s.get(B+'/dashboard/analytics?period=12m').json()
bk=sql("select b.id from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null where b.status<>'cancelled' and b.currency='USD'")
inper=json.loads(php("echo json_encode(1);"))
exp=float(one("select round(coalesce(sum(case when cm.id is not null then cm.expected+cm.adjustments_total else b.commission_expected end),0),2) from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null left join commissions cm on cm.booking_id=b.id and cm.reversed_at is null where b.status<>'cancelled' and b.currency='USD' and coalesce(json_unquote(json_extract(b.details_json,'$.bookedOn')), json_unquote(json_extract(b.details_json,'$.bookingDate')), date(b.created_at)) between '%s' and '%s'"%(d['from'], d['to'])))
check('3. Dashboard Commission card = expected commission on the same bookings as Sales volume (incl. the $400 Micato booking)', abs(float(d['commission']['expected'])-exp)<0.01 and abs(float(d['commission']['expected'])-float(d['kpis']['commissionOnSales']))<0.01 and float(d['commission']['expected'])>=400, {'card':d['commission']['expected'],'onSales':d['kpis']['commissionOnSales'],'bookings':exp})
# 5. $500 client payment on a trip invoice with no booking picked
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check (TEST)'}})
sm0=s.get(B+f'/trips/{tid}/summary').json(); fd0=float(s.get(B+'/finance/dashboard').json()['metrics']['paymentsRecorded']['converted']['total'])
iid=s.post(B+'/invoices',json={'tripId':tid,'contactId':cid,'currency':'USD','dueDate':'2027-12-15','lines':[{'description':'TEST deposit','quantity':'1','unitPrice':'500.00'}]}).json()['invoice']['id']
s.post(B+f'/invoices/{iid}/issue',json={'dueDate':'2027-12-15'})
tomorrow=time.strftime('%Y-%m-%d', time.gmtime(time.time()+12*3600))  # a Manila "today" can be UTC tomorrow
r=s.post(B+'/payments',json={'invoiceId':iid,'amount':'500.00','method':'check','receivedOn':tomorrow,'reference':'TEST 500'},headers={'Idempotency-Key':'t54p-%d'%time.time()})
sm=s.get(B+f'/trips/{tid}/summary').json(); fd=float(s.get(B+'/finance/dashboard').json()['metrics']['paymentsRecorded']['converted']['total']); bkk=s.get(B+'/bookings/'+one(f"select id from bookings where trip_id={tid}")).json()['booking']
check('5. $500 paid on a trip invoice (no booking picked): trip Paid +500 and balance -500', r.ok and abs(float(sm['paid'])-float(sm0['paid'])-500)<0.01 and abs(float(sm0['balance'])-float(sm['balance'])-500)<0.01, {'paid':[sm0['paid'],sm['paid']],'balance':[sm0['balance'],sm['balance']]})
check('5. The booking\'s Balance due follows too (only booking on the trip)', abs(bkk['balanceDue']-3500)<0.01, {k:bkk[k] for k in ('paid','balanceDue','paidSource')})
check('5. Finance dashboard "Payments recorded" includes it (dated today in Manila), unverified or not', abs(fd-fd0-500)<0.01, {'before':fd0,'after':fd})
s.post(B+f'/trips/{tid}/automation/stop',json={}); hold_jobs(tid); sql("update workflows set status='draft' where id=52")
done()
