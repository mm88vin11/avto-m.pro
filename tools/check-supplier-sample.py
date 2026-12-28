#!/usr/bin/env python3
"""Run AVTO-M's supplier preview on two local JSON files. Never load a live shop."""
import argparse
import json
import math
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
EXAMPLES = ROOT / 'tools' / 'supplier-sample'
LIMIT = 262144
# Only literal requires of this release, rooted in the application source. No bootstrap or PHP config.
REQUIRE = re.compile(r"^require_once\s+(__DIR__|APP_DIR)\s*\.\s*'/((?:lib/)?[a-z0-9_]+\.php)';", re.M)
PRIVATE = {'token', 'apikey', 'accesstoken', 'refreshtoken', 'authorization', 'cookie',
           'setcookie', 'secret', 'clientsecret', 'xapikey', 'xauthtoken', 'credentials', 'password',
           'пароль', 'токен', 'ключдоступа', 'ключapi'}
BLOCKED = ('curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,'
           'stream_socket_server,stream_socket_sendto,socket_create,socket_connect,socket_sendto,'
           'dns_get_record,gethostbyname,gethostbynamel,mail,exec,shell_exec,passthru,system,'
           'proc_open,popen,pcntl_exec,dl,putenv')

# This program is fixed. JSON is read via stdin and never interpolated into executable text.
RUNNER = r'''<?php
if(PHP_SAPI!=='cli'||PHP_VERSION_ID<80200||!extension_loaded('mbstring')
    ||!extension_loaded('pdo_sqlite')||ini_get('allow_url_fopen')||function_exists('curl_init'))exit(2);
define('AVTOM',true);
define('APP_DIR',__DIR__.'/app');
define('AVTOM_AUDIT_DB',__DIR__.'/attributes.sqlite');
require APP_DIR.'/lib/db.php';
require APP_DIR.'/lib/accounts.php';
require APP_DIR.'/lib/helpers.php';
require APP_DIR.'/lib/product_specs.php';
require APP_DIR.'/commerce/core.php';

function fail_sample(string $code,string $message):never {
    echo cm_json(['ok'=>false,'error'=>$code,'message'=>$message]);
    exit(1);
}
// Only the six public test attributes from the initial catalogue, without any real offers or settings.
function fixture_attributes():void {
    $db=new PDO('sqlite:'.AVTOM_AUDIT_DB);
    $db->exec('CREATE TABLE attributes(id INTEGER PRIMARY KEY,code TEXT,name TEXT,unit TEXT,type TEXT,in_card INTEGER)');
    $put=$db->prepare('INSERT INTO attributes(code,name,unit,type,in_card) VALUES(?,?,?,?,1)');
    foreach([
        ['force','Выталкивающая сила','Н','number'],['length','Длина','мм','number'],
        ['body_d','Диаметр корпуса','мм','number'],['rod_d','Диаметр штока','мм','number'],
        ['volume','Объём','мл','number'],['place','Место установки','','text']
    ] as $a)$put->execute($a);
}
function check_envelope(array $node):void {
    $failure=['error','fail','failed','failure','denied','unauthorized','forbidden'];
    $status=$node['status']??'';
    $code=$node['error']['code']??$node['statusCode']??$status;
    $off=[false,0,'0','false'];
    if(!empty($node['error'])||!empty($node['errors'])||in_array($node['ok']??true,$off,true)
        ||in_array($node['success']??true,$off,true)||!empty($node['isError'])
        ||(is_string($status)&&in_array(strtolower($status),$failure,true))
        ||(is_numeric($code)&&(int)$code>=400&&(int)$code<=599)){
        $message=match(is_numeric($code)?(int)$code:0){
            401,403=>'Поставщик отказал в доступе. Сверьте права в кабинете и запросите пример успешного ответа.',
            429=>'Поставщик ограничил частоту запросов. Для проверки нужен сохранённый успешный ответ.',
            default=>'Поставщик сообщил об ошибке. Возьмите пример успешного ответа без служебных данных.'
        };
        fail_sample('supplier',$message);
    }
}
function mismatch(array $rows,array $rest,string $sku,string $brand):void {
    $foundSku=$foundBrand=false;
    foreach(array_is_list($rows)?$rows:[$rows] as $line){
        if(!is_array($line))continue;
        $s=$line[$rest['fields']['sku']]??null;
        $b=$line[$rest['fields']['brand']]??null;
        if(!is_scalar($s)||mb_strtoupper(trim((string)$s))!==$sku)continue;
        $foundSku=true;
        if(is_scalar($b)&&mb_strtoupper(trim((string)$b))===$brand)$foundBrand=true;
    }
    if(!$foundSku)fail_sample('sku','Артикул не найден. Проверьте поле, начальные нули, алфавит, дефисы и дробные черты.');
    if(!$foundBrand)fail_sample('brand','Артикул найден, но бренд не совпал. Проверьте название производителя и поле бренда.');
    fail_sample('warehouse','Проверьте поле и код склада. Для кода с нулями используйте строку, регистр важен.');
}
function simulate(array $v,array $row):array {
    $cost=cm_cents($row['cost']);
    $tiers=cm_tiers($v['tiers']);
    $price=cm_retail($cost,$tiers);
    $delay=cm_int($v['delay']??0,0,365);
    $slot=cm_vendor_slot(['supplier'=>1,'days'=>$row['days'],'delay'=>$delay],['base'=>0]);
    $quotes=[];
    foreach($v['market_prices']??[] as $input){
        $value=cm_cents($input);
        cm_require($value>0,'Проверьте цены сравнения.');
        $quotes[]=['price'=>$value,'used'=>true];
    }
    $median=cm_fin_median($quotes);
    $fees=$v['fees']??[];
    cm_require(!array_diff_key($fees,CM_RATE_FIELDS+CM_FIXED_FIELDS+array_flip(['target','return_rate','reverse','step'])),
        'Проверьте статьи затрат.');
    foreach($tiers as $from=>$bp)if($from<=$cost)$fees['markup']=cm_decimal($bp);
    $m=cm_margin($cost,$price,$fees,$median);
    return ['retail'=>cm_decimal($price),'eta_days'=>$slot['eta'],'median'=>$median===null?null:cm_decimal($median),
        'expenses'=>cm_decimal($m['expenses']),'profit'=>cm_decimal($m['profit']),'margin_pct'=>$m['margin'],
        'break_even'=>cm_decimal($m['breakEven']),'recommended'=>cm_decimal($m['recommended']),'target_met'=>$m['goalMet']];
}
$phase='mapping';
try{
    [$rawMap,$rawSample]=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);
    $map=json_decode($rawMap,true,32,JSON_THROW_ON_ERROR);
    $response=json_decode($rawSample,true,32,JSON_THROW_ON_ERROR);
    $api=['url'=>'https://offline.example.invalid/search','rest'=>['host'=>'offline.example.invalid']];
    $input=['column'=>$map['fields'],'path'=>implode("\n",$map['rows']??[])]+$map;
    $mapping=cm_supplier_mapping_input($input,$api);
    $rest=cm_supplier_rest_config(['mapping'=>$mapping]+$api);
    $sku=cm_code($map['sku']);
    $brand=cm_code($map['brand']);
    $phase='response';
    $rows=$response;
    check_envelope($rows);
    foreach($rest['rows'] as $name){
        if(!is_array($rows[$name]??null))fail_sample('path','В ответе нет списка по указанному пути. Проверьте rows.');
        $rows=$rows[$name];
        check_envelope($rows);
    }
    if(isset($rest['fields']['attributes']))fixture_attributes();
    try{$row=cm_supplier_parse($rest,$response,$sku,$brand);}
    catch(DomainException $e){
        if(str_starts_with($e->getMessage(),'Нет точного совпадения'))mismatch($rows,$rest,$sku,$brand);
        throw $e;
    }
    $out=['ok'=>true,'cost'=>$row['cost'],'currency'=>'RUB','quantity'=>$row['qty'],'available'=>$row['qty']>0,
        'days'=>$row['days'],'has_description'=>trim($row['description']??'')!=='','attributes'=>count($row['attributes']??[])];
    if(isset($map['simulation'])){
        $phase='simulation';
        $out['simulation']=simulate($map['simulation'],$row);
    }
    echo cm_json($out);
}catch(JsonException $e){
    fail_sample('json','Проверьте JSON. Вложенность должна быть меньше 32 уровней.');
}catch(DomainException $e){
    // Never forward raw replies or values supplied by the caller.
    $message=$e->getMessage();
    if($phase==='mapping')fail_sample('mapping','Проверьте имена полей, путь к списку, единицы и пару «поле склада и код».');
    if($phase==='simulation')fail_sample('simulation','Проверьте интервалы наценки, расходы, цены и целевую маржу.');
    foreach(CM_SUPPLIER_FIELDS as $key=>$label){
        if(str_contains($message,'«'.$label.'»'))fail_sample('response','Проверьте поле «'.$label.'» в предложении и соответствие '.$key.' в карте.');
    }
    $label=match(true){
        str_contains($message,'несколько точных')=>'Несколько совпадений. Уточните склад. Остатки не суммируются.',
        str_contains($message,'закупочную цену')=>'Проверьте цену и единицу. В копейках нужна целая сумма, в рублях допустимы две цифры после запятой.',
        str_contains($message,'RUB')=>'Требуется валюта RUB. Автоматического пересчёта валют нет.',
        str_contains($message,'остаток')=>'Остаток должен быть целым числом от 0 до 1 000 000.',
        str_contains($message,'срок поставки')=>'Срок должен быть целым числом до 365 дней или 8 760 часов.',
        str_contains($message,'1 000 строк')=>'Проверьте путь к списку. Нужно от 1 до 1 000 предложений.',
        default=>'Проверьте наличие и тип обязательных полей предложения.'
    };
    fail_sample('response',$label);
}
'''


