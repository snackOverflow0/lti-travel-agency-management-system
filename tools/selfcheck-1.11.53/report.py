# 1.11.53 self-check: Reporting and Dashboard totals match the bookings; TEST data stops counting once removed. Test copy only.
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login(); today=time.strftime('%Y-%m-%d'); y0=today[:4]+'-01-01'
php=lambda code: subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; "+code],capture_output=True,text=True).stdout
def expected():
    rows=sql("select b.id, b.amount, b.commission_expected, b.currency, date(b.created_at), ifnull(json_unquote(json_extract(b.details_json,'$.bookingDate')),'x'), ifnull(json_unquote(json_extract(b.details_json,'$.bookedOn')),'x') from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null where b.status<>'cancelled'")
    ytd=[r for r in rows if r[3]=='USD' and y0 <= ((r[6] if r[6] not in ('x','null') else '') or (r[5] if r[5] not in ('x','null') else '') or r[4]) <= today]
    bal=float(php("$t=0; foreach (\\LTI\\Db::all(\"SELECT b.id FROM bookings b JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL WHERE b.status<>'cancelled'\") as $r) $t += \\LTI\\Controllers\\BookingController::paidFor((int)$r['id'])['balanceDue']; echo round($t,2);") or 0)
    rec=float(one(f"select coalesce(sum(r.amount),0) from commission_receipts r join commissions c on c.id=r.commission_id join bookings b on b.id=c.booking_id join trips t on t.id=b.trip_id and t.deleted_at is null where r.status='recorded' and c.reversed_at is null and b.status<>'cancelled' and r.received_on between '{y0}' and '{today}'"))
    return {'sales':round(sum(float(r[1]) for r in ytd),2),'n':len(ytd),'comm':round(sum(float(r[2]) for r in ytd),2),'sold':round(sum(float(r[1]) for r in rows),2),'count':len(rows),'balance':round(bal,2),'received':round(rec,2)}
def snap():
    d=s.get(B+'/dashboard/analytics?period=ytd').json(); a=s.get(B+'/dashboard/advisors').json()['totals']; rp=s.get(B+f'/finance/reports?name=bookings&from=2000-01-01&to=2099-12-31').json()['rows']
    return {'sales':d['kpis']['bookedSales'],'n':d['kpis']['bookings'],'comm':d['kpis']['commissionOnSales'],'received':(d.get('commission') or {}).get('received'),'open':(d.get('receivables') or {}).get('open'),
            'sold':float(a['totalSold']),'count':a['bookings'],'balance':float(a['balance']),'upcoming':[x['name'] for x in d.get('upcoming',[])],'report':rp}
E=expected(); S=snap()
check('Dashboard: booked sales and number of bookings (this year) match the bookings', abs(S['sales']-E['sales'])<0.01 and S['n']==E['n'], {'dashboard':[S['sales'],S['n']],'bookings':[E['sales'],E['n']]})
check('Dashboard: commission on sales matches the bookings', abs(S['comm']-E['comm'])<0.01, {'dashboard':S['comm'],'bookings':E['comm']})
check('Dashboard: commission received matches the receipts', abs(float(S['received'] or 0)-E['received'])<0.01, {'dashboard':S['received'],'receipts':E['received']})
check('Advisors table: total sold, bookings and balance match the bookings', abs(S['sold']-E['sold'])<0.01 and S['count']==E['count'] and abs(S['balance']-E['balance'])<0.01, {'advisors':[S['sold'],S['count'],S['balance']],'bookings':[E['sold'],E['count'],E['balance']]})
live=set(r[0] for r in sql("select b.confirmation_number from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null"))
check('Bookings report: only bookings on trips that exist (no deleted trips)', all(r['ConfNumber'] in live or r['ConfNumber'] is None for r in S['report']), [r['ConfNumber'] for r in S['report'] if r['ConfNumber'] not in live][:5])
tb=sql("select b.id, b.amount, b.commission_expected from bookings b join trips t on t.id=b.trip_id and t.deleted_at is null where b.status<>'cancelled' and (b.confirmation_number like '9999%' or b.confirmation_number like 'TEST-%' or t.name like 'TEST%' or t.name like '%Testrosa%')")
check('Setup: TEST bookings are counted before removal', len(tb)>=2, [r[0] for r in tb])
# remove the test data (Settings › Maintenance › Remove test data)
L=s.get(B+'/admin/test-data').json()
T=[x['id'] for x in L['trips'] if x['suggested'] or x['name'].startswith('TEST Azamara')]; Bk=[x['id'] for x in L['bookings'] if x['suggested'] or (x['tripId'] in T)]; C=[x['id'] for x in L['contacts'] if x['suggested']]
rm=s.post(B+'/admin/test-data/remove',json={'trips':T,'bookings':Bk,'contacts':C,'confirm':'DELETE'},headers={'Idempotency-Key':'t53rm-%d'%time.time()})
check('Remove test data runs', rm.ok, rm.text[:300])
E2=expected(); S2=snap()
check('After removal: dashboard booked sales drop to the remaining bookings', abs(S2['sales']-E2['sales'])<0.01 and S2['n']==E2['n'] and S2['sales']<S['sales'], {'before':S['sales'],'after':S2['sales'],'bookings now':E2['sales']})
check('After removal: commission received no longer counts TEST receipts', abs(float(S2['received'] or 0)-E2['received'])<0.01 and float(S2['received'] or 0) < float(S['received'] or 0)+0.001, {'before':S['received'],'after':S2['received']})
check('After removal: open invoices no longer include TEST invoices', float(S2['open'] or 0) <= float(S['open'] or 0) and not one("select count(*) from invoices i join bookings b on b.id=i.booking_id where b.confirmation_number like '9999%'").strip('0'), {'before':S['open'],'after':S2['open']})
check('After removal: advisors table matches the remaining bookings', abs(S2['sold']-E2['sold'])<0.01 and S2['count']==E2['count'] and abs(S2['balance']-E2['balance'])<0.01, {'advisors':[S2['sold'],S2['count']],'bookings':[E2['sold'],E2['count']]})
check('After removal: no TEST / Testrosa trips in Upcoming or in the bookings report', not [x for x in S2['upcoming'] if 'Testrosa' in x or x.startswith('TEST')] and not [r for r in S2['report'] if str(r['ConfNumber']).startswith('9999') or str(r['ConfNumber']).startswith('TEST')], {'upcoming':S2['upcoming']})
# a trip deleted with "Delete trip" stops counting too
cid=one("select id from contacts where deleted_at is null order by id limit 1")
t=s.post(B+'/trips',json={'name':'TEST Delete check','startDate':'2027-03-01','endDate':'2027-03-08','status':'Planning'}).json()['trip']
s.post(B+'/bookings',json={'tripId':t['id'],'category':'tour','confirmationNumber':'TEST-DEL-1','amount':'1234.00','startDate':'2027-03-01'})
mid=snap(); s.post(B+f"/trips/{t['id']}/delete",json={'confirm':'DELETE','reason':'TEST'}); aft=snap()
check('"Delete trip": its booking stops counting on the dashboard and in reports', abs(mid['sold']-1234-aft['sold'])<0.01 and not [r for r in aft['report'] if r['ConfNumber']=='TEST-DEL-1'], {'with':mid['sold'],'after delete':aft['sold']})
done()
