#!/usr/bin/env python3
"""Offline tests. Build a clean private copy. Never open a deployed SQLite or config."""
import argparse, subprocess, tempfile, shutil, os
from pathlib import Path
parser=argparse.ArgumentParser()
parser.add_argument('--source', type=Path)
parser.add_argument('--upgrade-from', type=Path)
parser.add_argument('--unified-browser',action='store_true',help='Check the unified shop and marketplace order list')
parser.add_argument('--trial-browser',action='store_true',help='Preview a stock sale without writes, including shared kits and repeat input')
parser.add_argument('--buyer-browser',action='store_true',help='Run buyer isolation, ledger, garage and repeat order scenarios')
parser.add_argument('--notifications-browser',action='store_true',help='Test notice status, reset and legacy access links')
parser.add_argument('--queue-browser',action='store_true',help='Test owner queue filters and safe batch status refresh')
parser.add_argument('--watch-browser',action='store_true',help='Test expense comparison and report calendar')
parser.add_argument('--crm-browser',action='store_true',help='Run customer segments and marketing consent scenarios in Chromium')
parser.add_argument('--media-sets-browser',action='store_true',help='Check the photo selection for each channel')
parser.add_argument('--phone-call-browser',action='store_true',help='Check buyer voice call option in Chromium')
parser.add_argument('--tariffs-browser',action='store_true',help='Check tariffs and schedules in Chromium')
parser.add_argument('--cashflow-browser',action='store_true',help='Check calendar, reversals and supply scenarios')
parser.add_argument('--replies-browser',action='store_true',help='Check response review and publication')
parser.add_argument('--listing-browser',action='store_true',help='Run three local category workflows in Chromium')
parser.add_argument('--pick-browser',action='store_true',help='Run batch picking flow in Chromium')
parser.add_argument('--supply-browser',action='store_true',help='Run the supplier quote and checkout flow in Chromium')
parser.add_argument('--browser',action='store_true',help='Run Playwright Chromium in a second, isolated shop')
parser.add_argument('--screenshots',type=Path,help='Optional private directory for test screenshots')
args=parser.parse_args()
project=Path(__file__).resolve().parents[1]
src=(args.source or project/'site').resolve()
def install(tree, target):
    # Read program code only, don't copy runtime data even when invoked after installation.
    for item in tree.rglob('*'):
        rel=item.relative_to(tree)
        if rel.parts[:2] in [('app','data'),('app','config.php')] or rel.parts[0]=='uploads': continue
        if item.is_file() and not item.is_symlink():
            dest=target/rel
            dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copy2(item,dest)
# Freeze browser scripts and application together before the slow install/upgrade steps.
# This prevents a concurrent edit from exercising yesterday's page with tomorrow's selectors.
_snapshot=tempfile.TemporaryDirectory(prefix='avtom_source_')
frozen=Path(_snapshot.name)
install(src,frozen/'site')
install(project/'tools',frozen/'tools')
project=frozen
src=frozen/'site'
with tempfile.TemporaryDirectory(prefix='avtom_test_') as temp:
    root=Path(temp)
    site=root/'site'
    php=['php','-d','sendmail_path=/bin/false','-d','allow_url_fopen=0','-d','disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,mail']
    if args.upgrade_from: install(args.upgrade_from,site)
    else:install(src,site)
    (site/'app/config.php').write_text("""<?php return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'https://merchant.example.invalid','dev'=>true,'commerce'=>['test'=>true]];""")
    if args.upgrade_from:
        subprocess.run(php+['-r',"""require "app/lib/bootstrap.php";if(!in_array(q_val('PRAGMA user_version'),[33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56],true))exit(2);
setting_save('upgrade_sentinel','keep');echo "Existing catalog ",q_val('SELECT count(*) FROM products'),PHP_EOL;"""],cwd=site,check=True)
        install(src,site)
    subprocess.run(php+[str(project/'tools/commerce-test.php'),'upgrade' if args.upgrade_from else 'clean'],cwd=site,check=True)
    subprocess.run(php+['app/jobs/commerce.php'],cwd=site,check=True)
    assert b'"schema": 56' in subprocess.check_output(php+['app/jobs/commerce.php','--check'],cwd=site)

