"""Does the new BookingController.php serve extras.sbcSilver on the live API? (read-only GET)"""
import json
import sys
import urllib.error
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"


def get(path):
    req = urllib.request.Request(BASE + path, headers={"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        return e.code, {"__error": e.read().decode("utf-8", "replace")[:200]}


sys.stdout.reconfigure(encoding="utf-8", errors="replace")

c, d = get("/bookings?perPage=100")
items = d.get("items", []) if isinstance(d, dict) else []
print(f"bookings -> {c}, {len(items)} items (total {d.get('total')})")
seen = 0
for b in items[:12]:
    ex = b.get("extras") or {}
    print(f"  id={b.get('id'):>4} {str(b.get('confirmationNumber'))[:14]:14} {str(b.get('tripName'))[:34]:34} "
          f"sbcSilver key={'YES' if 'sbcSilver' in ex else 'no '} value={ex.get('sbcSilver')} creditSrc={sorted((ex.get('creditSrc') or {}).keys())}")
    seen += 1
if not items:
    print("  (no bookings)")

print("\nverdict: extras.sbcSilver present on all bookings =", all("sbcSilver" in (b.get("extras") or {}) for b in items) if items else "n/a")
