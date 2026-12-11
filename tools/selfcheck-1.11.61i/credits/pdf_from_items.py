"""Rebuild a PDF from pdf.js text items (page, y, x, text), optionally adding lines.

The result carries the same text at the same coordinates as the original, which is all the Viking parser looks at, so it
parses the same way — and a line can be added to test a layout the original document does not have.

  python pdf_from_items.py in_items.json out.pdf "x|y|page|text to add"
"""
import json
import sys

sys.path.insert(0, __import__("os").path.dirname(__file__))
from make_test_pdfs import make_pdf  # noqa: E402


def esc(s: str) -> str:
    s = s.encode("latin-1", "replace").decode("latin-1")
    return s.replace("\\", r"\\").replace("(", r"\(").replace(")", r"\)")


items = json.load(open(sys.argv[1], encoding="utf-8"))
out = sys.argv[2]
pages = {}
for p, y, x, s in items:
    pages.setdefault(int(p), []).append((x, y, s))

for extra in sys.argv[3:]:
    x, y, p, text = extra.split("|", 3)
    pages.setdefault(int(p), []).append((float(x), float(y), text))

make_pdf(out, [pages[k] for k in sorted(pages)])
print(f"{out}: {sum(len(v) for v in pages.values())} text runs over {len(pages)} page(s)")
