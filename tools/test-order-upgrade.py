#!/usr/bin/env python3
"""Offline migration of synthetic storefront orders. Only run trusted AVTO-M code."""

import argparse
import hashlib
import json
import re
import shutil
import sqlite3
import subprocess
import tempfile
from contextlib import closing
from pathlib import Path

PHP = [
    "php", "-d", "sendmail_path=/bin/false", "-d", "allow_url_fopen=0", "-d",
    "disable_functions=curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,"
    "stream_socket_client,socket_connect,mail",
]
CONFIG = """<?php return [
    'data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'https://upgrade.example.invalid','dev'=>true,
    'commerce'=>['test'=>true,'network_lock'=>true,'network'=>false,'mail'=>false,'storefront'=>false,
        'http'=>static fn()=>throw new LogicException('Unexpected HTTP request')]];
"""
BOOT = """
require 'app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
ini_set('error_log','php://stderr');
function verify($ok,$why){if(!$ok)throw new RuntimeException($why);}
verify(cfg('dev')&&cm_cfg('test')&&!function_exists('curl_init')&&!function_exists('mail')
    &&cm_cfg('network')===false&&cm_cfg('network_lock')===true,'Isolation check failed');
verify(q_val('PRAGMA user_version')===DB_SCHEMA_VERSION,'Unexpected schema version');
$GLOBALS['avtom_admin_user']=['role'=>'owner'];
"""

SEED = """
$buyer=cm_register('Покупатель','migration@example.invalid',bin2hex(random_bytes(16)),false);
q_upd('cm_customer',['verified'=>1],$buyer);
$product=q_val('SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1');
verify((bool)$product,'The old release needs its seed catalog');
cm_stock($product,20,0,10003,'QA');
$in=['items'=>[['id'=>$product,'qty'=>2]],'method'=>'offline'];
foreach(['paid','pending'] as $state){
    $sale=cm_checkout($buyer,$in,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$in))));
    $amount=cm_order($sale)['total'];
    // Reproduce records written by an earlier payment service without enabling it.
    q_upd('cm_order',['method'=>'yoo'],$sale);
    $payment=compact('sale','amount','state')+['external'=>'fixture-'.$state,'created'=>time(),
        'gateway'=>'yoo','nonce'=>cm_id(),'account_ref'=>cm_billing_account('yoo',['shop'=>'fixture','sandbox'=>true])];
    if(DB_SCHEMA_VERSION>=37)$payment['refund_profile']=cm_payback_profile('yoo',['receipt'=>true,'vat'=>3,'delivery_vat'=>4]);
    if(DB_SCHEMA_VERSION>=41&&$state==='paid')$payment['receipt_registration']='pending';
    $id=q_ins('cm_payment',$payment);
    if($state==='pending'){
        cm_queue('payment',"payment:$id",compact('id'),90);
        continue;
    }
    cm_paid($sale,$amount,'fixture-paid');
    $recipient='Тестовый получатель';$phone='+79990000001';$tracking='998877';
    q_upd('cm_order',compact('recipient','phone','tracking')+['delivery'=>'old-cdek','delivery_label'=>'СДЭК',
        'address'=>'Москва, Тестовая, 1','shipping_postcode'=>'109570','state'=>'shipped'],$sale);
    q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
    $line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
    q_ins('cm_parcel',compact('sale','recipient','phone')+['weight'=>800,'length'=>20,'width'=>10,'height'=>5,
        'item_weights'=>cm_json([$line=>300])]);
    $shipment=compact('sale','tracking')+['driver'=>'cdek-v2','remote'=>'33333333-4444-4111-8222-001122334455',
        'status'=>'CREATED','created'=>time(),'next_check'=>time()+600,'status_at'=>1700000000000000];
    $event=compact('sale')+['status'=>'CREATED','title'=>'Создан','created'=>1700000000];
    if(DB_SCHEMA_VERSION>=38){
        $shipment['account_ref']=cm_carrier_account(['driver'=>'cdek-v2','client'=>'fixture']);
        $event['event_at']=$shipment['status_at'];
    }
    q_ins('cm_shipment',$shipment);
    q_ins('cm_shipping_event',$event);
}
verify(q_val('SELECT COUNT(*) FROM cm_payment')===2,'Expected one paid and one pending invoice');
"""

CHECK = """
foreach(q_all('SELECT * FROM cm_payment') as $p){
    $plan=cm_receipt_plan($p['sale']);
    $paid=$p['state']==='paid';
    verify($plan['paid']===$paid&&$plan['doc']['amount']===$p['amount']&&!$plan['history'],'Receipt state changed');
    verify($plan['tax']===($p['refund_profile']?['goods'=>'Код 3','service'=>'Код 4']:null),'Receipt profile changed');
    verify($plan['doc']['bank']===$p['receipt_registration']&&$p['hint_received']===0,'Unexpected payment notification');
    if(!$paid){
        try{cm_verify_payment($p['id']);throw new RuntimeException('Pending payment was opened while offline');}
        catch(DomainException){}
    }
}
$sale=q_val('SELECT sale FROM cm_shipment');
verify(cm_order($sale)['tracking']===cm_shipment($sale)['tracking'],'Tracking mismatch');
cm_shipping_event_insert($sale,'CREATED','Создан',1700000000000000);
verify(q_val('SELECT COUNT(*) FROM cm_shipping_event')===1,'Duplicate shipment event');
verify(!q_all('PRAGMA foreign_key_check')&&q_val('PRAGMA integrity_check')==='ok','Invalid database');
"""
TABLES = (
    "cm_order", "cm_line", "cm_payment", "cm_ledger", "cm_history", "cm_parcel",
    "cm_shipment", "cm_shipping_event", "cm_job", "cm_stock", "cm_movement",
)


