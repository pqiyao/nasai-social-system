#!/usr/bin/env bash
set -euo pipefail

ROOT="${DEPLOY_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
STAMP="${1:-$(date -u +%Y%m%d-%H%M%S)}"
UPLOADS_DIR="${UPLOADS_DIR:-/data/ucooo/uploads}"

if [[ ! "$STAMP" =~ ^[0-9]{8}-[0-9]{6}$ ]]; then
  echo "备份时间戳格式错误：$STAMP"
  exit 1
fi

backup_root="/root/ucooo-prod-backups"
backup_dir="$backup_root/$STAMP"
if [ -e "$backup_dir" ]; then
  echo "备份目录已存在，拒绝覆盖：$backup_dir"
  exit 1
fi

mkdir -p "$backup_dir"
cd "$ROOT"

docker compose exec -T mysql sh -lc \
  'exec mysqldump --single-transaction --quick --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' \
  > "$backup_dir/database.sql"

tar -czf "$backup_dir/runtime-code.tar.gz" \
  --exclude='runtime/backend/runtime' \
  --exclude='runtime/admin/runtime' \
  --exclude='runtime/admin/public/uploads' \
  runtime/backend runtime/admin docker docker-compose.yml sql_patches

cp -- runtime/admin/application/extra/site.php "$backup_dir/site.php"
tar -czf "$backup_dir/admin-secrets.tar.gz" -C /root ucooo-prod-secrets/admin
tar -czf "$backup_dir/uploads.tar.gz" -C "$(dirname "$UPLOADS_DIR")" "$(basename "$UPLOADS_DIR")"
sha256sum .env docker/env/backend.env docker/env/admin.env > "$backup_dir/environment.sha256"

{
  printf 'users='
  docker compose exec -T mysql sh -lc \
    'mysql --batch --skip-column-names -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "SELECT COUNT(*) FROM py_user"'
  printf 'uploads='
  find "$UPLOADS_DIR" -type f | wc -l
  printf 'upload_bytes='
  du -sb "$UPLOADS_DIR" | cut -f1
  printf 'site_sha256='
  sha256sum runtime/admin/application/extra/site.php | cut -d' ' -f1
} > "$backup_dir/baseline.txt"

sha256sum "$backup_dir"/*.sql "$backup_dir"/*.php "$backup_dir"/*.tar.gz > "$backup_dir/backup.sha256"
echo "生产备份完成：$backup_dir"
