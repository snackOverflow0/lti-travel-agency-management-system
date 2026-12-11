"""Compare a release zip with the working release/ tree: which entries differ or are missing."""
import hashlib
import pathlib
import sys
import zipfile

zpath = pathlib.Path(sys.argv[1])
root = pathlib.Path(sys.argv[2])

def sha(b):
    return hashlib.sha256(b).hexdigest()

zf = zipfile.ZipFile(zpath)
names = [n for n in zf.namelist() if not n.endswith('/')]
# zip may contain a top folder
tops = {n.split('/')[0] for n in names}
print('zip:', zpath.name, '| entries:', len(names), '| top:', sorted(tops)[:3])

diff, missing, extra = [], [], []
zin = set()
for n in names:
    rel = n.split('/', 1)[1] if len(tops) == 1 and '/' in n else n
    zin.add(rel.replace('\\', '/'))
    p = root / rel
    if not p.exists():
        missing.append(rel)
        continue
    if sha(zf.read(n)) != sha(p.read_bytes()):
        diff.append(rel)
for p in root.rglob('*'):
    if p.is_file():
        rel = str(p.relative_to(root)).replace('\\', '/')
        if rel not in zin:
            extra.append(rel)
print('changed in the tree:', len(diff))
for x in sorted(diff)[:40]:
    print('   M', x)
print('only in the zip:', len(missing))
for x in sorted(missing)[:20]:
    print('   -', x)
print('only in the tree:', len(extra))
for x in sorted(extra)[:40]:
    print('   +', x)
