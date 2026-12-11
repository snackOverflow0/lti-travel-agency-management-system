"""Send the immediate test email (Settings > Email setup > Send a test) to an address."""
import json
import sys
import urllib.error
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
TO = sys.argv[2] if len(sys.argv) > 2 else "castelochristopher00@gmail.com"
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
print("sending to", TO)
c, r = call("POST", "/settings/mail/test", {"to": TO}, csrf)
print("status", c)
print(json.dumps(r, indent=1)[:600])
