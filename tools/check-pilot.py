#!/usr/bin/env python3
"""AVTO-M. Inspect an offline SQLite backup for one shop and selected SKUs. No site bootstrap."""
from __future__ import annotations

import argparse
import json
import re
import sqlite3
import sys
from contextlib import closing
from pathlib import Path

MARKETS = {'wb': 'Wildberries', 'ozon': 'Ozon', 'ym': 'Яндекс Маркет', 'avito': 'Авито'}
REMOTE = {'wb': 'chrtId варианта WB', 'ozon': 'offer_id Ozon',
          'ym': 'offerId Маркета', 'avito': 'номер активного объявления'}
LIMIT = 2**63 - 1

class Problem(Exception):
    pass

def valid_id(v):
    return bool(re.fullmatch('[1-9][0-9]{0,18}', str(v))) and int(v) <= LIMIT

def channel(value):
    parts = re.fullmatch(r'(wb|ozon|ym|avito)\.(0|[1-9][0-9]{0,9})', value)
    if not parts:
        raise Problem('Укажите код площадки и номер магазина на сайте. Например, wb.0.')
    return parts[1], int(parts[2])

def snapshot(source):
    path = Path(source)
    if path.is_symlink() or not path.is_file() or path.name == 'avtom.sqlite':
        raise Problem('Выберите отдельную копию SQLite Backup, например pilot.sqlite.')
    if any(Path(str(path) + suffix).exists() for suffix in ('-wal','-shm','-journal')):
        raise Problem('У копии есть журнал. Создайте отдельный снимок через SQLite Backup.')
    # Only for a static snapshot, never use immutable on a database being written.
    db = sqlite3.connect(path.resolve().as_uri()+'?mode=ro&immutable=1', uri=True)
    try:
        db.row_factory = sqlite3.Row
        db.execute('PRAGMA query_only=ON')
        db.execute('PRAGMA trusted_schema=OFF')
        return db
    except Exception:
        db.close()
        raise

