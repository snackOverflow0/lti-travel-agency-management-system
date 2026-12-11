"""Word-level audit of the SOP edit: what actually changed between the old emails and the new ones.

Rules checked:
  1. an email with no green edit is byte-identical to the old build;
  2. every word inserted is part of the text highlighted green in "LTI NEW sop 2.docx";
  3. every word deleted is listed, so it can be reviewed by hand (a green replacement can force a deletion).

  python audit_sop_diff.py old_bodies.json new_bodies.json sop_green.json
"""
import difflib
import json
import re
import sys

sys.stdout.reconfigure(encoding="utf-8", errors="replace")

old = json.load(open(sys.argv[1], encoding="utf-8"))
new = json.load(open(sys.argv[2], encoding="utf-8"))
green = json.load(open(sys.argv[3], encoding="utf-8"))


def norm(s: str) -> str:
    return s.replace("\u2019", "'").replace("\u2018", "'").replace("\u201c", '"').replace("\u201d", '"')


def words(s: str):
    """word tokens with the punctuation around them dropped, so "arrives." and "arrives" are the same word"""
    return re.findall(r"[A-Za-z0-9$][A-Za-z0-9$'\-]*[A-Za-z0-9$]|[A-Za-z0-9$]", norm(s))


green_blob = " " + " ".join(words(" ".join(e["green"] for e in green))).lower() + " "

insert_bad = 0
changed = []
for kind in old:
    if old[kind]["body"] == new[kind]["body"]:
        continue
    sm = difflib.SequenceMatcher(None, words(old[kind]["body"]), words(new[kind]["body"]), autojunk=False)
    adds, dels = [], []
    for tag, i1, i2, j1, j2 in sm.get_opcodes():
        if tag in ("insert", "replace"):
            adds.append(" ".join(words(new[kind]["body"])[j1:j2]))
        if tag in ("delete", "replace"):
            dels.append(" ".join(words(old[kind]["body"])[i1:i2]))
    changed.append((kind, adds, dels))

print(f"emails with no green edit, byte-identical: {len(old) - len(changed)} of {len(old)}")
print(f"emails that changed: {len(changed)}\n")


def covered(key: str) -> bool:
    """the words are in the highlighted text, whatever punctuation sits around them there"""
    key = re.sub(r"\s+", " ", key.lower()).strip()
    return bool(key) and re.search(r"(?<![a-z0-9$])" + re.escape(key) + r"(?![a-z0-9$])", green_blob) is not None


for kind, adds, dels in changed:
    print(f"=== {kind}")
    for t in adds:
        ok = covered(t)
        if not ok:
            insert_bad += 1
        print(("  ADD! " if not ok else "  add  ") + repr(t))
    for t in dels:
        print("  DEL  " + repr(t))
    print()

print(f"inserted text not highlighted in the SOP: {insert_bad}")
sys.exit(1 if insert_bad else 0)
