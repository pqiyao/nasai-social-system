<?php

use GatewayWorker\Lib\Gateway;

class Events
{
    protected static $pdo = null;
    protected static $env = null;

    protected static function projectRoot()
    {
        return dirname(__DIR__, 4);
    }

    protected static function env()
    {
        if (self::$env !== null) {
            return self::$env;
        }
        $env = [];
        $section = '';
        $file = self::projectRoot() . DIRECTORY_SEPARATOR . '.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, '#') === 0 || strpos($line, ';') === 0) {
                    continue;
                }
                if ($line[0] === '[' && substr($line, -1) === ']') {
                    $section = trim($line, '[]');
                    continue;
                }
                if (strpos($line, '=') === false) {
                    continue;
                }
                list($key, $value) = array_map('trim', explode('=', $line, 2));
                $value = trim($value, "\"'");
                $env[$section ? $section . '.' . $key : $key] = $value;
            }
        }
        self::$env = $env;
        return self::$env;
    }

    protected static function envValue($key, $default = '')
    {
        $env = self::env();
        return array_key_exists($key, $env) && $env[$key] !== '' ? $env[$key] : $default;
    }

    protected static function pdo()
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $host = self::envValue('database.hostname', '127.0.0.1');
        $db = self::envValue('database.database', 'haiwaishejiao');
        $port = self::envValue('database.hostport', '3306');
        $user = self::envValue('database.username', 'root');
        $pass = self::envValue('database.password', '');
        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        return self::$pdo;
    }

    protected static function table($name)
    {
        return self::envValue('database.prefix', 'py_') . $name;
    }

    protected static function tokenHash($token)
    {
        $config = @file_get_contents(self::projectRoot() . DIRECTORY_SEPARATOR . 'application' . DIRECTORY_SEPARATOR . 'config.php');
        $key = 'q%Y$GDH&_EirP5e@NNrU@6%9yCR@W&@^hug_*6~*f#R+66z!^Apv8(s';
        $algo = 'ripemd160';
        if ($config) {
            if (preg_match("/'key'\\s*=>\\s*'([^']+)'/", $config, $m)) {
                $key = $m[1];
            }
            if (preg_match("/'hashalgo'\\s*=>\\s*'([^']+)'/", $config, $m)) {
                $algo = $m[1];
            }
        }
        return hash_hmac($algo, $token, $key);
    }

    protected static function validateToken($uid, $token)
    {
        if (!$uid || !$token) {
            return false;
        }
        try {
            $sql = 'SELECT user_id, expiretime FROM ' . self::table('user_token') . ' WHERE token = ? LIMIT 1';
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute([self::tokenHash($token)]);
            $row = $stmt->fetch();
            if (!$row || (int) $row['user_id'] !== (int) $uid) {
                return false;
            }
            return (int) $row['expiretime'] === 0 || (int) $row['expiretime'] > time();
        } catch (Exception $e) {
            return false;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function onConnect($client_id)
    {
        Gateway::sendToClient($client_id, json_encode([
            'type' => 'init',
            'client_id' => $client_id,
            'msg' => 'connect is success',
        ], JSON_UNESCAPED_UNICODE));
    }

    public static function onMessage($client_id, $message)
    {
        $data = json_decode($message, true);
        if (!is_array($data)) {
            return;
        }

        $uid = isset($data['uid']) ? (int) $data['uid'] : 0;
        $token = isset($data['token']) ? (string) $data['token'] : '';
        if ($uid) {
            if ($token !== '' && !self::validateToken($uid, $token)) {
                Gateway::sendToClient($client_id, json_encode([
                    'type' => 'auth_failed',
                    'msg' => 'invalid token',
                ], JSON_UNESCAPED_UNICODE));
                return;
            }
            $bound = Gateway::getClientIdByUid((string) $uid);
            foreach ($bound as $oldClientId) {
                if ($oldClientId !== $client_id) {
                    Gateway::unbindUid($oldClientId, (string) $uid);
                }
            }
            Gateway::bindUid($client_id, (string) $uid);
            Gateway::sendToClient($client_id, json_encode([
                'type' => 'bind',
                'client_id' => $client_id,
                'uid' => (string) $uid,
                'msg' => 'bind is success',
            ], JSON_UNESCAPED_UNICODE));
        }

        $userIds = isset($data['user_ids']) ? (string) $data['user_ids'] : '';
        if ($userIds !== '') {
            $ids = array_filter(array_map('trim', explode(',', $userIds)));
            $onlineIds = array_map('strval', Gateway::getAllUidList());
            $result = [];
            foreach ($ids as $userId) {
                $result[] = [
                    'uid' => (string) $userId,
                    'status' => in_array((string) $userId, $onlineIds, true) ? 'normal' : 'hidden',
                ];
            }
            Gateway::sendToClient($client_id, json_encode([
                'type' => 'getOnline',
                'client_id' => $client_id,
                'data' => $result,
                'msg' => 'success',
            ], JSON_UNESCAPED_UNICODE));
        }
    }

    public static function getAllUserIds()
    {
        return Gateway::getAllUidList();
    }

    public static function onClose($client_id)
    {
        Gateway::sendToAll(json_encode([
            'type' => 'close',
            'client_id' => $client_id,
            'msg' => 'close is success',
        ], JSON_UNESCAPED_UNICODE));
    }
}
