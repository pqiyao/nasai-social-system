<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Ems;
use App\Model\SysNotice;
use App\Service\GoEasyImService;
use App\Service\UniPushService;
use Hyperf\Context\Context;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Contract\RequestInterface;

//use Hyperf\HttpServer\Contract\ResponseInterface;
use Hyperf\DbConnection\Db;
use \App\Controller\TokenController as Token;
use Hyperf\View\RenderInterface;
use Hyperf\Utils\ApplicationContext;

//use App\Model\Sample;
use App\Model\Sms;
use App\Model\User;
use App\Model\Banner;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;
use Hyperf\Nsq\Nsq;
use Hyperf\Utils\Network;
// use GuzzleHttp\Client;
// use Hyperf\Guzzle\CoroutineHandler;
// use GuzzleHttp\HandlerStack;

use Hyperf\Guzzle\ClientFactory;
use Hyperf\Logger\LoggerFactory;
use Ramsey\Uuid\Uuid; // 引入 ramsey 的 Uuid 类



#[AutoController]
class IndexController extends AbstractController
{
    const  LoginFiled = ['id', 'gender', 'nickname', 'mobile', 'avatar', 'score', 'status', 'need_edit', 'girl_switch', 'salt', 'password', 'have_exit', 'brand_new', 'is_partner', 'vip_type', 'status', 'on_line', 'is_auth', 'img_auth', 'video_auth', 'auth_file', 'video_failure'];

    private const VALID_LANGUAGES = ['zh-cn', 'zh-hk', 'en', 'ja', 'ko', 'de', 'fr'];


    public function getPayConfig(RequestInterface $request)
    {
        return success('ok', ['guid' => env('baseurl') . '_' . Uuid::uuid4()->getHex(), 'url_referrer_domain' => env('baseurl'), 'ip' => $this->getClientRealIp($request), 'language' => 'en']);
    }


    /**
     * 解析客户端真实IP（支持反向代理）
     * @param RequestInterface $request
     * @return string
     */
    private function getClientRealIp(RequestInterface $request): string
    {
        // 常见的反向代理IP头（按优先级排序）
        $ipHeaders = [
            'CF-Connecting-IP',
            'X-Forwarded-For',
            'X-Real-IP',
            'Proxy-Client-IP',
            'WL-Proxy-Client-IP',
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
        ];

        // 1. 从代理头中获取IP
        foreach ($ipHeaders as $header) {
            $ip = $request->header($header);
            if ($ip && $ip !== 'unknown') {
                // X-Forwarded-For 可能包含多个IP（逗号分隔，首个为真实客户端IP）
                $ipList = explode(',', $ip);
                foreach ($ipList as $realIp) {
                    $realIp = trim($realIp);
                    // 过滤内网IP和无效IP（确保是公网IP或有效内网IP）
                    if ($this->isValidIp($realIp)) {
                        return $realIp;
                    }
                }
            }
        }

        // 2. 无代理时，直接获取原生REMOTE_ADDR
        $serverParams = $request->getServerParams();
        $remoteIp = $serverParams['remote_addr'] ?? $serverParams['REMOTE_ADDR'] ?? 'unknown';
        return $this->isValidIp($remoteIp) ? $remoteIp : 'unknown';
    }

    /**
     * 验证IP是否有效（排除内网/保留IP）
     * @param string $ip
     * @return bool
     */
    private function isValidIp(string $ip): bool
    {
        // 排除非IP格式
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        // 排除内网IP（根据需求调整，若需要保留内网IP可删除此判断）
        $privateIps = [
            '/^127\.\d+\.\d+\.\d+$/', // 本地回环
            '/^10\.\d+\.\d+\.\d+$/',   // A类内网
            '/^172\.(1[6-9]|2\d|3[0-1])\.\d+\.\d+$/', // B类内网
            '/^192\.168\.\d+\.\d+$/',  // C类内网
            '/^fd[0-9a-f]{2}:/i',      // IPv6内网
        ];

        foreach ($privateIps as $pattern) {
            if (preg_match($pattern, $ip)) {
                return false;
            }
        }

        return true;
    }

    // 过滤关键词
    public function filtered_words()
    {
        return success('ok', ['微信']);
    }
    /**
     * 获取图片验证码
     */
    public function getCaptchaUrl()
    {
        $base_uri = env('uri', '');
        if (!$base_uri) {
            return error('captcha uri not configured');
        }

        $url = rtrim($base_uri, '/') . '/api/captcha/getCode';
        $result = @file_get_contents($url);
        if ($result === false) {
            return error('captcha service unavailable');
        }

        return success('', json_decode($result, true));
    }

    public function getCountryForIp()
    {
        // 定义国家到语言的映射关系
        $countryLanguageMap = [
            // 中文简体地区
            'China'       => 'zh-cn',
            'Singapore'   => 'zh-cn',  // 新加坡使用中文简体
            'Malaysia'    => 'zh-cn',  // 马来西亚使用中文简体
            // 中文繁体地区
            'Hong Kong'   => 'zh-hk',
            'Taiwan'      => 'zh-hk',  // 台湾使用中文繁体
            // 其他语言地区
            'Japan'       => 'ja',
            'South Korea' => 'ko',     // 直接使用ip-api返回的韩国名称
            'Korea'       => 'ko',
            'Germany'     => 'de',
            'France'      => 'fr',
            // 主要英语国家
            'United States' => 'en',
            'United Kingdom' => 'en',
            'Canada'      => 'en',
            'Australia'   => 'en',
            'New Zealand' => 'en',
        ];

        $language = null;
        try {
            $ip = $this->getRealIp();
            // 验证IP格式
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return success('', null);
            }

            $url = "http://ip-api.com/json/{$ip}";

            // 设置超时时间，避免请求阻塞
            $context = stream_context_create([
                'http' => [
                    'timeout' => 3, // 3秒超时
                ]
            ]);

            $response = file_get_contents($url, false, $context);
            if ($response === false) {
                throw new \Exception('API请求失败');
            }

            $data = json_decode($response, true);

            // 检查JSON解析和返回状态
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \Exception('响应解析失败: ' . json_last_error_msg());
            }

