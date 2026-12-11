"""Read-only proof that the new Credits.php + StatementController.php are live.

POST /api/statements/preview writes nothing (it merges the documents and returns the booking it *would* create).
The synthetic statement below carries an sbcSilver line; only the 1.11.61g code reads it and puts it in sbc.silver.
"""
import json
import sys
import urllib.error
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"
HDR = {"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA}


def call(method, path, payload=None, csrf=None):
    data = json.dumps(payload).encode() if payload is not None else None
    h = dict(HDR)
    if data:
        h["Content-Type"] = "application/json"
    if csrf:
        h["X-CSRF-Token"] = csrf
    req = urllib.request.Request(BASE + path, data=data, headers=h, method=method)
    try:
        with urllib.request.urlopen(req, timeout=40) as r:
            return r.status, json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        return e.code, {"__error": e.read().decode("utf-8", "replace")[:400]}


sys.stdout.reconfigure(encoding="utf-8", errors="replace")

c, me = call("GET", "/auth/me")
if c != 200:
    print("auth failed", c, me); sys.exit(1)
csrf = me.get("csrf") or me.get("csrfToken")
print("signed in as", me["user"]["fullName"], "| csrf", (csrf or "")[:8] + "...")

doc = {
    "type": "statement", "copy": "client", "bookingNumber": "9999001", "ship": "Viking Kari",
    "cruiseName": "Paris & The Heart of Normandy", "embarkDate": "2027-07-21", "disembarkDate": "2027-07-28",
    "stateroom": "309", "category": "Veranda Stateroom", "deposit": 500, "finalPaymentDate": "2027-03-11",
    "total": 5999.0, "paid": 0.0, "tripMate": "declined", "currency": "USD",
    "guests": [{"title": "Mr", "first": "Silver", "last": "Cheque", "total": 5999.0, "cruiseFare": 5999.0}],
    # the line the new scanner reads; the 1.11.61f code has no field for it
    "sbcSilver": 560.0, "sbcViking": 100.0, "sbcCode": "SBT26",
}
choices = {"guests": [], "tripId": -1, "templateId": -1, "perDay": 4, "edits": {}}

c, r = call("POST", "/statements/preview", {"docs": [doc], "choices": choices}, csrf)
print("preview ->", c)
if c != 200:
    print(json.dumps(r, indent=1)[:800]); sys.exit(1)

b = r.get("booking") or {}
sbc = b.get("sbc") or {}
src = b.get("creditSrc") or {}
print("bookingNumber:", b.get("bookingNumber"), "| folder:", b.get("folder"))
print("sbc keys      :", sorted(sbc.keys()))
print("sbc.silver    :", sbc.get("silver", "<<absent>>"))
print("creditSrc keys:", sorted(src.keys()))
print("creditSrc.sbcSilver:", src.get("sbcSilver", "<<absent>>"))
print()
print("NEW Credits.php + StatementController.php live?",
      ("silver" in sbc) and ("sbcSilver" in src) and sbc.get("silver") == 560.0)
