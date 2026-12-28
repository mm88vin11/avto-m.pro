#!/usr/bin/env python3
"""Exercise the public CLI with temporary fixtures only, including invalid and private-looking inputs."""
import json
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

TOOL = Path(__file__).resolve().with_name('check-provider-config.py')
CANARY = 'SYNTHETIC_DO_NOT_PRINT'
checks = 0


def run(*args, code=0, raw=b'', env=None):
    global checks
    result = subprocess.run([sys.executable,str(TOOL),*args], input=raw, capture_output=True,
                            env=env, cwd=tmp, timeout=15)
    output = result.stdout + result.stderr
    if result.returncode != code or CANARY.encode() in output or b'Traceback' in output:
        raise AssertionError(f'Check {checks+1} returned {result.returncode} or exposed input')
    checks += 1
    return result.stdout


def check(plan, code=0):
    raw = json.dumps(plan).encode()
    result = json.loads(run('--file','-','--json',raw=raw,code=code))
    assert result['offline'] and result['ok']==(code==0)
    return result


def change(name, code=1, **patch):
    row = check({name:examples[name] | patch},code)['profiles'][name]
    assert row['ok']==(code==0) and bool(row['errors'])==(code!=0)
    return row


with TemporaryDirectory(prefix='avtom_test_profiles_') as folder:
    tmp = Path(folder)
    examples = json.loads(run('--example','all'))
    assert len(examples)==11
    assert list(examples)==[name.split(' — ')[0] for name in run('--list').decode().splitlines()
                            if not name.startswith(' ')]
    default = json.loads(run('--json'))
    assert default['examples'] and default['ok']
    results = check(examples)['profiles']
    assert results['payments.yoo']['facts']['methods']==['yoo','sbp']
    assert results['payments.yandex']['facts']['basket_positions']==2
    for name in examples:
        assert json.loads(run('--example',name))=={name:examples[name]}
        assert results[name]['ok'] and results[name]['need']
    for name in ('delivery.search-ozon','delivery.search-cdek'):
        assert results[name]['facts']['box']==dict(length=32,width=20,height=20,weight=1020)
        assert 'box' not in change(name,0,auto_rate=False,tare=0)['facts']
        change(name,tare=0)
        change(name,padding=51)
        change(name,tare=50001)
        change(name,limit='0')
        change(name,auto_rate='false')
    for name in ('delivery.cdek-point','delivery.ozon'):
        assert results[name]['facts']['fixed_point']
    change('delivery.ozon',point_id=0)
    change('delivery.ozon',point_id=True)
    change('delivery.ozon',shipment_method_id=100000000000)
    change('delivery.ozon',limit='0.00')
    change('delivery.cdek-v2',limit='0')
    change('delivery.cdek-v2',from_code=-1)
    change('delivery.cdek-point',point='0')
    change('delivery.cdek-point',point='A'*33)
    change('delivery.express',price='-1.20')
    change('delivery.express',price='1.003')
    change('delivery.express',price='10000000.01')
    change('delivery.express',**{'class':'Courier'})
    change('delivery.express',0,price='300,50',status_push=True)
    change('delivery.cdek',adapter_host='https://example.invalid/'+CANARY)
    change('payments.yoo',sandbox=False)
    change('payments.yoo',sbp=1)
    change('payments.yoo',vat='12')
    assert change('payments.yoo',0,sbp=False)['facts']['methods']==['yoo']
    for name,vat in [('payments.yoo','12'),('payments.yandex','10'),('payments.ozon-checkout','VAT_22')]:
        assert change(name,0,receipt=True,vat=vat,delivery_vat=vat)['facts']['basket_positions']==2
        change(name,receipt=True,vat=vat,delivery_vat='INVALID')
        change(name,receipt=True,vat='',delivery_vat=vat)
        change(name,0,refund_api=True)
    conflict=change('payments.yandex',receipt=True,vat='1',delivery_vat='1',refund_api=True)
    assert 'кабинете' in conflict['errors'][0]
    change('payments.ozon-checkout',0,notifications=True,receipt=True,vat='VAT_NONE',delivery_vat='VAT_5',refund_api=True)
    change('payments.ozon',receipt=True)
    for hosts in ([], ['localhost'], ['*.example.invalid'], ['127.0.0.1'], ['1:1:1:1::1'],
                  ['User@domain.invalid'], ['HTTPS://example.invalid'], ['example.invalid/'],
                  ['example.invalid:443'], ['a.invalid','a.invalid'], [[]], ['a.'+'a'*64+'.invalid']):
        change('payments.ozon-checkout',hosts=hosts)
    broken = {'payments.yoo':examples['payments.yoo'], 'delivery.cdek-point':{}}
    mixed = check(broken,1)
    assert mixed['profiles']['payments.yoo']['ok'] and not mixed['profiles']['delivery.cdek-point']['ok']
    assert any('tariff' in s for s in mixed['profiles']['delivery.cdek-point']['errors'])
    assert any('онлайн-оплаты' in s for s in check({'delivery.express':examples['delivery.express']})['notes'])
    for field in ('secret','key','network','enabled','token','credential','phone','address','url',CANARY):
        change('payments.yoo',**{field:CANARY})
    change('payments.yoo',receipt=True,vat=CANARY,delivery_vat='2')
    check({CANARY:{}},2)
    run('--example',CANARY,code=2)
    run('--'+CANARY,code=2)
    for bad in [b'{}',b'[]',b'\xff',b'{"x":',b'{"x":NaN}',b'{"x":1,"x":2}',b'x'*65537,
                b'{"payments.yoo":{"sandbox":true,"sandbox":false}}']:
        assert 'error' in json.loads(run('--json','--file','-',code=2,raw=bad))
    path=tmp/'plan.json'
    payload=json.dumps(examples).encode()
    path.write_bytes(payload)
    # Loading php.ini or using an inherited auto_prepend_file would abort this invocation.
    (tmp/'abort.php').write_text('<?php exit(42);')
    (tmp/'php.ini').write_text('auto_prepend_file="'+str(tmp/'abort.php')+'"\n')
    env=dict(os.environ, PHPRC=str(tmp/'php.ini'), PHP_INI_SCAN_DIR=str(tmp))
    run('--file',str(path),env=env)
    assert path.read_bytes()==payload
    run('--file',str(tmp/'abort.php'),code=2)
    run('--file',str(tmp/(CANARY+'.json')),code=2)
    if os.name!='nt':
        link=tmp/'linked.json'
        link.symlink_to(path)
        run('--file',str(link),code=2)
    run('--json',code=2,env=dict(os.environ,PATH=str(tmp)))
print(f'PASS provider-config. {checks} CLI checks, {len(examples)} profiles, offline.')