if args.browser or args.unified_browser or args.trial_browser or args.supply_browser or args.pick_browser or args.listing_browser or args.crm_browser or args.buyer_browser or args.notifications_browser or args.queue_browser or args.watch_browser or args.phone_call_browser or args.tariffs_browser or args.cashflow_browser or args.replies_browser or args.media_sets_browser:
    import secrets, socket, time
    with tempfile.TemporaryDirectory(prefix='avtom_test_') as tmp:
        root=Path(tmp)
        site=root/'site'
        install(src,site)
        (root/'tools').mkdir()
        shutil.copy2(project/'tools/dev-router.php',root/'tools/dev-router.php')
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            address='127.0.0.1:'+str(sock.getsockname()[1])
        url='http://'+address
        pwd=secrets.token_hex(14)
        (site/'app/config.php').write_text("""<?php return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'"""+url+"""','dev'=>true,'commerce'=>['test'=>true,'suppliers'=>['offline-test'=>['enabled'=>false,'label'=>'Проверка JSON','url'=>'https://test-supply.example.invalid/search','rest'=>['host'=>'test-supply.example.invalid']]]]];""")
        subprocess.run(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test'))exit(2);
q_ins('users',['login'=>'test-ops','pass_hash'=>password_hash(trim(fgets(STDIN)),PASSWORD_DEFAULT),'role'=>'owner','name'=>'Менеджер']);
cm_stock(1,20,0,179900,'Тест');
q("DELETE FROM settings WHERE key='seed.photos_pending'");"""],input=pwd.encode(),cwd=root,check=True)
        server=subprocess.Popen(php+['-S',address,'-t','site','tools/dev-router.php'],cwd=root,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            time.sleep(.4)
            assert server.poll() is None
            import runpy
            options=dict(isolated=True,here=root,scr=args.screenshots or root/'shots',url=url,pwd=pwd,php=php,project=project)
            if args.browser: runpy.run_path(str(project/'tools/commerce-browser.py'),init_globals=options)
            if args.pick_browser: runpy.run_path(str(project/'tools/commerce-pick-browser.py'),init_globals=options)
            if args.supply_browser: runpy.run_path(str(project/'tools/commerce-supply-browser.py'),init_globals=options)
            if args.buyer_browser: runpy.run_path(str(project/'tools/commerce-buyer-browser.py'),init_globals=options)
            if args.notifications_browser: runpy.run_path(str(project/'tools/notifications-browser.py'),init_globals=options)
            if args.queue_browser: runpy.run_path(str(project/'tools/commerce-queue-browser.py'),init_globals=options)
            if args.crm_browser: runpy.run_path(str(project/'tools/commerce-crm-browser.py'),init_globals=options)
            if args.watch_browser: runpy.run_path(str(project/'tools/commerce-watch-browser.py'),init_globals=options)
            if args.replies_browser: runpy.run_path(str(project/'tools/replies-browser.py'),init_globals=options)
            if args.phone_call_browser: runpy.run_path(str(project/'tools/phone-call-browser.py'),init_globals=options)
            if args.cashflow_browser: runpy.run_path(str(project/'tools/cashflow-browser.py'),init_globals=options)
            if args.tariffs_browser: runpy.run_path(str(project/'tools/tariffs-browser.py'),init_globals=options)
            if args.media_sets_browser: runpy.run_path(str(project/'tools/media-sets-browser.py'),init_globals=options)
            if args.unified_browser: runpy.run_path(str(project/'tools/unified-browser.py'),init_globals=options)
            if args.trial_browser: runpy.run_path(str(project/'tools/trial-browser.py'),init_globals=options)
            if args.listing_browser: runpy.run_path(str(project/'tools/commerce-listing-browser.py'),init_globals=options)
            error=root/'data/error.log'
            assert not error.exists() or not error.stat().st_size,'PHP log contains errors'
        finally:
            server.terminate()
            server.wait()
