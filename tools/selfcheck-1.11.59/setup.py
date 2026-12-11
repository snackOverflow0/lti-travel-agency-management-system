# TEST Micato tour trip with the RIVERS set scheduled (~20 rows). Test copy only.
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login()
sql("update trips set deleted_at=now() where deleted_at is null and name like 'TEST Micato L59%'")
sup=one("select id from suppliers where name='TEST Micato Safaris'")
if not sup: s.post(B+'/suppliers',json={'name':'TEST Micato Safaris','category':'cruise'}); sup=one("select id from suppliers where name='TEST Micato Safaris'")
cid=one("select id from contacts where email='chloe+t54@example.com' and deleted_at is null order by id desc limit 1")
if not cid: cid=s.post(B+'/contacts',json={'firstName':'Testrosa','lastName':'Micato','email':'chloe+t54@example.com'}).json()['contact']['id']
t=s.post(B+'/trips',json={'name':'TEST Micato L59 Kenya','primaryContactId':int(cid),'status':'Planning','tags':['RIVERS'],'startDate':'2028-06-10','endDate':'2028-06-20'}).json()['trip']; tid=t['id']
s.post(B+'/bookings',json={'tripId':tid,'supplierId':int(sup),'category':'tour','confirmationNumber':'TEST-MIC-L59','startDate':'2028-06-10','endDate':'2028-06-20','amount':'4000.00','commissionRate':'10','status':'confirmed','finalPaymentDate':'2028-03-10'})
r=s.post(B+f'/trips/{tid}/automation/schedule',json={}); print(r.text[:200], file=sys.stderr)
n=len([m for m in s.get(B+f'/trips/{tid}/automation').json()['emails'] if m['status'] in ('queued','draft')])
print(json.dumps({'tid':tid,'n':n}))
