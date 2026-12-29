#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
APP_DOMAIN="${APP_DOMAIN:-ucooo.tech}"
ADMIN_DOMAIN="${ADMIN_DOMAIN:-admin.ucooo.tech}"
APP_ORIGIN="${APP_ORIGIN:-https://${APP_DOMAIN}}"
ADMIN_ORIGIN="${ADMIN_ORIGIN:-https://${ADMIN_DOMAIN}}"
APP_WS_ORIGIN="${APP_WS_ORIGIN:-wss://${APP_DOMAIN}}"
UPLOADS_DIR="${UPLOADS_DIR:-/data/ucooo/uploads}"
ADMIN_RUNTIME_UID="${ADMIN_RUNTIME_UID:-33}"
ADMIN_RUNTIME_GID="${ADMIN_RUNTIME_GID:-33}"
ADMIN_SECRETS_DIR="${ADMIN_SECRETS_DIR:-/root/ucooo-prod-secrets/admin}"
export UPLOADS_DIR

cd "$ROOT"

backend_pkg="$(ls -1 packages/backend-api-*.tar.gz 2>/dev/null | tail -n 1 || true)"
frontend_pkg="$(ls -1 packages/frontend-h5-*.tar.gz 2>/dev/null | tail -n 1 || true)"
legacy_public_pkg="$(ls -1 packages/public-legacy-*.tar.gz 2>/dev/null | tail -n 1 || true)"
admin_pkg="$(ls -1 packages/admin-web-*.tar.gz 2>/dev/null | tail -n 1 || true)"
official_site_pkg="$(ls -1 packages/official-site-*.tar.gz 2>/dev/null | tail -n 1 || true)"

if [ -z "$backend_pkg" ]; then
  echo "找不到后端包：packages/backend-api-*.tar.gz"
  exit 1
fi

if [ -z "$frontend_pkg" ]; then
  echo "找不到前端包：packages/frontend-h5-*.tar.gz"
  exit 1
fi

if [ -z "$admin_pkg" ]; then
  echo "找不到后台包：packages/admin-web-*.tar.gz"
  exit 1
fi

if [ -z "$official_site_pkg" ]; then
  echo "找不到官网包：packages/official-site-*.tar.gz"
  exit 1
fi

if [ ! -f docker/env/backend.env ]; then
  echo "缺少 docker/env/backend.env，请根据 backend.env.example 创建正式配置"
  exit 1
fi

if [ ! -f docker/env/admin.env ]; then
  echo "缺少 docker/env/admin.env，请根据 admin.env.example 创建正式配置"
  exit 1
fi

