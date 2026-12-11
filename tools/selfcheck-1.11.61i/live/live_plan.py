"""Print every SOP plan row's 220-char preview from the live preview endpoint (read-only)."""
import json
import sys
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
BN = sys.argv[2] if len(sys.argv) > 2 else "10092140"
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
    with urllib.request.urlopen(req, timeout=40) as r:
        return json.loads(r.read().decode("utf-8", "replace"))


sys.stdout.reconfigure(encoding="utf-8", errors="replace")
csrf = call("GET", "/auth/me").get("csrf")
doc = {"type": "statement", "copy": "client", "bookingNumber": BN, "ship": "Viking Kari",
       "cruiseName": "Paris & The Heart of Normandy", "embarkDate": "2027-07-21", "disembarkDate": "2027-07-28",
       "stateroom": "309", "category": "Veranda Stateroom", "deposit": 500, "finalPaymentDate": "2027-03-11",
       "total": 5999.0, "paid": 0.0, "tripMate": "declined", "currency": "USD",
       "guests": [{"title": "Mr", "first": "Silver", "last": "Cheque", "total": 5999.0, "cruiseFare": 5999.0}],
       "sbcSilver": 560.0}
r = call("POST", "/statements/preview", {"docs": [doc], "choices": {"guests": [], "tripId": -1, "templateId": -1, "perDay": 4, "edits": {}}}, csrf)
for p in r.get("schedule") or []:
    print(f"--- {p.get('name')} [{p.get('status')}]")
    print("   ", (p.get("preview") or "").strip())
