#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
APP_DOMAIN="${APP_DOMAIN:-ucooo.tech}"
APP_ORIGIN="${APP_ORIGIN:-https://${APP_DOMAIN}}"
APP_WS_ORIGIN="${APP_WS_ORIGIN:-wss://${APP_DOMAIN}}"

cd "$ROOT"

frontend_pkg="$(ls -1 packages/frontend-h5-*.tar.gz 2>/dev/null | tail -n 1 || true)"
legacy_public_pkg="$(ls -1 packages/public-legacy-*.tar.gz 2>/dev/null | tail -n 1 || true)"

if [ -z "$frontend_pkg" ]; then
  echo "找不到前端包：packages/frontend-h5-*.tar.gz"
  exit 1
fi

rm -rf runtime/frontend
mkdir -p runtime/frontend runtime/uploads

tar -xzf "$frontend_pkg" -C runtime/frontend

if [ -n "$legacy_public_pkg" ]; then
  tar -xzf "$legacy_public_pkg" -C runtime/frontend
fi

find runtime/frontend -type f \( -name '*.js' -o -name '*.html' -o -name '*.css' \) -print0 \
  | xargs -0 sed -i \
      -e "s|ws://localhost:9501/ws|${APP_WS_ORIGIN}/ws|g" \
      -e "s|http://localhost:8080|${APP_ORIGIN}|g" \
      -e "s|http://localhost:9501|${APP_ORIGIN}/api|g" \
      -e "s|http://110.40.207.55|${APP_ORIGIN}|g" \
      -e "s|https://ucooo.tech|${APP_ORIGIN}|g" \
      -e "s|https://www.yuming.com|${APP_ORIGIN}|g" || true

mkdir -p runtime/frontend/uploads runtime/uploads
chmod -R 777 runtime/frontend/uploads runtime/uploads || true

docker compose up -d --force-recreate web
docker compose ps web

echo "H5 更新完成："
echo "前端包：$frontend_pkg"
echo "正式用户端：${APP_ORIGIN}/"
