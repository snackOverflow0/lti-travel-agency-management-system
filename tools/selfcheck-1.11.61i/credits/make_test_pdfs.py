"""Build small Viking-style PDFs so the real pdf.js + scanner can be tested on the two layouts no real document has.

Each row is a separate text item at an absolute position, which is what the Viking statements look like to pdf.js.

  python make_test_pdfs.py <out dir>
"""
import os
import sys


def esc(s: str) -> str:
    return s.replace("\\", r"\\").replace("(", r"\(").replace(")", r"\)")


def make_pdf(path: str, pages):
    """pages: list of list of (x, y, text) placed with an absolute text matrix."""
    objs = []  # (number, body bytes)
    n_pages = len(pages)
    page_ids = [4 + 2 * i for i in range(n_pages)]
    content_ids = [5 + 2 * i for i in range(n_pages)]
    kids = " ".join(f"{i} 0 R" for i in page_ids)

    objs.append((1, b"<< /Type /Catalog /Pages 2 0 R >>"))
    objs.append((2, f"<< /Type /Pages /Kids [{kids}] /Count {n_pages} >>".encode()))
    objs.append((3, b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>"))
    for i, rows in enumerate(pages):
        ops = []
        for x, y, text in rows:
            ops.append(f"BT /F1 9 Tf 1 0 0 1 {x} {y} Tm ({esc(text)}) Tj ET")
        stream = "\n".join(ops).encode("cp1252", "replace")  # WinAnsi covers the bullets and dashes the statements use
        objs.append((page_ids[i], f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents {content_ids[i]} 0 R >>".encode()))
        objs.append((content_ids[i], b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"\nendstream"))

    out = bytearray(b"%PDF-1.4\n")
    offsets = {}
    for num, body in sorted(objs):
        offsets[num] = len(out)
        out += f"{num} 0 obj\n".encode() + body + b"\nendobj\n"
    xref_at = len(out)
    size = max(offsets) + 1
    out += f"xref\n0 {size}\n".encode() + b"0000000000 65535 f \n"
    for n in range(1, size):
        out += (f"{offsets.get(n, 0):010d} 00000 n \n").encode()
    out += f"trailer\n<< /Size {size} /Root 1 0 R >>\nstartxref\n{xref_at}\n%%EOF\n".encode()
    with open(path, "wb") as f:
        f.write(out)
    return path


# 1. the printed amount is inside the label, and a trailing column prints a different figure
printed_in_label = [
    (40, 700, "Booking Number:"), (200, 700, "TEST-9900001"),
    (40, 686, "Cruise Name:"), (200, 686, "Paris & The Heart of Normandy"),
    (40, 672, "Ship:"), (200, 672, "Viking Kari"),
    (40, 640, "DESCRIPTION"), (300, 640, "AMOUNT (USD)"), (430, 640, "COMMISSION"),
    (40, 626, "Viking Shipboard Credit ($100.00)"), (430, 626, "($999.00)"),
    (40, 612, "Silver beverage package and gratuities"), (330, 612, "$560.00"),
    (40, 598, "Pre-paid gratuities"), (330, 598, "$140.00"),
    (40, 500, "Shipboard credits on this booking, if applicable, are not included in the amount above."),
]

# 2. everything printed inside the label; upper case and thousands
inside_label = [
    (40, 700, "Booking Number:"), (200, 700, "TEST-9900002"),
    (40, 686, "Cruise Name:"), (200, 686, "Paris & The Heart of Normandy"),
    (40, 672, "Ship:"), (200, 672, "Viking Kari"),
    (40, 640, "DESCRIPTION"), (300, 640, "AMOUNT (USD)"),
    (40, 626, "Viking shipboard credit ($1,100.00)"), (430, 626, "($1,100.00)"),
    (40, 612, "SILVER BEVERAGE PACKAGE AND GRATUITIES ($1,035.00)"),
    (40, 598, "Promo SBT26- $500 SBC per stateroom"),
]

# 3. no credit line at all: sbcViking and sbcSilver must both stay null
no_credits = [
    (40, 700, "Booking Number:"), (200, 700, "TEST-9900003"),
    (40, 686, "Cruise Name:"), (200, 686, "Paris & The Heart of Normandy"),
    (40, 672, "Ship:"), (200, 672, "Viking Kari"),
    (40, 640, "DESCRIPTION"), (300, 640, "AMOUNT (USD)"),
    (40, 626, "Cruise Fare"), (330, 626, "$5,299.00"),
]

if __name__ == "__main__":
    out = sys.argv[1] if len(sys.argv) > 1 else "."
    os.makedirs(out, exist_ok=True)
    for name, rows in [("synthetic_printed_in_label.pdf", printed_in_label), ("synthetic_inside_label.pdf", inside_label), ("synthetic_no_credits.pdf", no_credits)]:
        print(make_pdf(os.path.join(out, name), [rows]))
