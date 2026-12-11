"""1.11.62: read the green (BRIGHT_GREEN) edits out of "LTI NEW sop 2.docx" into JSON, with the email each one belongs to.

The document is the master copy of the Viking Client Email Automation SOP; the advisor marks every change in bright green.
A green run is word-level, so the runs of one paragraph are joined back into the sentence that was edited.
"""
import json
import sys

from docx import Document

sys.stdout.reconfigure(encoding="utf-8", errors="replace")

DOC = r"C:\Users\Christopher\scene 1\LTI NEW sop 2.docx"
OUT = sys.argv[1] if len(sys.argv) > 1 else "sop_green.json"

# paragraph index -> the VikingSop kind (email) the paragraph belongs to
SECTIONS = [
    (0, 37, "booking"), (38, 50, "ins1"), (51, 63, "ins2"), (64, 76, "ins3"),
    (77, 83, "insCall"), (84, 97, "fp7"), (98, 115, "pre124"), (116, 124, "task"),
    (125, 139, "recap30"), (140, 158, "address"), (159, 182, "bonvoyage"), (183, 213, "pre7tips"),
    (214, 227, "home"), (228, 245, "nextvoyage"), (246, 258, "anniv"),
]


def kind_of(i):
    for a, b, k in SECTIONS:
        if a <= i <= b:
            return k
    return "?"


doc = Document(DOC)
edits = []
for i, para in enumerate(doc.paragraphs):
    runs = [r for r in para.runs if r.font.highlight_color is not None]
    if not runs:
        continue
    green = "".join(r.text for r in runs)
    edits.append({"p": i, "kind": kind_of(i), "runs": len(runs), "green": green, "full": para.text})

with open(OUT, "w", encoding="utf-8") as f:
    json.dump(edits, f, ensure_ascii=False, indent=1)

total = sum(e["runs"] for e in edits)
print(f"{len(edits)} highlighted paragraphs, {total} highlighted runs -> {OUT}")
for e in edits:
    print(f"  p{e['p']:3d} {e['kind']:9s} runs={e['runs']} green={e['green']!r}")