def release(path):
    site = path.resolve(strict=True)
    if not (site / "app/lib/db.php").is_file():
        site /= "site"
    schema = site / "app/lib/db.php"
    if not schema.is_file() or schema.is_symlink():
        raise ValueError(f"Expected a release containing app/lib/db.php in {path}")
    version = re.search(r"\bconst\s+DB_SCHEMA_VERSION\s*=\s*(\d+)\s*;", schema.read_text(encoding="utf-8"))
    if not version:
        raise ValueError(f"No schema version in {schema}")
    return site, int(version[1])


def install(source, target):
    # No deployed config, user data, uploads, database, log or backup directories.
    for folder in ("lib", "commerce", "seed"):
        tree = source / "app" / folder
        if not tree.is_dir() or tree.is_symlink() or tree.parent.is_symlink():
            raise ValueError(f"Missing or linked application folder: {tree}")
        for path in tree.rglob("*"):
            if path.is_symlink() or not path.is_file():
                continue
            if path.suffix not in (".php", ".sql") and path != tree / "ozon.json":
                continue
            if path.name == "config.php":
                continue
            dest = target / path.relative_to(source)
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(path, dest)
    (target / "app/config.php").write_text(CONFIG, encoding="utf-8")


def run(site, code):
    # Pass PHP source on stdin to avoid shell quoting and command-line length limits.
    subprocess.run(PHP, input=("<?php\n" + BOOT + code).encode(), cwd=site, check=True)


def snapshot(database, expected):
    with closing(sqlite3.connect(database.resolve().as_uri() + "?mode=ro", uri=True)) as db:
        if db.execute("PRAGMA user_version").fetchone()[0] != expected:
            raise RuntimeError("The application did not migrate the database to the expected version")
        db.row_factory = sqlite3.Row
        tables = TABLES + (("cm_notice",) if expected >= 43 else ())
        return {table: [dict(row) for row in db.execute(f"SELECT * FROM {table} ORDER BY rowid")] for table in tables}


def check_notice_migration(before, after):
    """Schema 43 replaces legacy e-mail text and links with references to private notices."""
    notices = {n["uniq"]: n for n in after["cm_notice"]}
    for old in before["cm_job"]:
        if old["kind"] != "email":
            continue
        source = json.loads(old["payload"])
        key = old["uniq"]
        access = source["url"].startswith("/account/verify?token=")
        if access:
            topic, target = "verify", None
        else:
            prefix, sale, event = key.split(":", 2)
            if prefix != "order" or source["url"] != "/account/orders":
                raise RuntimeError("Unexpected legacy notification")
            target = int(sale)
            topic = "payment" if "оплат" in event.lower() else "order"
            key = f"order:{target}:" + hashlib.sha256(event.encode()).hexdigest()
        notice = notices.pop(key, None)
        required = dict(customer=source["customer"], channel="email", topic=topic, target=target,
                        state="queued", reason="", attempts=old["attempts"], created=old["created"], updated=old["updated"])
        if not notice or any(notice[k] != v for k, v in required.items()) or notice["expires"] <= old["created"]:
            raise RuntimeError("Legacy notification did not retain its delivery context")
        # Only these two columns change for a fresh, pending e-mail job.
        old["uniq"] = key
        old["payload"] = json.dumps(dict(notice=notice["id"], access=access), separators=(",", ":"))
    if notices or not after["cm_notice"]:
        raise RuntimeError("Missing or duplicate notifications after upgrade")


def compare(before, after):
    for table, old in before.items():
        if len(old) != len(after[table]):
            raise RuntimeError(f"Row count changed in {table}")
        for index, (a, b) in enumerate(zip(old, after[table]), 1):
            for key, value in a.items():
                if key not in b or b[key] != value:
                    raise RuntimeError(f"Existing value changed in {table}.{key}, row {index}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, default=Path(__file__).resolve().parents[1] / "site",
                        help="Target site directory or project root (schema 41 or later)")
    parser.add_argument("--upgrade", "--upgrade-from", required=True, type=Path,
                        help="Previous site directory or project root (schema 36 or later)")
    args = parser.parse_args()
    try:
        old, previous = release(args.upgrade)
        new, current = release(args.source)
    except (OSError, ValueError) as exc:
        parser.error(str(exc))
    if previous < 36 or current < 41 or previous >= current:
        parser.error(f"Expected an older schema >=36 and a newer schema >=41, got {previous} to {current}")
    with tempfile.TemporaryDirectory(prefix="avtom_test_") as tmp:
        root = Path(tmp)
        database = root / "data/avtom.sqlite"
        install(old, root / "before")
        run(root / "before", SEED)
        original = snapshot(database, previous)
        install(new, root / "after")
        run(root / "after", CHECK)
        migrated = snapshot(database, current)
        if previous < 43 <= current:
            check_notice_migration(original, migrated)
        compare(original, migrated)
        # Reopening the same database must also leave the queue and tracking untouched.
        run(root / "after", CHECK)
        compare(migrated, snapshot(database, current))
    print(f"PASS {previous} -> {current}: invoices, receipt profile, stock, ledger, parcels, tracking and jobs preserved. Offline.")


if __name__ == "__main__":
    main()
