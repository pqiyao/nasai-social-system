<?php

namespace app\common\library;

use app\common\model\User;
use think\Config;
use think\Db;
use think\Env;

/**
 * Validates APP tokens for the standalone upload service.
 */
class UploadAuth
{
    protected static $userId = 0;
    protected static $quotaKeys = [];
    protected static $redis = null;

    public static function authenticate($request)
    {
        if (self::$userId !== 0) {
            return self::$userId;
        }

        $token = trim((string)$request->server('HTTP_TOKEN', $request->request('token', '')));
        if ($token === '') {
            $authorization = trim((string)$request->server('HTTP_AUTHORIZATION', ''));
            if (stripos($authorization, 'Bearer ') === 0) {
                $token = trim(substr($authorization, 7));
            }
        }
        if ($token === '' || strlen($token) > 255) {
            throw new \RuntimeException('Please login first', 401);
        }

        $userId = self::fastAdminUserId();
        if ($userId <= 0) {
            $userId = self::appRedisUserId($token);
        }
        if ($userId <= 0) {
            $userId = self::pendingRegisterUserId($token);
            if ($userId === 0) {
                throw new \RuntimeException('Login expired', 401);
            }
        }

        if ($userId < 0) {
            self::$userId = $userId;
            return self::$userId;
        }

        $user = User::where('id', $userId)->field('id,status')->find();
        if (!$user || (string)$user['status'] !== 'normal') {
            throw new \RuntimeException('Account unavailable', 403);
        }

        self::$userId = $userId;
        return self::$userId;
    }

    public static function assertCanUpload($userId, $bytes)
    {
        $bytes = max(0, (int)$bytes);
        $quotaKey = $userId . ':' . $bytes;
        if (isset(self::$quotaKeys[$quotaKey])) {
            return;
        }

        $redis = self::redis();
        $isPendingRegister = (int)$userId < 0;
        $rateLimit = $isPendingRegister
            ? max(1, (int)self::configValue('register_upload_rate_limit', 15))
            : max(1, (int)self::configValue('upload_rate_limit', 20));
        $dailyQuotaMb = $isPendingRegister
            ? max(1, (int)self::configValue('register_upload_daily_quota_mb', 100))
            : max(1, (int)self::configValue('upload_daily_quota_mb', 1024));
        $rateKey = 'upload:rate:' . $userId . ':' . date('YmdHi');
        $dailyKey = 'upload:bytes:' . $userId . ':' . date('Ymd');

        if ($isPendingRegister) {
            $maxFiles = max(1, (int)self::configValue('register_upload_max_files', 20));
            $countKey = 'upload:pending:count:' . $userId;
            $count = (int)$redis->incr($countKey);
            if ($count === 1) {
                $redis->expire($countKey, 172800);
            }
            if ($count > $maxFiles) {
                throw new \RuntimeException('Registration upload limit exceeded', 429);
            }
        }

        $rate = (int)$redis->incr($rateKey);
        if ($rate === 1) {
            $redis->expire($rateKey, 120);
        }
        if ($rate > $rateLimit) {
            throw new \RuntimeException('Upload rate limit exceeded', 429);
        }

        $dailyBytes = (int)$redis->incrBy($dailyKey, $bytes);
        if ($dailyBytes === $bytes) {
            $redis->expire($dailyKey, 172800);
        }
        if ($dailyBytes > $dailyQuotaMb * 1024 * 1024) {
            if ($bytes > 0) {
                $redis->decrBy($dailyKey, $bytes);
            }
            throw new \RuntimeException('Daily upload quota exceeded', 429);
        }

        self::$quotaKeys[$quotaKey] = true;
    }

    protected static function fastAdminUserId()
    {
        $auth = Auth::instance();
        return $auth->isLogin() ? (int)$auth->id : 0;
    }

    protected static function appRedisUserId($token)
    {
        $config = Config::get('token');
        $key = (string)($config['key'] ?? '');
        $algorithm = (string)($config['hashalgo'] ?? 'ripemd160');
        if ($key === '' || !in_array($algorithm, hash_hmac_algos(), true)) {
            throw new \RuntimeException('Upload token config invalid', 500);
        }

        $redisKey = 'app_tp:' . hash_hmac($algorithm, $token, $key);
        $value = self::redis()->get($redisKey);
        return is_numeric($value) ? (int)$value : 0;
    }

    protected static function pendingRegisterUserId($token)
    {
        if (!preg_match('/^reg_[A-Za-z0-9_-]{16,200}$/', (string)$token)) {
            return 0;
        }

        $prefix = (string)Env::get('redis.redis_prefix', '');
        if ($prefix === '') {
            $prefix = self::envValue('REDIS_PREFIX', '');
        }
        $payload = self::redis()->get($prefix . 'pending_register:' . $token);
        if (!is_string($payload) || $payload === '') {
            return 0;
        }

        $data = json_decode($payload, true);
        if (!is_array($data) || !isset($data['token']) || !hash_equals((string)$data['token'], (string)$token)) {
            return 0;
        }
        $createdAt = isset($data['created_at']) ? (int)$data['created_at'] : 0;
        if ($createdAt <= 0 || $createdAt < time() - 86500 || $createdAt > time() + 300) {
            return 0;
        }

        $identity = (int)hexdec(substr(hash('sha256', (string)$token), 0, 8));
        return -max(1, $identity);
    }

    protected static function redis()
    {
        if (self::$redis instanceof \Redis) {
            return self::$redis;
        }
        if (!extension_loaded('redis')) {
            throw new \RuntimeException('Redis extension unavailable', 500);
        }

        $host = self::envValue('REDIS_HOST', '127.0.0.1');
        $port = (int)self::envValue('REDIS_PORT', '6379');
        $password = self::envValue('REDIS_AUTH', '');
        $database = (int)self::envValue('REDIS_DB', '0');

        $redis = new \Redis();
        if (!$redis->connect($host, $port, 2.0)) {
            throw new \RuntimeException('Redis connection failed', 503);
        }
        if ($password !== '' && !$redis->auth($password)) {
            throw new \RuntimeException('Redis authentication failed', 503);
        }
        if ($database !== 0 && !$redis->select($database)) {
            throw new \RuntimeException('Redis database selection failed', 503);
        }

        self::$redis = $redis;
        return self::$redis;
    }

    protected static function configValue($name, $default)
    {
        try {
            $value = Db::name('config')->where('name', $name)->value('value');
            if ($value !== null && $value !== '') {
                return $value;
            }
        } catch (\Throwable $e) {
        }

        return self::envValue(strtoupper($name), (string)$default);
    }

    protected static function envValue($name, $default = '')
    {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            return (string)$value;
        }

        $thinkKey = strtolower(str_replace('_', '.', $name));
        $value = Env::get($thinkKey, '');
        return $value === null || $value === '' ? $default : (string)$value;
    }
}
