#!/usr/bin/env bash
# Собираем только проверенный код из текущего коммита, без рабочих данных.
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ -n $(git status --porcelain -- site) ]]; then
    echo "В site есть незафиксированные изменения. Сначала проверьте и зафиксируйте их." >&2
    exit 1
fi
git ls-files -z -- 'site/*.php' | xargs -0 -n 1 php -l >/dev/null
git ls-files -z -- 'site/*.js' | xargs -0 -n 1 node --check
python3 tools/release.py "$@"
