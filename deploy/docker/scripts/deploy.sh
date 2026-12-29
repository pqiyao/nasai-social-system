#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
UPLOADS_DIR="${UPLOADS_DIR:-/data/ucooo/uploads}"
ADMIN_RUNTIME_UID="${ADMIN_RUNTIME_UID:-33}"
ADMIN_RUNTIME_GID="${ADMIN_RUNTIME_GID:-33}"
export UPLOADS_DIR
export ADMIN_RUNTIME_UID ADMIN_RUNTIME_GID

cd "$ROOT"

admin_site_snapshot=""
cleanup() {
  if [ -n "$admin_site_snapshot" ] && [ -f "$admin_site_snapshot" ]; then
    rm -f -- "$admin_site_snapshot"
  fi
}
trap cleanup EXIT

# site.php is generated from the production database. Preserve it across
# package extraction so a packaged snapshot cannot roll configuration back.
if [ -f runtime/admin/application/extra/site.php ]; then
  admin_site_snapshot="$(mktemp)"
  cp -- runtime/admin/application/extra/site.php "$admin_site_snapshot"
fi

if [ ! -f .env ] && { [ -z "${MYSQL_ROOT_PASSWORD:-}" ] || [ -z "${MYSQL_PASSWORD:-}" ]; }; then
  echo "缺少数据库密码配置，请根据 .env.example 创建 .env，或导出 MYSQL_ROOT_PASSWORD 和 MYSQL_PASSWORD"
  exit 1
fi

# Apply schema changes before starting application services that depend on them.
docker compose up -d mysql redis nsqd
if compgen -G "sql_patches/*.sql" > /dev/null; then
  mysql_ready=false
  for i in {1..40}; do
    if docker compose exec -T mysql sh -lc 'mysqladmin ping -h 127.0.0.1 -uroot -p"$MYSQL_ROOT_PASSWORD" --silent' >/dev/null 2>&1; then
      mysql_ready=true
      break
    fi
    sleep 2
  done
  if [ "$mysql_ready" != true ]; then
    echo "MySQL health check timed out before applying SQL patches"
    exit 1
  fi
  for patch in sql_patches/*.sql; do
    echo "Applying SQL patch: $patch"
    docker compose exec -T mysql sh -lc 'mysql --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < "$patch"
  done
fi

bash docker/scripts/prepare.sh
if [ -n "$admin_site_snapshot" ]; then
  install -o root -g "$ADMIN_RUNTIME_GID" -m 664 \
    "$admin_site_snapshot" runtime/admin/application/extra/site.php
fi
docker compose up -d --build --force-recreate

official_site_probe=""
for i in {1..30}; do
  if official_site_probe="$(curl --fail --silent --show-error --max-time 10 http://127.0.0.1:18082/)"; then
    break
  fi
  sleep 2
done
if [[ "$official_site_probe" != *"UCOOO"* ]]; then
  echo "官网容器验收失败：未能从 127.0.0.1:18082 读取 UCOOO 首页"
  exit 1
fi
echo "官网容器检查通过"

# A stale Hyperf proxy can keep executing old controller code even when the
# source file inside the image is current. Verify the running API, not just
# image/file hashes, with a multi-hop proxy header.
api_ip_probe=""
for i in {1..30}; do
  if api_ip_probe="$(curl --fail --silent --show-error --max-time 10 \
    -H 'X-Forwarded-For: 2001:4860:4860::8888, 198.51.100.10, 172.18.0.1' \
    http://127.0.0.1:18080/api/index/getPayConfig)"; then
    break
  fi
  sleep 2
done
if [[ "$api_ip_probe" != *'"ip":"2001:4860:4860::8888"'* ]]; then
  echo "Hyperf 代理缓存/IP 解析验收失败，运行实例可能仍在执行旧 runtime/container 代理"
  echo "$api_ip_probe"
  exit 1
fi
echo "Hyperf 代理缓存与客户端 IP 解析检查通过"

# Repeat after startup in case initialization created runtime paths as root.
chown -R "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" runtime/admin/runtime
find runtime/admin/runtime -type d -exec chmod 775 {} +
find runtime/admin/runtime -type f -exec chmod 664 {} +
docker compose exec -T -u "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" admin-php php -r '
$root = "/var/www/html/runtime";
$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $path => $info) {
    if (!$info->isWritable()) {
        $bad[] = $path;
    }
}
if ($bad) {
    fwrite(STDERR, "不可写 runtime 路径:\n" . implode("\n", $bad) . "\n");
    exit(1);
}
echo "后台 runtime 权限检查通过\n";
'
docker compose exec -T -u "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" admin-php php -r '
$path = "/var/www/html/application/extra/site.php";
$directory = dirname($path);
if (!is_writable($directory) || !is_writable($path)) {
    fwrite(STDERR, "后台配置目录或 site.php 不可写\n");
    exit(1);
}
$probe = tempnam($directory, "site.permission.");
if ($probe === false || file_put_contents($probe, "permission-probe", LOCK_EX) === false) {
    fwrite(STDERR, "后台配置原子写入探测失败\n");
    exit(1);
}
$target = $probe . ".renamed";
if (!rename($probe, $target)) {
    @unlink($probe);
    fwrite(STDERR, "后台配置原子重命名探测失败\n");
    exit(1);
}
unlink($target);
echo "后台 site.php 权限检查通过\n";
'
docker compose exec -T -u "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" \
  -e ADMIN_CONFIG_MODE=sync admin-php php < docker/scripts/admin-config-sync.php
docker compose exec -T -u "${ADMIN_RUNTIME_UID}:${ADMIN_RUNTIME_GID}" admin-php php -r '
$config = parse_ini_file("/var/www/html/.env", true, INI_SCANNER_RAW);
$redisConfig = is_array($config) && isset($config["redis"]) ? $config["redis"] : [];
$host = trim((string)($redisConfig["host"] ?? ""));
$port = (int)($redisConfig["port"] ?? 0);
$database = (int)($redisConfig["db"] ?? 0);
$auth = (string)($redisConfig["auth"] ?? "");
if ($host !== "redis" || $port !== 6379) {
    fwrite(STDERR, "后台 Redis 配置错误：必须使用 redis:6379\n");
    exit(1);
}
$redis = new Redis();
if (!$redis->connect($host, $port, 2.0)) {
    fwrite(STDERR, "后台 Redis 连接失败\n");
    exit(1);
}
if ($auth !== "" && !$redis->auth($auth)) {
    fwrite(STDERR, "后台 Redis 认证失败\n");
    exit(1);
}
if ($database !== 0 && !$redis->select($database)) {
    fwrite(STDERR, "后台 Redis DB 选择失败\n");
    exit(1);
}
if ($redis->ping() === false) {
    fwrite(STDERR, "后台 Redis PING 失败\n");
    exit(1);
}
echo "后台 Redis 配置与连接检查通过\n";
'

docker compose ps

echo
echo "启动完成。访问地址："
echo "容器本机用户端：http://127.0.0.1:18080/"
echo "容器本机后台：http://127.0.0.1:18081/OjRoBPiuFw.php?s=/index/login"
echo "正式用户端：https://${APP_DOMAIN:-ucooo.tech}/"
echo "正式后台：https://${ADMIN_DOMAIN:-admin.ucooo.tech}/OjRoBPiuFw.php?s=/index/login"
echo "正式官网：https://${OFFICIAL_DOMAIN:-www.ucooo.tech}/"
echo
echo "查看日志：docker compose logs -f api"
