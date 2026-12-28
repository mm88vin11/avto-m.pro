#!/usr/bin/env python3
"""Test the read-only preflight, including rejected archives and local changes."""
from pathlib import Path
from tempfile import TemporaryDirectory
from hashlib import sha256
from subprocess import run
from zipfile import ZipFile
import json,sys
tool=Path(__file__).with_name('check-release.py')
with TemporaryDirectory() as tmp:
    workspace=Path(tmp)
    root=workspace/'site'
    f=workspace/'full.zip'
    doc=workspace/'full.json'
    code=['.htaccess','app/.htaccess','app/data/.htaccess','index.php','uploads/.htaccess','app/test.php']
    files={}
    with ZipFile(f,'w') as z:
        for name in code:
            path=root/name
            path.parent.mkdir(exist_ok=True,parents=True)
            path.write_bytes(b'synthetic')
            files[name]=sha256(path.read_bytes()).hexdigest()
            z.write(path,name)
    m=dict(commit='0'*40,files=files,sha256=sha256(f.read_bytes()).hexdigest())
    def check(expected=0,variant=m):
        doc.write_text(json.dumps(variant))
        r=run([sys.executable,str(tool),str(doc),'--site',str(root),'--zip',str(f)],capture_output=True)
        assert r.returncode==expected and b'sensitive' not in r.stdout+r.stderr,r
    for name in ('app/config.php','app/data/test.sqlite','uploads/example.php'):
        (root/name).write_text('sensitive')
    check()
    check(2,dict(m,kind='patch'))
    check(2,dict(m,files=files|{'../sensitive':'0'*64}))
    check(2,dict(m,files=files|{'app/config.php':'0'*64}))
    path=root/'app/test.php'
    path.write_text('changed')
    check(1)
    path.unlink()
    check(1)
    path.symlink_to(root/'app/config.php')
    check(1)
    path.unlink()
    path.write_bytes(b'synthetic')
    extra=root/'app/third-party.php'
    extra.touch()
    check(1)
    extra.unlink()
    check()
    f.write_bytes(b'broken')
    check(2)
    check(2,dict(m,sha256=sha256(f.read_bytes()).hexdigest()))
print('PASS preflight. Archive, private data exclusions, extra code, file changes, links, missing and corrupted files.')
