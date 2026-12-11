# 1.11.53 self-check: commission (expected 18/5/12, split, commission invoice, commission totals). TEST data only.
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login(); reset_finance()
def imp(mod, bn):
    D=copy.deepcopy(json.load(open('/tmp/claude-0/t42/delarosa45.json'))); D['bookingNumber']=bn; mod(D)
    for g,(f,l,full) in zip(D['guests'],[('Robert','Testrosa','MR ROBERT ERIC TESTROSA'),('Suzanne','Testrosa','MRS SUZANNE S TESTROSA')]): g['first'],g['last'],g['full'],g['email']=f,l,full,'chloe+t53@example.com'
    sql("update trips set deleted_at=now() where deleted_at is null and id in (select trip_id from bookings where confirmation_number='"+bn+"')"); sql("delete from idempotency_keys")
    return s.post(B+'/statements/import',json={'docs':[D],'choices':{'perDay':4,'edits':{},'guests':{},'tripId':-1,'templateId':-1,'schedule':False,'automationConfirmed':True}},headers={'Idempotency-Key':'t53c-%s-%d'%(bn,time.time())}).json()
# A) agency statement: commission printed (18% cruise + 5% air)
j=imp(lambda D: None, '99992105'); tid,bid=j['tripId'],j['bookingId']; hold_jobs(tid)
bk=s.get(B+f'/bookings/{bid}').json()['booking']
calc=round(2*(4799*0.18+1049*0.05),2)
check('Agency statement: expected commission = statement (18% of 4,799 + 5% of 1,049 per guest = 1,832.54)', abs(bk['commissionExpected']-1832.54)<0.01 and abs(calc-1832.54)<0.01, {'booking':bk['commissionExpected'],'18/5 calc':calc})
check('Advisor / agency split adds up (default 50/50)', abs(bk['advisorShareAmount']+bk['agencyShareAmount']-bk['commissionExpected'])<0.01 and abs(bk['advisorShareAmount']-bk['commissionExpected']*bk['advisorSharePct']/100)<0.02, {k:bk[k] for k in ('advisorSharePct','advisorShareAmount','agencyShareAmount')})
sm=s.get(B+f'/trips/{tid}/summary').json()
check('Trip overview: Expected commission and advisor share match the booking', abs(float(sm['commissionExpected'])-1832.54)<0.01 and abs(float(sm['advisorShare'])-bk['advisorShareAmount'])<0.01, {k:sm[k] for k in ('commissionExpected','advisorShare','advisorSharePct')})
# B) guest copy with no commission line + a 500 extension: 18% cruise + 5% air + 12% add-ons
def guestcopy(D):
    D['copy']='guest'; D['commission']=None
    for g in D['guests']: g['commission']=None; g['rates']={}; g['total']=g['cruiseTotal']+g['airTotal']+500
    D['commissionRates']={}; D['total']=D['total']+1000; D['addOns']=['Prague Extension']; D['cruiseName']='Grand European Tour'
j2=imp(guestcopy,'99992106'); tid2,bid2=j2['tripId'],j2['bookingId']; hold_jobs(tid2)
bk2=s.get(B+f'/bookings/{bid2}').json()['booking']; exp2=round(2*(4799*0.18+1049*0.05+500*0.12),2)
check('Guest copy without a commission line: 18%% cruise + 5%% air + 12%% add-ons (= %.2f)'%exp2, abs(bk2['commissionExpected']-exp2)<0.01, {'booking':bk2['commissionExpected'],'expected':exp2})
# C) commission invoice
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check (TEST)'}}); s.put(B+'/invoicing/commission-invoicing',json={'enabled':True})
cb=s.get(B+'/commission-invoices/bookings').json(); rows=cb.get('items',cb if isinstance(cb,list) else [])
mine=[x for x in rows if (x.get('id') or x.get('bookingId'))==bid]
check('Commission invoices: the TEST booking is listed with what is still owed', mine and abs(float(mine[0]['due'])-1832.54)<0.01 and mine[0]['canInvoice'], mine[:1] or rows[:1])
r=s.post(B+'/commission-invoices',json={'bookingId':bid,'amount':'1832.54'}); ci=r.json().get('invoice',{})
check('Commission invoice: created and issued to the supplier for 1,832.54', r.ok and ci.get('status')=='issued' and abs(float(ci.get('total',0))-1832.54)<0.01 and ci.get('recipientType')=='supplier', r.text[:300])
r=s.post(B+'/payments',json={'invoiceId':ci.get('id'),'amount':'1000.00','method':'check','reference':'TEST VIKING COMM'},headers={'Idempotency-Key':'t53cp-%d'%time.time()})
check('Commission invoice payment (1,000) recorded', r.ok, r.text[:300])
sm2=s.get(B+f'/trips/{tid}/summary').json(); bk3=s.get(B+f'/bookings/{bid}').json()['booking']
check('Trip: commission received 1,000; client Paid / balance NOT changed by the commission payment', abs(float(sm2['commissionReceived'])-1000)<0.01 and abs(bk3['paid']-bk['paid'])<0.01 and abs(bk3['balanceDue']-bk['balanceDue'])<0.01, {'received':sm2['commissionReceived'],'booking paid before':bk['paid'],'after':bk3['paid'],'trip bookings':sm2['bookings']})
cl=s.get(B+f'/commissions?bookingId={bid}').json()['items']
check('Commission record: expected 1,832.54, received 1,000', cl and abs(float(cl[0]['agencyExpected'])-1832.54)<0.01 and abs(float(cl[0]['agencyReceived'])-1000)<0.01, cl[:1])
my=s.get(B+'/accounting/my-bookings').json()['items']; m1=[x for x in my if x['id']==bid]; m2=[x for x in my if x['id']==bid2]
check('Commission page: TEST bookings show est. commission and received (partial)', m1 and abs(float(m1[0]['estCommission'])-1832.54)<0.01 and abs(float(m1[0]['received'])-1000)<0.01 and m1[0]['status']=='partial' and m2 and abs(float(m2[0]['estCommission'])-exp2)<0.01, {'b1':m1[:1],'b2':m2[:1]})
tot_api=round(sum(float(x['estCommission']) for x in my if x['status']!='canceled'),2)
tot_db=float(one("select round(sum(coalesce(c.expected+c.adjustments_total, b.commission_expected)),2) from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null left join commissions c on c.booking_id=b.id and c.reversed_at is null where (b.agent_id=1 or (b.agent_id is null and t.owner_id=1)) and b.status<>'cancelled'") or 0)
check('Commission page total = sum of the bookings (owner)', abs(tot_api-tot_db)<0.05, {'page':tot_api,'db':tot_db})
json.dump({'tid':tid,'bid':bid,'tid2':tid2,'bid2':bid2,'ci':ci.get('id')}, open('/tmp/claude-0/t53/comm_state.json','w'))
r=s.post(B+'/commission-invoices',json={'bookingId':bid,'amount':'1832.54'})
check('Commission invoice: refuses to invoice more than is still owed', r.status_code==422 and ('still owed' in json.dumps(r.json()) or 'Nothing is owed' in json.dumps(r.json())), r.text[:250])
done()
