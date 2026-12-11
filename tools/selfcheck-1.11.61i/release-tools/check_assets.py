"""Show what the app is wired to: asset names, index.html references, and whether the loader points at the right file."""
import glob
import hashlib
import os
import re
import sys

lti = sys.argv[1]
assets = os.path.join(lti, "assets")
html = open(os.path.join(lti, "index.html"), encoding="utf-8").read()

print("assets:")
for p in sorted(glob.glob(os.path.join(assets, "*.js"))):
    h = hashlib.sha256(open(p, "rb").read()).hexdigest()[:10]
    name = os.path.basename(p)
    stem = name.rsplit("-", 1)[-1].replace(".js", "")
    ok = "OK" if stem == h else ("(not hashed)" if not re.fullmatch(r"[0-9a-f]{10}", stem) else "MISMATCH")
    print(f"   {name:32} len={os.path.getsize(p):>7}  sha10={h}  {ok}")

print("\nindex.html references:")
for m in re.finditer(r"assets/[A-Za-z0-9._-]+", html):
    exists = os.path.exists(os.path.join(lti, m.group(0))[len(lti) + 1:]) if False else os.path.exists(os.path.join(lti, m.group(0)))
    print(f"   {m.group(0):40} {'present' if exists else 'MISSING'}")

meta = re.search(r'<meta name="lti-build" content="([^"]+)"', html)
print("\nmeta lti-build:", meta.group(1) if meta else "?")

entry = [p for p in glob.glob(os.path.join(assets, "index-*.js"))]
if entry:
    src = open(entry[0], encoding="utf-8").read()
    refs = re.findall(r"lti-live-[0-9a-f]{10,12}\.js", src)
    print(f"entry bundle {os.path.basename(entry[0])} loads: {refs}")
    for r in refs:
        print("   ", r, "present" if os.path.exists(os.path.join(assets, r)) else "MISSING")
