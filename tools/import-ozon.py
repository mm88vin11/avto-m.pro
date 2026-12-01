#!/usr/bin/env python3
"""
Выгрузка товаров из личного кабинета Ozon (xlsx «Шаблон») → данные для сайта: site/app/seed/ozon.json.

Что берём из выгрузки: артикул, бренд, тип (упор багажника / капота / ручка), оригинальные номера, номер производителя,
аналоги, комплектацию, страну, размеры из описания (длина, ход, сила, диаметры), ссылки на фото.
Совместимость с машинами записана ниже вручную по описаниям карточек: в выгрузке она обычным текстом.
Если в описании карточки нет годов — стоят годы выпуска поколения модели (отмечено в docs/OWNER_TODO.md).

python3 tools/import-ozon.py <выгрузка.xlsx> [site/app/seed/ozon.json]       (нужен openpyxl)
Размеры со снимков: python3 tools/ozon-ocr.py site/app/seed/ozon.json <папка_снимков> → tools/ozon-specs.json, затем ещё раз import-ozon.
Дальше фото: python3 tools/ozon-photos.py site/app/seed/ozon.json <папка_снимков> site/app/seed/photos/ozon
"""
import sys, re, json
import openpyxl

SRC = sys.argv[1]
DST = sys.argv[2] if len(sys.argv) > 2 else 'site/app/seed/ozon.json'

