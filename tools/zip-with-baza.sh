#!/usr/bin/env bash
# Общий архив для хостинга: сайт БАЗА в корне + сайт AVTO-M в подпапке /avto-m.
# Запуск из корня репозитория baza.digital:  bash avto-m/tools/zip-with-baza.sh
#   SKIP_BUILD=1 — не пересобирать БАЗУ (взять готовую prototype/dist/site)
#   NAME=слово   — имя архива baza-<слово>-369.zip (по умолчанию avtom)
# Архив распаковывается в корень сайта (public_html): файлы БАЗЫ не меняются,
# AVTO-M ложится в папку avto-m и открывается по адресу https://домен/avto-m/.
# В архив не попадают config.php, база, журналы, копии и обработанные фото AVTO-M —
# при повторной распаковке данные сайта на хостинге сохраняются.
set -euo pipefail
cd "$(dirname "$0")/../.."
ROOT=$(pwd)
[ -f prototype/v3/build.mjs ] && [ -d avto-m/site ] || { echo "Запустите из репозитория baza.digital"; exit 1; }

if [ "${SKIP_BUILD:-}" != "1" ] || [ ! -f prototype/dist/site/index.html ]; then
  echo "Сборка БАЗЫ…"
  node prototype/v3/build.mjs >/dev/null
fi

if command -v php >/dev/null; then
  while IFS= read -r f; do php -l "$f" >/dev/null || { echo "Ошибка синтаксиса: $f"; exit 1; }; done < <(find avto-m/site -name '*.php')
fi

out="$ROOT/prototype/dist/baza-${NAME:-avtom}-369.zip"
tmp=$(mktemp -d)
trap '[ -n "$tmp" ] && [ -d "$tmp" ] && rm -r "$tmp"' EXIT

# .htaccess БАЗЫ + короткие адреса AVTO-M: /авто-м и /avtom ведут на /avto-m/
cp prototype/dist/site/.htaccess "$tmp/.htaccess"
cat >> "$tmp/.htaccess" <<'EOF'

# AVTO-M в подпапке /avto-m: короткие адреса ведут туда (правила самой папки — в avto-m/.htaccess)
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule ^(авто-м|авто-m|avtom|avto_m)(/(.*))?$ /avto-m/$3 [R=301,L,NC]
</IfModule>
EOF
ln -s "$ROOT/avto-m/site" "$tmp/avto-m"

rm -f "$out"
# базы, журналы и сессии из локальных проверок в архив не попадают никогда — иначе на хостинге они смешаются с настоящими
(cd prototype/dist/site && zip -qr9X "$out" . -x '.htaccess' -x 'api/data/*.sqlite*' -x 'api/data/*.log' -x 'api/data/sessions/*' -x 'api/data/backup-*' -x 'api/data/baza-*' -x 'api/config.php')
(cd "$tmp" && zip -qX "$out" .htaccess && zip -qr9X "$out" avto-m \
  -x 'avto-m/app/config.php' -x 'avto-m/app/data/*' -x 'avto-m/uploads/p/*' -x '*.DS_Store' \
  && zip -q "$out" avto-m/app/data/.htaccess)

# код первого входа в панель AVTO-M: кладём в архив (avto-m/app/data/setup-code.txt); код БАЗЫ уже лежит в api/data из сборки
code=$(head -c 5 /dev/urandom | od -An -tx1 | tr -d ' \n' | tr 'a-f' 'A-F')
mkdir -p "$tmp/c/avto-m/app/data" && printf '%s\n' "$code" > "$tmp/c/avto-m/app/data/setup-code.txt"
(cd "$tmp/c" && zip -qX "$out" avto-m/app/data/setup-code.txt)
bcode=$(cat prototype/dist/site/api/data/setup-code.txt 2>/dev/null || echo "—")
printf 'Коды первого входа (архив %s)\n\nБАЗА: https://bazadigital.ru/admin/\nКод настройки: %s\n(файл в архиве: api/data/setup-code.txt)\n\nAVTO-M: https://bazadigital.ru/avto-m/admin\nКод настройки: %s\n(файл в архиве: avto-m/app/data/setup-code.txt)\n\nКод нужен только пока в админке нет пароля. После первого входа файл удаляется сам.\nЕсли пароль уже задан — код не спросят, входите как обычно.\n' "$(basename "$out")" "$bcode" "$code" > "${out%.zip}-КОДЫ.txt"

echo "Готово: $out ($(du -h "$out" | cut -f1))"
unzip -l "$out" | tail -1
