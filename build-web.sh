#!/usr/bin/env bash
# Gera dist-web/: build estático publicado em /demos/orders-laravel/ (hash routing, sem fallback de SPA).
# Padrão: modo mock (sem backend). Para apontar a interface ao backend real:
#   ORDERS_API=http ORDERS_API_BASE=http://127.0.0.1:4720/api ./build-web.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WEB="$ROOT/web"
MODE="${ORDERS_API:-mock}"
API_BASE="${ORDERS_API_BASE:-http://127.0.0.1:4720/api}"

cd "$WEB"
pnpm install --frozen-lockfile
node scripts/gen-fixtures.mjs
node scripts/gen-build.mjs "$MODE" "$API_BASE"
pnpm exec ng build --configuration production --output-path "$WEB/.ng-out"

mkdir -p "$ROOT/dist-web"
find "$ROOT/dist-web" -mindepth 1 -delete
cp -R "$WEB/.ng-out/browser/." "$ROOT/dist-web/"
rm -rf "$WEB/.ng-out"
echo "dist-web gerado em $ROOT/dist-web (modo: $MODE)"