# Артикул → [(марка, модель, год с, год по, кузов(а), примечание)]
C = {
 '11-10262-HB': [('Ford', 'Focus II', 2004, 2011, 'Хэтчбек')],
 '11-10488-SD': [('Ford', 'Focus II', 2004, 2011, 'Седан')],
 '11-10375-UN': [('Ford', 'Focus II', 2004, 2011, 'Универсал')],
 'BSG30-980-005-SD': [('Ford', 'Focus II', 2004, 2011, 'Седан')],
 'BSG30-980-004-HB': [('Ford', 'Focus II', 2004, 2011, 'Хэтчбек')],
 '77-24715-L': [('Renault', 'Logan I', 2004, 2015, 'Седан, Универсал'), ('Lada', 'Largus', 2012, None, 'Универсал, Фургон')],
 '77-24718-R': [('Renault', 'Logan I', 2004, 2015, 'Седан, Универсал'), ('Lada', 'Largus', 2012, None, 'Универсал, Фургон')],
 '11-10333-RN': [('Renault', 'Sandero', 2008, 2013, 'Хэтчбек', 'в том числе Stepway')],
 '11-10337-NT31': [('Nissan', 'X-Trail T31', 2007, 2014, 'Кроссовер')],
 '11-10336-RD': [('Renault', 'Duster', 2010, 2018, 'Кроссовер')],
 '11-10491-XTR30': [('Nissan', 'X-Trail T30', 2000, 2007, 'Кроссовер')],
 '11-10491-NT30': [('Nissan', 'X-Trail T30', 2000, 2007, 'Кроссовер')],
 '11-10363-М3ВК': [('Mazda', '3 (BK)', 2003, 2009, 'Седан')],
 '11-10366-NQ': [('Nissan', 'Qashqai J10', 2006, 2013, 'Кроссовер')],
 '11-10352-CHLHB': [('Chevrolet', 'Lacetti', 2004, 2013, 'Хэтчбек')],
 '11-10379-FFU': [('Ford', 'Fusion', 2002, 2012, 'Хэтчбек')],
 '11-10290-M6SD': [('Mazda', '6 (GG)', 2002, 2008, 'Седан')],
 '11-10350-OAHSD': [('Opel', 'Astra H', 2004, 2014, 'Седан')],
 '11-10484-KCSW': [('Kia', 'Ceed I', 2006, 2012, 'Универсал')],
 '11-10537-HSXB': [('Hyundai', 'Solaris I', 2010, 2017, 'Хэтчбек')],
 '11-10331-KCHB': [('Kia', 'Ceed I', 2006, 2012, 'Хэтчбек')],
 '11-10358-SYR': [('SsangYong', 'Rexton', 2001, 2017, 'Внедорожник', 'Rexton и Rexton II')],
 '11-10993-FF1-UN': [('Ford', 'Focus I', 1998, 2005, 'Универсал')],
 '11-40343-FFIII': [('Ford', 'Focus III', 2011, 2017, 'Хэтчбек')],
 '11-40351-MLXS': [('Mitsubishi', 'Lancer X', 2007, 2017, 'Седан')],
 '11-40390-SUSW': [('Suzuki', 'Swift IV', 2010, 2017, 'Хэтчбек')],
 '11-40344-CHLSW': [('Chevrolet', 'Lacetti', 2004, 2013, 'Универсал')],
 '11-10372-ZCH': [('ZAZ', 'Chance', 2009, 2017, 'Хэтчбек')],
 '11-10965-ABFF1': [('Ford', 'Focus I', 1998, 2005, 'Хэтчбек')],
 '11-30247-RNS': [('Renault', 'Scenic I', 1998, 2003, 'Компактвэн', 'упор для самой двери багажника, не для стекла')],
 '11-20873-OAG': [('Opel', 'Astra G', 1998, 2009, 'Хэтчбек')],
 '11-40412-KSIV': [('Kia', 'Sportage IV', 2016, 2022, 'Кроссовер')],
 '11-30258-RMUN': [('Renault', 'Megane II', 2002, 2009, 'Универсал', 'без открывающегося стекла')],
 '11-40426-RMS': [('Renault', 'Megane II', 2002, 2009, 'Седан')],
 '11-30620-SOH': [('Skoda', 'Octavia I', 1997, 2010, 'Лифтбек')],
 '11-40326-SFII': [('Skoda', 'Fabia II', 2007, 2014, 'Универсал')],
 '11-10649-CCOA': [('Citroen', 'C5 I', 2000, 2004, 'Лифтбек'), ('Opel', 'Ascona C', 1981, 1988, 'Хэтчбек')],
 '11-10529-SOA7': [('Skoda', 'Octavia III', 2012, 2020, 'Лифтбек')],
 '11-10424-BM5': [('BMW', '5 (E34)', 1987, 1995, 'Седан')],
 '11-10294-BM3': [('BMW', '3 (E90)', 2004, 2011, 'Седан')],
 '11-10330-LGS': [('Lexus', 'GS III', 2005, 2011, 'Седан', 'GS300, GS450h')],
 '11-10355-VTI': [('Volkswagen', 'Tiguan I', 2007, 2018, 'Кроссовер')],
 '11-40120-VPBY': [('Volkswagen', 'Passat B3', 1988, 1993, 'Универсал'), ('Volkswagen', 'Passat B4', 1993, 1997, 'Универсал')],
 '11-20732-NPRH': [('Nissan', 'Primera P12', 2002, 2008, 'Лифтбек')],
 '11-20731-PSED': [('Nissan', 'Primera P12', 2002, 2008, 'Седан')],
 '11-40328-SKY': [('Skoda', 'Yeti', 2009, 2018, 'Кроссовер')],
 '11-20719-PPS': [('Nissan', 'Primera P10', 1990, 1996, 'Седан')],
 '11-20818-OAU': [('Opel', 'Astra G', 1997, 2004, 'Универсал')],
 '11-20845-OOS': [('Opel', 'Omega B', 1994, 2003, 'Седан')],
 '11-10544-AQ5': [('Audi', 'Q5 I', 2009, 2017, 'Кроссовер')],
 '11-10220-AC4': [('Audi', '100 (C4)', 1990, 1994, 'Седан'), ('Audi', 'A6 (C4)', 1994, 1997, 'Седан')],
 '11-10231-A100U': [('Audi', '100 (C4)', 1990, 1994, 'Универсал'), ('Audi', 'A6 (C4)', 1994, 1997, 'Универсал')],
 '11-40331-KSI': [('Kia', 'Sorento I', 2002, 2009, 'Внедорожник', 'упоры стекла крышки багажника')],
 '11-20849-OVBU': [('Opel', 'Vectra B', 1996, 2002, 'Универсал')],
 '11-10215-A8B3': [('Audi', '80 (B3)', 1986, 1991, 'Седан'), ('Audi', '90 (B3)', 1987, 1994, 'Седан')],
 '11-10260-A8B4': [('Audi', '80 (B4)', 1991, 1994, 'Седан')],
 '11-10976-FM3L': [('Ford', 'Mondeo III', 2000, 2007, 'Лифтбек')],
 '11-10422-BME46': [('BMW', '3 (E46)', 1999, 2006, 'Седан, Купе')],
 '11-10306-AA6U': [('Audi', 'A6 (C5)', 1997, 2005, 'Универсал', 'Avant и Allroad')],
 '11-10340-AA6S': [('Audi', 'A6 (C5)', 1997, 2005, 'Седан')],
 '11-40341-HM': [('Hyundai', 'Matrix', 2001, 2010, 'Компактвэн')],
 '11-10244-AA4U': [('Audi', 'A4 (B6)', 2000, 2004, 'Универсал')],
 '11-10293-VG1': [('Volkswagen', 'Golf V', 2003, 2009, 'Хэтчбек, Универсал'), ('Volkswagen', 'Jetta V', 2004, 2010, 'Седан')],
 '11-20931-PGU': [('Peugeot', '406', 1996, 2004, 'Универсал')],
 '11-20930-PGS': [('Peugeot', '406', 1995, 2004, 'Седан')],
 '11-10556-NMZ': [('Nissan', 'Murano Z50', 2004, 2008, 'Кроссовер')],
 '11-20888-OMA': [('Opel', 'Meriva A', 2003, 2010, 'Компактвэн'), ('Land Rover', 'Freelander II', 2006, 2014, 'Внедорожник')],
 '11-30635-SOUN': [('Skoda', 'Octavia I', 1998, 2010, 'Универсал')],
 '11-30282-RMIH': [('Renault', 'Megane I', 1996, 2001, 'Хэтчбек')],
 '11-20737-NANH': [('Nissan', 'Almera N16', 2000, 2006, 'Хэтчбек')],
 '11-10466-CC3': [('Citroen', 'C3 I', 2002, 2009, 'Хэтчбек')],
 '11-10481-TYAH': [('Toyota', 'Yaris II', 2005, 2011, 'Хэтчбек')],
 '11-20516-MBAC': [('Mercedes-Benz', 'A-Class W168', 1997, 2004, 'Хэтчбек')],
 '11-10469-CC4': [('Citroen', 'C4 I', 2004, 2011, 'Хэтчбек')],
 '11-40229-VOLS': [('Volvo', '850', 1991, 1997, 'Седан')],
 '11-10232-VPBV2': [('Audi', 'A6 (C5)', 1997, 2005, 'Седан, Универсал'), ('Volkswagen', 'Passat B5', 1996, 2005, 'Седан, Универсал')],
 '11-40416-NMZ2': [('Nissan', 'Murano Z51', 2007, 2014, 'Кроссовер')],
 '11-20929-PEU2': [('Peugeot', '406', 1995, 2004, 'Седан, Универсал')],
 '11-10978-FMIII2': [('Ford', 'Mondeo III', 2000, 2007, 'Седан, Универсал, Лифтбек')],
 '11-10303-NPPH': [('Nissan', 'Primera P11', 1996, 2002, 'Лифтбек')],
 '11-20819-OAFH': [('Opel', 'Astra F', 1991, 1998, 'Хэтчбек')],
 '11-20871-OCC': [('Opel', 'Corsa C', 2000, 2006, 'Хэтчбек')],
 '11-20817-OAGH': [('Opel', 'Astra G', 1998, 2005, 'Хэтчбек')],
 '11-10498-RL3H': [('Renault', 'Laguna III', 2007, 2015, 'Лифтбек')],
 '11-40402-MSR': [('Mitsubishi', 'Space Runner II', 1999, 2002, 'Компактвэн')],
 '11-40410-TAZE': [('Toyota', 'Auris II', 2012, 2018, 'Хэтчбек')],
 '11-10555-MTR': [('Mazda', 'Tribute', 2000, 2008, 'Кроссовер', 'упоры стекла крышки багажника')],
 '11-10249-AA3H': [('Audi', 'A3 (8P)', 2003, 2012, 'Хэтчбек')],
 '11-10429-BME32': [('BMW', '7 (E32)', 1985, 1994, 'Седан')],
 '11-10351-AQ7': [('Audi', 'Q7 I', 2006, 2014, 'Кроссовер')],
 '11-10405-PE07': [('Peugeot', '207', 2006, 2012, 'Хэтчбек')],
 '11-10367-KSG': [('Kia', 'Sportage II', 2004, 2010, 'Кроссовер')],
 '11-10527-VXC': [('Volvo', 'XC60 I', 2008, 2017, 'Кроссовер')],
 '11-10526-RGS': [('Renault', 'Grand Scenic III', 2009, 2012, 'Компактвэн')],
 '11-10271-VPB6': [('Volkswagen', 'Passat B6', 2005, 2010, 'Седан')],
 '11-10289-VPV6': [('Volkswagen', 'Passat B6', 2005, 2010, 'Универсал')],
 '11-10458-VGO1': [('Volkswagen', 'Golf VI', 2008, 2013, 'Хэтчбек, Универсал')],
 '11-40330-LRX1': [('Lexus', 'RX II', 2003, 2009, 'Кроссовер')],
 '11-10288-OVC1': [('Opel', 'Vectra C', 2002, 2008, 'Седан, Универсал, Хэтчбек', 'в том числе GTS'), ('Opel', 'Signum', 2003, 2008, 'Хэтчбек')],
 '11-10343-BME2': [('BMW', '5 (E34)', 1987, 1996, 'Седан, Универсал')],
 '11-40334-RM3': [('Renault', 'Megane III', 2008, 2015, 'Хэтчбек')],
 '11-20857-OZA': [('Opel', 'Zafira A', 1999, 2005, 'Компактвэн')],
 '11-10473-TCH': [('Toyota', 'Corolla IX', 2001, 2007, 'Хэтчбек')],
 '11-10378-HC8': [('Honda', 'Civic VIII', 2005, 2012, 'Хэтчбек')],
 '11-10507-BME38': [('BMW', '7 (E38)', 1994, 2001, 'Седан')],
 '11-40247-VS60': [('Volvo', 'S60 I', 2000, 2009, 'Седан')],
 '11-10551-RS3': [('Renault', 'Scenic III', 2009, 2013, 'Компактвэн')],
 '11-40370-CCRH': [('Chevrolet', 'Cruze', 2011, 2015, 'Хэтчбек')],
 '11-10462-MOII': [('Mitsubishi', 'Outlander XL', 2005, 2012, 'Кроссовер'), ('Citroen', 'C-Crosser', 2007, 2012, 'Кроссовер'), ('Peugeot', '4007', 2007, 2013, 'Кроссовер')],
 '11-40378-COJ3': [('Chevrolet', 'Orlando', 2011, 2015, 'Компактвэн')],
 '11-10324-LRF2': [('Land Rover', 'Freelander II', 2006, 2014, 'Внедорожник')],
 '11-10436-BKW2': [('BMW', '3 (E46)', 1997, 2006, 'Седан, Купе, Универсал, Хэтчбек', 'в том числе Compact')],
 '11-10348-OZB': [('Opel', 'Zafira B', 2005, 2015, 'Компактвэн')],
 '11-50813-KSOR': [('Kia', 'Sorento I', 2006, 2011, 'Внедорожник')],
 '11-10460-CHR': [('Chrysler', '300C', 2004, 2012, 'Седан')],
 '11-10523-HSF': [('Hyundai', 'Santa Fe II', 2006, 2012, 'Кроссовер')],
 '11-10277-HSFI': [('Hyundai', 'Santa Fe I', 2001, 2006, 'Кроссовер')],
 '11-20745-NPR': [('Nissan', 'Primera P11', 1996, 2002, 'Хэтчбек')],
 '11-20124-CRV': [('Honda', 'CR-V II', 2001, 2007, 'Кроссовер')],
 '11-10286-VTU': [('Volkswagen', 'Touareg I', 2002, 2010, 'Внедорожник', 'упоры стекла крышки багажника')],
 '11-10538-JCH': [('Jeep', 'Cherokee III', 2001, 2008, 'Внедорожник')],
 '11-10387-HI20': [('Hyundai', 'i20 I', 2008, 2014, 'Хэтчбек')],
 '11-10482-SSK': [('SsangYong', 'Kyron', 2005, 2015, 'Внедорожник')],
 '11-40112-VPS': [('Volkswagen', 'Passat B5', 2000, 2005, 'Седан'), ('Volkswagen', 'Bora', 1998, 2005, 'Седан'), ('Audi', 'A4 (B5)', 1994, 2000, 'Седан'), ('Seat', 'Toledo II', 1998, 2004, 'Седан')],
 '11-10547-RTR': [('Renault', 'Trafic', 2001, 2014, 'Фургон, Минивэн'), ('Opel', 'Vivaro A', 2001, 2014, 'Фургон, Минивэн'), ('Opel', 'Vivaro B', 2014, 2019, 'Минивэн'), ('Nissan', 'Primastar', 2002, 2008, 'Фургон, Минивэн'), ('Nissan', 'NV300', 2016, 2019, 'Фургон, Минивэн')],
 '11-40405-PES': [('Peugeot', '508', 2010, 2018, 'Седан')],
 '11-10548-CHPT': [('Chrysler', 'PT Cruiser', 2000, 2010, 'Хэтчбек')],
 '11-10263-HCR': [('Honda', 'CR-V I', 1999, 2002, 'Кроссовер')],
 '11-10426-BEK2': [('BMW', '5 (E39)', 1995, 2004, 'Седан, Универсал')],
 '11-10398-CC5': [('Citroen', 'C5 I', 2004, 2008, 'Хэтчбек')],
 '11-10497-LR/2': [('Land Rover', 'Range Rover III', 2002, 2012, 'Внедорожник'), ('Hyundai', 'Santa Fe III', 2012, 2019, 'Кроссовер')],
}

