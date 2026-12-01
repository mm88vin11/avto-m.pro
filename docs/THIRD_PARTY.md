# Сторонние компоненты

Сайт и панель управления написаны специально для AVTO-M, без готовой CMS, фреймворков и JS-библиотек. Используются только:

| Компонент | Где | Лицензия |
|---|---|---|
| Шрифт **Onest** (вариативный, кириллица и латиница), Onest Project Authors | `site/assets/fonts/` | SIL Open Font License 1.1 (`OFL.txt` рядом) |
| Шрифт **Montserrat** ExtraBold Italic, Montserrat Project Authors — заголовки | `site/assets/fonts/` | SIL Open Font License 1.1 (`OFL-Montserrat.txt`) |
| Контуры иконок на основе набора **Lucide** | `site/app/views/_icons.php` | ISC |
| **PHP 8**, **SQLite**, расширение **GD** | хостинг | лицензии PHP и SQLite (public domain) |
| **Яндекс Метрика** (подключается после согласия), **Яндекс Карты** (по кнопке) | внешние сервисы ООО «Яндекс» | условия использования Яндекса |

Инструменты разработки, не входящие в сайт: Python + Pillow (`tools/prepare-assets.py`), Playwright (`tools/qa*.mjs`), openpyxl (`tools/import-ozon.py`), OpenCV (`tools/ozon-photos.py`, `tools/clean-photos.py`), Tesseract OCR (`tools/ozon-ocr.py`, лицензия Apache 2.0).
