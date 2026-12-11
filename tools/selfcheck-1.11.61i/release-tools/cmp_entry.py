"""Compare the entry bundle before/after the cache-busting rename: only the lti-live reference may differ."""
import pathlib
import zipfile

old = zipfile.ZipFile(r"lti-1.11.61\LTI_release_1.11.61h.zip").read("public_html/lti/assets/index-47ed3f7da5.js").decode("utf-8")
new_path = next(pathlib.Path(r"lti-1.11.61\release\public_html\lti\assets").glob("index-*.js"))
new = new_path.read_text(encoding="utf-8")

print("old:", len(old), "chars |", old.count("\r\n"), "CRLF |", old.count("\n"), "LF")
print("new:", len(new), "chars |", new.count("\r\n"), "CRLF |", new.count("\n"), "LF")

a = old.splitlines()
b = new.splitlines()
print("lines:", len(a), "->", len(b))
diffs = [(i, x, y) for i, (x, y) in enumerate(zip(a, b)) if x != y]
print("differing lines:", len(diffs))
for i, x, y in diffs[:5]:
    print(f"  line {i + 1}")
    print(f"    old: {x[:170]}")
    print(f"    new: {y[:170]}")
if not diffs:
    print("  (same lines; only the file's own bytes may differ)")