# Повторы одной и той же детали на Ozon: на сайте показываем одну карточку, вторую — скрываем (можно включить в админке)
HIDDEN = {'11-10491-NT30': 'повтор 11-10491-XTR30 (тот же упор Nissan X-Trail T30)'}
# Количество в комплекте, где поля выгрузки спорят друг с другом (в «Комплектации» 1 шт., в описании «Комплект — 2 шт.»)
KIT = {'11-10343-BME2': 2}
# Строки, помеченные продавцом в выгрузке как «обнулить», не берём
SKIP_PREFIX = 'обнулить'

# Русские названия для поиска (марка) и модели
MAKE_RU = {
 'Ford': 'форд', 'Renault': 'рено', 'Lada': 'лада ваз', 'Nissan': 'ниссан нисан', 'Mazda': 'мазда', 'Chevrolet': 'шевроле шевролет',
 'Opel': 'опель', 'Kia': 'киа кия', 'Hyundai': 'хендай хундай хёндай хюндай', 'SsangYong': 'ссангйонг санг енг саньенг',
 'Mitsubishi': 'мицубиси митсубиси мицубиши', 'Suzuki': 'сузуки', 'ZAZ': 'заз', 'Skoda': 'шкода', 'Citroen': 'ситроен',
 'BMW': 'бмв', 'Lexus': 'лексус', 'Volkswagen': 'фольксваген фольцваген vw', 'Audi': 'ауди', 'Peugeot': 'пежо',
 'Land Rover': 'ленд ровер лэнд ровер', 'Toyota': 'тойота', 'Mercedes-Benz': 'мерседес бенц', 'Volvo': 'вольво',
 'Honda': 'хонда', 'Chrysler': 'крайслер', 'Jeep': 'джип', 'Seat': 'сеат',
}
MODEL_RU = {
 'Focus I': 'фокус 1', 'Focus II': 'фокус 2', 'Focus III': 'фокус 3', 'Fusion': 'фьюжн фюжн', 'Mondeo III': 'мондео 3',
 'Logan I': 'логан 1', 'Largus': 'ларгус', 'Sandero': 'сандеро степвей', 'Duster': 'дастер', 'Scenic I': 'сценик 1',
 'Megane I': 'меган 1', 'Megane II': 'меган 2', 'Megane III': 'меган 3', 'Laguna III': 'лагуна 3', 'Grand Scenic III': 'гранд сценик 3',
 'Scenic III': 'сценик 3', 'Trafic': 'трафик', 'X-Trail T30': 'икс трейл х трейл т30', 'X-Trail T31': 'икс трейл х трейл т31',
 'Qashqai J10': 'кашкай', 'Primera P10': 'примера п10', 'Primera P11': 'примера п11', 'Primera P12': 'примера п12',
 'Almera N16': 'альмера н16', 'Murano Z50': 'мурано', 'Murano Z51': 'мурано 2', 'Primastar': 'примастар', 'NV300': 'нв300',
 '3 (BK)': 'мазда 3 бк', '6 (GG)': 'мазда 6', 'Tribute': 'трибьют', 'Lacetti': 'лачетти лачети лацетти', 'Cruze': 'круз',
 'Orlando': 'орландо', 'Astra F': 'астра ф', 'Astra G': 'астра г', 'Astra H': 'астра аш', 'Omega B': 'омега б',
 'Vectra B': 'вектра б', 'Vectra C': 'вектра с', 'Signum': 'сигнум', 'Corsa C': 'корса с', 'Zafira A': 'зафира а',
 'Zafira B': 'зафира б', 'Meriva A': 'мерива', 'Ascona C': 'аскона', 'Vivaro A': 'виваро', 'Vivaro B': 'виваро б',
 'Ceed I': 'сид сиид', 'Sportage II': 'спортейдж 2', 'Sportage IV': 'спортейдж 4', 'Sorento I': 'соренто',
 'Solaris I': 'солярис солaрис', 'Matrix': 'матрикс', 'Santa Fe I': 'санта фе 1', 'Santa Fe II': 'санта фе 2',
 'Santa Fe III': 'санта фе 3', 'i20 I': 'ай 20 и20', 'Rexton': 'рекстон', 'Kyron': 'кайрон', 'Lancer X': 'лансер 10',
 'Outlander XL': 'аутлендер xl', 'Space Runner II': 'спейс раннер', 'Swift IV': 'свифт 4', 'Chance': 'шанс',
 'Octavia I': 'октавия тур', 'Octavia III': 'октавия а7', 'Fabia II': 'фабия 2', 'Yeti': 'йети етти', 'C3 I': 'с3',
 'C4 I': 'с4', 'C5 I': 'с5', 'C-Crosser': 'с кроссер', '5 (E34)': 'е34 пятерка', '5 (E39)': 'е39 пятерка',
 '3 (E46)': 'е46 тройка', '3 (E90)': 'е90 тройка', '7 (E32)': 'е32 семерка', '7 (E38)': 'е38 семерка',
 'GS III': 'гс', 'RX II': 'рх', 'Tiguan I': 'тигуан', 'Passat B3': 'пассат б3', 'Passat B4': 'пассат б4',
 'Passat B5': 'пассат б5', 'Passat B6': 'пассат б6', 'Golf V': 'гольф 5', 'Golf VI': 'гольф 6', 'Jetta V': 'джетта 5',
 'Bora': 'бора', 'Touareg I': 'туарег', 'Q5 I': 'ку5', 'Q7 I': 'ку7', '100 (C4)': 'ауди 100 сотка', 'A6 (C4)': 'а6 с4',
 'A6 (C5)': 'а6 с5', 'A4 (B5)': 'а4 б5', 'A4 (B6)': 'а4 б6', 'A3 (8P)': 'а3', '80 (B3)': 'ауди 80 бочка', '80 (B4)': 'ауди 80 б4',
 '90 (B3)': 'ауди 90', '406': 'пежо 406', '207': 'пежо 207', '508': 'пежо 508', '4007': 'пежо 4007', 'Freelander II': 'фрилендер 2',
 'Range Rover III': 'рендж ровер 3', 'Yaris II': 'ярис 2', 'Auris II': 'аурис 2', 'Corolla IX': 'королла',
 'A-Class W168': 'а класс', '850': 'вольво 850', 'XC60 I': 'хс60', 'S60 I': 'с60', 'Civic VIII': 'цивик сивик 8',
 'CR-V I': 'срв црв 1', 'CR-V II': 'срв црв 2', '300C': '300с', 'PT Cruiser': 'пт крузер', 'Cherokee III': 'чероки 3', 'Toledo II': 'толедо 2',
}

