"""Create a TEST Viking trip with automation on, let the scheduler send the Booking Confirmation to the test address,
and print the status of every scheduled email (the drafts vs the ones that will send).

  python send_test_email.py <cookie> <to-address>
"""
import json
import sys
import time
import urllib.error
import urllib.request
import uuid

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
TO = sys.argv[2] if len(sys.argv) > 2 else "castelochristopher00@gmail.com"
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"
HDR = {"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA}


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
        with urllib.request.urlopen(req, timeout=90) as r:
            return r.status, json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        try:
            return e.code, json.loads(body)
        except Exception:
            return e.code, {"__error": body[:300]}


sys.stdout.reconfigure(encoding="utf-8", errors="replace")
c, me = call("GET", "/auth/me")
csrf = me["csrf"]
uid = me["user"]["id"]
print(f"signed in as {me['user']['fullName']} (user {uid})")

BN = "9999003"
doc = {
    "type": "statement", "copy": "client", "bookingNumber": BN, "ship": "Viking Kari",
    "cruiseName": "Paris & The Heart of Normandy", "embarkPort": "Paris", "disembarkPort": "Paris",
    "embarkDate": "2027-07-21", "disembarkDate": "2027-07-28", "stateroom": "309", "category": "Veranda Stateroom",
    "deposit": 500, "finalPaymentDate": "2027-03-11", "bookingDate": "2026-12-10",
    "total": 5999.0, "paid": 500.0, "tripMate": "declined", "currency": "USD",
    "guests": [{"title": "Mr", "first": "Test", "last": "Christopher", "email": TO,
                "phone": "(352) 555-0101", "total": 5999.0, "cruiseFare": 5999.0}],
    "attention": me["user"]["fullName"], "attentionEmail": me["user"]["email"],
}
choices = {"guests": [], "tripId": -1, "templateId": -1, "perDay": 4, "noAutomation": False,
           "edits": {"advisorId": uid}}

print(f"\n== import (automation on, guest email {TO})")
c, r = call("POST", "/statements/import", {"docs": [doc], "choices": choices}, csrf, {"Idempotency-Key": "mail-test-" + uuid.uuid4().hex})
print(f"   status {c}: trip={r.get('tripId')} booking={r.get('bookingId')} folder={r.get('folder')!r}")
trip_id, book_id = int(r.get("tripId") or 0), int(r.get("bookingId") or 0)
if not trip_id:
    print(json.dumps(r)[:600]); sys.exit(1)

time.sleep(2)
c, a = call("GET", f"/trips/{trip_id}/automation")
print(f"\n== scheduled on trip {trip_id} (folder {a.get('folder')})")
rows = a.get("emails") or []
for e in rows:
    when = (e.get("scheduledAt") or "")[:16]
    print(f"   {str(e.get('step') or '-'):16} {str(e.get('status')):10} {when:16} {str(e.get('subject'))[:62]}")

print("\n== not scheduled (skipped steps):")
for s in (a.get("notScheduled") or []):
    print(f"   {s.get('key',''):16} {str(s.get('name'))[:48]:48} {str(s.get('reason'))[:60]}")

# run the scheduler until the send attempt happened
print("\n== scheduler")
for attempt in range(6):
    c, t = call("POST", "/scheduler/tick", {}, csrf)
    print(f"   tick {attempt + 1}: {json.dumps(t)[:220]}")
    if t.get("ran"):
        res = t.get("result") or {}
        if res.get("emails") or res.get("sent"):
            break
    time.sleep(20)

print("\n== after the scheduler")
c, a2 = call("GET", f"/trips/{trip_id}/automation")
for e in (a2.get("emails") or []):
    if e.get("step") in ("sop:booking", None) or "booked" in str(e.get("subject", "")).lower():
        print(f"   {e.get('step')} {e.get('status'):10} sentAt={e.get('sentAt')} err={e.get('error')}  {str(e.get('subject'))[:60]}")
print(f"\nTRIP_ID={trip_id} BOOKING_ID={book_id}")
