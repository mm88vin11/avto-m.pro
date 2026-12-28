#!/usr/bin/env python3
"""Run only AVTO-M's local preparation tools. Never install a release or start the web server."""
import argparse
from contextlib import contextmanager
from hashlib import sha256
from io import BytesIO
import os
from pathlib import Path
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
from zipfile import ZipFile

BASE = Path(__file__).resolve().parents[1]
RC = 'AVTO-M-3.2.0-rc4'
SHA = 'ed964eb981052561e30963cf6daf21f4e0a95be04054b8b149014802398969b8'
APPS = {
    'catalog':'check-pilot.py',
    'supplier':'check-supplier-sample.py',
    'margin':'check-first-margin.py',
    'profile':'check-provider-config.py'
}
TESTS = ['test-supplier-sample.py','test-first-margin.py','test-provider-config.py','test-pilot.py']
EXAMPLES = ['first-margin.json','provider-config/profiles.json','provider-config/validate.php',
            *['supplier-sample/'+file+'.json' for file in ('mapping','response','other-brand','error')]]

@contextmanager
def project():
    release=BASE/'release'
    if not release.exists():
        if not (BASE/'site/app/commerce/core.php').is_file():
            raise ValueError('Нужны файлы проекта или полный комплект с папкой release.')
        yield BASE
        return
    # Only this exact, published-to-Git release may be extracted by the standalone kit.
    archive=release/(RC+'.zip')
    if not archive.is_file() or archive.is_symlink() or archive.stat().st_size>32*1024**2:
        raise ValueError('В комплекте нет исходного архива RC4. Проверьте папку release.')
    payload=archive.read_bytes()
    if sha256(payload).hexdigest()!=SHA:
        raise ValueError('Архив сайта отличается от проверенной версии. Программа остановлена до распаковки.')
    with TemporaryDirectory(prefix='avtom_pilot_check_') as temp:
        root=Path(temp)
        with ZipFile(BytesIO(payload)) as pack:
            pack.extractall(root/'site')
        for name in list(APPS.values())+TESTS+EXAMPLES+['test-commerce.py','commerce-test.php']:
            file=BASE/'tools'/name
            dest=root/'tools'/name
            if file.is_symlink() or not file.is_file():
                raise ValueError('Проверьте инструменты в папке tools.')
            dest.parent.mkdir(exist_ok=True,parents=True)
            shutil.copyfile(file,dest)
        yield root

def execute(file, *args, seconds=180):
    cmd=[sys.executable,'-I','-B',str(file),*map(str,args)]
    allowed=('PATH','HOME','LANG','LC_ALL','TMP','TEMP','TMPDIR','SYSTEMROOT','WINDIR')
    env={k:v for k,v in os.environ.items() if k in allowed}
    return subprocess.run(cmd,timeout=seconds,env=env).returncode

def main():
    parser=argparse.ArgumentParser(description='AVTO-M. Подготовка без отправки данных. Параметры модуля — после его названия.')
    parser.add_argument('task',nargs='?',choices=['demo','test','full',*APPS],default='demo',
                        help='demo — примеры, test — проверки инструментов, full — также тесты магазина')
    parser.add_argument('args',nargs=argparse.REMAINDER)
    opts=parser.parse_args()
    if opts.task not in APPS and opts.args:
        parser.error('Для проверок и примеров дополнительные параметры не нужны.')
    if opts.task=='catalog':
        return execute(BASE/'tools'/APPS['catalog'],*opts.args)
    with project() as root:
        tools=root/'tools'
        if opts.task in APPS:
            return execute(tools/APPS[opts.task],*opts.args)
        if opts.task=='demo':
            cases=[('Поставщик','supplier',['--demo']),('Сверка выплаты','margin',[tools/'first-margin.json']),
                   ('Настройки платежей и перевозчиков','profile',[])]
            print('Учебные примеры. Права и реальные договоры не проверяются.',flush=True)
            for title,task,args in cases:
                print('\n'+title+'\n'+'─'*34,flush=True)
                code=execute(tools/APPS[task],*args)
                if code:return code
        else:
            for name in TESTS:
                print(name,flush=True)
                code=execute(tools/name)
                if code:return code
            if opts.task=='full':
                # The existing test suite freezes its tool tree next to a new, private installation.
                return execute(BASE/'tools/test-commerce.py','--source',root/'site',seconds=600)
        print('\nЛокальные проверки пройдены. Обмен с площадками не запускался.',flush=True)
        return 0

if __name__=='__main__':
    try:
        raise SystemExit(main())
    except (OSError,subprocess.TimeoutExpired):
        sys.exit('Проверка прервана. Проверьте доступ к временной папке, Python и PHP CLI.')
    except ValueError as e:
        sys.exit(str(e))
