<?php

declare(strict_types=1);

namespace App\Controller;

use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\DbConnection\Db;

use App\Model\User;
use App\Model\Photo;
use App\Model\PhotoLog;
use App\Model\DynamicImg;
use App\Model\UnlockChat;
use App\Model\ForbidUser;
use Hyperf\Utils\ApplicationContext;

use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;
use Hyperf\HttpServer\Annotation\Middlewares;
use App\Middleware\Auth\TokenMiddleware;
use App\Service\PaymentOutboxService;
use Hyperf\Context\Context;

#[AutoController]
#[Middlewares([TokenMiddleware::class])]
class FriendController extends AbstractController
{
    #[Inject]
    private Redis $redis;
    #[Inject]
    private PaymentOutboxService $paymentOutbox;

    /**
     * 验证用户登录状态
     */
    private function validateUser(): int
    {
        $user_id = Context::get('user_id', 0);
        if (!$user_id) {
            throw new \Exception(\Hyperf\Translation\trans('params.loginError'), 10001);
        }
        return (int) $user_id;
    }

    /**
     * 验证数字参数
     */
    private function validateNumericParam(string $value, string $errorKey = 'params.codeError'): int
    {
        if (!is_num($value)) {
            throw new \Exception(\Hyperf\Translation\trans($errorKey));
        }
        return (int) $value;
    }

    /**
     * 获取分页参数
     */
    private function getPaginationParams(RequestInterface $req): array
    {
        $page = $req->input('page', '1');
        $limit = $req->input('limit', '10');

        return [
            'page' => is_num($page) ? (int) $page : 1,
            'limit' => is_num($limit) ? (int) $limit : 10
        ];
    }

    /**
     * 处理异常
     */
    private function handleException(\Exception $e)
    {
        $code = $e->getCode() ?: null;
        return error($e->getMessage(), null, $code);
    }

    //人员列表
    public function user_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $header = $req->getHeaders();
            $lang = $header['accept-language'][0] ?? 'zh-cn';
            $page = is_num($req->input('page', '1')) ? (int) $req->input('page', '1') : 1;
            $limitInput = $req->input('limit', '10');
            $limit = is_num($limitInput) ? max(1, min((int)$limitInput, 30)) : 10;

            // 获取所有输入参数
            $params = [
                'key_word' => $req->input('key_word', ''),
                'on_line' => $req->input('on_line', ''),
                'hot_top' => $req->input('hot_top', ''),
                'have_auth' => $req->input('have_auth', ''),
                'city_name' => $req->input('city_name', ''),
                'nearby' => $req->input('nearby', ''),
                'lng' => $req->input('lng', '0.0'),
                'lat' => $req->input('lat', '0.0'),
                'brand_new' => $req->input('brand_new', ''),
                'age_between' => $req->input('age_between', ''),
                'girl_switch' => $req->input('girl_switch', ''),
                'is_vip' => $req->input('is_vip', ''),
                'find_sex' => $req->input('find_sex', ''),
                'height' => $req->input('height', ''),
                'weights' => $req->input('weights', ''),
                'language' => $req->input('language', ''),
                'revenue' => $req->input('revenue', ''),
                'occupation' => $req->input('occupation', ''),
                'relation' => $req->input('relation', ''),
                'time' => $req->input('time', ''),
                'car_budget' => $req->input('car_budget', ''),
                'is_real' => $req->input('is_real', ''),
                'country' => $req->input('country', ''),
                'recommend_scene' => $req->input('recommend_scene', ''),
                'exclude_ids' => $req->input('exclude_ids', '')
            ];

            // 验证附近搜索参数
            if ($params['nearby'] == '1' && (!$params['lng'] || !$params['lat'])) {
                return error(\Hyperf\Translation\trans('params.postingError'));
            }

            // 获取用户信息
            $user_info = Db::table('user')
                ->where('id', $user_id)
                ->select('gender', 'point_city', 'point_province', 'vip_type', 'is_vip')
                ->first();

            if (!$user_info) {
                throw new \RuntimeException(\Hyperf\Translation\trans('params.loginError'), 10001);
            }
            $user_info = (array)$user_info;

