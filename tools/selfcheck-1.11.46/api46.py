# 1.11.46 API self-check: item 3 (old -> new on an existing booking) and item 10 (Pre-Purchased credits saved with the import).
import json, requests, copy, random, subprocess
B='http://127.0.0.1:8099/api'; s=requests.Session(); s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
sql=lambda q: subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip()
R=[]
def check(n, ok, info=''): R.append(bool(ok)); print(('PASS ' if ok else 'FAIL ')+n+(' | '+json.dumps(info) if info!='' else ''))
D=json.load(open('/tmp/claude-0/t42/delarosa45.json')); P=json.load(open('/tmp/claude-0/t42/peters45.json'))
sql("UPDATE bookings SET confirmation_number=CONCAT('OLD',id,'-',confirmation_number) WHERE confirmation_number='10170412'")
D2=copy.deepcopy(D); D2['bookingNumber']='10170412'
for g,(f,l) in zip(D2['guests'],[('Paula','Peters'),('Stephen','Peters')]): g['first'],g['last'],g['full']=f,l,'MR '+f.upper()+' '+l.upper()
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
# 10. import statement + Pre-Purchased Items together -> credits and promo on the booking
r=s.post(B+'/statements/import',json={'docs':[D2,P],'choices':ch},headers={**H,'Idempotency-Key':'stmt-10170412-%d'%random.randint(1,10**9)}); j=r.json()
x=s.get(B+'/bookings/%d'%j['bookingId']).json()['booking']['extras']; cd=x.get('credits') or {}
check('10. After import: Viking SBC 500 and promo SBT26 on the booking, from the Pre-Purchased Items PDF', x['sbcViking']==500 and x['sbcCode']=='SBT26' and x['creditSrc']['sbcViking']=='Pre-Purchased Items PDF', {'sbcViking':x['sbcViking'],'sbcCode':x['sbcCode']})
check('10. Booking edit data: per guest, applied/remaining, status date, promo', [g['eligible'] for g in cd.get('sbcGuests',[])]==[250,250] and cd.get('sbcRemaining')==500 and cd.get('statusAsOf')=='2026-10-08' and cd['promo']['description']=='$500 SBC per stateroom')
# 3. re-upload onto the existing booking: old -> new
same=s.post(B+'/statements/preview',json={'docs':[D2,P],'choices':ch},headers=H).json()
check('3. Same PDFs again: mode update, nothing changes', same['mode']=='update' and same['changes']==[], same['changes'])
D3=copy.deepcopy(D2); D3['tripMate']='bought'; D3['tripMateGuests']=[{'name':'MRS PAULA PETERS','status':'bought','amount':199}]; D3['achPct']=3
P2=copy.deepcopy(P); P2['sbcViking']=750; P2['sbcCode']='SBT27'; P2['sbcPromo']={'code':'SBT27','description':'$750 SBC per stateroom','shared':True,'complimentary':True}
chg=s.post(B+'/statements/preview',json={'docs':[D3,P2],'choices':ch},headers=H).json()['changes']
got={c['field']:(c['old'],c['new']) for c in chg}
print('   ', got)
check('3. Changed PDFs: old -> new listed for TripMate, eCheck, Viking SBC and promo code', got.get('tripMate')==('declined','bought') and got.get('sbcViking')==(500,750) and got.get('sbcCode')==('SBT26','SBT27') and 'achPct' in got)
check('3. Preview saves nothing', s.get(B+'/bookings/%d'%j['bookingId']).json()['booking']['extras']['sbcViking']==500)
s.post(B+'/trips/%d/archive'%j['tripId'],json={},headers=H)
print('\n%d/%d passed' % (sum(R), len(R)))
