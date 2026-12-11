"""Rebuild the release zip from release/ with the same layout as the earlier builds.

Entries sit at the zip root (no wrapping folder), UTF-8 names, deflate; the empty lti_app/vendor/ folder is kept
because the shipped zips carry it. The result is verified entry by entry against the tree before it is written.
"""
import hashlib
import pathlib
import sys
import zipfile

root = pathlib.Path(sys.argv[1]).resolve()
out = pathlib.Path(sys.argv[2]).resolve()

TOPS = ["lti_app", "public_html", "tools"]
ROOTFILES = ["DEPLOY_README.md", "MANIFEST.sha256", "RELEASE_NOTES.md", "VERSION"]

entries = []  # (arcname, path or None for a folder)
if (root / "lti_app" / "vendor").is_dir():
    entries.append(("lti_app/vendor/", None))  # the shipped zips carry this folder entry first; keep the layout identical
for top in TOPS:
    base = root / top
    if not base.exists():
        continue
    for p in sorted(base.rglob("*"), key=lambda x: str(x.relative_to(root)).replace("\\", "/")):
        rel = str(p.relative_to(root)).replace("\\", "/")
        if p.is_dir():
            if not any(p.iterdir()):
                entries.append((rel + "/", None))
        else:
            entries.append((rel, p))
for f in ROOTFILES:
    p = root / f
    if p.exists():
        entries.append((f, p))

with zipfile.ZipFile(out, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9, strict_timestamps=False) as z:
    for arc, p in entries:
        if p is None:
            z.writestr(zipfile.ZipInfo(arc), b"")
        else:
            z.writestr(arc, p.read_bytes())

# verify: every file in the zip matches the tree, and every tree file is in the zip
tree = {}
for p in root.rglob("*"):
    if p.is_file():
        tree[str(p.relative_to(root)).replace("\\", "/")] = hashlib.sha256(p.read_bytes()).hexdigest()

zf = zipfile.ZipFile(out)
bad = []
for i in zf.infolist():
    if i.is_dir():
        if (root / i.filename.rstrip("/")).is_dir() is False:
            bad.append(("dir not in tree", i.filename))
        continue
    h = hashlib.sha256(zf.read(i)).hexdigest()
    if tree.get(i.filename) != h:
        bad.append(("content differs", i.filename))
extra = sorted(set(tree) - set(zf.namelist()))

print(f"{out.name}: {len(zf.infolist())} entries ({sum(1 for i in zf.infolist() if i.is_dir())} folder), {out.stat().st_size / 1048576:.2f} MB")
print(f"tree files: {len(tree)}, zip files: {sum(1 for i in zf.infolist() if not i.is_dir())}")
print("mismatches:", len(bad), "| in tree but not in zip:", len(extra))
for b in bad:
    print("   ", b)
for e in extra:
    print("   missing", e)
sys.exit(1 if bad or extra else 0)