            $point_province = $user_info['point_province'] ?? '';
            $point_city = $user_info['point_city'] ?? '';
            $prefix = env('redis_prefix');

            // 确定性别筛选
            $serviceId = $this->redis->hGet($prefix . 'global_config', 'set_customer_service');
            if ($serviceId != $user_id) {
                $gender = $user_info['gender'] ?? 0;
                $gender = $gender == 0 ? 2 : ($gender == 1 ? 2 : 1);
            } else {
                $gender = '';
            }

            // 获取用户列表
            $OBJ = new User();
            $list = $OBJ->user_list(
                $user_id, $page, $limit, $params['key_word'], $params['hot_top'],
                $params['nearby'], $params['lng'], $params['lat'], $params['city_name'],
                $params['on_line'], $params['girl_switch'], $params['have_auth'],
                $params['brand_new'], $params['age_between'], $params['is_vip'],
                $gender, $params['find_sex'], $point_city, $point_province,
                $params['height'], $params['weights'], $params['language'],
                $params['revenue'], $params['occupation'], $params['relation'],
                $params['time'], $params['car_budget'], $params['is_real'],
                $params['country'], $lang, $params['recommend_scene'], $params['exclude_ids']
            );

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    public function simple_user_list(RequestInterface $req)
    {
        try {
            $page = is_num($req->input('page', '1')) ? (int) $req->input('page', '1') : 1;
            $nickname = $req->input('nickname', '');
            $gender = $req->input('gender', '');
            $point_province = $req->input('point_province', '');
            $point_city = $req->input('point_city', '');
            $limit = 10;

            // 构建查询条件
            $query = User::query()->whereNotIn('forever_on', ['1', '2']);

            if ($gender !== '') {
                $query->where('gender', $gender);
            }
            if ($nickname !== '') {
                $query->where('nickname', 'like', '%' . $nickname . '%');
            }
            if ($point_province !== '') {
                $query->where('point_province', $point_province);
            }
            if ($point_city !== '') {
                $query->where('point_city', $point_city);
            }

            // 获取总数和分页信息
            $count = $query->count();
            $page_num = ceil($count / $limit);
            $have_more = $page < $page_num;

            // 获取列表数据
            $list = $query->orderBy('on_line', 'asc')
                ->orderBy('online_time', 'desc')
                ->offset(($page - 1) * $limit)
                ->limit($limit)
                ->select('id', 'nickname', 'avatar', 'on_line', 'point_city', 'birthday')
                ->get();

            // 处理列表数据
            $result_list = [];
            if (!$list->isEmpty()) {
                foreach ($list as $item) {
                    $result_list[] = [
                        'id' => $item['id'],
                        'nickname' => $item['nickname'],
                        'avatar' => get_avatar($item['avatar']),
                        'on_line' => $item['on_line'],
                        'point_city' => $item['point_city'],
                        'age' => $item['birthday'] ? get_age($item['birthday']) : 0
                    ];
                }
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['have_more' => $have_more, 'list' => $result_list]);
    }


    //Ta的主页 - 优化版本（合并query_times_debutante功能）
    public function user_info(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''), 'params.userEmpty');

            // 获取请求参数
            $headers = $req->getHeaders();
            $lang = $headers['accept-language'][0] ?? 'zh-cn';
            $lng = $req->input('lng', '');
            $lat = $req->input('lat', '');
            $point_city = $req->input('point_city', '');
            $prefix = env('redis_prefix');

        // 批量获取用户信息和VIP状态
        $users = User::whereIn('id', [$user_id, $uid])
            ->select('id', 'is_vip', 'country', 'vip_type', 'nickname', 'avatar', 'gender', 'birthday', 'bio', 'wx_id',
                    'height', 'weight', 'master_city', 'point_city', 'lng', 'lat', 'is_auth', 'characters', 'relation',
                    'occupation', 'label', 'girl_switch', 'play_city', 'similar_rate', 'forever_on', 'weights',
                    'time', 'revenue', 'language','nomessage','on_line', 'status', 'have_exit')
            ->get()
            ->keyBy('id');

        $target_user = $users->get($uid);
        if (!$target_user) {
            return error(\Hyperf\Translation\trans('params.userEmpty'));
        }

