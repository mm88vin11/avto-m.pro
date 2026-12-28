#!/usr/bin/env python3
"""Create a disposable empty store using approved application sources and exercise check-pilot.py."""
import argparse
import hashlib
import json
import shutil
import sqlite3
import subprocess
import sys
import tempfile
from pathlib import Path

tools=Path(__file__).resolve().parent
args=argparse.ArgumentParser()
args.add_argument('--source',type=Path,default=tools.parent/'site',help='Trusted unpacked release with index.php')
args.add_argument('--old',action='store_true',help='Test 2.24.8 (schema 33) only')
config=args.parse_args()

def run(root):
    src=config.source.resolve()
    if not (src/'app/lib/bootstrap.php').is_file():
        raise SystemExit('Укажите каталог доверенной сборки с помощью --source.')
    site=root/'site'
    for item in src.rglob('*'):
        rel=item.relative_to(src)
        if rel.parts[:2] in [('app','data'),('app','config.php')] or rel.parts[0]=='uploads':
            continue
        if item.is_file() and not item.is_symlink():
            target=site/rel
            target.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(item,target)
    (site/'app/config.php').write_text("""<?php return ['data_dir'=>dirname(__DIR__,2).'/data',
        'site_url'=>'https://pilot.example.invalid','dev'=>true,
        'commerce'=>['network_lock'=>true,'network'=>false,'test'=>true]];""")
    subprocess.run(['php','-d','sendmail_path=/bin/false','-d','allow_url_fopen=0','-d',
                    'disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,mail',
                    '-r','require "app/lib/bootstrap.php";q_val("SELECT count(*) FROM products");'],cwd=site,check=True)
    path=root/'pilot.sqlite'
    db=sqlite3.connect(root/'data/avtom.sqlite')
    assert db.execute('PRAGMA user_version').fetchone()==(33 if config.old else 56,)
    db.execute("INSERT INTO categories(id,slug,name) VALUES(110000,'pilot','Проверка')")
    db.execute("INSERT INTO integration_shops(id,kind,name) VALUES(28,'mp','Второй магазин')")
    for i,name in enumerate(['00-Я/100','00-Я/100-1','00-Я/100-2','00-Я/100-3'],start=100000):
        db.execute("INSERT INTO products(id,slug,sku,name,category_id,published) VALUES(?,?,?,'SYNTHETIC-HIDDEN',110000,?)",
                   (i,'pilot-'+str(i),name,int(i!=100003)))
    for m,external,code in [('wb','2026299','OTHER-SKU'),('ozon','99','O-42'),('ymarket','1:001','001')]:
        db.execute('INSERT INTO mp_product_ids(market,external_id,product_id,offer_code) VALUES(?,?,100000,?)',
                   (m,external,code))
    db.execute("INSERT INTO avito_items(product_id,ad_id,avito_id,avito_status) VALUES(100000,'ad-001',919191,'active')")
    db.execute("INSERT OR REPLACE INTO settings(key,value) VALUES('pilot.private','SYNTHETIC-HIDDEN')")
    def freeze():
        db.commit()
        if path.exists():path.unlink()
        dst=sqlite3.connect(path)
        db.backup(dst)
        dst.close()
    freeze()
    n=0
    def check(code, channel='wb.0', sku='00-Я/100', extra=(), loc='55', src=None):
        nonlocal n
        fn=src or path
        before=hashlib.sha256(fn.read_bytes()).hexdigest()
        cmd=[sys.executable,str(tools/'check-pilot.py'),'--snapshot',str(fn),'--channel',channel,'--sku',sku,'--json']
        if loc:cmd+=['--location',loc]
        result=subprocess.run(cmd+list(extra),text=True,capture_output=True)
        assert result.returncode==code,(code,result.stdout,result.stderr)
        out=result.stderr if code==2 else result.stdout
        assert not any(v in out for v in ('SYNTHETIC-HIDDEN','00-Я/100','OTHER-SKU','Traceback','919191','2026299'))
        assert before==hashlib.sha256(fn.read_bytes()).hexdigest()
        n+=1
        return json.loads(out)
    assert 'error' in check(2,channel='wb.28;')
    check(2,channel='wb.29')
    check(2,channel='avito.28',loc=None)
    check(2,loc='001')
    check(2,channel='avito.0',loc=None,extra=['--platform'])
    check(2,src=root/'data/avtom.sqlite')
    check(2,extra=['--sku','X']*20)
    (root/'pilot.sqlite-wal').touch()
    check(2)
    (root/'pilot.sqlite-wal').unlink()
    assert 'другую позицию' in str(check(1,sku='00-Я/100-3'))
    assert 'Нет такого' in str(check(1,sku='00-Я/10'))
    assert 'уже есть' in str(check(1,extra=['--sku','00-Я/100']))
    assert 'именно этого магазина' in str(check(1,channel='wb.28'))
    assert 'Нет такого' not in str(check(1))
    if not config.old:
        assert 'chrtId' in str(check(1))
        assert not check(0,loc=None,extra=['--platform'])['products'][0]['checks']
        for pid,qty,buffer in [(100000,20,2),(100001,0,0),(100002,0,0)]:
            db.execute('INSERT INTO cm_stock(product,qty,buffer,revision,updated) VALUES(?,?,?,1,1)',(pid,qty,buffer))
        db.execute("""INSERT INTO cm_package_version VALUES(1,100001,'00-Я/100-1',1,'QA',1)""")
        db.execute("""INSERT INTO cm_package_item VALUES(1,100000,'00-Я/100',2)""")
        db.execute('INSERT INTO cm_package VALUES(100001,1)')
        for i,(m,remote,wh) in enumerate([('wb','456','55'),('ym','001','55'),('ozon','O-42','55'),('avito','919191','')],1):
            db.execute('INSERT INTO cm_link(id,product,market,shop,remote,warehouse,enabled) VALUES(?,100000,?,0,?,?,1)',(i,m,remote,wh))
            db.execute("INSERT INTO cm_stock_account VALUES(?,'SYNTHETIC-HIDDEN','SYNTHETIC-HIDDEN','QA',1)",(i,))
        freeze()
        assert check(0)['products'][0]['free']==18
        assert check(1,sku='00-Я/100-1')['products'][0]['free']==9
        assert 'Нет свободного' in str(check(1,sku='00-Я/100-2'))
        check(0,channel='ozon.0')
        check(0,channel='avito.0',loc=None)
        assert 'маршрут' in str(check(1,channel='ym.0'))
        assert 'склад' in str(check(1,loc='56'))
        db.execute("INSERT INTO cm_inventory_route VALUES(0,11,55,'stamp','{}','QA',1)")
        db.execute("UPDATE avito_items SET avito_status='removed',excluded=1")
        db.execute("UPDATE cm_link SET remote='O-43' WHERE market='ozon'")
        db.execute("DELETE FROM cm_stock_account WHERE link=1")
        freeze()
        check(0,channel='ym.0')
        assert 'привязка' in str(check(1,channel='ozon.0')).lower()
        assert 'исключён' in str(check(1,channel='avito.0',loc=None))
        assert 'нет отметки' in str(check(1))
        db.execute("UPDATE cm_link SET enabled=0 WHERE market='wb'")
        db.execute("UPDATE cm_link SET remote='1' WHERE market='ym'")
        freeze()
        assert 'выключена' in str(check(1))
        assert 'расходится' in str(check(1,channel='ym.0'))
    db.close()
    print('PASS',n,'offline snapshot scenarios, schema',33 if config.old else 56,'unchanged file digests, no network')

with tempfile.TemporaryDirectory(prefix='avtom_pilot_') as temp:
    run(Path(temp))