            if ($data && $data['status'] === 'success') {
                $country = $data['country'];

                // 只有明确识别到支持的地区才给出建议，未知地区不改变用户语言。
                $language = $countryLanguageMap[$country] ?? null;
            }
        } catch (\Exception $e) {
            ApplicationContext::getContainer()
                ->get(LoggerFactory::class)
                ->get('ip_service')
                ->error('IP语言解析失败: ' . $e->getMessage());
        }

        // 确保返回的语言在有效列表中
        if (in_array($language, self::VALID_LANGUAGES, true)) {
            return success('', $language);
        }

        return success('', null);
    }




    /**
     * 解冻天使币
     * @return string
     */
    private function unlock_score()
    {
        try {
            $list = Db::table('user_score_log')
                ->where('type', 2)
                ->where('endtime', '<', time())
                ->where('is_jubao', 2)
                ->where('is_ice', 2)
                ->select();

            foreach ($list as $v) {
                $userInfo = User::query()->where('id', $v->user_id)->first();
                if ($userInfo) {
                    $ice_score = bcsub(strval($userInfo->ice_score), strval($v->score), 2);
                    $after_from_score = bcadd(strval($userInfo->from_score), strval($v->score), 2);

                    if ($ice_score < 0) {
                        $ice_score = 0;
                        $after_from_score = bcadd(strval($userInfo->from_score), strval($userInfo->ice_score), 2);
                    }

                    Db::table('user')->where('id', $userInfo->id)->update([
                        'from_score' => $after_from_score,
                        'ice_score' => $ice_score
                    ]);
                }
                Db::table('user_score_log')->where('id', $v->id)->update(['is_ice' => 1]);
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
        return success(\Hyperf\Translation\trans('params.success'));
    }

    public function send_msg(RequestInterface $request)
    {
        $from_id = $request->input('from_id', '');
        $to_id = $request->input('to_id', '');
        $data = $request->input('data', '');

        if (!$from_id || !$to_id || !$data) {
            return error(\Hyperf\Translation\trans('params.codeError'));
        }

        return error('legacy im api disabled');
    }

    /**
     * 获取头像和昵称
     * @param RequestInterface $request
     * @return array|string[]
     */
    public function getAvatar(RequestInterface $request)
    {
        $uid = $request->input('id', '');
        $user_id = $request->input('user_id', '');

        if (!$uid || !$user_id) {
            return error(\Hyperf\Translation\trans('params.codeError'));
        }

        $prefix = $this->getRedisPrefix();
        $uidArr = explode(',', $uid);
        $users = User::query()
            ->whereIn('id', $uidArr)
            ->select(['id', 'nickname', 'avatar'])
            ->get()
            ->toArray();

        foreach ($users as &$user) {
            $alias_name = $this->redis->hget("{$prefix}alias_user_{$user_id}", "{$user['id']}");
            $user['alias_name'] = $alias_name === false ? '' : $alias_name;
            $user['avatar'] = get_avatar($user['avatar']);
        }

        return success('', $users);
    }


    public function forgetPwd(RequestInterface $req)
    {
        try {
            $email = $req->input('email', '');
            $newpassword = $req->input('newpassword', '');
            $code = $req->input('code', '');

            // 验证必填参数
            if (!$newpassword || !$code || !$email) {
                return error(\Hyperf\Translation\trans('params.codeMissing'));
            }

            // 验证密码长度
            if (strlen($newpassword) < 8) {
                return error(\Hyperf\Translation\trans('params.passwordShort'));
            }

            // 验证邮箱格式
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return error(\Hyperf\Translation\trans('params.emailError'), (object)[]);
            }

            // 验证验证码格式
            if (!preg_match('/^\d{4}$/', $code)) {
                return error(\Hyperf\Translation\trans('params.captchaError'), (object)[]);
            }

            // 验证验证码
            $ret = Ems::check($email, $code, 'resetpwd');
            if (!$ret) {
                return error(\Hyperf\Translation\trans('params.captchaError'), (object)[]);
            }

            // 查询用户
            $user = User::query()->where('email', $email)->select(self::LoginFiled)->first();
            if (!$user) {
                return error(\Hyperf\Translation\trans('params.userEmpty'));
            }

            // 更新密码
            $salt = alnum();
            $user->loginfailure = 0;
            $user->password = getEncryptPassword($newpassword, $salt);
            $user->salt = $salt;

            if (!$user->save()) {
                return error(\Hyperf\Translation\trans('params.updateError'), (object)[]);
            }
            Token::clear((int)$user->id);

            // 检查用户状态
            if ($user->status !== 'normal' && !$this->releaseFaceAuthIfDisabled($user)) {
                return error(\Hyperf\Translation\trans('params.accountBanned'));
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
        return success(\Hyperf\Translation\trans('params.success'), $loginResult);
    }


    #[Inject]
    private Nsq $nsq;
    #[Inject]
    private Redis $redis;
    #[Inject]
    private ClientFactory $clientFactory;
    #[Inject]
    private GoEasyImService $goEasyImService;
    #[Inject]
    private UniPushService $uniPushService;

    /**
     * 验证用户登录状态
     * @param string $token
     * @return int
     * @throws \Exception
     */
    private function validateUser(string $token): int
    {
        $token_user = Token::get($token);
        if ($token_user === false) {
            throw new \Exception(\Hyperf\Translation\trans('params.loginError'), 10001);
        }
        return (int) $token_user['user_id'];
    }

    /**
     * 统一异常处理
     * @param \Exception $e
     * @return array
     */
    private function handleException(\Exception $e): array
    {
        if (strpos($e->getMessage(), 'SQLSTATE[') !== false) {
            ApplicationContext::getContainer()
                ->get(LoggerFactory::class)
                ->get('database')
                ->error('数据库操作失败', [
                    'exception' => get_class($e),
                    'code' => $e->getCode(),
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

            return error('服务器处理失败，请稍后重试', null, 500);
        }

        return error($e->getMessage(), null, $e->getCode() ?: null);
    }

    /**
     * 获取Redis前缀
     * @return string
     */
    private function getRedisPrefix(): string
    {
        return env('redis_prefix');
    }

    private function isFemaleFaceAuthEnabled(): bool
    {
        $value = $this->getFemaleFaceAuthValue();
        return (string)$value !== '0';
    }

    private function getFemaleFaceAuthValue(): string
    {
        return $this->getConfigValue('female_face_auth_enabled', '1');
    }

    private function isMaleFaceAuthEnabled(): bool
    {
        $value = $this->getMaleFaceAuthValue();
        return (string)$value !== '0';
    }

    private function getMaleFaceAuthValue(): string
    {
        return $this->getConfigValue('male_face_auth_enabled', '0');
    }

    private function isFaceAuthEnabledForGender($gender): bool
    {
        if ((string)$gender === '2') {
            return $this->isFemaleFaceAuthEnabled();
        }
        if ((string)$gender === '1') {
            return $this->isMaleFaceAuthEnabled();
        }
        return false;
    }

    private function getConfigValue(string $name, string $default = ''): string
    {
        $value = $this->redis->hget($this->getRedisPrefix() . 'global_config', $name);
        if ($value === false || $value === null || $value === '') {
            try {
                $dbValue = Db::table('config')->where('name', $name)->value('value');
                if ($dbValue !== null && $dbValue !== '') {
                    $value = (string)$dbValue;
                    $this->redis->hset($this->getRedisPrefix() . 'global_config', $name, $value);
                    return $value;
                }
            } catch (\Throwable $e) {
            }
            return $default;
        }
        return (string)$value;
    }

    private function requestUserId(RequestInterface $request): int
    {
        $token = trim((string)$request->input('token', ''));
        if ($token === '') {
            $token = trim((string)$request->header('token', ''));
        }
        if ($token === '') {
            $authorization = trim((string)$request->header('authorization', ''));
            if (stripos($authorization, 'Bearer ') === 0) {
                $token = trim(substr($authorization, 7));
            }
        }

        $tokenUser = $token === '' ? false : Token::get($token);
        return $tokenUser === false ? 0 : (int)($tokenUser['user_id'] ?? 0);
    }

    private function buildCryptoPayPayload(array $list): array
    {
        $enabled = (string)($list['crypto_pay_enabled'] ?? '0') === '1';
        $type = strtolower(trim((string)($list['crypto_pay_type'] ?? 'link')));
        if (!in_array($type, ['link', 'qrcode'], true)) {
            $type = 'link';
        }
        $qrcode = trim((string)($list['crypto_pay_qrcode'] ?? ''));

        return [
            'enabled' => $enabled ? 1 : 0,
            'type' => $type,
            'title' => trim((string)($list['crypto_pay_title'] ?? '')),
            'link' => trim((string)($list['crypto_pay_link'] ?? '')),
            'qrcode' => $qrcode,
            'qrcode_url' => $this->resolvePublicAssetUrl($qrcode),
            'remark' => trim((string)($list['crypto_pay_remark'] ?? '')),
        ];
    }

    private function resolvePublicAssetUrl(string $path): string
    {
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        $base = trim($this->getConfigValue('frontend_url', ''));
        if ($base === '') {
            $base = trim((string) env('url', ''));
        }
        $base = preg_replace('#/api/?$#', '/', rtrim($base, '/')) ?: $base;
        if ($base === '') {
            return $path;
        }

        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    private function getRegisterPhotoMinCount(): int
    {
        $value = (int)$this->getConfigValue('register_photo_min_count', '3');
        return max(1, $value);
    }

    private function getPendingRegisterKey(string $token): string
    {
        return $this->getRedisPrefix() . 'pending_register:' . $token;
    }

    private function createPendingRegister(array $payload): array
    {
        $token = 'reg_' . uuid((string)time());
        $payload['token'] = $token;
        $payload['created_at'] = time();
        $this->redis->setex($this->getPendingRegisterKey($token), 86400, json_encode($payload, JSON_UNESCAPED_UNICODE));

        $avatar = $this->getConfigValue('default_avatar', '');
        return [
            'userinfo' => [
                'id' => 0,
                'user_id' => 0,
                'username' => $payload['username'] ?? '',
                'nickname' => $payload['username'] ?? '',
                'avatar' => get_avatar($avatar),
                'status' => 'normal',
                'need_edit' => 0,
                'is_register_temp' => 1,
                'token' => $token,
            ]
        ];
    }

    private function getPendingRegister(string $token): ?array
    {
        if ($token === '' || strpos($token, 'reg_') !== 0) {
            return null;
        }
        $payload = $this->redis->get($this->getPendingRegisterKey($token));
        if (!$payload) {
            return null;
        }
        $data = json_decode($payload, true);
        return is_array($data) ? $data : null;
    }

    private function clearPendingRegister(string $token): void
    {
        if ($token !== '') {
            $this->redis->del($this->getPendingRegisterKey($token));
        }
    }

    private function normalizeAvatarList($avatar): array
    {
        $items = is_array($avatar) ? $avatar : explode(',', (string)$avatar);
        $items = array_map('trim', $items);
        $items = array_filter($items, function ($item) {
            return $item !== '';
        });

        return array_values(array_unique($items));
    }

    private function syncRegistrationPhotos(int $userId, array $avatarList): void
    {
        if (empty($avatarList)) {
            return;
        }

        $exists = Db::table('photo')
            ->where('user_id', $userId)
            ->whereIn('image', $avatarList)
            ->pluck('image')
            ->toArray();
        $exists = array_flip($exists);

        $rows = [];
        foreach ($avatarList as $image) {
            if (isset($exists[$image])) {
                continue;
            }
            $rows[] = [
                'user_id' => $userId,
                'file_type' => '1',
                'image' => $image,
                'type_status' => '1',
                'coin' => 0,
                'status' => '2',
            ];
        }

        if (!empty($rows)) {
            Db::table('photo')->insert($rows);
        }
    }

    private function releaseFaceAuthIfDisabled($user): bool
    {
        if ((string)$user->status === 'normal') {
            return true;
        }
        if ($this->isFaceAuthEnabledForGender($user->gender)) {
            return false;
        }
        if (!in_array((string)$user->video_auth, ['2', '3'], true)) {
            return false;
        }

        $user->status = 'normal';
        $user->is_auth = '1';
        $user->img_auth = '1';
        $user->video_auth = '1';
        $user->video_failure = '';
        $user->save();
        return true;
    }



    /**
     * 处理用户登录后的通用操作
     * @param User $user
     * @param string $wx_openid
     * @return array
     */
    private function processUserLogin($user, string $wx_openid = ''): array
    {
        // $user->on_line = 1;
        $user->online_time = time();
        $user->save();

        // 重新获取用户信息
        $user = User::query()->where('id', $user->id)->select(self::LoginFiled)->first();
        unset($user->salt);
        unset($user->password);

        if ($wx_openid !== '') {
            $user->wx_openid = $wx_openid;
            $user->save();
        }

        if ($user->have_exit == 2) {
            $user->exit_time = null;
            $user->have_exit = 0;
            $user->save();
        }
        unset($user->have_exit);

        $user->user_id = $user->id;
        $user->avatar = get_avatar($user->avatar);
        $token = uuid($user->id);
        Token::set($token, $user->id, 604800);
        $user->token = $token;

        return ['userinfo' => $user];
    }

    /**
     * 验证邀请码
     * @param string $pid
     * @throws \Exception
     */
    private function validateInviteCode(string $pid): ?array
    {
        if ($pid === '') {
            $need_invite_code = $this->redis->hget($this->getRedisPrefix() . 'global_config', 'need_invite_code');
            if ($need_invite_code == '1') {
                throw new \Exception(\Hyperf\Translation\trans('params.forgetUsername'));
            }
            return null;
        }

        $prefix = $this->getRedisPrefix();
        $have = $this->redis->sismember($prefix . 'all_invite_code', $pid);
        if (!$have) {
            $info = Db::table('user')->where('invite_code', $pid)->select('id', 'is_vip', 'invite_code')->first();
            if (!$info) {
                throw new \Exception(\Hyperf\Translation\trans('params.forgetUsername'));
            }
            $this->redis->sadd($prefix . 'all_invite_code', $pid);
        } else {
            $info = Db::table('user')->where('invite_code', $pid)->select('id', 'is_vip', 'invite_code')->first();
        }

        if (!$info) {
            throw new \Exception('请核对您的邀请码是否正确哦~');
        }
        $info = (array)$info;
        if (($info['is_vip'] ?? '') !== 'one') {
            throw new \Exception('请核对您的邀请码是否正确哦~');
        }

        return $info;
    }

    private function applyRegisterAwards(?array $inviteInfo, int $registerUserId): void
    {
        if (!$inviteInfo || $registerUserId <= 0) {
            return;
        }

        $arr = $this->redis->hMGet($this->getRedisPrefix() . 'global_config', [
            "register_send_money",
            "register_send_diamond",
            "invite_success_award",
            "invited_success_award"
        ]);

        if (!empty($arr["register_send_money"])) {
            User::money($arr["register_send_money"], $registerUserId, "注册奖励", 1);
        }
        if (!empty($arr["register_send_diamond"])) {
            User::score($arr["register_send_diamond"], $registerUserId, "注册奖励");
        }
        if (!empty($arr["invite_success_award"]) && !empty($inviteInfo['id'])) {
            User::money($arr["invite_success_award"], (int)$inviteInfo['id'], "邀请奖励", 1);
        }
        if (!empty($arr["invited_success_award"]) && !empty($inviteInfo['id'])) {
            User::money($arr["invited_success_award"], $registerUserId, "被邀请奖励", 1);
        }
    }

    private function index()
    {
        try {
            $user = $this->request->input('user', 'Hyperf');
            $method = $this->request->getMethod();

            $this->nsq->publish('users', json_encode(['action' => 'on_line', 'user_id' => 60]));
            $add = ['action' => 'hellow_project', 'user_id' => 69, 'gender' => 1, 'city' => '北京市'];
            $this->nsq->publish('users', json_encode($add));

            return success('', ['user' => $user, 'method' => $method]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return [
            'method'  => $method,
            'message' => "Hello {$user}.",
        ];
    }

    /**
     * 国家列表
     * @return array|string[]
     */
    public function countryList(RequestInterface $request)
    {
        $header = $request->getHeaders();
        $lang = strtolower($header['accept-language'][0] ?? 'zh-cn');

        $info = Db::table('words')
            ->select()
            ->orderBy('weigh', 'desc')
            ->get()
            ->toArray();

        if (empty($info)) {
            $info = Db::table('select_resources')
                ->where('type', 'country')
                ->select(['id', 'code as name', 'en_code as en_name', 'weigh'])
                ->orderBy('weigh', 'desc')
                ->get()
                ->toArray();
        }

        $list = [];
        foreach ($info as $item) {
            $name = trim((string)($item['name'] ?? ''));
            if (strpos($lang, 'en') === 0) {
                $enName = trim((string)($item['en_name'] ?? ''));
                if ($enName !== '') {
                    $name = $enName;
                }
            }
            if ($name === '') {
                continue;
            }
            $item['name'] = $name;
            $list[] = $item;
        }

        return success('', ['list' => $list]);
    }


    public function invite(RenderInterface $render)
    {
        // $prefix = env('redis_prefix');
        $arr      = $this->redis->hmget($this->getRedisPrefix() . 'global_config', ['open_image', 'live_weixin_img']);
        $bj_img   = get_avatar($arr['open_image']);
        $live_img = get_avatar($arr['live_weixin_img']);
        return $render->render('index.invite', ['bj_img' => $bj_img, 'live_weixin_img' => $live_img]);
    }

    private function user()
    {
        $user   = $this->request->input('user', 'Hyperf');
        $method = $this->request->getMethod();
        return [
            'method'  => $method,
            'message' => "Hello {$user}.",
        ];
    }

    private function getRealIp(): string
    {
        $request = ApplicationContext::getContainer()->get(RequestInterface::class);
        return $this->getClientRealIp($request);
    }

    public function register(RequestInterface $req)
    {
        try {
            $password = $req->input('password', '123456');
            $mobile = $req->input('mobile', '');
            $code = $req->input('code', '');
            $wx_openid = $req->input('wx_openid', '');
            $pid = $req->input('pid', '');
            $type = $req->input('type', 0); // 0正常注册；1一键登录注册；2微信注册

            if ((string)$type === '1') {
                return error('一键注册暂未开放，请使用短信验证码注册', (object)[]);
            }

            // 验证邀请码
            $inviteInfo = $this->validateInviteCode($pid);
            if ($inviteInfo && isset($inviteInfo['error'])) {
                return $inviteInfo;
            }

            // 设置邀请奖励处理
            if ($inviteInfo) {
                \Hyperf\Coroutine\defer(function () use ($inviteInfo) {
                    $register_user_id = Context::get("register_user_id");
                    if (!$register_user_id) {
                        echo "注册后处理邀请任务失败: 没有找到register_user_id" . PHP_EOL;
                        return;
                    }

                    $arr = $this->redis->hMGet($this->getRedisPrefix() . 'global_config', [
                        "register_send_money",
                        "register_send_diamond",
                        "invite_success_award",
                        "invited_success_award"
                    ]);

                    if (!empty($arr["register_send_money"])) {
                        User::money($arr["register_send_money"], $register_user_id, "注册奖励", 1);
                    }
                    if (!empty($arr["register_send_diamond"])) {
                        User::score($arr["register_send_diamond"], $register_user_id, "注册奖励");
                    }
                    if (!empty($arr["invite_success_award"])) {
                        User::money($arr["invite_success_award"], $inviteInfo['id'], "邀请奖励", 1);
                    }
                    if (!empty($arr["invited_success_award"]) && (int)$register_user_id > 0) {
                        User::money($arr["invited_success_award"], $register_user_id, "被邀请奖励", 1);
                    }
                });
            }
            // 验证手机号格式
            if (!preg_match('/^1\d{10}$/', $mobile)) {
                return error('电话号格式不正确哦~', (object)[]);
            }

            // 验证密码长度
            if (strlen($password) < 6) {
                return error('密码太短啦~', (object)[]);
            }

            if (!preg_match('/^\d{4}$/', $code)) {
                return error('验证码格式不对哦~', (object)[]);
            }
            $ret = Sms::check($mobile, $code, 'register');
            if (!$ret) {
                return error('验证码不正确哦~', (object)[]);
            }

            // 检查用户是否已存在
            $exists = Db::table('user')->select('id')->where('mobile', $mobile)->first();

            if ($type == 2) { // 微信注册
                if (!$wx_openid) {
                    return error('微信信息有误哦~', (object)[]);
                }

                if (!empty($exists)) {
                    $exists = (array)$exists;
                    if (!empty($exists['wx_openid'])) {
                        return error('手机号已被绑定哦~', (object)[]);
                    }
                    Db::table('user')->where('mobile', $mobile)->update(['wx_openid' => $wx_openid]);
                    $user_id = $exists['id'];
                } else {
                    $user_id = $this->mini_register($mobile, $wx_openid, $password, $pid, null, $mobile);
                }
            } else {
                if (!empty($exists)) {
                    return error('手机号已被注册哦~', (object)[]);
                }
                $user_id = $this->mini_register($mobile, $wx_openid, $password, $pid, null, $mobile);
            }

            if (!$user_id) {
                return error('注册失败', (object)[]);
            }

            // 清除验证码
            Sms::flush($mobile, 'register');

            // 处理用户登录
            $user = User::query()->where('id', $user_id)->select(self::LoginFiled)->first();
            $loginResult = $this->processUserLogin($user);

            Context::set("register_user_id", $user_id);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }

    /**
     * 邮箱注册账号
     * @param RequestInterface $req
     * @return array|string[]
     */
    public function emsregister(RequestInterface $req)
    {
        try {
            $password = $req->input('password', '123456');
            $email = trim((string)$req->input('email', ''));
            $code = trim((string)$req->input('code', ''));
            $pid = $req->input('pid', '');
            $type = $req->input('type', 0); // 0正常注册；1一键登录注册；2微信注册
            $wx_openid = $req->input('wx_openid', '');
            $username = $req->input('username', '');

            // 验证用户名
            if (!$username) {
                return error(\Hyperf\Translation\trans('params.usernameError'), (object)[]);
            }

            // 验证邀请码
            $inviteInfo = $this->validateInviteCode($pid);
            if ($inviteInfo && isset($inviteInfo['error'])) {
                return $inviteInfo;
            }

            if ($email !== '') {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return error(\Hyperf\Translation\trans('params.emailError'), (object)[]);
                }
                $emailExists = Db::table('user')->where('email', $email)->value('id');
                if ($emailExists) {
                    return error('该邮箱已被注册', (object)[]);
                }
                if (!preg_match('/^\d{4}$/', $code) || !Ems::check($email, $code, 'register')) {
                    return error(\Hyperf\Translation\trans('params.captchaError'), (object)[]);
                }
            }

            // 验证密码长度
            if (strlen($password) < 6) {
                return error(\Hyperf\Translation\trans('params.passwordShort'), (object)[]);
            }

            // 检查用户是否已存在
            $exists = Db::table('user')
                ->select(['id', 'wx_openid', 'email', 'username'])
                ->where('username', $username)
                ->first();

            if (!empty($exists)) {
                return error(\Hyperf\Translation\trans('params.userHave'), (object)[]);
            }

            if ($type == 2 && !$wx_openid) {
                return error('微信信息有误哦~', (object)[]);
            }

            $loginResult = $this->createPendingRegister([
                'username' => $username,
                'password' => $password,
                'email' => $email,
                'pid' => $pid,
                'wx_openid' => $wx_openid,
                'type' => $type,
                'invite_info' => $inviteInfo,
            ]);
            if ($email !== '') {
                Ems::flush($email, 'register');
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $loginResult);
    }


    /**
     * 获取客服邮箱
     * @return array|string[]
     */
    public function getEmail()
    {
        $email = $this->redis->hGet($this->getRedisPrefix() . 'global_config', 'kefu_email');
        return success('', ['email' => $email]);
    }


    /**
     * 邮箱登录
     * @param RequestInterface $req
     * @return array|string[]
     */
    public function emslogin(RequestInterface $req)
    {
        try {
            $password = $req->input('password', '');
            $account = $req->input('account', '');
            $wx_openid = $req->input('wx_openid', '');
            $type = $req->input('type', '');

            // 验证密码
            if ($password === '') {
                return error(\Hyperf\Translation\trans('params.passwordShort'), (object)[]);
            }

            // 查询用户
            $query = User::query()
                ->where(function ($q) use ($account) {
                    $q->where('id', $account)
                        ->orWhere('email', $account)
                        ->orWhere('username', $account);
                });

            if ($type !== '' && $type === 'web') {
                $query->where('is_ls', '1');
            }

            $user = $query->select(self::LoginFiled)->first();

            if (!$user) {
                if ($type !== '' && $type === 'web') {
                    return error('权限不足', (object)[]);
                }
                return error(\Hyperf\Translation\trans('params.noRegister'), (object)[]);
            }

            // 验证密码
            if ($user->password !== getEncryptPassword($password, $user->salt)) {
                return error(\Hyperf\Translation\trans('params.accountError'), (object)[]);
            }

            // 更新微信openid
            if ($user->status !== 'normal' && !$this->releaseFaceAuthIfDisabled($user)) {
                if ((string)$user->video_auth === '3') {
                    $loginResult = $this->processUserLogin($user, $wx_openid);
                    return error($user->video_failure ?: '真人认证审核未通过，请重新提交认证视频', $loginResult, 4003);
                }
                if ((string)$user->video_auth === '2') {
                    return error('真人认证审核中，请耐心等待', (object)[], 4002);
                }
                return error(\Hyperf\Translation\trans('params.accountAudit'), (object)[], 4002);
            }

            if ($wx_openid !== '') {
                $user->wx_openid = $wx_openid;
                $user->save();
            }

            // 处理注销状态
            if ($user->have_exit == 2) {
                $user->exit_time = null;
                $user->have_exit = 0;
                $user->save();
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user, $wx_openid);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }

    //密码登录
    public function login(RequestInterface $req)
    {
        try {
            $password = $req->input('password', '');
            $account = $req->input('account', '');
            $wx_openid = $req->input('wx_openid', '');
            $type = $req->input('type', '');

            // 验证手机号格式
            if (!preg_match('/^1\d{10}$/', $account)) {
                return error('电话号格式不正确', (object)[]);
            }

            // 验证密码
            if ($password === '') {
                return error('密码过短', (object)[]);
            }

            // 查询用户
            if ($type !== '' && $type === 'web') {
                $user = User::query()
                    ->where('mobile', $account)
                    ->where('is_ls', '1')
                    ->select(self::LoginFiled)
                    ->first();
                if (!$user) {
                    return error('权限不足', (object)[]);
                }
            } else {
                $user = User::query()
                    ->where('mobile', $account)
                    ->select(self::LoginFiled)
                    ->first();
            }

            if (!$user) {
                return error('您还未注册账户哦~', (object)[]);
            }

            if ($user->status !== 'normal') {
                return error('该账号已封禁', (object)[]);
            }

            // 验证密码
            if ($user->password !== getEncryptPassword($password, $user->salt)) {
                return error('账号或密码错误', (object)[]);
            }

            // 更新微信openid
            if ($wx_openid !== '') {
                $user->wx_openid = $wx_openid;
                $user->save();
            }

            // 处理注销状态
            if ($user->have_exit == 2) {
                $user->exit_time = null;
                $user->have_exit = 0;
                $user->save();
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user, $wx_openid);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }




    //短信验证码登录
    public function mobilelogin(RequestInterface $req)
    {
        try {
            $mobile = $req->input('mobile', '');
            $captcha = $req->input('captcha', '');
            $wx_openid = $req->input('wx_openid', '');

            // 验证手机号格式
            if (!preg_match('/^1\d{10}$/', $mobile)) {
                return error('电话号格式不正确', (object)[]);
            }

            // 验证验证码格式
            if (!preg_match('/^\d{4}$/', $captcha)) {
                return error('验证码格式错误', (object)[]);
            }

            // 验证验证码
            if (!Sms::check($mobile, $captcha, 'mobilelogin')) {
                return error('验证码不正确哦~', (object)[]);
            }

            // 查询用户
            $user = User::query()->where('mobile', $mobile)->select(self::LoginFiled)->first();

            if (!$user) {
                return error('您还未注册账户哦~', (object)[]);
            }

            // 检查用户状态
            if ($user->status !== 'normal') {
                return error('该账号已封禁', (object)[]);
            }

            // 更新微信openid
            if ($wx_openid !== '') {
                $user->wx_openid = $wx_openid;
                $user->save();
            }

            // 处理注销状态
            if ($user->have_exit == 2) {
                $user->exit_time = null;
                $user->have_exit = 0;
                $user->save();
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user, $wx_openid);

            // 清除验证码
            Sms::flush($mobile, 'mobilelogin');
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }

    //注册实体
    private function mini_register($username = '', $wx_openid = '', $password = '', $pid = '', $email = null, $mobile = '')
    {
        if ($password == '') {
            $password = '123456';
        }
        $nickname    = $username; //substr_replace($username, '****', 3, 4);
        $time        = time();
        $salt        = alnum();
        $ip          = $this->getRealIp();
        $newpassword = getEncryptPassword($password, $salt);
        $prefix      = $this->getRedisPrefix();
        $arr         = $this->redis->hmget($prefix . 'global_config', ['unlock_chatup_pub', 'txy_max_times', 'send_vip_leng', 'default_avatar']);
        do {
            $invite_code = rand_invite_code(6);
            $have        = $this->redis->sismember($prefix . 'all_invite_code', $invite_code);
        } while ($have);
        $data = [
            'id'            => User::getUserId(),
            'username'      => $username,
            /*'password'      => $password,*/
            'email'         => $email,
            'mobile'        => $mobile,
            'level'         => 1,
            'score'         => 0,
            'avatar'        => $arr['default_avatar'],
            'nickname'      => $nickname,
            'salt'          => $salt,
            'password'      => $newpassword,
            'jointime'      => $time,
            'joinip'        => $ip,
            'logintime'     => $time,
            'loginip'       => $ip,
            'prevtime'      => $time,
            'status'        => 'normal',
            'createtime'    => $time,
            'updatetime'    => $time,
            'unlock_chat'   => 0,
            'unlock_weixin' => 0,
            'unlock_chatup' => $arr['unlock_chatup_pub'],
            'txy_times'     => $arr['txy_max_times'],
            'brand_new'     => '1',
            'invite_code'   => $invite_code,
        ];
        if ($arr['send_vip_leng'] > 0) {
            $data['is_vip']        = 'one';
            $data['vip_type']      = 1;
            $config_arr            = $this->redis->hmget($prefix . 'global_config', ['unlock_chat_num', 'unlock_weixin_num', 'unlock_chatup_vip']);
            $data['unlock_chat']   = $config_arr['unlock_chat_num'];
            $data['unlock_weixin'] = $config_arr['unlock_weixin_num'];
            $data['unlock_chatup'] = $config_arr['unlock_chatup_vip'];
            if ($arr['send_vip_leng'] > 1) {
                $data['vip_end_time'] = strtotime("+{$arr['send_vip_leng']} hours");
            } elseif ($arr['send_vip_leng'] == 1) {
                $data['vip_end_time'] = strtotime("+1 hour");
            }
        }
        if ($wx_openid != '') {
            $data['wx_openid'] = $wx_openid;
        }
        if ($pid != '') {
            $if = User::query()->where('invite_code', $pid)->value('id');
            if ($if) {
                $data['p_user'] = $if;
            }
        }
        Db::table('user')->insert($data);
        $user_id = $data['id'];
        Db::table('user_base')->insert(['user_id' => $user_id]);
        if ($user_id) {
            $this->redis->sadd($prefix . 'all_invite_code', $invite_code);
        }
        return $user_id;
    }


    //第三方登录
    public function other_login(RequestInterface $req)
    {
        try {
            $type = $req->input('type', '');
            $open_id = $req->input('open_id', '');

            if ($type !== 'wechat' && $type !== 'yjdl') {
                return error('登陆类型不允许', (object)[]);
            }

            if ($type === 'wechat') {
                return error('微信登录暂未开放', (object)[]);
            } else {
                // 一键登录获取手机号
                $client = $this->clientFactory->create();
                $url = env('uri') . 'api/index/getAliMobile?access_token=' . $open_id;
                $response = $client->get($url);
                $info = json_decode($response->getBody()->getContents(), true);

                if ($info['code'] !== '1') {
                    return error('获取失败', (object)[]);
                }

                $mobile = $info['data'];
                $user = User::query()->where('mobile', $mobile)->select(self::LoginFiled)->first();

                if (!$user) {
                    return error('未注册', (object)['mobile' => $mobile], '10012');
                }
            }

            // 检查用户状态
            if ($user->status !== 'normal') {
                return error('该账号已封禁', (object)[]);
            }

            // 处理注销状态
            if ($user->have_exit == 2) {
                $user->exit_time = null;
                $user->have_exit = 0;
                $user->save();
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }


    /**
     * 退出登录
     * @ApiMethod (POST)
     */
    public function logout(RequestInterface $request)
    {
        try {
            $token = $request->input('token', '');
            $user_id = $this->validateUser($token);

            $user = User::query()->where('id', $user_id)->select(self::LoginFiled)->first();
            $user->on_line = 2;
            $user->save();

            $this->uniPushService->disableUserDevices($user_id);
            Token::clear($user_id);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), '');
    }

    //注销信息
    public function forever_exit(RequestInterface $request)
    {
        try {
            $token = $request->input('token', '');
            $user_id = $this->validateUser($token);

            $wait_forever_del = $this->redis->hget($this->getRedisPrefix() . 'global_config', 'wait_forever_del');
            Db::table('user')->where('id', $user_id)->update([
                'exit_time' => strtotime("+ {$wait_forever_del} days"),
                'have_exit' => 2
            ]);

            $this->uniPushService->disableUserDevices($user_id);
            Token::clear($user_id);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), '');
    }

    /**
     * 修改会员个人信息
     *
     * @ApiMethod (POST)
     * @param string $avatar 头像地址
     * @param string $username 用户名
     * @param string $nickname 昵称
     * @param string $bio 个人简介
     */
    public function profile(RequestInterface $request)
    {
        try {
            $token = $request->input('token', '');
            $pendingRegister = $this->getPendingRegister($token);
            $isPendingRegister = $pendingRegister !== null;
            $user_id = $isPendingRegister ? 0 : $this->validateUser($token);

            // 获取所有输入参数
            $inputs = [
                'need_edit' => $request->input('need_edit', ''),
                'play_city' => $request->input('play_city', ''),
                'nickname' => $request->input('nickname', ''),
                'bio' => $request->input('bio', ''),
                'avatar' => $request->input('avatar', ''),
                'gender' => $request->input('gender', ''),
                'birthday' => $request->input('birthday', ''),
                'wx_id' => $request->input('wx_id', ''),
                'height' => $request->input('height', ''),
                'weight' => $request->input('weight', ''),
                'point_city' => $request->input('point_city', ''),
                'lng' => $request->input('lng', ''),
                'lat' => $request->input('lat', ''),
                'master_city' => $request->input('master_city', ''),
                'characters' => $request->input('characters', ''),
                'relation' => $request->input('relation', ''),
                'occupation' => $request->input('occupation', ''),
                'label' => $request->input('label', ''),
                'true_name' => $request->input('true_name', ''),
                'true_code' => $request->input('true_code', ''),
                'wechat_name' => $request->input('wechat_name', ''),
                'wechat' => $request->input('wechat', ''),
                'alipay_name' => $request->input('alipay_name', ''),
                'alipay' => $request->input('alipay', ''),
                'nearby_hide' => $request->input('nearby_hide', ''),
                'distance_hide' => $request->input('distance_hide', ''),
                'auth_file' => $request->input('auth_video', ''),
                'country' => $request->input('country', ''),
                'weights' => $request->input('weights', ''),
                'revenue' => $request->input('revenue', ''),
                'language' => $request->input('language', ''),
                'time' => $request->input('time', ''),
                'auth_image' => $request->input('auth_image', ''),
                'car_budget' => $request->input('car_budget', ''),
                'meet_budget' => $request->input('meet_budget', '')
            ];

            $user = [];
            $avatarList = $this->normalizeAvatarList($inputs['avatar']);
            $registerPhotoMinCount = $this->getRegisterPhotoMinCount();
            $currentUser = $isPendingRegister ? null : Db::table('user')->where('id', $user_id)->select(['need_edit'])->first();
            $isCompletingProfile = (string)$inputs['need_edit'] === '1'
                && ($isPendingRegister || $currentUser === null || (string)($currentUser['need_edit'] ?? '0') === '0');

            if ($isCompletingProfile && count($avatarList) < $registerPhotoMinCount) {
                return error('请至少上传' . $registerPhotoMinCount . '张照片', (object)[]);
            }

            $inputs['avatar'] = empty($avatarList) ? '' : $avatarList[0];

            // 处理基本字段
            $basicFields = [
                'car_budget',
                'meet_budget',
                'weights',
                'revenue',
                'language',
                'time',
                'auth_image',
                'nickname',
                'bio',
                'country',
                'avatar',
                'birthday',
                'wx_id',
                'height',
                'weight',
                'master_city',
                'play_city',
                'point_city',
                'lng',
                'lat',
                'true_name',
                'true_code',
                'wechat_name',
                'wechat',
                'alipay_name'
            ];

            foreach ($basicFields as $field) {
                if ($inputs[$field] !== '') {
                    $user[$field] = $inputs[$field];
                }
            }

            // 处理性别字段
            if ($inputs['gender'] !== '' && in_array($inputs['gender'], ['1', '2'])) {
                $user['gender'] = $inputs['gender'];
            }

            // 处理认证相关字段
            $gender = (string)($inputs['gender'] !== '' ? $inputs['gender'] : ($user['gender'] ?? ''));

            if (in_array($gender, ['1', '2'], true)) {
                if ($this->isFaceAuthEnabledForGender($gender)) {
                    if ($inputs['auth_file'] === '') {
                        return error('请先上传真人认证视频', (object)[]);
                    }
                    $user['status'] = 'hidden';
                    $user['is_auth'] = '0';
                    $user['img_auth'] = '1';
                    $user['video_auth'] = '2';
                    $user['auth_file'] = $inputs['auth_file'];
                    $user['video_failure'] = '';
                } else {
                    $user['status'] = 'normal';
                    $user['is_auth'] = '1';
                    $user['img_auth'] = $gender === '2' ? '1' : '0';
                    $user['video_auth'] = '1';
                    $user['video_failure'] = '';
                    if ($inputs['auth_file'] !== '') {
                        $user['auth_file'] = $inputs['auth_file'];
                    }
                }
            } elseif ($inputs['auth_file'] !== '') {
                $user['status'] = 'hidden';
                $user['is_auth'] = '0';
                $user['img_auth'] = '1';
                $user['video_auth'] = '2';
                $user['auth_file'] = $inputs['auth_file'];
                $user['video_failure'] = '';
            }


            // 处理选择类字段验证
            $selectFields = ['characters', 'relation', 'occupation', 'label'];
            $hasSelectFields = false;
            foreach ($selectFields as $field) {
                if ($inputs[$field] !== '') {
                    $hasSelectFields = true;
                    break;
                }
            }

            if ($hasSelectFields) {
                $all_keys = $this->redis->hkeys($this->getRedisPrefix() . 'global_select_code');
                foreach ($selectFields as $field) {
                    if ($inputs[$field] !== '') {
                        $diff_ar = array_diff(explode(',', $inputs[$field]), $all_keys);
                        if (!empty($diff_ar)) {
                            $errorMap = [
                                'characters' => 'params.likeError',
                                'relation' => 'params.relationError',
                                'occupation' => 'params.occupationError',
                                'label' => 'params.labelError'
                            ];
                            return error(\Hyperf\Translation\trans($errorMap[$field]));
                        }
                        $user[$field] = $inputs[$field];
                    }
                }
            }

            // 处理隐私设置
            if (in_array($inputs['nearby_hide'], ['0', '1'])) {
                $user['nearby_hide'] = $inputs['nearby_hide'];
            }
            if (in_array($inputs['distance_hide'], ['0', '1'])) {
                $user['distance_hide'] = $inputs['distance_hide'];
            }

            // 处理编辑状态
            if (in_array($inputs['need_edit'], ['0', '1', '2'])) {
                $user['need_edit'] = $inputs['need_edit'];
            }

            // 处理支付宝账号验证
            if ($inputs['alipay'] !== '') {
                if (
                    !preg_match('/^[a-zA-Z]{1}[-_a-zA-Z0-9]{5,19}+$/', $inputs['alipay']) &&
                    !preg_match('/^1\d{10}$/', $inputs['alipay'])
                ) {
                    return error(\Hyperf\Translation\trans('params.aliAccountError'), '');
                }
                $user['alipay'] = $inputs['alipay'];
            }

            // 检查是否有更新数据
            if (empty($user)) {
                return error(\Hyperf\Translation\trans('params.updateEmpty'));
            }

            if ($isPendingRegister) {
                Db::transaction(function () use (&$user_id, $pendingRegister, $user, $avatarList) {
                    $username = (string)($pendingRegister['username'] ?? '');
                    if ($username === '') {
                        throw new \Exception(\Hyperf\Translation\trans('params.usernameError'));
                    }
                    $exists = Db::table('user')->where('username', $username)->value('id');
                    if ($exists) {
                        throw new \Exception(\Hyperf\Translation\trans('params.userHave'));
                    }

                    $pendingEmail = trim((string)($pendingRegister['email'] ?? ''));
                    $user_id = $this->mini_register(
                        $username,
                        (string)($pendingRegister['wx_openid'] ?? ''),
                        (string)($pendingRegister['password'] ?? ''),
                        (string)($pendingRegister['pid'] ?? ''),
                        $pendingEmail !== '' ? $pendingEmail : null,
                        ''
                    );
                    if (!$user_id) {
                        throw new \Exception(\Hyperf\Translation\trans('param.registerError'));
                    }

                    Db::table('user')->where('id', $user_id)->update($user);
                    $this->syncRegistrationPhotos((int)$user_id, $avatarList);
                });

                $officialUser = User::query()->where('id', $user_id)->select(self::LoginFiled)->first();
                if (!$officialUser) {
                    return error(\Hyperf\Translation\trans('param.registerError'), (object)[]);
                }

                Context::set("register_user_id", $user_id);
                $this->clearPendingRegister($token);
                try {
                    $this->applyRegisterAwards($pendingRegister['invite_info'] ?? null, (int)$user_id);
                } catch (\Throwable $e) {
                }

                if (isset($user['status']) && $user['status'] == 'hidden') {
                    return success('真人认证已提交，请等待审核', '', '4003');
                }

                $loginResult = $this->processUserLogin($officialUser);
                return success(\Hyperf\Translation\trans('params.success'), $loginResult);
            }

            // 更新用户数据
            Db::transaction(function () use ($user_id, $user, $isCompletingProfile, $avatarList) {
                Db::table('user')->where('id', $user_id)->update($user);
                if ($isCompletingProfile) {
                    $this->syncRegistrationPhotos((int)$user_id, $avatarList);
                }
            });
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
        if (isset($user['status']) && $user['status'] == 'hidden') {
            return success('真人认证已提交，请等待审核', '', '4003');
        }
        return success();
    }


    /**
     * 验证当前用户手机号
     * User: camel
     * Date: 2023/9/16
     * Time: 15:46
     * @param RequestInterface $request
     * @return array|string[]
     */
    public function check_old_mobile(RequestInterface $request)
    {
        try {
            $token = $request->input('token', '');
            $this->validateUser($token);

            $mobile = $request->input('mobile', '');
            $captcha = $request->input('captcha', '');

            // 验证手机号格式
            if (!preg_match('/^1\d{10}$/', $mobile)) {
                return error('电话号格式不正确', (object)[]);
            }

            // 验证验证码格式
            if (!preg_match('/^\d{4}$/', $captcha)) {
                return error('验证码格式错误', (object)[]);
            }

            // 验证验证码
            if (!Sms::check($mobile, $captcha, 'check')) {
                return error('验证码错误');
            }

            // 清除验证码
            Sms::flush($mobile, 'check');
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('验证成功', (object)[]);
    }

    /**
     * 修改手机号
     *
     * @ApiMethod (POST)
     * @param string $mobile 手机号
     * @param string $captcha 验证码
     */
    public function changemobile(RequestInterface $req)
    {
        $token      = $req->input('token', '');
        $token_user = Token::get($token);
        if ($token_user === false) {
            return error('未登录', null, '10001');
        }
        $user_id = $token_user['user_id'];

        $user = User::query()->where('id', $user_id)->first();

        $mobile  = $req->input('mobile', '');
        $captcha = $req->input('captcha', '');
        if (!$mobile || !$captcha) {
            return error('缺少参数');
        }
        if (!preg_match('/^1\d{10}$/', $mobile)) {
            return error('手机号格式错误');
        }
        if (!preg_match('/^\d{4}$/', $captcha)) {
            return error('验证码格式错误', (object)[]);
        }
        if (User::query()->where('mobile', $mobile)->where('id', '<>', $user_id)->first()) {
            return error('该手机号已注册', '');
        }
        $result = Sms::check($mobile, $captcha, 'changemobile');
        if (!$result) {
            return error('验证码错误');
        }
        $verification = $user->verification;
        //$verification->mobile = 1;
        $user->verification = $verification;
        $user->mobile       = $mobile;
        $user->save();

        Sms::flush($mobile, 'changemobile');
        return success('绑定成功');
    }

    /**
     * 重置密码
     *
     * @ApiMethod (POST)
     * @param string $mobile 手机号
     * @param string $newpassword 新密码
     * @param string $captcha 验证码
     */
    public function resetpwd(RequestInterface $req)
    {
        try {
            $mobile = $req->input('mobile');
            $newpassword = $req->input('newpassword', '');
            $captcha = $req->input('captcha', '');

            // 验证必填参数
            if (!$newpassword || !$captcha) {
                return error(\Hyperf\Translation\trans('params.codeMissing'));
            }

            // 验证密码长度
            if (strlen($newpassword) < 6) {
                return error(\Hyperf\Translation\trans('params.passwordShort'));
            }

            // 验证手机号格式
            if (!preg_match("/^1\d{10}$/", $mobile)) {
                return error(\Hyperf\Translation\trans('params.userHave'));
            }

            // 查询用户
            $user = User::query()->where('mobile', $mobile)->select(self::LoginFiled)->first();
            if (!$user) {
                return error(\Hyperf\Translation\trans('params.userEmpty'));
            }

            // 验证验证码
            if (!Sms::check($mobile, $captcha, 'resetpwd')) {
                return error(\Hyperf\Translation\trans('params.captchaError'));
            }

            // 清除验证码
            Sms::flush($mobile, 'resetpwd');

            // 更新密码
            $salt = alnum();
            $user->loginfailure = 0;
            $user->password = getEncryptPassword($newpassword, $salt);
            $user->salt = $salt;

            if (!$user->save()) {
                return error(\Hyperf\Translation\trans('params.updateError'));
            }
            Token::clear((int)$user->id);

            // 检查用户状态
            if ($user->status !== 'normal') {
                return error(\Hyperf\Translation\trans('params.accountBanned'));
            }

            // 处理用户登录
            $loginResult = $this->processUserLogin($user);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $loginResult);
    }

    //获取配置资源
    public function get_global_config(RequestInterface $request)
    {
        try {
            $headers = $request->getHeaders();
            $lang = $headers['accept-language'][0] ?? 'zh-cn';

            $configKeys = [
                'unlock_chat_money',
                'unlock_weixin_money',
                'unlock_chat_num',
                'unlock_weixin_num',
                'unlock_chatup_pub',
                'unlock_chatup_girl',
                'unlock_chatup_vip',
                'fire_leng',
                'vip_fire_leng',
                'y_parent_rate',
                'x_parent_money',
                'ios_version',
                'ios_download_url',
                'and_version',
                'and_download_url',
                'cmt_blurred_vision',
                'set_customer_service',
                'settle_in_url',
                'need_invite_code',
                'female_face_auth_enabled',
                'male_face_auth_enabled',
                'chat_announ',
                'customer_service_url',
                'ios_is_process',
                'chat_announ_en',
                'chat_announ_ko',
                'chat_announ_ja',
                'chat_announ_hk',
                'chat_announ_fr',
                'chat_announ_de',
                'im_realtime_provider',
                'im_realtime_provider_state',
                'im_realtime_provider_epoch',
                'im_realtime_provider_changed_at',
                'goeasy_client_appkey',
                'goeasy_client_host',
                'goeasy_identity_mode',
                'crypto_pay_enabled',
                'crypto_pay_type',
                'crypto_pay_title',
                'crypto_pay_link',
                'crypto_pay_qrcode',
                'crypto_pay_remark',
            ];

            $list = $this->redis->hmget($this->getRedisPrefix() . 'global_config', $configKeys);

            // 处理多语言公告
            if (!isset($list['female_face_auth_enabled']) || $list['female_face_auth_enabled'] === false || $list['female_face_auth_enabled'] === '') {
                $list['female_face_auth_enabled'] = '1';
            }
            if (!isset($list['male_face_auth_enabled']) || $list['male_face_auth_enabled'] === false || $list['male_face_auth_enabled'] === '') {
                $list['male_face_auth_enabled'] = '0';
            }
            if (!isset($list['im_realtime_provider']) || !in_array($list['im_realtime_provider'], ['self', 'hybrid', 'goeasy'], true)) {
                $list['im_realtime_provider'] = 'goeasy';
            }
            if (!isset($list['im_realtime_provider_state']) || !in_array($list['im_realtime_provider_state'], ['active', 'preparing', 'rollback'], true)) {
                $list['im_realtime_provider_state'] = 'active';
            }
            $list['im_realtime_provider_epoch'] = max(1, (int)($list['im_realtime_provider_epoch'] ?? 1));
            $list['im_realtime_provider_changed_at'] = max(0, (int)($list['im_realtime_provider_changed_at'] ?? 0));
            if (empty($list['goeasy_client_appkey'])) {
                $list['goeasy_client_appkey'] = $this->getConfigValue('goeasy_client_appkey', '');
            }
            if (empty($list['goeasy_client_host'])) {
                $list['goeasy_client_host'] = $this->getConfigValue('goeasy_client_host', 'singapore.goeasy.io');
            }
			$identityMode = strtolower(trim($this->getConfigValue('goeasy_identity_mode', 'account')));
			if (!in_array($identityMode, ['account', 'device'], true)) {
				$identityMode = 'account';
			}
			$list['goeasy_identity_mode'] = $identityMode;

            $currentUserId = $this->requestUserId($request);
			$installationId = trim((string)$request->input('installation_id', ''));
			$installationValid = preg_match('/^[A-Za-z0-9_-]{16,80}$/', $installationId) === 1;
            $providerUsesGoEasy = in_array($list['im_realtime_provider'], ['hybrid', 'goeasy'], true);
			$identityRequestValid = $identityMode !== 'device' || $installationValid;
            $goEasyOtp = $providerUsesGoEasy && $currentUserId > 0 && $identityRequestValid
                ? $this->goEasyImService->createOtp()
                : '';
            $goEasyReady = $list['goeasy_client_appkey'] !== ''
                && $this->goEasyImService->isConfigured()
                && $goEasyOtp !== '';
            $list['goeasy_ready'] = $goEasyReady ? 1 : 0;
            $list['goeasy_user_id'] = $goEasyReady && $currentUserId > 0 && $identityRequestValid
				? $this->goEasyImService->realtimeUserId(
					$currentUserId,
					$identityMode === 'device' ? $installationId : ''
				)
                : '';
			$list['goeasy_ready'] = $goEasyReady && $identityRequestValid ? 1 : 0;
			$list['goeasy_otp'] = $goEasyReady && $identityRequestValid ? $goEasyOtp : '';

            if ($lang !== 'zh-cn') {
                $langStr = choose_lang($lang);
                $list['chat_announ'] = $list['chat_announ_' . $langStr];
            }
            $list['crypto_pay'] = $this->buildCryptoPayPayload($list);
            array_walk_recursive($list, function (&$value) {
                if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                    $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8,GBK,GB2312,BIG5');
                }
            });
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $list);
    }

    public function female_face_auth_config()
    {
        return success('', [
            'female_face_auth_enabled' => $this->getFemaleFaceAuthValue(),
            'male_face_auth_enabled' => $this->getMaleFaceAuthValue(),
            'register_photo_min_count' => $this->getRegisterPhotoMinCount()
        ]);
    }

    public function get_down_url()
    {
        $list = $this->redis->hmget($this->getRedisPrefix() . 'global_config', [
            'ios_download_url',
            'and_download_url',
            'settle_in_url'
        ]);
        return success('', $list);
    }

    //获取下拉资源
    public function get_select(RequestInterface $req)
    {
        $header = $req->getHeaders();
        $lang = strtolower($header['accept-language'][0] ?? 'zh-cn');
        $rows = [];
        $occupation = $this->redis->hgetall($this->getRedisPrefix() . 'global_select_resources_all');

        if (!empty($occupation)) {
            foreach ($occupation as $item) {
                $row = json_decode($item, true);
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        } else {
            $rows = Db::table('select_resources')
                ->select()
                ->orderBy('weigh', 'desc')
                ->get()
                ->toArray();
        }

        $list = [];
        $langKey = choose_lang($lang) . '_code';
        foreach ($rows as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['code'] = trim((string)($item['code'] ?? ''));
            if ($lang != 'zh-cn') {
                $translated = trim((string)($item[$langKey] ?? ''));
                if ($translated !== '') {
                    $item['code'] = $translated;
                }
            }
            if (empty($item['type']) || $item['code'] === '') {
                continue;
            }
            $list[$item['type']][] = $item;
        }

        foreach ($list as &$item) {
            $sortArr = array_column($item, 'weigh');
            array_multisort($sortArr, SORT_DESC, $item);
        }

        return success('', $list);
    }

    //获取相册付费配置
    public function photo_money_list()
    {
        $str = $this->redis->hget($this->getRedisPrefix() . 'global_config', 'photo_money');
        $list = array_values(json_decode($str, true));
        return success('', $list);
    }

    //获取音视频配置
    public function video_money_config()
    {
        $arr = $this->redis->hmget($this->getRedisPrefix() . 'global_config', ['audio_money', 'video_money']);
        return success('', $arr);
    }

    //获取举报类型配置
    public function report_type_list(RequestInterface $request)
    {
        $header = $request->getHeaders();
        $lang = $header['accept-language'][0] ?? 'zh-cn';

        switch ($lang) {
            case 'zh-hk':
                $configKey = 'report_type_hk';
                break;
            case 'en':
                $configKey = 'report_type_en';
                break;
            case 'ja':
                $configKey = 'report_type_ja';
                break;
            case 'ko':
                $configKey = 'report_type_ko';
                break;
            default:
                $configKey = 'report_type';
                break;
        }

        $strs = $this->redis->hget($this->getRedisPrefix() . 'global_config', $configKey);
        $list = [];
        if ($strs) {
            $array = json_decode($strs, true);
            if (is_array($array)) {
                $list = array_values($array);
            }
        }
        return success('', $list);
    }

    //获取客服联系方式
    public function get_customer_service()
    {
        $str = $this->redis->hget($this->getRedisPrefix() . 'global_config', 'customer_service');
        return success('', $str);
    }

    //获取邀请文案
    public function get_invite_word(RequestInterface $request)
    {
        $heards = $request->getHeaders();
        $lang   = $heards['accept-language'][0] ?? 'zh-cn';
        switch ($lang) {
            case 'zh-hk':
                $str = 'invite_word_hk';
                break;
            case 'en':
                $str = 'invite_word_en';
                break;
            case 'ja':
                $str = 'invite_word_ja';
                break;
            case 'ko':
                $str = 'invite_word_ko';
                break;
            default:
                $str = 'invite_word';
                break;
        }
        $strs = $this->redis->hget(env('redis_prefix') . 'global_config', $str);
        return success('', $strs);
    }

    //获取邀请背景图
    public function get_invite_image(RequestInterface $req)
    {
        $user_id = $req->input('user_id', '');
        $str     = $this->redis->hget(env('redis_prefix') . 'global_config', 'invite_images');
        $arr     = explode(',', $str);
        foreach ($arr as &$v) {
            $v = get_avatar($v);
        }
        $invite_code = Db::table('user')->where('id', $user_id)->value('invite_code');
        $url         = env('url') . 'index/invite?pid=' . $invite_code;
        return success('', ['invite_url' => $url, 'img_arr' => $arr]);
    }

    //获取邀请链接
    public function get_invite_url(RequestInterface $req)
    {
        try {
            $token = $req->input('token', '');
            $user_id = $this->validateUser($token);

            $invite_code = Db::table('user')->where('id', $user_id)->value('invite_code');
            $url = env('url') . 'index/invite?pid=' . $invite_code;
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['invite_url' => $url]);
    }

    //获取轮播
    public function banner_list()
    {
        $list = Banner::query()
            ->where('on_switch', 1)
            ->orderBy('weigh', 'desc')
            ->select('id as banner_id', 'title', 'content', 'image', 'url')
            ->get()
            ->toArray();

        foreach ($list as &$item) {
            $item['image'] = get_avatar($item['image']);
        }

        return success('', $list);
    }

    //轮播图跳转内容
    public function banner_article(RequestInterface $req, RenderInterface $render)
    {
        $id   = $req->input('id', '');
        $info = Db::table('banner')->where('id', $id)->select('content', 'title', 'url')->first();
        $arr  = $this->redis->hmget(env('redis_prefix') . 'global_config', ['seo_keywords', 'seo_description']);
        $data = [
            'title'           => $info['title'],
            'content'         => $info['content'],
            'seo_keywords'    => $arr['seo_keywords'],
            'seo_description' => $arr['seo_description']
        ];
        return $render->render('index.banner_article', $data);
    }


    //文章协议
    public function article_info(RequestInterface $req, RenderInterface $render)
    {
        $id = $req->input('id', '');
        if (!is_num($id)) {
            return error('文章参数错误');
        }

        $languageHeader = strtolower((string)$req->header('Accept-Language', 'zh-cn'));
        $lang = trim(explode(';', explode(',', $languageHeader)[0])[0]);
        if (in_array($lang, ['zh-hk', 'zh-tw'], true) || strpos($lang, 'zh-hant') === 0) {
            $lang = 'zh-hk';
        } elseif (strpos($lang, '-') !== false) {
            $lang = explode('-', $lang)[0];
        }

        $info = Db::table('article')->where('id', $id)->first();
        if ($info === null) {
            return error('文章不存在');
        }

        $arr  = $this->redis->hmget(env('redis_prefix') . 'global_config', ['seo_keywords', 'seo_description']);
        if (in_array($lang, ['en', 'ja', 'ko', 'de', 'fr'], true)) {
            $info['title']   = $info[$lang . '_title'];
            $info['content'] = $info[$lang . '_content'];
        } elseif ($lang === 'zh-hk') {
            $info['title']   = $info['hk_title'];
            $info['content'] = $info['hk_content'];
        }
        $data = [
            'title'           => $info['title'],
            'content'         => $info['content'],
            'seo_keywords'    => $arr['seo_keywords'],
            'seo_description' => $arr['seo_description']
        ];
        //        return $render->render('index.article', $data);
        return success('ok', $data);
    }


    //文章协议IOS
    public function article_info_ios(RequestInterface $req)
    {
        $id   = $req->input('id', '');
        $info = Db::table('article')->where('id', $id)->first();
        if (!$info) {
            $info = [];
        }
        return success('', $info);
    }

    //获取真实ip #有时候根据代理环境，上面的函数获取不到就用这个
    function reaip()
    {
        $headers = $this->request->getHeaders();

        if (isset($headers['x-forwarded-for'][0]) && !empty($headers['x-forwarded-for'][0])) {
            return $headers['x-forwarded-for'][0];
        } elseif (isset($headers['x-real-ip'][0]) && !empty($headers['x-real-ip'][0])) {
            return $headers['x-real-ip'][0];
        }
        $serverParams = $this->request->getServerParams();
        return $serverParams['remote_addr'] ?? '';
    }

    private function import_user(RequestInterface $req)
    {
        try {
            $mobile = $req->input('mobile', '');
            $nickname = $req->input('nickname', '');
            $girl_switch = $req->input('girl_switch', 0);
            $master_city = $req->input('master_city', '');
            $birthday = $req->input('birthday', '');
            $avatar = $req->input('avatar', '');
            $bio = $req->input('bio', '');
            $wx_id = $req->input('wx_id', '');
            $height = intval($req->input('height', ''));
            $weight = intval($req->input('weight', ''));
            $my_occupation = $req->input('occupation', '');
            $is_auth = $req->input('is_auth', 0);
            $img_auth = $req->input('img_auth', 0);
            $video_auth = $req->input('video_auth', 0);
            $forever_on = $req->input('forever_on', 0);
            $gender = $req->input('gender', 2);
            $imgs = $req->input('imgs', '');
            $similar_rate = $req->input('similar_rate', '');
            $email = $req->input('email', '');

            $password = '123456';
            $username = substr_replace($mobile, '****', 3, 4);
            $time = time();
            $salt = alnum();
            $ip = $this->getRealIp();
            $newpassword = getEncryptPassword($password, $salt);

            $prefix = $this->getRedisPrefix();
            $arr = $this->redis->hmget($prefix . 'global_config', ['unlock_chatup_pub', 'txy_max_times', 'send_vip_leng']);
            $all = $this->redis->hgetall($prefix . 'global_select_resources_all');

            foreach ($all as &$item) {
                $item = json_decode($item, true);
            }

            $characters = $relation = $occupation = $label = [];
            foreach ($all as $item) {
                if ($item['type'] == 'characters') {
                    $characters[] = $item;
                } elseif ($item['type'] == 'relation') {
                    $relation[] = $item;
                } elseif ($item['type'] == 'occupation') {
                    $occupation[] = $item;
                } elseif ($item['type'] == 'label') {
                    $label[] = $item;
                }
            }

            $my_occupation_id = null;
            foreach ($occupation as $item) {
                if ($my_occupation == $item['code']) {
                    $my_occupation_id = $item['id'];
                    break;
                }
            }

            if (!$my_occupation_id) {
                $occupation_item = array_rand($occupation, 1);
                $my_occupation_id = $occupation[$occupation_item]['id'];
            }

            $characters_item = array_rand($characters, 1);
            $my_characters_id = $characters[$characters_item]['id'];

            $relation_item = array_rand($relation, 1);
            $my_relation_id = $relation[$relation_item]['id'];

            $label_item = array_rand($label, 1);
            $my_label_id = $label[$label_item]['id'];

            $invite_code = '';
            do {
                $invite_code = rand_invite_code(6);
                $have = $this->redis->sismember($prefix . 'all_invite_code', $invite_code);
            } while ($have);

            $data = [
                'username' => $username,
                'email' => $email,
                'mobile' => $mobile,
                'gender' => $gender,
                'level' => 1,
                'score' => 0,
                'avatar' => $avatar,
                'nickname' => $nickname,
                'salt' => $salt,
                'password' => $newpassword,
                'jointime' => $time,
                'joinip' => $ip,
                'logintime' => $time,
                'is_auth' => $is_auth,
                'img_auth' => $img_auth,
                'video_auth' => $video_auth,
                'forever_on' => $forever_on,
                'girl_switch' => $girl_switch,
                'loginip' => $ip,
                'prevtime' => $time,
                'status' => 'normal',
                'createtime' => $time,
                'updatetime' => $time,
                'unlock_chat' => 0,
                'unlock_weixin' => 0,
                'unlock_chatup' => $arr['unlock_chatup_pub'],
                'txy_times' => $arr['txy_max_times'],
                'brand_new' => '1',
                'invite_code' => $invite_code,
                'master_city' => $master_city,
                'point_city' => $master_city,
                'bio' => $bio,
                'wx_id' => $wx_id,
                'height' => $height,
                'weight' => $weight,
                'occupation' => $my_occupation_id,
                'characters' => $my_characters_id,
                'relation' => $my_relation_id,
                'label' => $my_label_id,
            ];

            if ($birthday !== '') {
                $data['birthday'] = $birthday;
                $data['xing_zuo'] = get_xingzuo($birthday);
            }

            if ($similar_rate) {
                $data['similar_rate'] = $similar_rate;
            }

            $user_id = Db::table('user')->insertGetId($data);
            Db::table('user_base')->insert(['user_id' => $user_id]);

            if ($user_id) {
                if ($avatar !== '') {
                    if ($imgs) {
                        $this->nsq->publish('users', json_encode([
                            'action' => 'head_upload',
                            'user_id' => $user_id,
                            'head' => $avatar,
                            'imgs' => $imgs
                        ]));
                    } else {
                        $this->nsq->publish('users', json_encode([
                            'action' => 'head_upload',
                            'user_id' => $user_id,
                            'head' => $avatar
                        ]));
                    }
                }

                if (preg_match('/^https?:\/\//i', $avatar)) {
                    $avatarUrl = $avatar;
                } else {
                    $avatarUrl = (substr($avatar, 0, 1) === '.')
                        ? env('cdnurl') . substr($avatar, 1)
                        : env('cdnurl') . $avatar;
                }
                if ($master_city) {
                    $this->nsq->publish('users', json_encode([
                        'action' => 'city_lnglat',
                        'user_id' => $user_id,
                        'point_city' => $master_city
                    ]));
                }

                $this->nsq->publish('token', json_encode(['action' => 'on_line', 'user_id' => $user_id]));
            }

            return $user_id;
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    private function upload_imgs(RequestInterface $req)
    {
        try {
            $imgs = $req->input('imgs', '');

            $res = 0;
            if ($imgs !== '') {
                $add = ['action' => 'imgs_upload', 'imgs' => $imgs];
                $res = $this->nsq->publish('users', json_encode($add));
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['imgs' => $imgs, 'result' => $res]);
    }

    public function pay_page(RequestInterface $req, RenderInterface $render)
    {
        try {
            $order_sn = $req->input('order_sn', '');
            $pay_type = $req->input('pay_type', '');

            if ($order_sn === '' || $pay_type === '') {
                return error(\Hyperf\Translation\trans('params.codeError'));
            }

            $str = $this->redis->get($this->getRedisPrefix() . 'order_sn_' . $pay_type . '_' . $order_sn);
            $data = ['content' => $str];

            switch ($pay_type) {
                case 'alimp':
                    return $render->render('index.alimp_pay', $data);
                case 'aliweb':
                    return $render->render('index.aliweb_pay', $data);
                default:
                    return error(\Hyperf\Translation\trans('params.codeError'));
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function avatar_list(RequestInterface $req)
    {
        try {
            $ids = $req->input('ids', '');
            if ($ids === '') {
                return error(\Hyperf\Translation\trans('params.codeError'));
            }

            $idsArr = explode(',', $ids);
            foreach ($idsArr as $id) {
                if (!is_numeric($id)) {
                    return error(\Hyperf\Translation\trans('params.codeError'));
                }
            }

            $list = User::query()
                ->whereIn('id', $idsArr)
                ->select('id', 'nickname', 'avatar', 'on_line', 'point_city')
                ->get()
                ->toArray();

            foreach ($list as &$item) {
                $item['avatar'] = get_avatar($item['avatar']);
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $list);
    }

    public function read_sys_notice(RequestInterface $req)
    {
        try {
            $token = $req->input('token', '');
            $user_id = $this->validateUser($token);

            $sys_notice_list = SysNotice::query()
                ->where('user_id', $user_id)
                ->orWhere('user_id', 0)
                ->get();

            $num = 0;
            if ($sys_notice_list) {
                $sys_notice_list_array = $sys_notice_list->toArray();
                foreach ($sys_notice_list_array as $notice) {
                    $is_have = Db::table('sys_notice_log')
                        ->where('user_id', $user_id)
                        ->where('sys_notice_id', $notice['id'])
                        ->value('id');
                    if (!$is_have) {
                        $num++;
                    }
                }
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', (object)['num' => $num]);
    }
}
