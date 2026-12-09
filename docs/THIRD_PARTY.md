# Сторонние компоненты

Сайт и панель управления написаны специально для AVTO-M, без готовой CMS, фреймворков и JS-библиотек. Используются только:

| Компонент | Где | Лицензия |
|---|---|---|
| Шрифт **Onest** (вариативный, кириллица и латиница), Onest Project Authors | `site/assets/fonts/` | SIL Open Font License 1.1 (`OFL.txt` рядом) |
| Шрифт **Montserrat** ExtraBold Italic, Montserrat Project Authors — заголовки | `site/assets/fonts/` | SIL Open Font License 1.1 (`OFL-Montserrat.txt`) |
| Контуры иконок на основе набора **Lucide** | `site/app/views/_icons.php` | ISC |
| **PHP 8**, **SQLite**, расширение **GD** | хостинг | лицензии PHP и SQLite (public domain) |
| **Авито API** (автозагрузка: профиль, запуск, отчёты v4), ООО «КЕХ еКоммерц» | `site/app/lib/avito.php`, запросы к api.avito.ru только с сервера сайта | условия использования API Авито |
| Справочники Авито (разделы запчастей, производители, страны, автокаталог), снимок 09.12.2026 | `site/app/lib/avito-ref/` | данные Авито для автозагрузки |
| **Telegram Bot API** — уведомления владельцу о новых заявках (номер и ссылка, без данных клиента), подключается владельцем | `site/app/lib/admin_notifications.php`, запросы к api.telegram.org только с сервера сайта | условия использования Telegram Bot API |
| **Яндекс Метрика** (подключается после согласия), **Яндекс Карты** (по кнопке) | внешние сервисы ООО «Яндекс» | условия использования Яндекса |

Инструменты разработки, не входящие в сайт: Python + Pillow (`tools/prepare-assets.py`), Playwright (`tools/qa*.mjs`), openpyxl (`tools/import-ozon.py`), OpenCV (`tools/ozon-photos.py`, `tools/clean-photos.py`), Tesseract OCR (`tools/ozon-ocr.py`, лицензия Apache 2.0).
