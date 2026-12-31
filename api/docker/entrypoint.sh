#!/bin/sh
# APP_KEY nunca entra no repositório: o serviço init gera em um volume compartilhado.
set -e
if [ -z "$APP_KEY" ] && [ -f /shared/app_key ]; then
  export APP_KEY="$(cat /shared/app_key)"
fi
exec "$@"
