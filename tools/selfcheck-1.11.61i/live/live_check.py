"""Read-only check of the live LTI site: is 1.11.61g really serving the new SOP bodies and sbcSilver?

  python live_check.py <LTISESS cookie value>

Only GET requests. Prints a small report.
"""
import json
import sys
import urllib.error
import urllib.request

BASE = "https://traveladvisor.pro/api"
COOKIE = sys.argv[1] if len(sys.argv) > 1 else ""


def get(path):
    # NB: a Chrome-looking User-Agent is refused by the openresty proxy (403) because the TLS fingerprint does not match;
    # a neutral one reaches the app.
    req = urllib.request.Request(BASE + path, headers={
        "Cookie": "LTISESS=" + COOKIE,
        "Accept": "application/json",
        "User-Agent": "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1",
    })
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")[:300]
        return e.code, {"__error": body}


sys.stdout.reconfigure(encoding="utf-8", errors="replace")

code, me = get("/auth/me")
print(f"auth/me -> {code}")
if code != 200:
    print("   ", me)
    sys.exit(1)
print(f"   signed in as {me['user']['fullName']} <{me['user']['email']}> role={me['user']['role']}")

code, trips = get("/trips?perPage=100")
items = trips.get("items", []) if isinstance(trips, dict) else []
print(f"trips -> {code}, {len(items)} trips")

found = []
for t in items:
    c, a = get(f"/trips/{t['id']}/automation")
    if c != 200 or not a.get("folder"):
        continue
    sop = [e for e in (a.get("emails") or []) if str(e.get("step") or "").startswith("sop:")]
    if not sop:
        continue
    found.append((t, a, sop))
    if len(found) >= 3:
        break

if not found:
    print("no Viking trip with a SOP plan found")
    sys.exit(0)

for t, a, sop in found:
    print(f"\n== trip {t['id']} {t['name']} | folder {a['folder']} | {len(sop)} SOP rows")
    print("   steps:", ", ".join(sorted({e["step"] for e in sop})))

t, a, sop = found[0]
c, bk = get(f"/bookings?tripId={t['id']}")
b = (bk.get("items") or [{}])[0] if c == 200 else {}
ex = b.get("extras") or {}
print(f"\nbooking {b.get('id')} {b.get('reference')} extras keys: {sorted(ex.keys())}")
print("   has sbcSilver key:", "sbcSilver" in ex, "| value:", ex.get("sbcSilver"))
print("   creditSrc keys:", sorted((ex.get("creditSrc") or {}).keys()))

e0 = next((e for e in sop if e["step"] == "sop:booking"), sop[0])
c, em = get(f"/emails/{e0['id']}")
body = ((em or {}).get("email") or {}).get("body") or ""
print(f"\n== {e0['step']} ({e0['subject']}) email {e0['id']} -> {c}, {len(body)} chars")
checks = [
    ("NEW  6-months shore-excursion line", "The full list of shore excursions becomes available 6 months before departure."),
    ("NEW  124/270-day Airplus sentence", "124 days and, 270 days if you have upgraded to Viking Airplus"),
    ("NEW  closing line", "Of course, at anytime you have a question, please don't hesitate to call me!"),
    ("OLD  124-day sentence", "If you have Viking Air Plus, I will reach out sooner"),
]
for label, needle in checks:
    print(f"   {label:38} {'present' if needle in body else 'absent'}")

start = body.find("**WHAT'S NEXT**")
print("\n   ---- WHAT'S NEXT ----")
print("   " + (body[start:start + 700].replace("\n", "\n   ") if start >= 0 else body[:700].replace("\n", "\n   ")))
