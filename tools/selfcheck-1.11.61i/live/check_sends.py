"""Is the scheduler actually delivering? Look at the test trip's emails and the most recent sends on the account."""
import json
import sys
import urllib.request

BASE = "https://traveladvisor.pro/api"
CK = sys.argv[1]
UA = "Mozilla/5.0 (Windows NT; Windows NT 10.0; en-PH) WindowsPowerShell/5.1"


def get(p):
    r = urllib.request.Request(BASE + p, headers={"Cookie": "LTISESS=" + CK, "Accept": "application/json", "User-Agent": UA})
    return json.loads(urllib.request.urlopen(r, timeout=40).read())


sys.stdout.reconfigure(encoding="utf-8", errors="replace")
a = get("/trips/79/automation")
print("test trip 79:")
for e in sorted(a.get("emails") or [], key=lambda x: (x.get("scheduledAt") or "", x.get("id") or 0)):
    print(f"   {str(e.get('step') or '-'):14} {str(e.get('status')):9} sched={str(e.get('scheduledAt'))[:16]:16} sent={str(e.get('sentAt'))[:19]:19} err={str(e.get('error'))[:40]}")

print("\nlatest emails on the account:")
d = get("/emails?perPage=8")
for e in d.get("items", [])[:8]:
    print(f"   {e.get('id'):>4} {str(e.get('status')):9} created={str(e.get('createdAt'))[:19]:19} sent={str(e.get('sentAt'))[:19]:19} {str(e.get('subject'))[:46]}")
