#!/usr/bin/env python3
"""Offline validation of a redacted payment and delivery plan, never an active configuration."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
DIR = ROOT/'tools'/'provider-config'
LIMIT = 65536
NO_NETWORK = ('curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,stream_socket_server,'
              'socket_create,socket_connect,socket_sendto,mail,gethostbyname,gethostbynamel,dns_get_record,'
              'exec,shell_exec,passthru,system,popen,proc_open,pcntl_exec,fopen,file_put_contents,'
              'file_get_contents,readfile,unlink,rename,touch,mkdir,rmdir,copy,chmod')


class InputError(Exception):
    """Static messages only. Never include an input path, key, value or raw PHP error."""


class SafeParser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, 'Проверьте параметры команды через --help. Не передавайте ключи и адреса.\n')


def parse(raw):
    def nonfinite(_):
        raise InputError('Используйте конечные числа JSON.')

    def unique(pairs):
        result = {}
        for key, value in pairs:
            if key in result:
                raise InputError('Удалите повторяющиеся ключи JSON.')
            result[key] = value
        return result

    if len(raw) > LIMIT:
        raise InputError('Файл больше 64 КиБ.')
    try:
        data = json.loads(raw.decode('utf-8'), object_pairs_hook=unique, parse_constant=nonfinite)
    except (ValueError, RecursionError):
        raise InputError('Проверьте JSON и кодировку UTF-8.') from None
    if type(data) is not dict or not data:
        raise InputError('Ожидается непустой объект JSON с одним или несколькими профилями.')
    return data


def load(path):
    if path == '-':
        return parse(sys.stdin.buffer.read(LIMIT+1))
    file = Path(path)
    if file.suffix.lower() != '.json' or file.is_symlink() or not file.is_file():
        raise InputError('Нужен обычный локальный файл .json или ввод через --file -.')
    with file.open('rb') as stream:
        return parse(stream.read(LIMIT+1))


def domain(s):
    return (isinstance(s, str) and len(s) <= 253 and re.fullmatch(
        r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', s))


def validate(v, template):
    # Only known, typed fields can cross into the PHP process.
    if type(v) is not dict:
        return ['Ожидается объект JSON.']
    if v.keys()-template.keys():
        return ['Есть лишние поля. Используйте --example без ключей, контактов, адресов и флагов включения.']
    errors = []
    for key, example in template.items():
        if key not in v:
            errors.append(f'Добавьте поле {key}.')
            continue
        value = v[key]
        if type(example) is bool:
            if type(value) is not bool:
                errors.append(f'{key} принимает только true или false без кавычек.')
            elif key == 'sandbox' and not value:
                errors.append('Оставьте sandbox=true. Рабочий режим здесь недоступен.')
        elif type(example) is int:
            low, high = {'padding': (0, 50), 'tare': (0, 50000),
                         'from_code': (1, 2147483647), 'tariff': (1, 2147483647)}.get(key, (1, 99999999999))
            if type(value) is not int or not low <= value <= high:
                errors.append(f'{key} ожидает целое число от {low} до {high}.')
        elif key in ('price','limit'):
            if type(value) is not str or not re.fullmatch(r'[0-9]{1,9}(?:[.,][0-9]{1,2})?', value):
                errors.append(f'{key} задайте строкой в рублях с точностью до копеек.')
        elif key in ('hosts','adapter_host'):
            names = [value] if key == 'adapter_host' else value
            if (type(names) is not list or not 1 <= len(names) <= 32
                    or not all(domain(s) for s in names) or len(names) != len(set(names))):
                errors.append(f'{key} требует домены в нижнем регистре без схемы, пути, IP и повторов.')
        elif type(value) is not str or not re.fullmatch('[A-Za-z0-9_-]{0,60}', value):
            errors.append(f'Уточните формат поля {key}.')
    if v.get('receipt') is False and (v.get('vat') or v.get('delivery_vat')):
        errors.append('Передача данных для чека выключена. Оставьте vat и delivery_vat пустыми.')
    return errors


def run_php(profiles):
    exe = shutil.which('php')
    if not exe:
        raise InputError('Нужен PHP CLI 8.2 или новее с mbstring.')
    roots = [DIR, ROOT/'site'/'app'/'commerce', ROOT/'site'/'app'/'lib']
    # Do not load local php.ini, site bootstrap, real credentials or environment variables.
    cmd = [exe, '-n', '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0',
           '-d', 'disable_functions='+NO_NETWORK, '-d', 'open_basedir='+os.pathsep.join(map(str, roots)),
           '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'memory_limit=128M']
    opts = dict(capture_output=True, cwd=DIR, timeout=10, env={'LC_ALL':'C'})
    probe = subprocess.run(cmd+['-r','exit(extension_loaded("mbstring")?0:1);'], **opts)
    if probe.returncode:
        cmd += ['-d','extension=mbstring']
    raw = json.dumps(profiles, ensure_ascii=False, separators=(',',':')).encode()
    checked = subprocess.run(cmd+[str(DIR/'validate.php'),'--offline'], input=raw, **opts)
    if checked.returncode:
        raise InputError('Не удалось вызвать проверки проекта. Нужны PHP CLI 8.2+, mbstring и исходный каталог site/app.')
    data = json.loads(checked.stdout)
    if type(data) is not dict or data.keys() != profiles.keys():
        raise InputError('Не все проверки проекта завершились.')
    return data


def report(profiles, catalog):
    if profiles.keys()-catalog.keys():
        raise InputError('Неизвестный профиль. Команда --list покажет доступные варианты.')
    ready, rows = {}, {}
    for name, v in profiles.items():
        entry = catalog[name]
        errors = validate(v, entry['sample'])
        rows[name] = {'title': entry['title'], 'need': entry['need'], 'ok':False, 'errors':errors}
        if not errors:
            ready[name] = v
    if ready:
        for name, check in run_php(ready).items():
            rows[name].update(check)
    notes = ['Проверена форма параметров. Договоры, ключи и доступность сервисов не проверялись.']
    if any(name.startswith('delivery.') for name in profiles):
        if not any(name.startswith('payments.') and row['ok'] for name, row in rows.items()):
            notes.append('Для доставки потребуется хотя бы один способ онлайн-оплаты. В этом наборе нет проверенного способа.')
    if any(name.startswith('delivery.search-') for name in profiles):
        notes.append('Для выдачи ПВЗ в поиске нужен загруженный справочник. Размеры и тарифы требуют сверки.')
    if any(type(v) is dict and (v.get('notifications') or v.get('status_push')) for v in profiles.values()):
        notes.append('Для уведомлений нужен публичный HTTPS-адрес. Получение и подпись проверяют отдельно на стенде.')
    if any(type(v) is dict and (v.get('receipt') or v.get('refund_api')) for v in profiles.values()):
        notes.append('Данные чека и возврат через API требуют отдельного подтверждения договора владельцем.')
    return {'offline':True, 'ok':all(r['ok'] for r in rows.values()), 'profiles':rows, 'notes':notes}


def main():
    p = SafeParser(allow_abbrev=False, description='Проверка обезличенного плана подключений без сети. Без параметров проверяет все примеры.')
    actions = p.add_mutually_exclusive_group()
    actions.add_argument('--file', metavar='PLAN.json', help='файл профилей или - для стандартного ввода')
    actions.add_argument('--list', action='store_true', help='профили и что потребуется для подключения')
    actions.add_argument('--example', metavar='NAME', help='шаблон профиля или all для всех')
    p.add_argument('--json', action='store_true', help='результат для автоматической проверки')
    args = p.parse_args()
    try:
        catalog = load(str(DIR/'profiles.json'))
        if args.list:
            for name, entry in catalog.items():
                print(f"{name} — {entry['title']}\n  {entry['need']}")
            return 0
        examples = {name: entry['sample'] for name,entry in catalog.items()}
        if args.example is not None:
            if args.example != 'all' and args.example not in examples:
                raise InputError('Неизвестный профиль. Используйте --list.')
            data = examples if args.example == 'all' else {args.example: examples[args.example]}
            print(json.dumps(data, ensure_ascii=False, indent=2))
            return 0
        outcome = report(load(args.file) if args.file is not None else examples, catalog)
        outcome['examples'] = args.file is None
        if args.json:
            print(json.dumps(outcome, ensure_ascii=False))
        else:
            print('Образцы. Настройки сайта не изменены.' if outcome['examples'] else 'Проверка локального плана без сети.')
            for name, row in outcome['profiles'].items():
                print(f"{'OK' if row['ok'] else 'Исправить'}  {name} — {row['title']}")
                for error in row['errors']:
                    print('  '+error)
                print('  '+row['need'])
            print('\n'+'\n'.join(outcome['notes']))
        return 0 if outcome['ok'] else 1
    except (InputError, OSError, subprocess.SubprocessError, ValueError, KeyError, TypeError) as exc:
        message = str(exc) if isinstance(exc,InputError) else 'Не удалось прочитать план или выполнить локальную проверку.'
        if args.json:
            print(json.dumps({'offline':True,'ok':False,'error':message}, ensure_ascii=False))
        else:
            print(message, file=sys.stderr)
        return 2


if __name__ == '__main__':
    sys.exit(main())
