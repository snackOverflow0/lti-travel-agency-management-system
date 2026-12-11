# 1.11.53 self-check: client view (publish, trip link without sign-in, Limited travelers). TEST data only, nothing emailed.
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login()
st=json.load(open('/tmp/claude-0/t53/state.json')); tid=int(one("select trip_id from bookings where confirmation_number='99992105'"))
t=s.get(B+f'/trips/{tid}').json()['trip']
r=s.post(B+f'/trips/{tid}/publish',json={}); check('Publish the TEST trip', r.ok, r.text[:200])
lk=s.post(B+f'/trips/{tid}/share-link',json={}).json(); tok=lk['token'][1:]
anon=requests.get(B+f'/public/trips/{tok}'); it=anon.json().get('itinerary',{}) if anon.ok else {}
check('Trip link opens with no sign-in', anon.ok and it.get('title')==t['name'], {'status':anon.status_code,'title':it.get('title')})
check('Link shows the trip dates', it.get('startDate')==t['startDate'] and it.get('endDate')==t['endDate'], {k:it.get(k) for k in ('startDate','endDate')})
trav=sorted(it.get('travelers',[])); want=sorted([x.get('firstName','')+' '+x.get('lastName','') for x in t['travelers']])
check('Link shows the travelers (Robert and Suzanne Testrosa)', trav==want and any('Robert' in x for x in trav) and any('Suzanne' in x for x in trav), {'link':trav,'trip':want})
days=it.get('days',[]); check('Link shows the itinerary days (13, dated from the trip start)', len(days)==13 and days[0].get('date')==t['startDate'], {'days':len(days),'first':days[0].get('date') if days else None})
page=requests.get('http://127.0.0.1:8099/itinerary.html'); check('itinerary.html loads without sign-in', page.ok and 'itinerary.js' in page.text, page.status_code)
# Limited travelers (the client portal sign-in is closed, so clients see the trip link)
r=s.post(B+f'/trips/{tid}/share-link',json={'limited':True}).json(); ltok=r['token'][1:]
la=requests.get(B+f'/public/trips/{ltok}'); li=la.json().get('itinerary',{}) if la.ok else {}
check('Link for Limited travelers opens with no sign-in, same trip, dates and travelers', la.ok and li.get('title')==t['name'] and li.get('startDate')==t['startDate'] and sorted(li.get('travelers',[]))==want, {'status':la.status_code})
check('Link for Limited travelers: no prices, totals or payments (Pricing tab hidden)', li.get('pricingHidden') is True and li.get('bookings')==[] and float(li.get('total') or 0)==0 and not re.search(r'"(paid|balance|payments?)"', json.dumps(li)), {k:li.get(k) for k in ('pricingHidden','bookings','total')})
check('Full client link is a different link and still shows Pricing (for the primary traveler)', ltok!=tok and it.get('pricingHidden') is False and len(it.get('bookings',[]))>=1, {'bookings':len(it.get('bookings',[]))})
check('Neither link shows payments, balances or confirmation numbers', not re.search(r'"(paid|balance|payments?|confirmation\w*)"', json.dumps(it)) and '99992105' not in json.dumps(it), '')
js=requests.get('http://127.0.0.1:8099/share/itinerary.js?v=1.11.53').text
check('Client page hides the Pricing tab when the link is for Limited travelers', 'D.pricingHidden' in js, '')
pp=subprocess.run(['php','-r',"require '/tmp/claude-0/ltitest/lti_app/bootstrap.php'; echo json_encode(['ok'=>1]);"],capture_output=True,text=True)
done()