BODY_RU = {'Седан': 'седан', 'Хэтчбек': 'хэтчбек', 'Универсал': 'универсал', 'Лифтбек': 'лифтбек', 'Купе': 'купе'}


def num(s, pat):
    m = re.search(pat, s, re.I)
    return int(m.group(1)) if m else None


def specs(text):
    t = re.sub(r'<[^>]+>', ' ', text).replace('\xa0', ' ')
    out = {}
    v = num(t, r'(?<!хода)(?<!подъема)\bДлина\s*[-:–]?\s*(\d{3})\s*мм')
    if v is None:
        v = num(t, r'\bДлина\s*[-:–]?\s*(\d{3})(?!\d)')
    if v: out['length'] = v
    v = num(t, r'(?:Длинн?а хода|Высота подъ[её]ма)\s*[-:–]?\s*(\d{2,3})\s*мм')
    if v: out['stroke'] = v
    v = num(t, r'Выталкивающая сила\s*[-:–]?\s*(\d{3,4})\s*N')
    if v: out['force'] = v
    v = num(t, r'Диаметр корпуса\s*[-:–]?\s*(\d{2})\s*мм')
    if v: out['body_d'] = v
    v = num(t, r'Диаметр (?:поршневого )?штока\s*[-:–]?\s*(\d{1,2})\s*мм')
    if v: out['rod_d'] = v
    return out


