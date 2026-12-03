#!/usr/bin/env bash
# Atualiza o AlpDesk no servidor.
#
# Uso à mão:        ./scripts/deploy.sh            (pega o último código do master)
# Uso pelo GitHub:  ./scripts/deploy.sh <commit>   (pega EXATAMENTE o commit que passou nos testes)
#
# O CSS/JS (public/build) é enviado pronto pela pipeline "Publicar" (.github/workflows/deploy.yml).
# Atualizando à mão, rode antes: npm ci && npm run build
set -euo pipefail

cd "$(dirname "$0")/.."

php artisan down --retry=30 || true
trap 'php artisan up' EXIT

if [ -n "${1:-}" ]; then
    # Aceita só um código de commit (letras a-f e números), nada mais
    if ! [[ "$1" =~ ^[0-9a-f]{7,40}$ ]]; then
        echo "Commit inválido: $1" >&2
        exit 1
    fi
    # --ff-only: só avança o master até o commit testado; nunca mistura nem desfaz nada
    git fetch --quiet origin master
    git merge --ff-only "$1"
else
    git pull --ff-only
fi
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan optimize:clear
php artisan optimize

echo "Atualização concluída."
