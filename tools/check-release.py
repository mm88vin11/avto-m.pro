#!/usr/bin/env python3
"""Offline read-only preflight for the full AVTO-M release and both overlays.

Keep this script and the trusted manifests outside the web root. Never load
PHP configuration, order data, uploaded content or logs for this comparison.
"""
from pathlib import Path,PurePosixPath
from hashlib import sha256
from zipfile import BadZipFile,ZipFile
import argparse
import json
import os
import re
import sys

def valid(name):
    p=PurePosixPath(name)
    if (not name or name!=str(p) or p.is_absolute() or '\\' in name or ':' in name
            or '..' in p.parts or any(ord(c)<32 for c in name)):
        raise ValueError('Неверное имя файла в списке')
    if name in ('app/data/.htaccess','uploads/.htaccess'):
        return
    if (name.lower().startswith(('app/config.php','app/data/','uploads/','.env','app/commerce/private'))
        or re.search(r'(?i)\.(sqlite.*|db|log|sql\.gz|orig|key|pem|zip|env|bak|dump|tar|pyc)$',name)):
        raise ValueError('В списке есть файл с данными сервера')

def digest(f):
    h=sha256()
    for block in iter(lambda:f.read(1024*1024),b''):
        h.update(block)
    return h.hexdigest()

def manifest(path):
    m=json.loads(path.read_text(encoding='utf-8'))
    if not m['files'] or not re.fullmatch('[a-f0-9]{40}',m['commit']):
        raise ValueError('Уточните версию сборки')
    for n,s in m['files'].items():
        valid(n)
        if not re.fullmatch('[a-f0-9]{64}',s):
            raise ValueError('Повреждён список контрольных сумм')
    return m

def archive(path,m):
    with path.open('rb') as f:
        if digest(f)!=m['sha256']:
            raise ValueError('Контрольная сумма ZIP отличается. Скачайте комплект заново.')
    with ZipFile(path) as z:
        if len(z.namelist())!=len(m['files']) or set(z.namelist())!=set(m['files']):
            raise ValueError('Состав ZIP отличается')
        for entry in z.infolist():
            if (entry.external_attr>>16)&0o170000 not in (0,0o100000):
                raise ValueError('Недопустимая ссылка в архиве')
            with z.open(entry) as f:
                if digest(f)!=m['files'][entry.filename]:
                    raise ValueError('Файлы сборки отличаются от списка')

def compare(root,expected):
    if not root.is_dir() or root.is_symlink():
        raise ValueError('Укажите обычную папку с копией сайта')
    result={'Изменены':[],'Отсутствуют':[],'Ссылки или нестандартные файлы':[],'Дополнительный код':[]}
    for name,sha in expected.items():
        f=root
        for part in PurePosixPath(name).parts:
            f=f/part
            if f.is_symlink():
                result['Ссылки или нестандартные файлы'].append(name)
                break
        else:
            if not f.exists():
                result['Отсутствуют'].append(name)
            elif not f.is_file():
                result['Ссылки или нестандартные файлы'].append(name)
            else:
                with f.open('rb') as src:
                    if digest(src)!=sha:
                        result['Изменены'].append(name)
    def unreadable(exc):
        raise exc
    for folder,dirs,names in os.walk(root,followlinks=False,onerror=unreadable):
        base=Path(folder)
        for d in list(dirs):
            rel=(base/d).relative_to(root).as_posix()
            if rel in ('.git','app/data','uploads','app/commerce/private'):
                dirs.remove(d)
            elif (base/d).is_symlink():
                dirs.remove(d)
                result['Ссылки или нестандартные файлы'].append(rel)
        for n in names:
            rel=(base/n).relative_to(root).as_posix()
            if rel in expected or rel=='app/config.php':
                continue
            if n.lower() in ('.htaccess','.user.ini') or re.search(r'(?i)\.(php\d*|phtml|phar|css|js|mjs|html?|sql)$',n):
                result['Дополнительный код'].append(rel)
    return result

def main():
    parser=argparse.ArgumentParser(description='Сверить ZIP или копию сайта. Файлы останутся без изменений.')
    parser.add_argument('manifest',type=Path,help='JSON из доверенной поставки')
    parser.add_argument('--zip',type=Path,help='архив релиза')
    parser.add_argument('--site',type=Path,help='отдельная копия корня сайта с index.php')
    args=parser.parse_args()
    if not (args.zip or args.site):
        parser.error('Нужен --zip или --site')
    m=manifest(args.manifest)
    print('Версия',m['commit'][:12],'· файлов',len(m['files']))
    if args.zip:
        archive(args.zip,m)
        print('Состав и контрольные суммы ZIP совпали.')
    if args.site:
        if not {'index.php','.htaccess','app/.htaccess','uploads/.htaccess'}<=m['files'].keys() or m.get('kind')=='patch':
            raise ValueError('Для сравнения нужна полная ведомость версии до обновления или после него.')
        differences=compare(args.site,m['files'])
        if any(differences.values()):
            print('Есть отличия. Сохраните их и сверьте с разработчиком до обновления.')
            for label,items in differences.items():
                if items:
                    print(label,len(items))
                    for n in sorted(items)[:25]:
                        print('  ',json.dumps(n,ensure_ascii=False))
            return 1
        print('Код совпал. База, настройки и пользовательские данные не проверялись.')
    return 0

if __name__=='__main__':
    try:
        sys.exit(main())
    except (BadZipFile,OSError,ValueError,TypeError,AttributeError,KeyError) as exc:
        print('Проверка не завершена.',exc,file=sys.stderr)
        sys.exit(2)
