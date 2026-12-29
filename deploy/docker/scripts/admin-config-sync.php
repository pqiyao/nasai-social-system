<?php

declare(strict_types=1);

$mode = getenv('ADMIN_CONFIG_MODE') ?: 'check';
if (!in_array($mode, ['check', 'sync'], true)) {
    fwrite(STDERR, "ADMIN_CONFIG_MODE must be check or sync\n");
    exit(2);
}

$env = parse_ini_file('/var/www/html/.env', true, INI_SCANNER_RAW);
if (!is_array($env)) {
    fwrite(STDERR, "Unable to parse admin environment\n");
    exit(2);
}

$database = $env['database'] ?? [];
$redisConfig = $env['redis'] ?? [];
$prefix = (string)($database['prefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    fwrite(STDERR, "Invalid database table prefix\n");
    exit(2);
}

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        (string)($database['hostname'] ?? 'mysql'),
        (int)($database['hostport'] ?? 3306),
        (string)($database['database'] ?? ''),
        (string)($database['charset'] ?? 'utf8mb4')
    );
    $pdo = new PDO($dsn, (string)($database['username'] ?? ''), (string)($database['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $rows = $pdo->query(sprintf(
        'SELECT `name`, `value`, `type` FROM `%sconfig` ORDER BY `id`',
        $prefix
    ))->fetchAll();

    $rawConfig = [];
    $siteConfig = [];
    foreach ($rows as $row) {
        $name = (string)$row['name'];
        $value = (string)$row['value'];
        $rawConfig[$name] = $value;
        if (in_array((string)$row['type'], ['selects', 'checkbox', 'images', 'files'], true)) {
            $value = explode(',', $value);
        } elseif ((string)$row['type'] === 'array') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        $siteConfig[$name] = $value;
    }

    $sitePath = '/var/www/html/application/extra/site.php';
    $currentSite = is_file($sitePath) ? require $sitePath : [];
    if (!is_array($currentSite)) {
        $currentSite = [];
    }

    $redis = new Redis();
    if (!$redis->connect((string)($redisConfig['host'] ?? 'redis'), (int)($redisConfig['port'] ?? 6379), 2.0)) {
        throw new RuntimeException('Redis connection failed');
    }
    $redisAuth = (string)($redisConfig['auth'] ?? '');
    if ($redisAuth !== '' && !$redis->auth($redisAuth)) {
        throw new RuntimeException('Redis authentication failed');
    }
    if (!$redis->select((int)($redisConfig['db'] ?? 0))) {
        throw new RuntimeException('Redis database selection failed');
    }
    $redisKey = (string)($redisConfig['redis_prefix'] ?? '') . 'global_config';
    $currentRedis = $redis->hGetAll($redisKey);
    if (!is_array($currentRedis)) {
        $currentRedis = [];
    }

    if ($mode === 'check') {
        $siteDiff = differingKeys($siteConfig, $currentSite);
        $redisDiff = differingKeys($rawConfig, $currentRedis);
        printf("CONFIG_CHECK db_keys=%d site_diff=%s redis_diff=%s\n", count($rawConfig), formatKeys($siteDiff), formatKeys($redisDiff));
        exit($siteDiff || $redisDiff ? 1 : 0);
    }

    $directory = dirname($sitePath);
    if (!is_writable($directory)) {
        throw new RuntimeException('Admin config directory is not writable');
    }
    $content = "<?php\n\nreturn " . var_export($siteConfig, true) . ";\n";
    $temporary = tempnam($directory, 'site.deploy.');
    if ($temporary === false) {
        throw new RuntimeException('Unable to create temporary config file');
    }
    try {
        $written = file_put_contents($temporary, $content, LOCK_EX);
        if ($written !== strlen($content) || !chmod($temporary, 0664) || !rename($temporary, $sitePath)) {
            throw new RuntimeException('Atomic admin config write failed');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }

    $redis->multi();
    $redis->del($redisKey);
    if ($rawConfig) {
        $redis->hMSet($redisKey, $rawConfig);
    }
    if ($redis->exec() === false) {
        throw new RuntimeException('Redis config synchronization failed');
    }

    printf(
        "CONFIG_SYNC_OK keys=%d site_hash=%s redis_hash=%s\n",
        count($rawConfig),
        canonicalHash($siteConfig),
        canonicalHash($rawConfig)
    );
} catch (Throwable $error) {
    fwrite(STDERR, 'Admin config synchronization failed: ' . $error->getMessage() . "\n");
    exit(2);
}

function differingKeys(array $expected, array $actual): array
{
    $keys = array_unique(array_merge(array_keys($expected), array_keys($actual)));
    $different = [];
    foreach ($keys as $key) {
        if (!array_key_exists($key, $expected) || !array_key_exists($key, $actual) || $expected[$key] !== $actual[$key]) {
            $different[] = (string)$key;
        }
    }
    sort($different, SORT_STRING);
    return $different;
}

function formatKeys(array $keys): string
{
    return $keys ? implode(',', $keys) : 'none';
}

function canonicalHash(array $value): string
{
    ksort($value, SORT_STRING);
    return hash('sha256', serialize($value));
}
