#!/usr/bin/env python3
"""Reconcile one delivered kit against the marketplace statement. No deployment or live DB."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

APP = Path(__file__).resolve().parents[1] / "site" / "app"
LIMIT = 65536
EXPENSES = {
    "purchase": "Закупка комплекта", "commission": "Комиссия",
    "shipping": "Логистика", "acquiring": "Эквайринг", "tax": "Налог",
    "ads": "Реклама", "other": "Упаковка и прочее",
}


class InputError(Exception):
    pass


def unique(pairs):
    data = {}
    for key, value in pairs:
        if key in data:
            raise InputError("Поле указано дважды. Оставьте по одному значению каждого поля.")
        data[key] = value
    return data


def fields(obj, path, keys):
    if not isinstance(obj, dict):
        raise InputError(f"{path} — ожидается объект JSON.")
    for key in keys.split():
        if key not in obj:
            raise InputError(f"Заполните {path}.{key}. При отсутствии расходов укажите 0.")
    if obj.keys() - set(keys.split()):
        raise InputError(f"В разделе «{path}» лишние поля. Оставьте только поля образца.")


def number(value, path, positive=False):
    if type(value) not in (str, int) or not re.fullmatch(r"[0-9]{1,8}(?:[.,][0-9]{1,2})?", str(value)):
        raise InputError(f"{path} — укажите число без знака с точностью до двух знаков после запятой.")
    text = str(value).replace(",", ".")
    whole, _, fraction = text.partition(".")
    cents = int(whole) * 100 + int(fraction.ljust(2, "0"))
    if positive and not cents:
        raise InputError(f"{path} — нужна сумма больше нуля.")
    if path.endswith("_pct"):
        if cents >= 10000:
            raise InputError(f"{path} — укажите процент меньше 100.")
    elif cents > 1_000_000_000:
        raise InputError(f"{path} — сумма превышает 10 млн ₽.")


def read_input(source):
    if source == "-":
        raw = sys.stdin.buffer.read(LIMIT + 1)
    else:
        file = Path(source)
        if not file.is_file() or file.suffix.lower() != ".json":
            raise InputError("Укажите существующий файл .json или передайте данные через стандартный ввод.")
        with file.open("rb") as handle:
            raw = handle.read(LIMIT + 1)
    if len(raw) > LIMIT:
        raise InputError("Файл больше 64 КБ. Оставьте одну продажу по образцу.")
    try:
        data = json.loads(raw.decode("utf-8-sig"), object_pairs_hook=unique, parse_float=str)
    except json.JSONDecodeError as exc:
        raise InputError(f"Ошибка JSON в строке {exc.lineno}, столбец {exc.colno}.") from None
    except (UnicodeError, ValueError, RecursionError):
        raise InputError("Проверьте кодировку UTF-8 и структуру JSON.") from None
    fields(data, "продажа", "currency market components prices plan report seller")
    if data["currency"] != "RUB":
        raise InputError("Нужны все суммы в рублях и значение RUB в currency.")
    if data["market"] not in ("wb", "ozon", "ym", "avito"):
        raise InputError("В market укажите wb, ozon, ym или avito.")
    parts = data["components"]
    if not isinstance(parts, list) or not 1 <= len(parts) <= 100:
        raise InputError("В components укажите от 1 до 100 разных компонентов.")
    seen = set()
    for i, part in enumerate(parts, start=1):
        path = f"компонент №{i}"
        fields(part, path, "ref units plan_unit actual_unit")
        ref = part["ref"]
        if not isinstance(ref, str) or not re.fullmatch(r"[A-Z][A-Z0-9]{0,4}", ref):
            raise InputError(f"{path} — используйте короткую метку A, B или C1 вместо артикула.")
        if ref in seen:
            raise InputError(f"{path} — метка повторяется. Укажите количество одинаковых деталей в units.")
        seen.add(ref)
        if type(part["units"]) is not int or not 1 <= part["units"] <= 1000:
            raise InputError(f"{path}.units — нужно целое число от 1 до 1 000.")
        for key in ("plan_unit", "actual_unit"):
            number(part[key], f"{path}.{key}", True)
    prices = data["prices"]
    if not isinstance(prices, dict) or prices.keys() - {"wb", "ozon", "ymarket", "avito"}:
        raise InputError("В prices допустимы wb, ozon, ymarket и avito. Для пропуска медианы укажите {}.")
    for key, value in prices.items():
        number(value, f"prices.{key}", True)
    for group, keys in {
        "plan": "price target_pct commission_pct acquiring_pct tax_pct ads_pct shipping packing other",
        "report": "revenue commission shipping acquiring ads other payout",
        "seller": "tax packing other",
    }.items():
        fields(data[group], group, keys)
        for key, value in data[group].items():
            number(value, f"{group}.{key}", key in ("price", "revenue"))
    return data


# Reuse the same cost, order snapshot, tax allocation and reconciliation paths as the admin.
# Intentionally avoid bootstrap.php, config.php, db.php and any paths supplied in the JSON.
ENGINE = r"""
define('AVTOM', true);
define('APP_DIR', getcwd());
require APP_DIR.'/commerce/core.php';
require_once APP_DIR.'/lib/site_pricing.php';
function cfg($key,$default=null){return $key==='commerce'?['network'=>false,'network_lock'=>true]:$default;}
function db(){
    static $pdo;
    return $pdo??=new PDO('sqlite::memory:',null,null,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
}
function q($sql,$params=[]){$s=db()->prepare($sql);$s->execute($params);return $s;}
function q_one($sql,$params=[]){$r=q($sql,$params)->fetch();return $r===false?null:$r;}
function q_val($sql,$params=[]){$r=q($sql,$params)->fetchColumn();return $r===false?null:$r;}
function q_all($sql,$params=[]){return q($sql,$params)->fetchAll();}
function q_ins($table,$row){
    q("INSERT INTO $table (".implode(',',array_keys($row)).") VALUES (".implode(',',array_fill(0,count($row),'?')).")",array_values($row));
    return (int)db()->lastInsertId();
}
function receipt($market,$tag,$price){
    $sale=q_ins('cm_order',['market'=>$market,'shop'=>0,'remote'=>$tag,'version'=>1,'state'=>'done','payment'=>'external',
        'method'=>'market','delivery'=>'market','address'=>'','subtotal'=>$price,'total'=>$price,'created'=>time(),'updated'=>time()]);
    q_ins('cm_line',['sale'=>$sale,'product'=>1,'sku'=>'KIT','title'=>'Комплект','qty'=>1,'price'=>$price]);
    return cm_fin_sale($sale);
}
function summary($sale){
    $line=cm_fin_parts($sale)[0];
    cm_require(isset($line['profit'],$line['target'])&&$line['profit']===$sale['profit'],'Не удалось сверить состав расходов.');
    return ['revenue'=>$sale['revenue']]+$line['fees']+['profit'=>$sale['profit'],'margin_pct'=>number_format($sale['margin'],2,'.',''),
        'target_profit'=>$line['target'],'gap'=>$sale['profit']-$line['target']];
}
try{
    $v=json_decode(stream_get_contents(STDIN),true,12,JSON_THROW_ON_ERROR);
    $market=$v['market'];$plan=$v['plan'];
    $report=array_map('cm_cents',$v['report']);$seller=array_map('cm_cents',$v['seller']);
    $expectedPayout=$report['revenue']-array_sum(array_intersect_key($report,array_flip(['commission','shipping','acquiring','ads','other'])));
    if($expectedPayout!==$report['payout']){
        echo cm_json(['error'=>'payout','calculated'=>$expectedPayout,'reported'=>$report['payout'],'difference'=>$report['payout']-$expectedPayout]);
        exit(3);
    }
    db()->exec("PRAGMA temp_store=MEMORY; PRAGMA foreign_keys=ON;
        CREATE TABLE settings(key TEXT PRIMARY KEY,value TEXT);
        CREATE TABLE products(id INTEGER PRIMARY KEY); INSERT INTO products VALUES (1);");
    foreach(['schema','fulfill','finance','insights'] as $name)db()->exec(file_get_contents(APP_DIR."/commerce/$name.sql"));
    $supplier=cm_supplier(['name'=>'Локальная сверка','delay'=>0,'tiers'=>'0=0']);
    $parts=[];
    foreach($v['components'] as $part){
        $ref=$part['ref'];$units=$part['units'];
        $data=['brand'=>'KIT','sku'=>$ref,'title'=>$ref,'qty'=>$units,'days'=>0];
        $id=cm_offer($supplier,['cost'=>$part['plan_unit']]+$data);
        cm_part(1,$id,$units);
        $parts[$ref]=['units'=>$units,'plan'=>cm_cents($part['plan_unit'])*$units,'actual'=>cm_cents($part['actual_unit'])*$units];
    }
    $cost=cm_cost(1)['cost'];
    $prices=[];
    foreach($v['prices'] as $k=>$price)$prices[$k]=['used'=>true,'price'=>cm_cents($price)];
    $median=cm_fin_median($prices);
    $fees=cm_fin_params(['commission'=>$plan['commission_pct'],'acquiring'=>$plan['acquiring_pct'],'tax'=>$plan['tax_pct'],
        'ads'=>$plan['ads_pct'],'target'=>$plan['target_pct'],'logistics'=>$plan['shipping'],'packing'=>$plan['packing'],
        'surcharge'=>$plan['other'],'sources'=>array_keys($prices)]);
    $price=cm_cents($plan['price']);
    $guide=cm_margin($cost,$price,$fees,$median);
    cm_fin_store(1,$market.'.0',$fees,'Проверка','План');
    $estimated=summary(receipt($market,'PLAN',$price));
    $sale=receipt($market,'REPORT',$report['revenue']);
    $revised=summary($sale);
    cm_require($estimated['profit']===$guide['profit'],'Проверьте расходы в плане и заказе.');
    // Update the purchase invoice only after both immutable order snapshots have been captured.
    foreach($v['components'] as $part)cm_offer($supplier,['brand'=>'KIT','sku'=>$part['ref'],'title'=>$part['ref'],
        'cost'=>$part['actual_unit'],'days'=>0,'qty'=>$part['units']]);
    $actualCost=cm_cost(1)['cost'];
    cm_require($actualCost<=1000000000,'Закупка по накладной выше 10 млн ₽. Проверьте цену и количество.');
    $amounts=['purchase'=>$actualCost,'tax'=>$seller['tax'],'other'=>$seller['packing']+$seller['other']+$report['other']]+$report;
    cm_fin_settle(['id'=>$sale['id'],'version'=>$sale['version'],'reference'=>'REPORT','checked'=>1]+
        array_map('cm_decimal',array_intersect_key($amounts,CM_REAL)),'Проверка');
    $verified=cm_fin_sale($sale['id']);
    cm_require($verified['basis']==='actual'&&$verified['expected']===$sale['expected'],'Не удалось подтвердить исходный план.');
    $actual=summary($verified);
    cm_require($actual['profit']===$report['payout']-$actualCost-array_sum($seller),'Проверьте выплату и расходы продавца.');
    $effects=['price'=>$revised['profit']-$estimated['profit']];
    foreach(CM_REAL as $key=>$_)$effects[$key]=$revised[$key]-$actual[$key];
    cm_require(array_sum($effects)===$actual['profit']-$estimated['profit'],'Разница с планом не сходится.');
    echo cm_json(['market'=>$market,'currency'=>'RUB','components'=>$parts,'median'=>$median,'minimum'=>$guide['minPrice'],
        'recommended'=>$guide['recommended'],'payout'=>$report['payout'],'target_pct'=>$fees['target'],'plan'=>$estimated,
        'at_sale_price'=>$revised,'actual'=>$actual,'effects'=>$effects,'profit_delta'=>array_sum($effects),'target_met'=>$actual['gap']>=0]);
}catch(DomainException $e){
    echo cm_json(['error'=>$e->getMessage()]);exit(2);
}catch(Throwable $e){exit(1);}
"""


def engine(data):
    php = shutil.which("php")
    if not php:
        raise RuntimeError("Установите PHP CLI 8.2+ с pdo_sqlite и mbstring и проверьте команду php -v.")
    if not (APP / "commerce/core.php").is_file():
        raise RuntimeError("Рядом с tools нужна папка site с файлами этой версии проекта.")
    # Do not inherit application credentials, PHP_INI_SCAN_DIR or custom auto_prepend_file.
    clean = {k: os.environ[k] for k in ("SystemRoot", "WINDIR") if k in os.environ}
    command = [php, "-n", "-d", "display_errors=0", "-d", "log_errors=0",
               "-d", "allow_url_fopen=0", "-d", "memory_limit=128M",
               "-d", "open_basedir=" + os.pathsep.join(("commerce", "lib")),
               "-d", "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,mail,exec,shell_exec,system,proc_open,popen"]
    run = dict(cwd=APP, env=clean, capture_output=True, timeout=10)
    probe = subprocess.run(command + ["-m"], stdin=subprocess.DEVNULL, **run)
    modules = probe.stdout.lower().splitlines()
    for name in ("pdo", "pdo_sqlite", "mbstring"):
        if name.encode() not in modules:
            command.extend(("-d", "extension=" + name))
    preflight = ("if(PHP_VERSION_ID<80200||PHP_INT_SIZE<8||!extension_loaded('pdo_sqlite')"
                 "||!extension_loaded('mbstring'))exit(4);")
    result = subprocess.run(command + ["-r", preflight + ENGINE], input=json.dumps(data).encode(), **run)
    if result.returncode == 4:
        raise RuntimeError("Нужен 64-битный PHP CLI 8.2+ с модулями pdo_sqlite и mbstring.")
    if result.returncode not in (0, 2, 3):
        raise RuntimeError("Не удалось запустить расчёт. Проверьте версию PHP и целостность папки site/app.")
    try:
        report = json.loads(result.stdout)
    except ValueError:
        raise RuntimeError("Ядро расчёта не вернуло результат. Проверьте комплект файлов проекта.") from None
    if result.returncode == 2:
        raise InputError(report["error"])
    report["money_unit"] = "kopeck"
    return result.returncode, report


def rub(cents, signed=False):
    if cents is None:
        return "—"
    digits = f"{abs(cents) // 100:,}".replace(",", " ") + f",{abs(cents) % 100:02d}"
    return ("−" if cents < 0 else "+" if signed and cents else "") + digits


def render(result):
    market = {"ym": "Яндекс Маркет", "wb": "Wildberries", "ozon": "Ozon", "avito": "Авито"}[result["market"]]
    actual = result["actual"]
    pct = lambda v: v.replace(".", ",") + "%"
    print(f"Первая продажа · {market} · 1 комплект")
    print(f"Прибыль {rub(actual['profit'])} ₽, маржа {pct(actual['margin_pct'])}, цель {pct(result['target_pct'])}.")
    if result["target_met"]:
        print(f"Цель выполнена. Запас {rub(actual['gap'])} ₽.")
    else:
        print(f"До целевой прибыли не хватило {rub(-actual['gap'])} ₽.")
    print(f"Выплата {rub(result['payout'])} ₽ совпала с выручкой за вычетом удержаний площадки.")
    print(f"\n{'В рублях':<21}{'План':>13}{'При цене сделки':>18}{'Факт':>13}")
    for label, key in [("Выручка", "revenue"), *((title, key) for key, title in EXPENSES.items()),
                       ("Прибыль", "profit"), ("Маржа", "margin_pct")]:
        values = [result[col][key] for col in ("plan", "at_sale_price", "actual")]
        a, b, c = map(pct if key == "margin_pct" else rub, values)
        print(f"{label:<21}{a:>13}{b:>18}{c:>13}")
    print(f"\nИзменение прибыли к плану {rub(result['profit_delta'], True)} ₽")
    reasons = {"price": "Цена с пересчётом процентов", **EXPENSES}
    for key, value in sorted(result["effects"].items(), key=lambda item: -abs(item[1])):
        if value:
            print(f"  {reasons[key]:<30}{rub(value, True):>13} ₽")
    print("\nЗакупка по спецификации, план → накладная")
    for ref, part in result["components"].items():
        print(f"  {ref} · {part['units']} шт.   {rub(part['plan'])} → {rub(part['actual'])} ₽")
    median = rub(result["median"]) + " ₽" if result["median"] is not None else "нет цен для сравнения"
    print(f"\nМедиана · {median}")
    print(f"По плановым расходам минимум для цели {rub(result['minimum'])} ₽, с учётом медианы {rub(result['recommended'])} ₽.")
    print("Перед новой продажей сверьте закупку и тарифы площадки.")


def main():
    parser = argparse.ArgumentParser(description="Сверить одну продажу комплекта без обращения к сайту и маркетплейсам.")
    parser.add_argument("file", metavar="ФАЙЛ", help="обезличенный JSON по образцу tools/first-margin.json или - для стандартного ввода")
    parser.add_argument("--json", action="store_true", help="вывод для автоматизации, деньги в копейках")
    args = parser.parse_args()
    try:
        code, report = engine(read_input(args.file))
        if code == 3:
            report["message"] = (f"Выплата не сходится. По суммам отчёта выходит {rub(report['calculated'])} ₽, "
                                 f"введено {rub(report['reported'])} ₽. Разница {rub(report['difference'], True)} ₽. "
                                 "Сверьте удержания по одной продаже. Прибыль не подтверждена.")
        if args.json:
            print(json.dumps(report, ensure_ascii=False))
        elif code == 3:
            print(report["message"], file=sys.stderr)
        else:
            render(report)
        return code
    except (InputError, RuntimeError, OSError, subprocess.TimeoutExpired) as exc:
        if isinstance(exc, OSError):
            message = "Не удалось открыть файл или запустить PHP. Проверьте права доступа."
        elif isinstance(exc, subprocess.TimeoutExpired):
            message = "Расчёт занял дольше 10 секунд. Проверьте PHP CLI."
        else:
            message = str(exc)
        if args.json:
            print(json.dumps({"error": message}, ensure_ascii=False))
        else:
            print(message, file=sys.stderr)
        return 2 if isinstance(exc, InputError) else 1


if __name__ == "__main__":
    raise SystemExit(main())
