#!/usr/bin/env bash
set -eu
case "${1:-}" in
  dev) file=docker-compose.yml ;;
  staging|prod) file=docker-compose.$1.yml ;;
  *) exit 2 ;;
esac
cd "$HOME/lessons-blog/$1"
exec 9>".git/fiontech-scheduler.lock"
flock -n 9 || exit 0
docker compose --env-file ".env.compose.$1" --env-file .env -f "$file" exec -T app php artisan schedule:run --no-ansi
