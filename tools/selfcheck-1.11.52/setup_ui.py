import json, requests, copy, subprocess, time
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip()
D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); BN='9999%04d'%(int(time.time())%10000); D['bookingNumber']=BN
for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,'chloe+nv52@example.com'
sql("update trips set deleted_at=now() where name like '%Testrosa%' or name like '%Delarosa%' or name like '%Heart Of Normandy%'"); sql("delete from idempotency_keys")
j=s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':True,'automationConfirmed':True}},headers={**H,'Idempotency-Key':'nv52u-%s'%BN}).json(); tid=j['tripId']
eid=s.get(B+f'/trips/{tid}/next-voyage').json()['email']['id']; s.post(B+f'/emails/{eid}/cancel',headers=H)
print(json.dumps({'tid':tid,'eid':eid}))
