#!/usr/bin/env bash
set -euo pipefail

APP_URL="${APP_URL:-http://127.0.0.1:18080}"
ADMIN_URL="${ADMIN_URL:-http://127.0.0.1:18081}"
OFFICIAL_URL="${OFFICIAL_URL:-http://127.0.0.1:18082}"

echo "检查容器状态"
docker compose ps

echo
echo "检查后台 runtime 权限"
docker compose exec -T -u 33:33 admin-php php -r '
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
echo "runtime 可由 www-data (33:33) 写入\n";
' 

echo
echo "检查后台站点配置原子写入权限"
docker compose exec -T -u 33:33 admin-php php -r '
$path = "/var/www/html/application/extra/site.php";
$directory = dirname($path);
if (!is_writable($directory) || !is_writable($path)) {
    fwrite(STDERR, "后台配置目录或 site.php 不可写\n");
    exit(1);
}
$probe = tempnam($directory, "site.permission.");
if ($probe === false || file_put_contents($probe, "permission-probe", LOCK_EX) === false) {
    fwrite(STDERR, "后台配置写入探测失败\n");
    exit(1);
}
$target = $probe . ".renamed";
if (!rename($probe, $target)) {
    @unlink($probe);
    fwrite(STDERR, "后台配置原子重命名探测失败\n");
    exit(1);
}
unlink($target);
echo "后台 site.php 写入权限正常\n";
'

echo
echo "检查后台 Redis 配置与连接"
docker compose exec -T -u 33:33 admin-php php -r '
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
echo "后台 Redis 配置与连接正常\n";
'

echo
echo "检查首页"
curl -sS -I --max-time 10 "${APP_URL}/" | head -n 1

echo
echo "检查登录页"
curl -sS -I --max-time 10 "${APP_URL}/pages/login/login" | head -n 1

echo
echo "检查支付页"
curl -sS -I --max-time 10 "${APP_URL}/gw/payment.html" | head -n 1

echo
echo "检查后台入口"
curl -sS -I --max-time 10 "${ADMIN_URL}/OjRoBPiuFw.php?s=/index/login" | head -n 1

echo
echo "检查官网"
curl -sS -I --max-time 10 "${OFFICIAL_URL}/" | head -n 1

echo
echo "检查官网推广 API"
curl -sS --max-time 10 "${OFFICIAL_URL}/api/promo/release?platform=android&app_id=__UNI__200F612&package_name=uni.app.UNI200F612&channel=official&locale=zh-cn"
echo

echo
echo "检查 API"
curl -sS --max-time 10 -X POST "${APP_URL}/api/money/pay" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -d "type=paypal&money=1&money_id=1&orderno="
echo
