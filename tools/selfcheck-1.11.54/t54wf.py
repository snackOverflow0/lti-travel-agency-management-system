import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login(); php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True)
sup=one("select id from suppliers where name='TEST Micato Safaris'"); cid=int(one("select id from contacts where email='chloe+t54@example.com' and deleted_at is null order by id desc limit 1"))
t=s.post(B+'/trips',json={'name':'TEST Micato Tanzania - Testrosa Micato','primaryContactId':cid,'status':'Planning','startDate':'2028-03-01','endDate':'2028-03-10'}).json()['trip']; tid=t['id']
s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-MIC-2','startDate':'2028-03-01','endDate':'2028-03-10','amount':'4000.00','commissionRate':'10','status':'confirmed'})
sql("update workflows set status='active', activated_at=now() - interval 1 day where id=7")
tr=s.get(B+f'/trips/{tid}').json()['trip']; s.put(B+f'/trips/{tid}',json={'status':'Booked','version':tr['version']})
runs=s.get(B+f'/trips/{tid}/automation').json()['runs']; print('runs', [(r['workflow'],r['status']) for r in runs])
for r in runs:
    if r['status']=='pending': print(php(f"echo json_encode(\\LTI\\Workflow::run({r['id']}));").stdout[:300])
e=sql(f"select status, subject, replace(body,'\\n',' ') from emails where trip_id={tid} and workflow_execution_id is not null")
print(e[:1])
ok=e and 'viking' not in (e[0][1]+e[0][2]).lower()
check('Workflow email (no email set) on a Micato trip: no Viking text', ok, e[0][1] if e else None)
sql("update workflows set status='draft' where id=7"); hold_jobs(tid); sql(f"update emails set status='cancelled' where trip_id={tid}")
done()