def kit_count(row):
    s = (row.get('Комплектация') or '') + ' ' + re.sub(r'<[^>]+>', ' ', row.get('Аннотация') or '')[:300]
    m = re.search(r'(\d)\s*-?\s*шт', s)
    return int(m.group(1)) if m else 2


def codes(s):
    """Список номеров: «1684312; 1321021», «GF-1137, 30-980-005» → без пустых и повторов."""
    out = []
    for p in re.split(r'[;,/]+', s or ''):
        p = p.strip()
        if len(re.sub(r'[^0-9A-Za-zА-Яа-я]', '', p)) >= 4 and p not in out:
            out.append(p)
    return out


def body_word(bodies):
    """Если в совместимости один кузов — слово для названия (седан, хэтчбек…)."""
    all_b = set()
    for b in bodies:
        all_b |= {x.strip() for x in b.split(',')}
    if len(all_b) == 1:
        return BODY_RU.get(next(iter(all_b)), '')
    return ''


def title(kind, brand, compat, side, n):
    cars, seen, prev = [], set(), None
    for c in compat:
        if (c[0], c[1]) in seen:
            continue
        seen.add((c[0], c[1]))
        # марку не повторяем подряд: «Audi 100 (C4), A6 (C4)»
        cars.append(c[1] if c[0] == prev else f'{c[0]} {c[1]}')
        prev = c[0]
    car = ', '.join(cars[:2]) + (' и другие' if len(cars) > 3 else (', ' + cars[2] if len(cars) == 3 else ''))
    bw = body_word([c[4] for c in compat]) if len(compat) == 1 or len({c[0] + c[1] for c in compat}) == 1 else ''
    if kind == 'handle':
        return f'Ручка двери наружная {side} {brand} для {car}'
    what = {'trunk': 'Газовые упоры багажника', 'glass': 'Газовые упоры стекла багажника', 'hood': 'Газовые упоры капота'}[kind]
    if n == 1:
        what = what.replace('Газовые упоры', 'Газовый упор')
    return f'{what} {brand} для {car}' + (f' {bw}' if bw else '')


