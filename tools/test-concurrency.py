#!/usr/bin/env python3
"""Concurrent local SQLite checkout, settlement and idempotency tests on a disposable store."""
import argparse, hashlib, json, os, secrets, shutil, sqlite3, statistics, subprocess, tempfile, time
from pathlib import Path
from contextlib import ExitStack

parser=argparse.ArgumentParser()
parser.add_argument('--source',type=Path)
parser.add_argument('--rounds',type=int,default=3)
parser.add_argument('--workers',type=int,choices=range(4,13),default=6)
parser.add_argument('--period',type=float,default=0,help='Seconds between workload bursts for a soak test')
args=parser.parse_args()
assert 1<=args.rounds<=20000 and 0<=args.period<=300
project=Path(__file__).resolve().parents[1]
src=(args.source or project/'site').resolve()
start=time.monotonic()
with tempfile.TemporaryDirectory(prefix='avtom_race_') as temp, ExitStack() as stack:
    root=Path(temp)
    site=root/'site'
    for item in src.rglob('*'):
        rel=item.relative_to(src)
        if rel.parts[:2] in [('app','data'),('app','config.php')] or rel.parts[0]=='uploads':continue
        if item.is_file() and not item.is_symlink():
            dest=site/rel
            dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copy2(item,dest)
    (site/'app/config.php').write_text("""<?php return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'https://local.example.invalid','dev'=>true,'commerce'=>['test'=>true,'network_lock'=>true]];""")
    php=['php','-d','sendmail_path=/bin/false','-d','allow_url_fopen=0','-d','disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,mail',str(project/'tools/commerce-concurrency.php')]
    pid=int(subprocess.check_output(php+['init'],cwd=site))
    con=sqlite3.connect(root/'data/avtom.sqlite',isolation_level=None)
    con.execute('PRAGMA foreign_keys=ON')
    stack.callback(con.close)
    value=lambda q,*vals:con.execute(q,vals).fetchone()[0]
    pool=[]
    def close(child):
        if child.poll() is None:
            child.stdin.close()
            try:child.wait(timeout=5)
            except subprocess.TimeoutExpired:child.kill();child.wait()
    for i in range(args.workers):
        child=subprocess.Popen(php,cwd=site,stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True,bufsize=1)
        pool.append(child);stack.callback(close,child)
        assert child.stdout.readline().strip()=='READY'
    latencies=[];requests=0
    def calls(op,per=lambda i:{},n=None,**kw):
        global requests
        clients=pool[:n]
        for i,child in enumerate(clients):
            params=dict(id=pid,user=i+1,op=op,round=seq)
            params.update(kw);params.update(per(i))
            child.stdin.write(json.dumps(params)+'\n')
            child.stdin.flush()
        result=[]
        for child in clients:
            row=json.loads(child.stdout.readline())
            latencies.append(row['ms']);requests+=1
            if row['ok']:result.append(row['result'])
            elif op=='void':assert 'Статус уже изменился' in row['message']
            elif op=='sale':assert any(k in row['message'] for k in ['уточнить цену','Промокод','списания бонусов'])
            elif op=='adjust':assert 'остаток' in row['message']
            else:raise AssertionError(row)
        return result
    def stock(qty,buffer=0):
        con.execute('UPDATE cm_stock SET qty=?,buffer=?,revision=revision+1 WHERE product=?',(qty,buffer,pid))
    def current():return value('SELECT qty FROM cm_stock WHERE product=?',pid)
    def digest(**kw):return calls('snapshot',n=1,**kw)[0]
    def orders():return value('SELECT count(*) FROM cm_order')
    def void(sale):assert len(calls('void',sale=sale))==1
    def check():
        assert value('PRAGMA integrity_check')=='ok' and not con.execute('PRAGMA foreign_key_check').fetchall()
        assert not con.execute("SELECT ref FROM cm_ledger GROUP BY ref HAVING count(*)>1").fetchall()
        assert not con.execute('SELECT product FROM cm_stock WHERE qty<0').fetchall()
        assert not con.execute("SELECT id FROM cm_job WHERE state IN ('running','done','review')").fetchall()
    print('Offline concurrency fixture',args.workers,'workers,',args.rounds,'rounds',flush=True)
    for seq in range(1,args.rounds+1):
        cycle=time.monotonic();count=orders()
        # Several buyers want the last sellable unit. One physical unit is a safety buffer.
        stock(2,1)
        one=calls('sale',lambda i:{'nonce':secrets.token_hex(16)},digest=digest())
        assert len(one)==1 and current()==1 and orders()==count+1
        void(one[0]);assert current()==2
        # One buyer retries the same request repeatedly after losing the confirmation page.
        stock(3)
        ids=calls('sale',nonce=secrets.token_hex(16),user=1,digest=digest())
        assert len(ids)==args.workers and len(set(ids))==1 and orders()==count+2 and current()==2
        # Payment confirmation and cancellation can arrive in either order.
        sale=ids[0]
        calls('void',lambda i:{'op':'paid' if (i+seq)%2 else 'void'},sale=sale)
        assert current()==3 and value("SELECT payment FROM cm_order WHERE id=?",sale)=='refund_due'
        assert value('SELECT sum(amount) FROM cm_ledger WHERE sale=?',sale)==10100
        assert value("SELECT count(*) FROM cm_ledger WHERE sale=? AND kind='Поступление'",sale)==1
        # One limited-use code, enough inventory for all requests.
        stock(20);coupon='TEST'+str(seq)
        con.execute("INSERT INTO cm_coupon VALUES(?,500,?,1)",(coupon,int(time.time()+86400)))
        one=calls('sale',lambda i:{'nonce':secrets.token_hex(16)},digest=digest(coupon=coupon),coupon=coupon)
        assert len(one)==1 and current()==19 and value('SELECT quota FROM cm_coupon WHERE code=?',coupon)==0
        void(one[0]);assert current()==20 and value('SELECT quota FROM cm_coupon WHERE code=?',coupon)==1
        # Two tabs try to spend the same balance on different orders.
        if seq==1:con.execute("INSERT INTO cm_ledger(customer,kind,amount,bonus,ref,created) VALUES(1,'QA',0,900,'points',?)",(int(time.time()),))
        one=calls('sale',lambda i:{'nonce':secrets.token_hex(16)},user=1,digest=digest(bonus=True),bonus=True)
        assert len(one)==1 and value('SELECT sum(bonus) FROM cm_ledger WHERE customer=1')==300
        void(one[0]);assert current()==20 and value('SELECT sum(bonus) FROM cm_ledger WHERE customer=1')==900
        # Duplicate marketplace events, cancellation and a late stale snapshot.
        ids=calls('receipt',state='new',step=1)
        assert len(set(ids))==1 and current()==19
        calls('receipt',lambda i:{'step':1 if i%2 else 3,'state':'new' if i%2 else 'cancelled'})
        calls('receipt',state='new',step=2)
        assert current()==20 and orders()==count+5
        # Only one edit is accepted for the same inventory revision.
        rev=value('SELECT revision FROM cm_stock WHERE product=?',pid)
        assert len(calls('adjust',lambda i:{'qty':120+i},rev=rev))==1
        assert 120<=current()<120+args.workers and value('SELECT revision FROM cm_stock WHERE product=?',pid)==rev+1
        if seq==1 or seq%10==0 or seq==args.rounds:
            check()
            print(json.dumps(dict(round=seq,workers=len(pool),requests=requests,sales=orders(),elapsed=round(time.monotonic()-start,2),
              median_ms=round(statistics.median(latencies),2),p95_ms=round(statistics.quantiles(latencies,n=20)[18],2),max_ms=round(max(latencies),2))),flush=True)
        if seq!=args.rounds and args.period:
            # Deliberately vary idle gaps so stale sessions, timeouts and checkpoint behavior are exercised.
            time.sleep(max(0,args.period-(time.monotonic()-cycle)))
    print('PASS concurrent sales, cancellations, duplicate callbacks, coupons, points, marketplace and inventory revisions. No external requests.',flush=True)
