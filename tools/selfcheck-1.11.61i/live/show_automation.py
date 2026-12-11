"""Print the scheduled emails of a trip with their status (Scheduled / Draft / Task / Hold / Skipped)."""
import json
import sys
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
TRIP = sys.argv[2] if len(sys.argv) > 2 else "79"
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"


def get(p):
    r = urllib.request.Request(BASE + p, headers={"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA})
    return json.loads(urllib.request.urlopen(r, timeout=40).read())


sys.stdout.reconfigure(encoding="utf-8", errors="replace")
a = get(f"/trips/{TRIP}/automation")
print(f"trip {TRIP} | folder {a.get('folder')} | scheduled {a.get('scheduled')} | {len(a.get('emails') or [])} rows")
rows = sorted(a.get("emails") or [], key=lambda x: (x.get("scheduledAt") or "", x.get("id") or 0))
counts = {}
for e in rows:
    counts[e.get("status")] = counts.get(e.get("status"), 0) + 1
    when = (e.get("scheduledAt") or "")[:16].replace("T", " ")
    print(f"  {str(e.get('step') or '-'):14} {str(e.get('status')):9} {when:16} {str(e.get('subject'))[:60]}")
print("\nby status:", counts)
for s in (a.get("notScheduled") or []):
    print("  not scheduled:", s.get("name"), "-", s.get("reason"))