class InputError(Exception):
    pass


def pairs(entries):
    row = {}
    for name, value in entries:
        if name in row:
            raise InputError('Повтор ключа в JSON. Оставьте одно значение для каждого поля.')
        if re.sub(r'[\s_-]', '', name).casefold() in PRIVATE:
            raise InputError('Удалите ключи доступа и заголовки авторизации из примера.')
        row[name] = value
    return row


def number(text):
    if not math.isfinite(float(text)):
        raise InputError('JSON содержит недопустимое число.')
    return float(text)


def read_sample(path):
    path = path.absolute()
    if (path.suffix.lower() != '.json' or not path.is_file() or path.is_symlink()
            or any(p.is_symlink() for p in path.parents)
            or ROOT / 'site' in path.resolve().parents):
        raise InputError('Укажите обычные локальные файлы .json вне папки сайта. Ссылки запрещены.')
    with path.open('rb') as handle:
        raw = handle.read(LIMIT + 1)
    if len(raw) > LIMIT:
        raise InputError('Каждый пример должен занимать не более 256 КБ.')
    try:
        text = raw.decode('utf-8-sig')
        data = json.loads(text, object_pairs_hook=pairs, parse_float=number, parse_constant=number)
    except (ValueError, RecursionError):
        raise InputError('Проверьте формат JSON и кодировку UTF-8.') from None
    if not isinstance(data, (list, dict)):
        raise InputError('Нужен объект или список JSON.')
    return text, data


