# 1.11.45 self-check: every field of "Protection, discounts and credits", with its value and where it came from.
import json, requests, copy, subprocess, sys
B='http://127.0.0.1:8099/api'; s=requests.Session()
s.post(B+'/auth/login',json={'email':'owner@test.local','password':'TestPassword123!'}); H={'X-CSRF-Token':s.get(B+'/auth/me').json()['csrf']}
R=[]
def check(n, ok, info=''): R.append(ok); print(('PASS ' if ok else 'FAIL ')+n+(' | '+str(info) if info!='' else ''))
FIELDS=[('tripMate','Viking travel protection (TripMate)'),('achPct','eCheck/ACH discount (%)'),('sbcViking','Viking shipboard credit'),('sbcSilver','Silver beverage package and gratuities'),('sbcCode','Viking promotion code'),('sbcLti','LTI shipboard credit'),('sbcOnboard','New onboard booking credit'),('sbcFcv','LTI FCV')]
def show(b):
    sbc=b.get('sbc') or {}; v={'tripMate':b.get('tripMate'),'achPct':b.get('achPct'),'sbcViking':sbc.get('viking'),'sbcCode':sbc.get('vikingCode'),'sbcLti':sbc.get('lti'),'sbcOnboard':sbc.get('onboard'),'sbcFcv':sbc.get('fcv')}
    for k,l in FIELDS: print('   %-38s %-14s %s' % (l, json.dumps(v[k]), (b.get('creditSrc') or {}).get(k)))
    return v
