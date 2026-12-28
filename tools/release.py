#!/usr/bin/env python3
"""Build the web root and optional code-only overlay. Only Git objects are read."""
import argparse
import hashlib
import io
import json
import re
import subprocess
import zipfile
from pathlib import Path, PurePosixPath
from datetime import datetime, timezone

def git(*args):
    return subprocess.check_output(['git',*args])

def validate(name):
    rel=PurePosixPath(name)
    if rel.is_absolute() or '..' in rel.parts or '\\' in name or not name or name!=str(rel):
        raise ValueError(name)
    if name in ('app/data/.htaccess','uploads/.htaccess'): return
    if (name.startswith(('app/data/','uploads/','app/config.php','.env','app/commerce/private'))
            or re.search(r'(?i)\.(sqlite.*|db|log|sql\.gz|orig|key|pem|zip|env|bak|dump|tar|pyc)$',name)):
        raise ValueError('Refusing a file that may contain private server data: '+name)

def write(label,records):
    path=out/(label+'.zip')
    entries={}
    with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for name in sorted(records):
            validate(name)
            data=web.read(name)
            entries[name]=hashlib.sha256(data).hexdigest()
            meta=zipfile.ZipInfo(name,dt)
            meta.external_attr=0o100644<<16
            meta.compress_type=zipfile.ZIP_DEFLATED
            z.writestr(meta,data)
    with zipfile.ZipFile(path) as check:
        if check.testzip() is not None or set(check.namelist())!=set(entries):
            raise ValueError('ZIP verification failed')
    digest=hashlib.sha256(path.read_bytes()).hexdigest()
    path.with_suffix('.json').write_text(json.dumps(dict(commit=head,kind='patch' if label.endswith('-patch') else 'full',base=base if label.endswith('-patch') else None,sha256=digest,files=entries),indent=2,ensure_ascii=False)+'\n')
    print(path,len(entries),'files',digest)

parser=argparse.ArgumentParser()
parser.add_argument('--base',help='Include an overlay against this git revision')
parser.add_argument('--out',type=Path,default=Path('dist'))
args=parser.parse_args()
head=git('rev-parse','HEAD').strip().decode()
base=git('rev-parse','--verify',args.base+'^{commit}').strip().decode() if args.base else None
out=args.out
out.mkdir(parents=True,exist_ok=True)
dt=datetime.fromtimestamp(int(git('show','-s','--format=%ct',head)),timezone.utc).timetuple()[:6]
tree=git('ls-tree','-r','-z',head+':site').split(b'\0')
if any(row and not row.startswith((b'100644 blob ',b'100755 blob ')) for row in tree):
    raise ValueError('No symlinks or submodules are allowed inside site')
with zipfile.ZipFile(io.BytesIO(git('archive','--format=zip',head+':site'))) as web:
    all_files={i.filename for i in web.infolist() if not i.is_dir()}
    if not {'.htaccess','app/.htaccess','app/data/.htaccess','uploads/.htaccess','app/commerce/schema.sql','index.php'} <= all_files:
        raise ValueError('Incomplete site')
    ver=re.search(rb"APP_VERSION', '([a-z0-9.-]+)'",web.read('app/lib/bootstrap.php'))[1].decode()
    label='AVTO-M-'+ver
    write(label,all_files)
    if base:
        if git('diff','--no-renames','--name-only','--diff-filter=D',base,head,'--','site'):
            raise ValueError('Deleted files require a separate upgrade procedure')
        names={p[5:] for p in git('diff','--name-only','-z',base,head,'--','site').decode().split('\0') if p}
        write(label+'-patch',names)
        with zipfile.ZipFile(io.BytesIO(git('archive','--format=zip',base+':site'))) as old:
            expected={}
            for entry in old.infolist():
                if not entry.is_dir():
                    validate(entry.filename)
                    expected[entry.filename]=hashlib.sha256(old.read(entry)).hexdigest()
            (out/(label+'-before.json')).write_text(json.dumps(dict(commit=base,kind='baseline',files=expected),indent=2,ensure_ascii=False)+'\n')