        if ((string)$target_user->status !== 'normal' || (int)$target_user->have_exit !== 0) {
            return error(\Hyperf\Translation\trans('params.userEmpty'));
        }

        $isBlocked = Db::table('forbid_user')
            ->where(function ($query) use ($user_id, $uid) {
                $query->where('from_id', $user_id)->where('to_id', $uid);
            })
            ->orWhere(function ($query) use ($user_id, $uid) {
                $query->where('from_id', $uid)->where('to_id', $user_id);
            })
            ->exists();
        if ($isBlocked) {
            return error(\Hyperf\Translation\trans('params.userEmpty'));
        }

        $info = $target_user->toArray();
        $info['user_id'] = $info['id']; // 重命名字段
        // 处理头像
        $avatar = get_avatar($info['avatar']);
        $info['avatar'] = $avatar;

        // 批量获取照片数据
        $photo = Photo::where('user_id', $uid)
            ->where('status', '2')
            ->select('id as photo_id', 'image', 'file_type', 'type_status', 'coin')
            ->orderBy('id', 'desc')
            ->limit(3)
            ->get();

        // 获取头像数组
        $avatar_images = Photo::where('user_id', $uid)
            ->where('type_status', '1')
            ->where('file_type', '1')
            ->orderBy('id', 'desc')
            ->limit(5)
            ->pluck('image')
            ->toArray();

        $avatar_arr = [];
        foreach ($avatar_images as $image) {
            $avatar_arr[] = get_avatar($image);
        }

        // 确保头像在数组首位
        if (!empty($avatar_arr)) {
            array_unshift($avatar_arr, $avatar);
        } else {
            $avatar_arr = [$avatar];
        }
        $info['avatar_arr'] = $avatar_arr;

        // 处理照片和视频数据
        $photo_arr = [];
        $video_arr = [];

        if (!$photo->isEmpty()) {
            $photo_data = $photo->toArray();
            $photo_ids = array_column($photo_data, 'photo_id');

            // 批量获取照片查看记录
            $photo_logs = PhotoLog::where('user_id', $user_id)
                ->whereIn('photo_id', $photo_ids)
                ->pluck('photo_id')
                ->toArray();

            foreach ($photo_data as $item) {
                $is_viewed = in_array($item['photo_id'], $photo_logs);
                $look_status = $this->calculateLookStatus($user_id, $uid, $item, $is_viewed);

                $processed_item = [
                    'video_png' => $item['file_type'] == '2' ?
                        get_avatar($item['image'] . '?spm=qipa250&x-oss-process=video/snapshot,t_7000,f_jpg,w_800,h_600,m_fast') : '',
                    'image' => $look_status === 1 || $look_status === 3 || $look_status === 5
                        ? get_avatar($item['image'])
                        : '',
                    'file_type' => $item['file_type'],
                    'type_status' => $item['type_status'],
                    'coin' => $item['coin'],
                    'look_status' => $look_status,
                ];
                if (!in_array($look_status, [1, 3, 5], true)) {
                    $processed_item['video_png'] = '';
                }

                if ($item['file_type'] == '1') {
                    $photo_arr[] = $processed_item;
                } else {
                    $video_arr[] = $processed_item;
                }
            }
        }

        $info['photo_array'] = $photo_arr;
        $info['video_arr'] = $video_arr;
        // 获取语言配置
        $select_code = $this->getSelectCodeByLang($lang, $prefix);
        $select_color = $this->redis->hgetall("{$prefix}global_select_color");
       
        //隐身状态
        $info['on_line_text'] = $info['gender'] == 2 ? $info['on_line'] : 1;
        //在线状态
        $on_line = $this->redis->get($prefix . 'on_line_' . $info['user_id']);
        if (!$on_line) {
            $info['on_line'] = last_time($this->redis->hget("{$prefix}global_online", strval($info['user_id'])));
        } else {
            $info['on_line'] = \Hyperf\Translation\trans('params.online');
        }
      
        $info['age'] = $info['birthday'] === null ? 0 : get_age($info['birthday']);
        if ($info['lng'] === null || $info['lat'] === null) {
            $info['distance_str'] = \Hyperf\Translation\trans('params.empty');
        } else {
            if ($info['forever_on'] == '1') {
                $nums                 = rand(0, 1500) / 100;
                $info['distance_str'] = $nums . 'km';
                $info['point_city']   = $point_city;
            } else {
                $info['distance_str'] = distance(floatval($lng), floatval($lat), floatval($info['lng']), floatval($info['lat'])) . 'km';
            }
        }