ch={'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1}
D=json.load(open('/tmp/claude-0/t42/delarosa45.json')); P=json.load(open('/tmp/claude-0/t42/peters45.json'))
s.put(B+'/settings/credit-rules',json={'rules':{k:{'enabled':False,'amount':0} for k in ('sbcLti','sbcOnboard','sbcFcv')}},headers=H)
print('\n== DELAROSA agency statement (LTI rules off)')
b=s.post(B+'/statements/preview',json={'docs':[D],'choices':ch},headers=H).json()['booking']; v=show(b); cs=b['creditSrc']
check('TripMate = declined, from agency statement', v['tripMate']=='declined' and cs['tripMate']=='agency statement')
check('TripMate per guest: both declined', [g['status'] for g in b['credits']['tripMateGuests']]==['declined','declined'], b['credits']['tripMateGuests'])
check('eCheck = 2 from agency statement', v['achPct']==2 and cs['achPct']=='agency statement')
check('Viking SBC / promo / LTI SBC / onboard / FCV = Not found', all(cs[k]=='Not found in the uploaded PDFs' for k in ('sbcViking','sbcCode','sbcLti','sbcOnboard','sbcFcv')))
check('Fare codes read (DN26)', any('DN26' in c for c in b['credits']['fareCodes']), b['credits']['fareCodes'])
check('Grand total still 11462.08, no mismatch', b['total']==11462.08 and 'total' not in b['uncertain'])
print('\n== DELAROSA with LTI rules on (FCV $100 per guest for RIVERS, onboard $250 per booking, LTI SBC off)')
s.put(B+'/settings/credit-rules',json={'rules':{'sbcFcv':{'enabled':True,'amount':100,'per':'guest','folders':['RIVERS']},'sbcOnboard':{'enabled':True,'amount':250,'per':'booking'},'sbcLti':{'enabled':False,'amount':50}}},headers=H)
b=s.post(B+'/statements/preview',json={'docs':[D],'choices':ch},headers=H).json()['booking']; v=show(b); cs=b['creditSrc']
check('LTI FCV = 200 From: LTI rule', v['sbcFcv']==200 and cs['sbcFcv']=='LTI rule')
check('Onboard credit = 250 From: LTI rule', v['sbcOnboard']==250 and cs['sbcOnboard']=='LTI rule')
check('LTI SBC rule off -> Not found', v['sbcLti'] is None and cs['sbcLti']=='Not found in the uploaded PDFs')
b=s.post(B+'/statements/preview',json={'docs':[D],'choices':{**ch,'edits':{'sbcFcv':75}}},headers=H).json()['booking']
check('Typed value wins over the rule', b['sbc']['fcv']==75 and b['creditSrc']['sbcFcv']=='Typed here')
s.put(B+'/settings/credit-rules',json={'rules':{k:{'enabled':False,'amount':0} for k in ('sbcLti','sbcOnboard','sbcFcv')}},headers=H)
print('\n== PETERS Pre-Purchased Items on its own, booking not in LTI')
mysql=lambda q: subprocess.run(['mysql','-ulti','-plti','lti','-N','-e',q],capture_output=True,text=True).stdout.strip()
mysql("UPDATE bookings SET confirmation_number=CONCAT('X',confirmation_number) WHERE confirmation_number='10170412'")
r=s.post(B+'/statements/credits/preview',json={'doc':P},headers=H)
check('Not in LTI -> "Booking 10170412 is not in LTI yet. Import its guest statement first."', r.status_code==404 and 'not in LTI yet. Import its guest statement first' in r.text, r.json().get('error'))
r=s.post(B+'/statements/preview',json={'docs':[P],'choices':ch},headers=H)
check('Import screen with only that PDF gives the same message (not "None of these files")', r.status_code==422 and 'not in LTI yet' in r.text)
print('\n== PETERS together with a statement for booking 10170412 (new import)')
D2=copy.deepcopy(D); D2['bookingNumber']='10170412'; D2['stateroom']='304'
for g,(f,l) in zip(D2['guests'],[('Paula','Peters'),('Stephen','Peters')]): g['first'],g['last'],g['full']=f,l,'MR '+f.upper()+' '+l.upper()
b=s.post(B+'/statements/preview',json={'docs':[D2,P],'choices':ch},headers=H).json()['booking']; v=show(b); cs=b['creditSrc']; cd=b['credits']
check('Viking SBC = 500 from Pre-Purchased Items PDF', v['sbcViking']==500 and cs['sbcViking']=='Pre-Purchased Items PDF')
check('Per guest 250 + 250, applied 0, remaining 500', [g['eligible'] for g in cd['sbcGuests']]==[250,250] and cd['sbcApplied']==0 and cd['sbcRemaining']==500, cd['sbcGuests'])
check('Promo SBT26 "$500 SBC per stateroom", Shared Yes, Complimentary Yes', v['sbcCode']=='SBT26' and cd['promo']['description']=='$500 SBC per stateroom' and cd['promo']['shared'] and cd['promo']['complimentary'])
check('Status on booking as of 2026-10-08', cd['statusAsOf']=='2026-10-08')
r=s.post(B+'/statements/import',json={'docs':[D2],'choices':ch},headers={**H,'Idempotency-Key':'stmt-10170412-t45'+str(__import__('random').randint(100000,999999))}); imp=r.json()
check('Statement-only import of 10170412 (no credits yet)', r.ok, imp.get('error',''))
print('\n== PETERS on its own, booking now in LTI: old -> new preview, then apply')
pv=s.post(B+'/statements/credits/preview',json={'doc':P},headers=H).json()
print('   old', pv['old']); print('   new', pv['new'])
check('Preview shows old (none) -> new 500 / SBT26', pv['old']['sbcViking'] in (None,0) and pv['new']['sbcViking']==500 and pv['new']['sbcCode']=='SBT26')
ap=s.post(B+'/statements/credits/apply',json={'doc':P},headers=H).json()
bk=s.get(B+'/bookings/%d'%ap['bookingId']).json()['booking']; x=bk['extras']
check('Apply: only credit fields changed', set(ap['changed'])<= {'sbcViking','sbcCode','sbcApplied','sbcRemaining','sbcPurchased','statusAsOf','promo'} and x['sbcViking']==500 and x['sbcCode']=='SBT26', ap['changed'])
check('Booking edit shows the source', (x.get('creditSrc') or {}).get('sbcViking')=='Pre-Purchased Items PDF', x.get('creditSrc'))
check('TripMate on the booking still declined', x['tripMate']=='declined')
s.post(B+'/trips/%d/archive'%ap['tripId'],json={},headers=H)
print('\n%d/%d passed' % (sum(R), len(R)))