def validate(mapping):
    keys = {'fields', 'rows', 'sku', 'brand', 'cost_unit', 'lead_unit', 'warehouse', 'warehouse_column', 'simulation'}
    strings = {'sku', 'brand', 'cost_unit', 'lead_unit'}
    if (not isinstance(mapping, dict) or set(mapping) - keys or not strings <= mapping.keys()
            or not isinstance(mapping.get('fields'), dict)
            or not isinstance(mapping.get('rows', []), list)
            or not all(isinstance(v, str) for v in mapping['fields'].values())
            or not all(isinstance(mapping[k], str) for k in mapping.keys() - {'rows', 'fields', 'simulation'})
            or not all(isinstance(k, str) and k.strip() for k in mapping.get('rows', []))):
        raise InputError('Проверьте карту полей по примеру. Подключения, адреса и команды не принимаются.')
    if any(re.search(r'[\r\n\u000b\u000c\u0085\u2028\u2029]', k) for k in mapping.get('rows', [])):
        raise InputError('Укажите каждый уровень пути отдельной строкой в списке rows.')
    if 'simulation' not in mapping:
        return
    sim = mapping['simulation']
    if (not isinstance(sim, dict) or set(sim) - {'tiers', 'delay', 'market_prices', 'fees'}
            or not isinstance(sim.get('tiers'), str) or not isinstance(sim.get('fees', {}), dict)
            or not isinstance(sim.get('market_prices', []), list) or len(sim.get('market_prices', [])) > 100
            or not all(type(v) in (str, int, float) for v in [sim.get('delay', 0), *sim.get('market_prices', []),
                                                             *sim.get('fees', {}).values()])):
        raise InputError('Проверьте блок simulation. Нужны интервалы наценки и числовые значения.')


