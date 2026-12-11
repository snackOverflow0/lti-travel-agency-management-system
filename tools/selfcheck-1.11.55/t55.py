# 1.11.55 self-check (test copy only; TEST addresses, nothing is sent: no mail transport). NOT RUN YET: needs the local test copy (MySQL + php -S on :8099).
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login()
# F1: steps turned off for every booking are listed with names, and can be turned back on (one or all)
off=s.get(B+'/statements/step-off').json()
check('F1. GET /statements/step-off lists each turned-off step with a name', all(x.get('name') for x in off.get('items',[])), off.get('items',[])[:3])
if off.get('off'):
    k=off['off'][0]; r=s.put(B+'/statements/step-off',json={'key':k,'off':False})
    check('F1. Turn back on removes the step from the list', r.ok and k not in r.json()['off'], r.json())
    s.put(B+'/statements/step-off',json={'key':k,'off':True})
    r=s.put(B+'/statements/step-off',json={'keys':off['off'],'off':False})
    check('F1. Turn all back on clears the list', r.ok and r.json()['off']==[], r.json())
    for k in off['off']: s.put(B+'/statements/step-off',json={'key':k,'off':True})
# F2: a manual booking with a final payment date schedules the 30/14/7-day notices
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Micato F2%'")
sup=one("select id from suppliers where name='TEST Micato Safaris'")
cid=int(one("select id from contacts where email='chloe+t54@example.com' and deleted_at is null order by id desc limit 1"))
t=s.post(B+'/trips',json={'name':'TEST Micato F2','primaryContactId':cid,'status':'Planning','tags':['RIVERS']}).json()['trip']; tid=t['id']
b=s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-MIC-F2','startDate':'2028-06-10','endDate':'2028-06-20','amount':'4000.00','commissionRate':'10','status':'confirmed','finalPaymentDate':'2028-03-10'}).json()['booking']
check('F2. The booking keeps its Final payment due date', b.get('finalPaymentDate')=='2028-03-10', b.get('finalPaymentDate'))
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); ns=s.get(B+f'/trips/{tid}/automation').json().get('notScheduled',[])
check('F2. No step skipped for "No final payment date"', not [x for x in ns if 'final payment date' in x['reason'].lower()], ns)
# F3: Booked on a trip with an email set: the unfiled "1. BOOKING CONFIRMATION" is skipped at once, no email
tr=s.get(B+f'/trips/{tid}').json()['trip']; s.put(B+f'/trips/{tid}',json={'status':'Booked','version':tr['version']})
a=s.get(B+f'/trips/{tid}/automation').json()
check('F3. The booking confirmation workflow shows as skipped at once', any('BOOKING CONFIRMATION' in x['workflow'].upper() and x['status']=='skipped' for x in a['runs']), a['runs'])
check('F3. No confirmation email from the workflow', one(f"select count(*) from emails where trip_id={tid} and workflow_execution_id is not null")=='0')
# F4: TEST items are ticked
td=s.get(B+'/admin/test-data').json()
check('F4. The TEST Micato F2 trip is ticked', any(x['id']==tid and x['suggested'] for x in td['trips']), [x for x in td['trips'] if x['id']==tid])
check('F4. Its TEST-… booking is ticked', any(x['number']=='TEST-MIC-F2' and x['suggested'] for x in td['bookings']))
# M4: typed field names are fields
php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True).stdout
out=php("echo \\LTI\\Template::fromTern('[Invoice number] [Invoice balance] [Balance due]');")
check('M4. Typed [Invoice number] / [Invoice balance] / [Balance due] become fields', out.strip()=='{{invoice.number}} {{invoice.balance}} {{booking.balance}}', out)
# M6: commission invoice above what is owed is refused
r=s.post(B+'/commission-invoices',json={'bookingId':b['id'],'amount':'999999','issue':False})
check('M6. Commission invoice above what is owed is refused', r.status_code==422 and ('owed' in r.text), r.text[:200])
done()
