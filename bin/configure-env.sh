#!/usr/bin/env bash
set -euo pipefail
umask 077

case "${1:-}" in
  dev|staging) sender=kovtunoff.tor@yandex.ru ;;
  production) sender=fiontech.ru@yandex.ru ;;
  *) echo 'Unknown deployment environment' >&2; exit 1 ;;
esac

keys=(MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_USERNAME MAIL_PASSWORD MAIL_ENCRYPTION MAIL_FROM_ADDRESS MAIL_FROM_NAME)
if [[ $1 == production ]]; then
  keys+=(APP_KEY DB_PASSWORD DB_MIGRATOR_PASSWORD REDIS_PASSWORD TELEGRAM_BOT_TOKEN TELEGRAM_CHAT_ID TGWS_WORKER_HOST GHCR_TOKEN)
elif [[ ! -f .env ]]; then
  echo 'Existing .env required' >&2
  exit 1
fi
for key in "${keys[@]}"; do
  value=${!key:-}
  if [[ -z $value || $value == *$'\n'* || $value == *$'\r'* ]]; then
    printf 'Missing or invalid %s\n' "$key" >&2
    exit 1
  fi
done

if [[ $MAIL_MAILER != smtp || $MAIL_HOST != smtp.yandex.ru || $MAIL_PORT != 587 ||
      $MAIL_ENCRYPTION != tls || $MAIL_USERNAME != "$sender" ||
      $MAIL_FROM_ADDRESS != "$sender" || $MAIL_FROM_NAME != '${APP_NAME}' ]]; then
  echo 'SMTP settings do not match the deployment environment' >&2
  exit 1
fi

# Single quotes are literal in Compose. A quote or trailing backslash
# needs double quotes and Compose's dollar escaping instead.
write_env() {
  local key=$1 value=$2
  if [[ $value != *"'"* && $value != *\\ ]]; then
    printf "%s='%s'\n" "$key" "$value"
  else
    value=${value//\\/\\\\}
    value=${value//\"/\\\"}
    value=${value//\$/\$\$}
    printf '%s="%s"\n' "$key" "$value"
  fi
}

tmp=$(mktemp .env.XXXXXXXX)
trap 'rm -f -- "$tmp"' EXIT
{
  if [[ $1 == production ]]; then
    cat <<'DEFAULTS'
APP_NAME=Laravel
APP_ENV=production
FIONTECH_DOCUMENTS_APPROVED=true
FIONTECH_ANALYTICS_ENABLED=true
FIONTECH_CONTACT_ENABLED=true
FIONTECH_SUBSCRIPTION_ENABLED=true
FIONTECH_MAIL_ENABLED=true
FIONTECH_TELEGRAM_ENABLED=true
APP_DEBUG=false
APP_URL=https://blog.sulfurfun.ru
FRONTEND_URL=https://fiontech.ru
LOG_CHANNEL=stderr
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=mysql-dev
DB_PORT=3306
DB_DATABASE=blog_prod
DB_USERNAME=blog_prod_user
DB_MIGRATOR_USERNAME=blog_prod_migrator
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=database
REDIS_HOST=redis
REDIS_PORT=6973
TELEGRAM_PROXY_URL=http://tgwsapiproxy:8080
TGWS_LISTEN_HOST=0.0.0.0
TGWS_LISTEN_PORT=1080
TGWS_HTTP_PORT=8080
DEFAULTS
    for key in APP_KEY DB_PASSWORD DB_MIGRATOR_PASSWORD REDIS_PASSWORD TELEGRAM_BOT_TOKEN TELEGRAM_CHAT_ID TGWS_WORKER_HOST; do
      write_env "$key" "${!key}"
    done
  fi
  for key in MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_USERNAME MAIL_PASSWORD MAIL_ENCRYPTION MAIL_FROM_ADDRESS; do
    write_env "$key" "${!key}"
  done
  printf '%s\n' 'MAIL_URL=null'
} > "$tmp"

if [[ -f .env ]]; then
  # Keep unmanaged entries, rejecting unsupported multiline input before replacement.
  awk '
    FNR == NR { split($0, field, "="); managed[field[1]] = 1; next }
    /^[[:space:]]*(#|$)/ { print; next }
    {
      key = $0
      sub(/^[[:space:]]*(export[[:space:]]+)?/, "", key)
      if (key !~ /^[A-Za-z_][A-Za-z0-9_]*[[:space:]]*=/) exit 1
      sub(/[[:space:]]*=.*/, "", key)
      if (!(key in managed) && key != "MAIL_FROM_NAME" && key != "MAIL_SCHEME") print
    }
  ' "$tmp" .env >> "$tmp"
fi
printf '%s\n' 'MAIL_FROM_NAME="${APP_NAME}"' >> "$tmp"
mv -f -- "$tmp" .env