        if ($info['characters'] != false) {
            $characters = explode(',', $info['characters']);
            foreach ($characters as $v) {
                $characters_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
            }
        } else {
            $characters_arr = [];
        }
        if ($info['relation'] != false) {
            $relation = explode(',', $info['relation']);
            foreach ($relation as $v) {
                $relation_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
            }
        } else {
            $relation_arr = [];
        }
        if ($info['occupation'] != false) {
            $occupation     = explode(',', $info['occupation']);
            $occupation_str = [];
            foreach ($occupation as $v) {
                $occupation_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
                $occupation_str[] = $select_code[$v]??'';
            }
            $occupation_str = implode(',', $occupation_str);
        } else {
            $occupation_arr = [];
            $occupation_str = '';
        }
        if ($info['label'] != false) {
            $label = explode(',', $info['label']);
            foreach ($label as $v) {
                $label_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
            }
        } else {
            $label_arr = [];
        }

        if ($info['language'] != false) {
            $language = explode(',', $info['language']);
            foreach ($language as $v) {
                $language_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
            }
        } else {
            $language_arr = [];
        }

        if ($info['time'] != false) {
            $time = explode(',', $info['time']);
            foreach ($time as $v) {
                $time_arr[] = ['id' => $v, 'code' => $select_code[$v] ?? '', 'color' => $select_color[$v] ?? ''];
            }
        } else {
            $time_arr = [];
        }

        $info['time_arr']         = $time_arr;
        $info['language_arr']     = $language_arr;
        $info['occupation_arr']   = $occupation_str;
        $info['characters_array'] = $characters_arr;
        $info['relation_array']   = $relation_arr;
        $info['occupation_array'] = $occupation_arr;
        $info['label_array']      = $label_arr;
        $info['weights_text']     = $select_code[$info['weights']] ?? '';
        $info['revenue_text']     = $select_code[$info['revenue']] ?? '';
        //是否已解锁微信
        $unlock_weixin                = $this->redis->sismember("{$prefix}unlock_weixin_{$user_id}", "{$uid}");
        $info['unlock_weixin_status'] = $unlock_weixin === true ? 1 : 0;
        if ($uid !== $user_id && $info['unlock_weixin_status'] !== 1) {
            $info['wx_id'] = '';
        }
        //是否已拉黑
        $forbid_user = $this->redis->sismember("{$prefix}forbid_user_{$user_id}", "{$uid}");
        if ($forbid_user == 1) {
            $info['lahei_status'] = 1;//已拉黑
        } else {
            $haved2 = $this->redis->sismember("{$prefix}forbid_user_{$uid}", "{$user_id}");
            if ($haved2 == 1) {
                $info['lahei_status'] = 2;//已被拉黑
            } else {
                $info['lahei_status'] = 0;//无拉黑
            }
        }
        if ($info['bio'] === null) {
            $info['bio'] = '';
        }
        if ($info['country'] === null) {
            $info['country'] = '';
        }
        //对他的备注
        $alias_name          = $this->redis->hget("{$prefix}alias_user_{$user_id}", "{$uid}");
        $info['alias_name']  = $alias_name === false ? '' : $alias_name;
        $myguanzhu           = Db::table('follow')->where('from_id', $user_id)->where('to_id', $uid)->count();
        $youguanzhu          = Db::table('follow')->where('to_id', $user_id)->where('from_id', $uid)->count();
        $info['have_follow'] = $myguanzhu;
        $info['is_follow']   = 0;
        if ($myguanzhu == 1 && $youguanzhu == 1) {
            $info['is_follow'] = 1;
        }
        $dynamic = DynamicImg::query()->where('user_id', $uid)
            ->select('id', 'dynamic_id', 'image', 'source_type')
            ->orderBy('id', 'desc')->limit(3)->get();
        if (!$dynamic) {
            $dynamic = [];
        } else {
            $dynamic = $dynamic->toArray();
            foreach ($dynamic as &$y) {
                $y['image'] = get_avatar($y['image']);
            }
        }
        $info['dynamic_arr'] = $dynamic;
        if ($info['point_city'] === null) {
            $info['point_city'] = '';
        }