def inspect(db, skus, shop_key, location=None, platform=False):
    market, shop = channel(shop_key)
    if platform and market == 'avito':
        raise Problem('Для Авито выберите склад продавца.')
    if location is not None and (market == 'avito' or platform or not valid_id(location)):
        raise Problem('Место указывают только для склада продавца WB, Ozon или кампании Маркета. Нужен положительный ID.')
    if not 1 <= len(skus) <= 20 or any(not isinstance(x, str) or not 0 < len(x.strip()) <= 150
                                       or re.search(r'[\x00-\x1f\x7f]', x) for x in skus):
        raise Problem('Проверьте артикулы. Допустимо от 1 до 20 строк по 150 символов.')
    one = lambda sql, args=(): db.execute(sql, args).fetchone()
    schema = one('PRAGMA user_version')[0]
    if schema not in (33, 56):
        raise Problem('Поддерживаются база 2.24.8 и схема 56. Для другой версии проверьте обновление на копии.')
    if shop and not one('SELECT 1 FROM integration_shops WHERE kind=? AND id=?', ('avito' if market == 'avito' else 'mp', shop)):
        raise Problem('Указанный кабинет не найден. Проверьте площадку и номер магазина на сайте.')
    result = {'schema':schema,'channel':shop_key,'platform':platform,'local_only':True,
              'checks':[], 'products':[], 'notes':[]}
    checks = result['checks']
    if schema == 33:
        checks.append('Перед настройкой продаж обновите копию до схемы 56. Связи каталога проверены отдельно.')
    if not platform and market != 'avito':
        name = 'кампании Маркета' if market == 'ym' else 'склада продавца'
        if not location:
            checks.append('Нужна сверка ID '+name+' с кабинетом.')
        if market == 'ym' and schema == 56 and location and not one(
                'SELECT 1 FROM cm_inventory_route WHERE shop=? AND campaign=?', (shop, int(location))):
            checks.append('Проверьте маршрут в «Сверить остатки». У Маркета кампания и склад могут иметь разные номера.')
    if platform:
        result['notes'].append('Заказы со склада площадки сверяйте в общей ленте. Привязки к собственному остатку не требуются.')
    seen = set()
    for number, sku in enumerate(skus, 1):
        item = {'row':number, 'checks':[]}
        result['products'].append(item)
        todo = item['checks']
        product = one('''SELECT p.id,p.published,c.published AS category_visible FROM products p
                          LEFT JOIN categories c ON p.category_id=c.id WHERE p.sku=?''', (sku.strip(),))
        if not product:
            todo.append('Нет такого внутреннего артикула. Проверьте его в каталоге, включая нули и разделители.')
            continue
        pid = product['id']
        if pid in seen:
            todo.append('Та же карточка уже есть в списке. Оставьте одну строку.')
            continue
        seen.add(pid)
        if not product['published'] or not product['category_visible']:
            todo.append('Товар или категория скрыты на сайте. Выберите другую позицию для проверки покупки на сайте.')
        expected = None
        if market == 'avito':
            table = 'avito_items' + ('_'+str(shop) if shop else '')
            ad = one(f'SELECT excluded,avito_status,avito_id FROM {table} WHERE product_id=?',(pid,))
            if not ad or ad['avito_status'] != 'active' or not valid_id(ad['avito_id']):
                todo.append('Копия не подтверждает активное объявление. Обновите статус перед сверкой. Не восстанавливайте автоматически.')
            if ad and ad['excluded']:
                todo.append('Товар исключён из выгрузки. Сохраните исключение и согласуйте другую позицию.')
            if ad and valid_id(ad['avito_id']):
                expected = str(ad['avito_id'])
        else:
            binding = one('''SELECT offer_code,external_id,retired FROM mp_product_ids
                             WHERE market=? AND shop_id=? AND product_id=?''',
                          ('ymarket' if market=='ym' else market, shop, pid))
            if not binding or binding['retired'] or not binding['external_id']:
                todo.append('Нет действующей связи с карточкой именно этого магазина. Сверьте её в «Маркетплейсах».')
            elif market == 'wb':
                if not valid_id(binding['external_id']):
                    todo.append('Проверьте номер карточки WB. Для склада отдельно нужен chrtId.')
            else:
                expected = binding['offer_code']
                if not expected:
                    todo.append('Нужно подтвердить '+REMOTE[market]+' в карточке площадки.')
        if schema == 33 or platform:
            continue
        stock = one('SELECT qty,buffer,package_version FROM cm_sale_stock WHERE product=?', (pid,))
        if not stock:
            todo.append('Нет складского учёта. Уточните свободный остаток, страховой запас и время сверки.')
        else:
            item['free'] = max(0, stock['qty'] - stock['buffer'])
            item['kit'] = bool(stock['package_version'])
            if not item['free']:
                todo.append('Нет свободного остатка. Для комплекта проверьте запас всех его деталей.')
        link = one('SELECT id,remote,warehouse,enabled FROM cm_link WHERE product=? AND market=? AND shop=?',
                   (pid,market,shop))
        if not link:
            todo.append('Нет привязки склада. Проверьте '+REMOTE[market]+' и кабинет.')
            continue
        if not link['remote'] or (market in ('avito','wb') and not valid_id(link['remote'])):
            todo.append('Проверьте '+REMOTE[market]+'.')
        if expected and expected != link['remote']:
            todo.append('Привязка к остатку расходится с карточкой. Сопоставьте '+REMOTE[market]+' вручную.')
        if market != 'avito' and (not valid_id(link['warehouse']) or (location and str(location) != link['warehouse'])):
            todo.append('Проверьте склад или кампанию этой привязки. Она не подходит для выбранного места.')
        if not link['enabled']:
            todo.append('Передача по привязке выключена. Оставьте её выключенной до сверки.')
        elif not one('SELECT 1 FROM cm_stock_account WHERE link=?',(link['id'],)):
            todo.append('В копии нет отметки сверки кабинета. Откройте «Сверить остатки → Сверить кабинет».')
    result['notes'].append('Проверка выполнена без подключения к площадкам. Права API, актуальность привязок и очередь нужно сверить отдельно.')
    result['pending'] = len(checks) + sum(len(i['checks']) for i in result['products'])
    return result

def main():
    parser = argparse.ArgumentParser(description='Проверка копии AVTO-M. Программа не меняет данные и не отправляет запросов.')
    parser.add_argument('--snapshot', required=True, help='Отдельная согласованная копия SQLite')
    parser.add_argument('--channel', required=True, help='wb.0, ozon.0, ym.0, avito.0 или номер дополнительного магазина')
    parser.add_argument('--sku', action='append', required=True, help='Внутренний артикул. Повторите для каждой позиции.')
    parser.add_argument('--location', help='ID склада WB, Ozon или кампании Маркета')
    parser.add_argument('--platform', action='store_true', help='Продажа со склада площадки')
    parser.add_argument('--json', action='store_true')
    a=parser.parse_args()
    try:
        with closing(snapshot(a.snapshot)) as db:
            result=inspect(db,a.sku,a.channel,a.location,a.platform)
    except (OSError,sqlite3.Error,ValueError,Problem) as error:
        message=str(error) if isinstance(error,Problem) else 'Снимок не удалось проверить. Уточните версию и целостность копии.'
        print(json.dumps({'error':message},ensure_ascii=False) if a.json else message, file=sys.stderr)
        return 2
    if a.json:
        print(json.dumps(result,ensure_ascii=False,indent=2))
    else:
        print(MARKETS[a.channel.split('.')[0]],'·',a.channel,'· схема',result['schema'])
        for warning in result['checks']:
            print('•',warning)
        for item in result['products']:
            status='проверьте данные' if item['checks'] else 'локальные связи найдены'
            print('Строка',item['row'],'·',status)
            if 'free' in item:
                print('  Свободно по копии',item['free'],'шт.', '· по составу комплекта' if item['kit'] else '')
            for warning in item['checks']:
                print('  •',warning)
        print(*result['notes'],sep='\n')
    return 1 if result['pending'] else 0

if __name__ == '__main__':
    raise SystemExit(main())
