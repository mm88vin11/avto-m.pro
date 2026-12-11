#!/usr/bin/env bash
# Собирает архив для загрузки на хостинг: dist/avto-m-site-<версия>-<дата>.zip
# В архив не попадают config.php, база, журналы, копии и обработанные фото — их создаёт сам сайт.
set -euo pipefail
case "${1:-}" in
  "") include_setup_code=true ;;
  --without-setup-code) include_setup_code=false ;;
  *) echo "Использование: bash tools/build.sh [--without-setup-code]" >&2; exit 2 ;;
esac
cd "$(dirname "$0")/.."
ver=$(grep -oP "APP_VERSION', '\K[^']+" site/app/lib/bootstrap.php)
out="dist/avto-m-site-${ver}-$(date +%Y%m%d).zip"
mkdir -p dist
rm -f "$out"
# стили: в архив идут style.css / admin-style.css как есть. С версии 2.7.62 в них есть правки, которых нет
# в site.css / admin.css, поэтому tools/theme-dark.py их перезапишет — не запускайте его перед сборкой
php -l site/index.php >/dev/null
for f in $(find site -name '*.php'); do php -l "$f" >/dev/null || { echo "Ошибка синтаксиса: $f"; exit 1; }; done
(cd site && zip -qr9 "../$out" . \
  -x 'app/config.php' -x 'app/data/*' -x 'uploads/p/*' -x '*.DS_Store' -x 'assets/css/dark-base.css' -x 'assets/css/admin-dark-base.css' && \
  zip -q "../$out" app/data/.htaccess)
if $include_setup_code; then
  # код первого входа в /admin: кладём в архив (app/data/setup-code.txt) и рядом с архивом — для владельца
  code=$(head -c 5 /dev/urandom | od -An -tx1 | tr -d ' \n' | tr 'a-f' 'A-F')
  tmp=$(mktemp -d); mkdir -p "$tmp/app/data"; printf '%s\n' "$code" > "$tmp/app/data/setup-code.txt"
  (cd "$tmp" && zip -q "$OLDPWD/$out" app/data/setup-code.txt)
  rm -rf "$tmp"
  printf 'AVTO-M — код первого входа в панель\n\nАдрес: https://avto-m.pro/admin\nКод настройки: %s\n\nКод лежит в архиве: app/data/setup-code.txt. После создания владельца файл удаляется сам.\n' "$code" > "${out%.zip}-КОД.txt"
  echo "Код настройки: $code (${out%.zip}-КОД.txt)"
fi
echo "Готово: $out ($(du -h "$out" | cut -f1))"
unzip -l "$out" | tail -1