        //记录访问
        if ($user_id != $uid) {
            $visit = $this->redis->get("{$prefix}{$user_id}-{$uid}");
            if ($visit === false) {
                $haved = Db::table('visit')->where('from_id', $user_id)->where('to_id', $uid)->first();
                $now = time();
                if ($haved) {
                    Db::table('visit')->where('id', (int)$haved['id'])->update(['createtime' => $now, 'total_num' => ((int)$haved['total_num']) + 1]);
                } else {
                    Db::table('visit')->insert(['from_id' => $user_id, 'to_id' => $uid, 'createtime' => $now, 'total_num' => 1]);
                }
                $this->redis->setex("{$prefix}{$user_id}-{$uid}", 3600, '1');
                Db::table('user_base')->where('user_id', $uid)->increment('visit_num', 1);
            }
        }

            // 获取每日剩余次数（合并query_times_debutante功能）
            $info['daily_remaining_times'] = $this->getDailyRemainingTimes($user_id, $prefix);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $info);
    }

    //询问是否已解锁某人私聊，1已解锁  2有剩余解锁次数  3vip去付费   4普人通去付费
    public function haved_unluck(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''), 'params.lookUserError');

            // 检查女性用户认证状态
            $user = Db::table('user')
                ->where('id', $user_id)
                ->select('gender', 'is_auth')
                ->first();

            $user = (array)$user;

            if ($user['gender'] == 2 && $user['is_auth'] == '0') {
                return success('', ['unlock_status' => 5]);
            }

            $prefix = env('redis_prefix');

            // 检查目标用户是否为机器人
            $to_user = Db::table('user')
                ->where('id', $uid)
                ->select('forever_on')
                ->first();

            $to_user = (array)$to_user;

            if ($to_user['forever_on'] == 1) {
                return success('', ['unlock_status' => 1]);
            }

            // 检查是否已解锁
            $haved = $this->redis->sismember("{$prefix}unlock_chat_{$user_id}", "{$uid}");
            if ($haved) {
                return success('', ['unlock_status' => 1]);
            }

            // 检查解锁次数和VIP状态
            $info = User::where('id', $user_id)->select('is_vip', 'unlock_chat')->first();
            if ($info->unlock_chat > 0 || $info->is_vip == 'one') {
                return success('', ['unlock_status' => 1]);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['unlock_status' => 1]);
    }

    //询问是否已解锁某人微信，1已解锁  2有剩余解锁次数  3vip去付费   4普人通去付费    //5请去认证
    public function haved_unluck_weixin(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''), 'params.lookUserError');

            // 检查女性用户认证状态
            $user = Db::table('user')
                ->where('id', $user_id)
                ->select('gender', 'is_auth')
                ->first();

            $user = (array)$user;

            if ($user['gender'] == 2 && $user['is_auth'] == '0') {
                return success('', ['unlock_status' => 5]);
            }

            $prefix = env('redis_prefix');
            $haved = $this->redis->sismember("{$prefix}unlock_weixin_{$user_id}", "{$uid}");

            if ($haved) {
                return success('', ['unlock_status' => 1]);
            }

            // 检查解锁次数和VIP状态
            $info = User::where('id', $user_id)->select('is_vip', 'unlock_weixin')->first();

            if ($info->unlock_weixin > 0) {
                return success('', ['unlock_status' => 2]);
            }

            if ($info->is_vip == 'one') {
                return success('', ['unlock_status' => 3]);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['unlock_status' => 4]);
    }

    //解锁聊天
    public function unlock_chat_touser(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''));
            $this->unlockContact(
                $user_id,
                $uid,
                'unlock_chat',
                'unlock_chat',
                'unlock_chat_money',
                \Hyperf\Translation\trans('params.unlockChat'),
                'unlock_chatup'
            );
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.unlockSuccess'));
    }

    //解锁微信号
    public function unlock_user_wexin(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''));
            $this->unlockContact(
                $user_id,
                $uid,
                'unlock_weixin',
                'unlock_weixin',
                'unlock_weixin_money',
                '解锁微信',
                'unlock_wx'
            );
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('解锁成功');
    }

    private function unlockContact(
        int $userId,
        int $targetId,
        string $table,
        string $freeField,
        string $priceConfig,
        string $memo,
        string $commissionType
    ): void {
        if ($targetId <= 0 || $targetId === $userId) {
            throw new \InvalidArgumentException(\Hyperf\Translation\trans('params.codeError'));
        }
        $prefix = (string)env('redis_prefix', '');
        $price = (int)$this->redis->hget($prefix . 'global_config', $priceConfig);
        if ($price < 0) {
            throw new \RuntimeException('unlock price config invalid');
        }

        $result = Db::transaction(function () use ($userId, $targetId, $table, $freeField, $price, $memo, $commissionType) {
            $targetExists = Db::table('user')->where('id', $targetId)->where('status', 'normal')->exists();
            if (!$targetExists) {
                throw new \RuntimeException(\Hyperf\Translation\trans('params.otherEmpty'));
            }

            $user = Db::table('user')
                ->where('id', $userId)
                ->select('id', 'score', $freeField)
                ->lockForUpdate()
                ->first();
            if (!$user) {
                throw new \RuntimeException(\Hyperf\Translation\trans('params.loginError'), 10001);
            }

            $user = (array)$user;

            $existing = Db::table($table)->where('from_id', $userId)->where('to_id', $targetId)->first();
            if ($existing) {
                return ['outbox_order_sn' => ''];
            }

            $paid = false;
            $score = (int)$user['score'];
            if ((int)$user[$freeField] > 0) {
                Db::table('user')->where('id', $userId)->decrement($freeField, 1);
            } elseif ($price > 0) {
                if ($score < $price) {
                    throw new \RuntimeException(\Hyperf\Translation\trans('params.diamondsNotEnough'), 10005);
                }
                Db::table('user')->where('id', $userId)->update(['score' => $score - $price]);
                Db::table('user_score_log')->insert([
                    'user_id' => $userId,
                    'score' => -$price,
                    'before' => $score,
                    'after' => $score - $price,
                    'memo' => $memo,
                    'createtime' => time(),
                ]);
                $paid = true;
            }

            $recordId = (int)Db::table($table)->insertGetId([
                'from_id' => $userId,
                'to_id' => $targetId,
                'createtime' => time(),
            ]);
            if (!$paid) {
                return ['outbox_order_sn' => ''];
            }

            $orderSn = 'UNLOCK' . $recordId;
            $dedupeKey = 'commission:' . $table . ':' . $recordId;
            $this->paymentOutbox->enqueue($dedupeKey, $orderSn, 'commission', 'money', [
                'event_id' => $dedupeKey,
                'action' => 'parent_get_money',
                'user_id' => $userId,
                'num' => $price,
                'type' => $commissionType,
            ]);
            return ['outbox_order_sn' => $orderSn];
        });

        $this->redis->sadd("{$prefix}{$table}_{$userId}", (string)$targetId);
        if (($result['outbox_order_sn'] ?? '') !== '') {
            try {
                $this->paymentOutbox->dispatch((string)$result['outbox_order_sn'], 10);
            } catch (\Throwable $e) {
                error_log('unlock commission dispatch deferred: ' . $e->getMessage());
            }
        }
    }

    //解锁我的人
    public function unlock_me_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $list = UnlockChat::unlock_me_list($user_id, $pagination['page'], $pagination['limit']);

            if ($list) {
                // 过滤无效用户
                $list = array_filter($list, function($item) {
                    return Db::table('user')->where('id', $item['user_id'])->exists();
                });
                $list = array_values($list);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //我解锁的人
    public function my_unlock_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $list = UnlockChat::my_unlock_list($user_id, $pagination['page'], $pagination['limit']);

            if ($list) {
                // 过滤无效用户
                $list = array_filter($list, function($item) {
                    return Db::table('user')->where('id', $item['user_id'])->exists();
                });
                $list = array_values($list);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //我拉黑的人列表
    public function lahei_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $list = ForbidUser::lahei_list($user_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //备注某人
    public function alias_user(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''));
            $name = $req->input('name', '');

            // if ($name === '') {
            //     return error(\Hyperf\Translation\trans('params.remarkEmpty'));
            // }

            // $leng = mb_strlen($name, 'utf8');
            // if ($leng > 6) {
            //     return error(\Hyperf\Translation\trans('params.wordTooLong'));
            // }

            $prefix = env('redis_prefix');
            $this->redis->hset("{$prefix}alias_user_{$user_id}", "{$uid}", $name);

            Db::table('alias_user')->updateOrInsert(
                ['from_id' => $user_id, 'to_id' => $uid],
                ['alias_name' => $name, 'createtime' => time()]
            );

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), '');
    }

    //我是否可以打一次电话
    public function can_audio_video(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $type = $req->input('type', '');

            if (!in_array($type, ['audio', 'video'])) {
                return error(\Hyperf\Translation\trans('params.chooseType'));
            }

            $my_money = Db::table('user')->where('id', $user_id)->value('score');
            $prefix = env('redis_prefix');
            $money_key = $type === 'video' ? 'video_money' : 'audio_money';
            $money = $this->redis->hget($prefix . 'global_config', $money_key);

            if ($my_money < $money) {
                return error('', '', '10005');
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success();
    }

    //音视频分次扣费
    public function audio_video_dec(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $type = $req->input('type', '');

            if (!in_array($type, ['audio', 'video'])) {
                return error(\Hyperf\Translation\trans('params.chooseType'));
            }

            $prefix = env('redis_prefix');
            $money_key = $type === 'video' ? 'video_money' : 'audio_money';
            $money = (int)$this->redis->hget($prefix . 'global_config', $money_key);
            if ($money <= 0) {
                throw new \RuntimeException('call price config invalid');
            }
            $commissionType = $type === 'video' ? 'video_online' : 'voice_online';
            $memo = $type === 'video'
                ? \Hyperf\Translation\trans('params.videoPay')
                : \Hyperf\Translation\trans('params.radioPay');

            $charge = Db::transaction(function () use ($user_id, $money, $commissionType, $memo) {
                $user = Db::table('user')->where('id', $user_id)->select('id', 'score')->lockForUpdate()->first();
                $score = (int)($user['score'] ?? 0);
                if (!$user || $score < $money) {
                    throw new \RuntimeException(\Hyperf\Translation\trans('params.diamondsNotEnough'), 10005);
                }
                Db::table('user')->where('id', $user_id)->update(['score' => $score - $money]);
                $logId = (int)Db::table('user_score_log')->insertGetId([
                    'user_id' => $user_id,
                    'score' => -$money,
                    'before' => $score,
                    'after' => $score - $money,
                    'memo' => $memo,
                    'createtime' => time(),
                ]);
                $orderSn = 'CALL' . $logId;
                $dedupeKey = 'commission:call_charge:' . $logId;
                $this->paymentOutbox->enqueue($dedupeKey, $orderSn, 'commission', 'money', [
                    'event_id' => $dedupeKey,
                    'action' => 'parent_get_money',
                    'user_id' => $user_id,
                    'num' => $money,
                    'type' => $commissionType,
                ]);
                return ['score' => $score - $money, 'outbox_order_sn' => $orderSn];
            });
            try {
                $this->paymentOutbox->dispatch((string)$charge['outbox_order_sn'], 10);
            } catch (\Throwable $e) {
                error_log('call commission dispatch deferred: ' . $e->getMessage());
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['score' => $charge['score']]);
    }

    //音视频时长扣费日志
    public function audio_video_times(RequestInterface $req)
    {
        try {
            $this->validateUser();
            $type = $req->input('type', '');
            if (!in_array($type, ['audio', 'video'])) {
                return error(\Hyperf\Translation\trans('params.chooseType'));
            }
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
        return success('', ['deprecated' => 1]);
    }





    //查询与某撩手的剩余次数
    public function query_times_debutante(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $prefix = env('redis_prefix');
            $remaining_times = $this->getDailyRemainingTimes($user_id, $prefix);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['to_uid' => $remaining_times]);
    }

    public function increment_times_debutante(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $uid = $this->validateNumericParam($req->input('uid', ''));

            $prefix = env('redis_prefix');
            $this->redis->hincrby($prefix . 'debutante_user_' . $user_id, "{$uid}", 1);

            $times_debutante = (int) $this->redis->hget($prefix . 'global_config', 'times_debutante');
            $this_times = (int) $this->redis->hget($prefix . 'debutante_user_' . $user_id, "{$uid}");

            $remaining_times = max(0, $times_debutante - $this_times);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['to_uid' => $remaining_times]);
    }

    /**
     * 根据语言获取选择代码
     */
    private function getSelectCodeByLang(string $lang, string $prefix): array
    {
        switch ($lang) {
            case 'zh-cn':
                return $this->redis->hgetall("{$prefix}global_select_code");
            case "en":
                return $this->redis->hgetall("{$prefix}global_select_en_code");
            case "ja":
                return $this->redis->hgetall("{$prefix}global_select_ja_code");
            case "ko":
                return $this->redis->hgetall("{$prefix}global_select_ko_code");
            case "zh-hk":
                return $this->redis->hgetall("{$prefix}global_select_hk_code");
            case "de":
                return $this->redis->hgetall("{$prefix}global_select_de_code");
            case "fr":
                return $this->redis->hgetall("{$prefix}global_select_fr_code");
            default:
                return $this->redis->hgetall("{$prefix}global_select_code");
        }
    }

    /**
     * 计算照片查看状态
     */
    private function calculateLookStatus(int $user_id, int $uid, array $photo, bool $is_viewed): int
    {
        // 如果是查看自己的照片，直接返回1
        if ($user_id == $uid) {
            return 1;
        }

        // 如果是视频，直接返回1
        if ($photo['file_type'] == '2') {
            return 1;
        }

        // 根据type_status和是否已查看来判断
        switch ($photo['type_status']) {
            case '1': // 公开照片
                return 1;
            case '2': // 需要解锁的照片
                return $is_viewed ? 3 : 2;
            case '3': // 其他类型
                return $is_viewed ? 5 : 4;
            default:
                return $is_viewed ? 5 : 4;
        }
    }

    /**
     * 获取每日剩余次数（合并query_times_debutante功能）
     */
    private function getDailyRemainingTimes(int $user_id, string $prefix): int
    {
        // 获取全局配置的每日总次数
        $daily_total_times = (int) $this->redis->hget($prefix . 'global_config', 'times_debutante');

        // 获取今天的日期（格式：YYYYMMDD）
        $today = date('Ymd');

        // 构建今日全局消息次数的Redis键名
        $today_key = $prefix . "daily_messages_{$user_id}";

        // 获取今日已发送次数
        $today_sent_times = (int) $this->redis->hget($today_key, $today);
        if ($today_sent_times === false) {
            $today_sent_times = 0;
        }

        // 计算剩余次数
        return max(0, $daily_total_times - $today_sent_times);
    }
    
     /**
     * 扣除聊天次数
     * @param int $user_id 用户ID
     * @param string $prefix 前缀标识
     * @param int $deductCount 扣除的次数，默认为1
     * @return bool 扣除成功返回true，次数不足返回false
     */
    public function deductChatTimes()
    {
        try {
        $user_id = $this->validateUser();
        $prefix = env('redis_prefix');
        $deductCount = 1;
        // 先检查剩余次数是否充足
        $remainingTimes = $this->getDailyRemainingTimes($user_id, $prefix);
        if ($remainingTimes < $deductCount) {
          return success('', ['daily_remaining_times'=>0]);
        }
    
        // 获取今天的日期（格式：YYYYMMDD）
        $today = date('Ymd');
        
        // 构建今日全局消息次数的Redis键名
        $today_key = $prefix . "daily_messages_{$user_id}";
        
        // 使用HINCRBY进行原子操作，确保并发安全
        // 增加今日已发送次数，返回增加后的值
        $newSentTimes = $this->redis->hincrby($today_key, $today, $deductCount);
        
        // 设置键的过期时间，避免Redis中积累过多过期数据
        // 计算今天剩余的秒数 + 1天（确保跨天也能正常过期）
        $expireSeconds = (strtotime('tomorrow') - time()) + 86400;
        $this->redis->expire($today_key, $expireSeconds);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', ['daily_remaining_times'=>$remainingTimes - 1]);
    }


}