admin_redis_value() {
  local key="$1"
  awk -F= -v wanted="$key" '
    /^\[redis\][[:space:]]*$/ { in_redis=1; next }
    /^\[/ { in_redis=0 }
    in_redis && $1 ~ "^[[:space:]]*" wanted "[[:space:]]*$" {
      value=$0
      sub(/^[^=]*=/, "", value)
      gsub(/^[[:space:]]+|[[:space:]]+$/, "", value)
      print value
      exit
    }
  ' docker/env/admin.env
}

admin_redis_host="$(admin_redis_value host)"
admin_redis_port="$(admin_redis_value port)"
admin_redis_db="$(admin_redis_value db)"
if [ "$admin_redis_host" != "redis" ] || [ "$admin_redis_port" != "6379" ] || [ -z "$admin_redis_db" ]; then
  echo "docker/env/admin.env 的 [redis] 配置不完整：必须设置 host=redis、port=6379、db=<数字>，auth 可为空"
  exit 1
fi

mkdir -p "$UPLOADS_DIR"
if [ -d runtime/uploads ]; then
  cp -a runtime/uploads/. "$UPLOADS_DIR"/ 2>/dev/null || true
fi

rm -rf runtime/backend runtime/frontend runtime/admin runtime/official-site
mkdir -p runtime/backend runtime/frontend runtime/admin runtime/official-site

tar -xzf "$backend_pkg" -C runtime/backend
tar -xzf "$frontend_pkg" -C runtime/frontend
tar -xzf "$admin_pkg" -C runtime/admin
tar -xzf "$official_site_pkg" -C runtime/official-site

if [ -d "$ADMIN_SECRETS_DIR" ]; then
  cp -a "$ADMIN_SECRETS_DIR"/. runtime/admin/

  # cp -a also copies the secret root's restrictive metadata onto the
  # application directory. Keep secrets readable by PHP-FPM without making
  # the entire admin application inaccessible to www-data.
  chmod 755 runtime/admin
  while IFS= read -r -d '' secret_dir; do
    relative_path="${secret_dir#"$ADMIN_SECRETS_DIR"/}"
    target_dir="runtime/admin/$relative_path"
    chown root:"$ADMIN_RUNTIME_GID" "$target_dir"
    chmod 750 "$target_dir"
  done < <(find "$ADMIN_SECRETS_DIR" -mindepth 1 -type d -print0)
  while IFS= read -r -d '' secret_file; do
    relative_path="${secret_file#"$ADMIN_SECRETS_DIR"/}"
    target_file="runtime/admin/$relative_path"
    chown root:"$ADMIN_RUNTIME_GID" "$target_file"
    chmod 640 "$target_file"
  done < <(find "$ADMIN_SECRETS_DIR" -type f -print0)
fi

if [ -n "$legacy_public_pkg" ]; then
  tar -xzf "$legacy_public_pkg" -C runtime/frontend
fi

# Hyperf route/annotation scan cache from the source machine can make newly
# added controller methods return 404 after deployment. Always rebuild it
# inside the container instead of shipping stale runtime/container files.
rm -rf runtime/backend/runtime/container

# Remove Baota-only open_basedir config. Docker uses /var/www/html,
# so keeping .user.ini files can make PHP-FPM return 403 Access denied.
find runtime/admin -name '.user.ini' -type f -delete

cp docker/env/backend.env runtime/backend/.env
cp docker/env/admin.env runtime/admin/.env
chown root:"$ADMIN_RUNTIME_GID" runtime/admin/.env
chmod 640 runtime/admin/.env

sed -i \
  -e "s|https://ucooo.tech|${APP_ORIGIN}|g" \
  runtime/backend/.env

sed -i \
  -e "s|https://ucooo.tech|${APP_ORIGIN}|g" \
  -e "s|https://admin.ucooo.tech|${ADMIN_ORIGIN}|g" \
  runtime/admin/.env

find runtime/frontend -type f \( -name '*.js' -o -name '*.html' -o -name '*.css' \) -print0 \
  | xargs -0 sed -i \
      -e "s|ws://localhost:9501/ws|${APP_WS_ORIGIN}/ws|g" \
      -e "s|http://localhost:8080|${APP_ORIGIN}|g" \
      -e "s|http://localhost:9501|${APP_ORIGIN}/api|g" \
      -e "s|http://110.40.207.55|${APP_ORIGIN}|g" \
      -e "s|https://ucooo.tech|${APP_ORIGIN}|g" \
      -e "s|https://www.yuming.com|${APP_ORIGIN}|g" || true

if [ -d runtime/admin/public/uploads ]; then
  cp -a runtime/admin/public/uploads/. "$UPLOADS_DIR"/ 2>/dev/null || true
fi

if [ -f runtime/admin/application/common/library/Redis.php ]; then
  sed -i "s|'host'[[:space:]]*=>[[:space:]]*'127.0.0.1'|'host'        => 'redis'|g" runtime/admin/application/common/library/Redis.php
fi

if [ -f runtime/admin/application/extra/queue.php ]; then
  sed -i "s|'host'[[:space:]]*=>[[:space:]]*'127.0.0.1'|'host'       => 'redis'|g" runtime/admin/application/extra/queue.php
fi

mkdir -p runtime/backend/runtime/logs runtime/backend/storage runtime/backend/public/uploads runtime/admin/runtime runtime/frontend/uploads "$UPLOADS_DIR"
chmod -R 777 runtime/backend/runtime runtime/backend/storage runtime/backend/public/uploads runtime/admin/runtime runtime/frontend/uploads "$UPLOADS_DIR" || true

# PHP-FPM runs as www-data (UID/GID 33). Normalize bind-mounted runtime
# ownership so SQL logging, cache and compiled templates cannot cause HTTP 500.
chown -R "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" runtime/admin/runtime
find runtime/admin/runtime -type d -exec chmod 775 {} +
find runtime/admin/runtime -type f -exec chmod 664 {} +

# FastAdmin refreshes application/extra/site.php through a temporary file and
# atomic rename. The directory and the existing file must both be writable by
# PHP-FPM while the rest of the application remains root-owned.
admin_extra_dir="runtime/admin/application/extra"
admin_site_file="$admin_extra_dir/site.php"
if [ ! -d "$admin_extra_dir" ] || [ ! -f "$admin_site_file" ]; then
  echo "后台配置文件缺失：$admin_site_file"
  exit 1
fi
chown root:"${ADMIN_RUNTIME_GID}" "$admin_extra_dir" "$admin_site_file"
chmod 775 "$admin_extra_dir"
chmod 664 "$admin_site_file"

echo "准备完成："
echo "后端目录：$ROOT/runtime/backend"
echo "前端目录：$ROOT/runtime/frontend"
echo "后台目录：$ROOT/runtime/admin"
echo "官网目录：$ROOT/runtime/official-site"
echo "容器本机用户端：http://127.0.0.1:18080/"
echo "容器本机后台：http://127.0.0.1:18081/OjRoBPiuFw.php?s=/index/login"
echo "正式用户端：${APP_ORIGIN}/"
echo "正式后台：${ADMIN_ORIGIN}/OjRoBPiuFw.php?s=/index/login"
echo "正式官网：https://${OFFICIAL_DOMAIN:-www.ucooo.tech}/"