def copy_code(dest):
    app = ROOT / 'site' / 'app'
    pending = [Path('commerce/core.php'), *(Path('lib') / n for n in
                ('db.php', 'accounts.php', 'helpers.php', 'product_specs.php'))]
    while pending:
        rel = pending.pop()
        target = dest / 'app' / rel
        if target.exists():
            continue
        path = app / rel
        if (rel.parent.name not in {'commerce', 'lib'} or rel.name in {'config.php', 'bootstrap.php'}
                or path.resolve() != path or not path.is_file()):
            raise OSError()
        text = path.read_text(encoding='utf-8')
        target.parent.mkdir(exist_ok=True, parents=True)
        target.write_text(text, encoding='utf-8')
        for where, name in REQUIRE.findall(text):
            pending.append(rel.parent / name if where == '__DIR__' else Path(name))


def preview(mapping, sample):
    php = shutil.which('php')
    if not php:
        raise OSError()
    with tempfile.TemporaryDirectory(prefix='avtom_supplier_') as folder:
        dest = Path(folder)
        copy_code(dest)
        (dest / 'preview.php').write_text(RUNNER, encoding='utf-8')
        command = [php, '-d', 'open_basedir=.', '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0',
                   '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'memory_limit=96M',
                   '-d', 'disable_functions=' + BLOCKED, '-d', 'display_errors=0', '-d', 'log_errors=0', 'preview.php']
        task = subprocess.run(command, input=json.dumps([mapping, sample]).encode(), capture_output=True,
                              cwd=dest, env={'PATH': os.defpath, 'LC_ALL': 'C.UTF-8'}, timeout=12)
        if task.returncode not in (0, 1):
            raise OSError()
        result = json.loads(task.stdout)
        if not isinstance(result, dict) or result.get('ok') is not (task.returncode == 0):
            raise OSError()
        return result


def display(result):
    if not result['ok']:
        return result['message']
    lines = ['Найдено одно точное предложение.',
             f"Закупка {result['cost']} ₽ · остаток {result['quantity']} шт. · срок {result['days']} дн.",
             f"Описание {'есть' if result['has_description'] else 'отсутствует'} · характеристик принято {result['attributes']}"]
    if not result['available']:
        lines.append('На складе нет товара. Предложение не будет видно покупателю.')
    if 'simulation' in result:
        s = result['simulation']
        lines += [f"По наценке {s['retail']} ₽ · срок с запасом {s['eta_days']} дн.",
                  f"Расходы {s['expenses']} ₽ · прибыль {s['profit']} ₽ · маржа {s['margin_pct']:.2f}%",
                  f"Безубыточность {s['break_even']} ₽ · рекомендация {s['recommended']} ₽"]
        if s['median'] is not None:
            lines.append(f"Медиана из примера {s['median']} ₽")
        if not s['target_met']:
            lines.append('Цена по наценке ниже цели. Проверьте расчёт перед продажей.')
    return re.sub(r'(?<=\d)\.(?=\d)', ',', '\n'.join(lines))


class Parser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, 'Укажите карту и ответ в двух файлах .json или выберите --demo. Справка --help.\n')


def main():
    parser = Parser(description='Локально проверить обезличенный ответ поставщика без доступа к магазину.')
    parser.add_argument('mapping', type=Path, nargs='?', help='Карта полей JSON')
    parser.add_argument('response', type=Path, nargs='?', help='Ответ поставщика JSON')
    parser.add_argument('--demo', action='store_true', help='Использовать комплектные примеры')
    parser.add_argument('--json', action='store_true', help='Вывести результат в JSON')
    args = parser.parse_args()
    if args.demo:
        if args.mapping or args.response:
            parser.error('')
        args.mapping, args.response = EXAMPLES / 'mapping.json', EXAMPLES / 'response.json'
    if not args.mapping or not args.response:
        parser.error('')
    try:
        mapping, schema = read_sample(args.mapping)
        validate(schema)
        sample, _ = read_sample(args.response)
        result = preview(mapping, sample)
        status = 0 if result['ok'] else 1
    except InputError as exc:
        result, status = {'ok': False, 'error': 'input', 'message': str(exc)}, 1
    except (OSError, subprocess.SubprocessError, ValueError):
        result, status = {'ok': False, 'error': 'runtime', 'message':
            'Проверьте доступ к файлам, исходный код проекта и PHP CLI от 8.2 с mbstring и pdo_sqlite.'}, 2
    print(json.dumps(result, ensure_ascii=False) if args.json else display(result))
    return status


if __name__ == '__main__':
    sys.exit(main())
