"""Write-path test on the live site: import a TEST booking with a Silver amount, save it from Edit booking, then remove it.

Nothing else is touched: the booking number is 9999002 and the guest is "Test Scratch", so the app's own
Settings > Maintenance > Remove test data finds exactly these rows, and the removal step passes only those ids.

  python test_write_paths.py <cookie>
"""
import json
import sys
import urllib.error
import urllib.request
import uuid

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"
HDR = {"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA}
OK = 0
FAIL = 0


def call(method, path, payload=None, csrf=None, extra=None):
    data = json.dumps(payload).encode() if payload is not None else None
    h = dict(HDR)
    if data:
        h["Content-Type"] = "application/json"
    if csrf:
        h["X-CSRF-Token"] = csrf
    for k, v in (extra or {}).items():
        h[k] = v
    req = urllib.request.Request(BASE + path, data=data, headers=h, method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        try:
            return e.code, json.loads(body)
        except Exception:
            return e.code, {"__error": body[:400]}


def check(name, cond, info=""):
    global OK, FAIL
    if cond:
        OK += 1
    else:
        FAIL += 1
    print(("PASS " if cond else "FAIL ") + name + (f" | {info}" if info else ""))


sys.stdout.reconfigure(encoding="utf-8", errors="replace")

c, me = call("GET", "/auth/me")
if c != 200:
    print("not signed in", c, me)
    sys.exit(1)
csrf = me["csrf"]
print(f"signed in as {me['user']['fullName']}\n")

BN = "9999002"
doc = {
    "type": "statement", "copy": "client", "bookingNumber": BN, "ship": "Viking Kari",
    "cruiseName": "Paris & The Heart of Normandy", "embarkDate": "2029-07-21", "disembarkDate": "2029-07-28",
    "stateroom": "309", "category": "Veranda Stateroom", "deposit": 500, "finalPaymentDate": "2029-03-11",
    "total": 5999.0, "paid": 0.0, "tripMate": "declined", "currency": "USD",
    "guests": [{"title": "Mr", "first": "Test", "last": "Scratch", "email": "castelochristopher00@gmail.com",
                "total": 5999.0, "cruiseFare": 5999.0}],
    "sbcSilver": 560.0,
}
choices = {"guests": [], "tripId": -1, "templateId": -1, "perDay": 4, "edits": {}, "noAutomation": True}

print("== 1. import (no automation, so nothing is scheduled or sent)")
c, r = call("POST", "/statements/import", {"docs": [doc], "choices": choices}, csrf, {"Idempotency-Key": "silver-test-" + uuid.uuid4().hex})
check("the import succeeded", c in (200, 201), f"{c} {json.dumps(r)[:200]}")
trip_id = int(r.get("tripId") or 0)
book_id = int(r.get("bookingId") or 0)
check("a trip and a booking were created", trip_id > 0 and book_id > 0, f"trip={trip_id} booking={book_id} created={r.get('tripCreated')}/{r.get('bookingCreated')}")
print(f"   contactsCreated={r.get('contactsCreated')} folder={r.get('folder')!r}")

c, b = call("GET", f"/bookings/{book_id}")
bk = b.get("booking") or {}
ex = bk.get("extras") or {}
check("the imported booking carries sbcSilver = 560", ex.get("sbcSilver") == 560.0, f"extras.sbcSilver={ex.get('sbcSilver')}")
check("and it says where it came from", (ex.get("creditSrc") or {}).get("sbcSilver") == "guest statement", json.dumps(ex.get("creditSrc")))
check("the other credit fields stay empty", ex.get("sbcViking") is None and (ex.get("sbcCode") or "") == "", json.dumps({k: ex.get(k) for k in ("sbcViking", "sbcCode", "sbcLti", "sbcOnboard", "sbcFcv")}))

print("\n== 2. save from Edit booking (sends the field)")
extras = {k: ex.get(k) for k in ("tripMate", "achPct", "sbcViking", "sbcCode", "sbcLti", "sbcOnboard", "sbcFcv", "emailAll")}
extras["sbcSilver"] = 750
c, u1 = call("PUT", f"/bookings/{book_id}", {"version": bk.get("version"), "extras": extras}, csrf)
check("the save was accepted", c == 200, f"{c} {json.dumps(u1)[:160]}")
c, b2 = call("GET", f"/bookings/{book_id}")
ex2 = (b2.get("booking") or {}).get("extras") or {}
check("the new amount is stored (750)", ex2.get("sbcSilver") == 750.0, f"extras.sbcSilver={ex2.get('sbcSilver')}")
check("and marked as typed", (ex2.get("creditSrc") or {}).get("sbcSilver") == "Typed here", json.dumps(ex2.get("creditSrc")))

print("\n== 3. a save from a form that does not send the field keeps it")
extras2 = {k: ex2.get(k) for k in ("tripMate", "achPct", "sbcViking", "sbcCode", "sbcLti", "sbcOnboard", "sbcFcv", "emailAll")}
c, u2 = call("PUT", f"/bookings/{book_id}", {"version": (b2.get("booking") or {}).get("version"), "extras": extras2}, csrf)
check("the save was accepted", c == 200, f"{c} {json.dumps(u2)[:160]}")
c, b3 = call("GET", f"/bookings/{book_id}")
ex3 = (b3.get("booking") or {}).get("extras") or {}
check("the stored amount survived (750)", ex3.get("sbcSilver") == 750.0, f"extras.sbcSilver={ex3.get('sbcSilver')}")

print("\n== 4. cleanup with the app's own 'Remove test data'")
c, td = call("GET", "/admin/test-data")
check("the test-data list loads", c == 200, str(c))
trips = [t for t in (td.get("trips") or []) if int(t["id"]) == trip_id]
books = [x for x in (td.get("bookings") or []) if int(x["id"]) == book_id]
contacts = [x for x in (td.get("contacts") or []) if "Test Scratch" in (x.get("name") or "")]
print(f"   on the list: trips={len(trips)} bookings={len(books)} contacts=[{', '.join(str(x['id']) + ' ' + x['name'] for x in contacts)}]")
check("my trip, booking and contact are recognised as test data", bool(trips) and bool(books) and bool(contacts))

if trips or books or contacts:
    c, rm = call("POST", "/admin/test-data/remove",
                 {"confirm": "DELETE", "trips": [t["id"] for t in trips], "bookings": [x["id"] for x in books], "contacts": [x["id"] for x in contacts]}, csrf)
    check("the cleanup ran", c == 200, f"{c} {json.dumps(rm)[:200]}")
    print("   removed:", json.dumps((rm or {}).get("removed")))
    code_b, gone_b = call("GET", f"/bookings/{book_id}")
    code_t, gone_t = call("GET", f"/trips/{trip_id}")
    check("the test booking is gone (404)", code_b == 404, str(gone_b))
    check("the test trip is gone (404)", code_t == 404, str(gone_t))
    for x in contacts:
        cc, _ = call("GET", f"/contacts/{x['id']}")
        check(f"contact {x['id']} {x['name']} is gone", cc == 404, str(cc))

print(f"\n{OK}/{OK + FAIL} passed")
sys.exit(1 if FAIL else 0)
