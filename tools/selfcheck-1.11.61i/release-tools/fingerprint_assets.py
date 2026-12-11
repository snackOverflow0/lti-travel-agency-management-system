"""Cache-busting rename: name the entry assets by their content hash, and point the files that reference them at the new names.

The build's naming convention is the first **10** hex characters of the file's SHA-256 (`lti-live-2e11139e7c.js`), so:

  assets/lti-live-<10>.js   the app bundle, named after its own content
  assets/index-<10>.js      the entry bundle (loads the lti-live file), named after its own content
  index.html                points at index-<10>.js and preloads lti-live-<10>.js

Safe to re-run: it always works from whatever the files are called now.
"""
import hashlib
import pathlib
import re
import sys

lti = pathlib.Path(sys.argv[1]).resolve()  # .../public_html/lti
assets = lti / "assets"


def sha10(p: pathlib.Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()[:10]


def find(pattern: str, folder: pathlib.Path) -> pathlib.Path:
    hits = [p for p in folder.glob(pattern) if p.is_file()]
    if len(hits) != 1:
        sys.exit(f"expected exactly one {pattern} in {folder}, found {[h.name for h in hits]}")
    return hits[0]


def rename(p: pathlib.Path, new_name: str) -> pathlib.Path:
    if p.name == new_name:
        return p
    q = p.with_name(new_name)
    if q.exists():
        q.unlink()  # an earlier run's name; the content is the same file
    p.rename(q)
    return q


live = find("lti-live-*.js", assets)
entry = find("index-*.js", assets)
print(f"before: {live.name}  {entry.name}")

# 1. the app bundle, named after its own content
live = rename(live, f"lti-live-{sha10(live)}.js")

# 2. the entry bundle loads it by name
src = entry.open(encoding="utf-8", newline="").read()
hits = re.findall(r"lti-live-[0-9a-f]{10,12}\.js", src)
if len(hits) != 1:
    sys.exit(f"expected one lti-live reference in {entry.name}, found {hits}")
src = src.replace(hits[0], live.name)
with entry.open("w", encoding="utf-8", newline="") as fh:
    fh.write(src)  # newline="" keeps the file's own line endings

# 3. the entry bundle is named after its own content too
entry = rename(entry, f"index-{sha10(entry)}.js")

# 4. index.html points at both
with (lti / "index.html").open(encoding="utf-8", newline="") as fh:
    html = fh.read()
html = re.sub(r"index-[0-9a-f]{10,12}\.js", entry.name, html)
html = re.sub(r"lti-live-[0-9a-f]{10,12}\.js", live.name, html)
with (lti / "index.html").open("w", encoding="utf-8", newline="") as fh:
    fh.write(html)

print(f"after : {live.name}  {entry.name}")
print("references:", sorted({m.group(0) for m in re.finditer(r"(?:lti-live|index)-[0-9a-f]{10,12}\.(?:js|css)", html)}))
