"""Verify MANIFEST.sha256 against the release tree, or rewrite the entries of the named files.

  python manifest.py <root> --verify
  python manifest.py <root> --update lti_app/src/VikingSop.php ...

The shipped manifest is UTF-8 with a BOM and CRLF line endings; both are kept byte-identical.
"""
import hashlib
import pathlib
import re
import sys

root = pathlib.Path(sys.argv[1]).resolve()
mode = sys.argv[2] if len(sys.argv) > 2 else "--verify"
manifest = root / "MANIFEST.sha256"

raw = manifest.read_bytes()
bom = raw.startswith(b"\xef\xbb\xbf")
text = raw.decode("utf-8-sig")
crlf = "\r\n" in text
lines = text.replace("\r\n", "\n").splitlines()
pat = re.compile(r"^([0-9a-f]{64})(\s+)(\./\S.*)$")


def save() -> None:
    body = "\n".join(lines) + "\n"
    if crlf:
        body = body.replace("\n", "\r\n")
    manifest.write_bytes((("\ufeff" if bom else "") + body).encode("utf-8"))


def rebuild() -> None:
    """Keep the shipped order, update every hash, drop files that are gone and append the new ones (that is how the
    manifest has always been extended)."""
    on_disk = {"." + "/" + str(p.relative_to(root)).replace("\\", "/") for p in root.rglob("*") if p.is_file()}
    on_disk.discard("./MANIFEST.sha256")  # the manifest never lists itself
    kept, seen, dropped = [], set(), []
    for line in lines:
        m = pat.match(line)
        if not m:
            continue
        rel = m.group(3)
        if rel not in on_disk:
            dropped.append(rel)
            continue
        kept.append(hashlib.sha256((root / rel[2:]).read_bytes()).hexdigest() + m.group(2) + rel)
        seen.add(rel)
    added = sorted(on_disk - seen)
    for rel in added:
        kept.append(hashlib.sha256((root / rel[2:]).read_bytes()).hexdigest() + "  " + rel)
    lines[:] = kept
    save()
    print(f"rebuilt {len(lines)} entries (BOM: {bom}, CRLF: {crlf})")
    for rel in dropped:
        print("   dropped", rel)
    for rel in added:
        print("   added  ", rel)


if mode == "--rebuild":
    rebuild()
    sys.exit(0)


bad, checked, updated = [], 0, []
for i, line in enumerate(lines):
    m = pat.match(line)
    if not m:
        print("not a manifest line:", line[:80])
        continue
    rel = m.group(3)[2:]
    p = root / rel
    if not p.exists():
        bad.append((rel, "missing"))
        continue
    d = hashlib.sha256(p.read_bytes()).hexdigest()
    checked += 1
    if mode == "--update" and rel in sys.argv[3:]:
        if d != m.group(1):
            lines[i] = d + m.group(2) + m.group(3)
        updated.append(rel)
    elif d != m.group(1):
        bad.append((rel, m.group(1)[:12] + " -> " + d[:12]))

if mode == "--update":
    save()
    print(f"updated {len(updated)} entries (BOM: {bom}, CRLF: {crlf})")
    for x in updated:
        print("   ", x)
else:
    print(f"checked {checked} entries, {len(bad)} wrong")
    for rel, why in bad:
        print("   ", rel, why)
    sys.exit(1 if bad else 0)