def main():
    import os
    # размеры, распознанные со снимков (tools/ozon-ocr.py); текст описания карточки важнее
    ocr_file = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'ozon-specs.json')
    ocr = json.load(open(ocr_file, encoding='utf-8')) if os.path.isfile(ocr_file) else {}
    wb = openpyxl.load_workbook(SRC, read_only=True)
    ws = wb['Шаблон']
    rows = list(ws.iter_rows(values_only=True))
    hdr = rows[1]
    out = []
    sort = 100
    for r in rows[4:]:
        if not r or not r[1]:
            continue
        row = {hdr[i]: (str(v).strip() if v is not None else '') for i, v in enumerate(r) if hdr[i]}
        sku = row['Артикул*']
        if sku.lower().startswith(SKIP_PREFIX):
            continue
        if sku not in C:
            raise SystemExit(f'нет совместимости для {sku}: допишите в словарь C')
        typ = row['Тип*']
        name_src = row['Название товара']
        ann = row.get('Аннотация', '')
        if typ.startswith('Ручка'):
            kind = 'handle'
        elif typ == 'Упор капота':
            kind = 'hood'
        elif 'стекла' in name_src.lower():
            kind = 'glass'
        else:
            kind = 'trunk'
        side = {'Слева': 'левая', 'Справа': 'правая'}.get(row.get('Сторона установки', ''), '')
        compat = C[sku]
        brand = row['Бренд*']
        brand = 'Stellox' if brand.lower() == 'stellox' else brand
        n = KIT.get(sku) or (kit_count(row) if kind != 'handle' else 1)
        sp = {**ocr.get(sku, {}), **specs(ann)} if kind != 'handle' else {}
        photos = [row['Ссылка на главное фото*']] + [u.strip() for u in row.get('Ссылки на дополнительные фото', '').split('\n') if u.strip()]
        notes = sorted({c[5] for c in compat if len(c) > 5})
        item = {
            'sku': sku,
            'name': title(kind, brand, compat, side, n),
            'kind': kind,
            'brand': brand,
            'country': row.get('Страна-изготовитель', ''),
            'partnumber': row.get('Партномер (артикул производителя)', ''),
            'oem': '; '.join(codes(row.get('OEM-номер', ''))),
            'cross': '; '.join(c for c in codes(row.get('Альтернативные артикулы товара', '')) if c not in codes(row.get('OEM-номер', ''))),
            'kit': f'{n} шт.',
            'attrs': sp,
            'compat': [{'make': c[0], 'model': c[1], 'year_from': c[2], 'year_to': c[3], 'bodies': c[4], 'note': c[5] if len(c) > 5 else ''} for c in compat],
            'notes': notes,
            'material': row.get('Материал', ''),
            'barcode': row.get('Штрихкод (Серийный номер / EAN)', ''),
            'published': 0 if sku in HIDDEN else 1,
            'hidden_reason': HIDDEN.get(sku, ''),
            'photos': photos,
            'photo_key': 'oz-' + re.sub(r'[^a-z0-9]+', '-', sku.lower().replace('м', 'm').replace('в', 'v').replace('к', 'k')).strip('-'),
            'sort': sort,
        }
        sort += 10
        out.append(item)
    makes = {}
    for it in out:
        for c in it['compat']:
            mk = makes.setdefault(c['make'], {'aliases': MAKE_RU.get(c['make'], ''), 'models': {}})
            md = mk['models'].setdefault(c['model'], {'aliases': MODEL_RU.get(c['model'], ''), 'year_from': c['year_from'], 'year_to': c['year_to'], 'bodies': []})
            if c['year_from'] and (not md['year_from'] or c['year_from'] < md['year_from']): md['year_from'] = c['year_from']
            if md['year_to'] is not None and (c['year_to'] is None or c['year_to'] > md['year_to']): md['year_to'] = c['year_to']
            for b in c['bodies'].split(','):
                b = b.strip()
                if b and b not in md['bodies']:
                    md['bodies'].append(b)
    for mk in makes.values():
        for md in mk['models'].values():
            md['bodies'] = ', '.join(md['bodies'])
    json.dump({'source': 'Выгрузка товаров Ozon от 01.12.2026', 'makes': makes, 'products': out}, open(DST, 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
    print(f'товаров: {len(out)}, марок: {len(makes)}, моделей: {sum(len(m["models"]) for m in makes.values())} → {DST}')


if __name__ == '__main__':
    main()
