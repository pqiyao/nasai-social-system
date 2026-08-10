<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;
use Hyperf\DbConnection\Db;
use Hyperf\Utils\ApplicationContext;

class User extends Model
{
    public bool $timestamps = false;
    protected ?string $table = 'user';
    protected array $fillable = ['username', 'nickname', 'password', 'salt', 'email', 'mobile', 'avatar', 'level', 'gender', 'prevtime', 'logintime', 'loginip', 'joinip', 'jointime', 'createtime', 'updatetime', 'status'];
    protected array $casts = ['id' => 'integer', 'group_id' => 'integer', 'level' => 'integer', 'gender' => 'integer', 'score' => 'integer', 'successions' => 'integer', 'maxsuccessions' => 'integer', 'prevtime' => 'integer', 'logintime' => 'integer', 'loginfailure' => 'integer', 'jointime' => 'integer', 'createtime' => 'integer', 'updatetime' => 'integer', 'height' => 'integer', 'weight' => 'integer', 'vip_end_time' => 'integer', 'girl_switch' => 'integer', 'p_user' => 'integer', 'fans_num' => 'integer', 'follow_num' => 'integer', 'visit_num' => 'integer', 'dynamic_num' => 'integer'];

    // 保留需要的查询字段
    private const USER_SELECT_FIELDS = [
        'point_city', 'play_city', 'master_city', 'weights', 'id as user_id', 'country', 'vip_type',
        'nickname', 'avatar', 'gender', 'girl_switch', 'birthday', 'height', 'weight', 'master_city',
        'point_city', 'is_vip', 'is_auth', 'on_line', 'occupation', 'nearby_hide', 'distance_hide',
        'lng', 'lat', 'forever_on', 'is_ls', 'relation', 'bio'
    ];

    /**
     * 重构核心：保留筛选、分页，删除合并/去重/交替插入
     * 原参数列表完全不变，仅注释未使用参数逻辑
     */
    public function user_list($user_id, $page, $limit, $key_word, $hot_top, $nearby, $lng, $lat, $city_name, $on_line, $girl_switch, $have_auth, $brand_new, $age_between, $is_vip, $gender, $find_sex, $point_city, $point_province, $height, $weights, $language, $revenue, $occupation, $relation, $time, $car_budget, $is_real, $country, $lang = 'zh-cn', $recommend_scene = '', $exclude_ids = '')
    {
        $lng = $this->safeCoordinate($lng);
        $lat = $this->safeCoordinate($lat);
        // 仅保留核心参数，其他参数注释（不删除，保持调用兼容）
        $params = [
            'user_id' => $user_id,
            'page' => $page < 1 ? 1 : $page, // 分页页码校正
            'limit' => $limit < 1 ? 20 : $limit, // 每页条数默认20
            'key_word' => trim($key_word ?? ''), // 关键词去空格
            'gender' => $gender, // 筛选：性别
            'girl_switch' => $girl_switch, // 筛选：女生开关
            'lng' => $lng, // 距离计算（非筛选）
            'lat' => $lat, // 距离计算（非筛选）
            'lang' => $lang,
            'recommend_scene' => $recommend_scene,
            'exclude_ids' => $this->normalizeExcludedIds($exclude_ids),
            'hot_top' => $hot_top, 'nearby' => $nearby, 'city_name' => $city_name, 'on_line' => $on_line,
            'have_auth' => $have_auth, 'brand_new' => $brand_new, 'age_between' => $age_between, 'is_vip' => $is_vip,
            'find_sex' => $find_sex, 'point_city' => $point_city, 'point_province' => $point_province, 'height' => $height,
            'weights' => $weights, 'language' => $language, 'revenue' => $revenue, 'occupation' => $occupation,
            'relation' => $relation, 'time' => $time, 'car_budget' => $car_budget, 'is_real' => $is_real, 'country' => $country
        ];

        // 1. 构建筛选条件
        $where = $this->buildQueryConditions($params);
        // 2. 执行查询（带分页，无合并/去重）
        $userList = $this->queryUserListWithPagination($where, $params);
        // 3. 处理用户数据（头像、在线状态等，删除去重）
        $redis = ApplicationContext::getContainer()->get(\Hyperf\Redis\Redis::class);
        return $this->processUserData($userList, $params, $redis);
    }

    private function safeCoordinate($value): string
    {
        if (is_numeric($value)) {
            $coordinate = (float)$value;
            return $coordinate == 0.0 ? '0.0' : (string)$coordinate;
        }

        return '0.0';
    }

    private function normalizeExcludedIds($ids): array
    {
        if (!is_array($ids)) {
            $ids = explode(',', (string)$ids);
        }

        return array_values(array_slice(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })), 0, 500));
    }

    /**
     * 构建发现页筛选条件。weights 是体型枚举；形如 50-70 的值按体重范围处理。
     */
    private function buildQueryConditions($params)
    {
        $where = [];

        // 筛选：性别（非空时添加）
        if (in_array($params['gender'], [1, 2])) {
            $where[] = ['gender', '=', $params['gender']];
        }

        // 筛选：女生开关（isset时添加，支持0/1）
        if (isset($params['girl_switch']) && in_array($params['girl_switch'], [0, 1])) {
            $where[] = ['girl_switch', '=', $params['girl_switch']];
        }

        foreach (['city_name' => 'point_city', 'point_city' => 'point_city', 'point_province' => 'point_province',
                  'have_auth' => 'is_auth', 'brand_new' => 'brand_new', 'is_vip' => 'is_vip', 'on_line' => 'on_line',
                  'revenue' => 'revenue', 'occupation' => 'occupation',
                  'country' => 'country'] as $input => $column) {
            $value = trim((string)($params[$input] ?? ''));
            if ($value === '') {
                continue;
            }
            if (strpos($value, ',') === false) {
                $where[] = [$column, '=', $value];
            }
        }

        return $where;
    }

    /**
     * 重构：直接查询+分页，删除LS用户合并逻辑
     */
    private function queryUserListWithPagination($where, $params)
    {
        // 计算分页偏移量（page=1时offset=0，page=2时offset=limit*1，以此类推）
        $offset = ($params['page'] - 1) * $params['limit'];

        $isSwipeRecommend = $params['recommend_scene'] === 'swipe';

        // 基础查询（过滤禁用、拉黑用户）
        $query = self::query()
            ->where($where)
            ->where('have_exit', 0) // 排除已退出用户
            ->where('status', 'normal') // 只查正常状态用户
            ->where('id', '<>', $params['user_id'])
            ->whereNotIn('id', function ($sql) use ($params) {
                // 排除当前用户拉黑的人
                return $sql->from('forbid_user')->where('from_id', $params['user_id'])->select('to_id');
            })
            ->whereNotIn('id', function ($sql) use ($params) {
                // 排除拉黑当前用户的人
                return $sql->from('forbid_user')->where('to_id', $params['user_id'])->select('from_id');
            })
            ->select(self::USER_SELECT_FIELDS)
            ->addSelect(Db::raw($this->getDistanceSelectRaw($params['lat'], $params['lng'])));

        $this->applyAdvancedFilters($query, $params);

        if ((string)$params['nearby'] === '1' && $params['lng'] !== '0.0' && $params['lat'] !== '0.0') {
            $lat = (float)$params['lat'];
            $lng = (float)$params['lng'];
            $query->whereBetween('lat', [$lat - 0.5, $lat + 0.5])
                ->whereBetween('lng', [$lng - 0.5, $lng + 0.5]);
        }

        if ($isSwipeRecommend) {
            $query
                ->whereNotIn('id', function ($sql) use ($params) {
                    return $sql->from('follow')->where('from_id', $params['user_id'])->select('to_id');
                })
                ->when(!empty($params['exclude_ids']), function ($q) use ($params) {
                    $q->whereNotIn('id', $params['exclude_ids']);
                })
                ->orderBy('on_line', 'desc')
                ->orderBy('is_auth', 'desc')
                ->orderBy('vip_type', 'desc')
                ->orderBy('online_time', 'desc')
                ->orderBy('id', 'desc');
        } else {
            $query->orderBy('avatar', 'desc'); // 保持其他调用方的原列表顺序
        }

        // 关键词搜索（有值时添加）
        if (!empty($params['key_word'])) {
            $query->where(function ($q) use ($params) {
                $escapedKeyword = str_replace(['_', '%'], ['\\_', '\\%'], $params['key_word']); // 转义特殊字符
                $q->where('nickname', 'like', "%{$escapedKeyword}%") // 昵称模糊匹配
                  ->orWhere('id', 'like', "%{$params['key_word']}%"); // ID模糊匹配
            });
        }

        // 执行分页查询（SQL层面实现，更高效）
        return $query->offset($offset)->limit($params['limit'])->get()->toArray();
    }

    private function applyAdvancedFilters($query, array $params): void
    {
        $multiValueColumns = [
            'language' => 'language',
            'relation' => 'relation',
            'time' => 'time',
            'car_budget' => 'car_budget',
        ];
        foreach ($multiValueColumns as $input => $column) {
            $values = $this->filterValues($params[$input] ?? '');
            if (!$values) {
                continue;
            }
            $query->where(function ($nested) use ($values, $column) {
                foreach ($values as $index => $value) {
                    $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                    $nested->{$method}('FIND_IN_SET(?, `' . $column . '`)', [$value]);
                }
            });
        }

        foreach (['revenue', 'occupation', 'country'] as $column) {
            $values = $this->filterValues($params[$column] ?? '');
            if (count($values) > 1) {
                $query->whereIn($column, $values);
            }
        }

        $weightRaw = trim((string)($params['weights'] ?? ''));
        $weightRange = $this->numericRange($weightRaw);
        if ($weightRange !== null) {
            $query->whereBetween('weight', $weightRange);
        } else {
            $bodyTypes = $this->filterValues($weightRaw);
            if (count($bodyTypes) > 1) {
                $query->whereIn('weights', $bodyTypes);
            } elseif ($bodyTypes) {
                $query->where('weights', $bodyTypes[0]);
            }
        }

        $heightRange = $this->numericRange($params['height'] ?? '');
        if ($heightRange !== null) {
            $query->whereBetween('height', $heightRange);
        } elseif (is_numeric($params['height'] ?? null) && (int)$params['height'] > 0) {
            $query->where('height', (int)$params['height']);
        }

        $ageRange = $this->numericRange($params['age_between'] ?? '');
        if ($ageRange !== null) {
            $youngestBirth = date('Y-m-d', strtotime('-' . $ageRange[0] . ' years'));
            $oldestBirth = date('Y-m-d', strtotime('-' . ($ageRange[1] + 1) . ' years +1 day'));
            $query->whereBetween('birthday', [$oldestBirth, $youngestBirth]);
        }
    }

    private function filterValues($raw): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$raw)), static function ($value) {
            return $value !== '';
        })));
    }

    private function numericRange($raw): ?array
    {
        if (!preg_match('/^(\d+)\s*[-_]\s*(\d+)$/', trim((string)$raw), $matches)) {
            return null;
        }
        $first = (int)$matches[1];
        $second = (int)$matches[2];
        return [min($first, $second), max($first, $second)];
    }

    /**
     * 重构：删除去重逻辑，直接处理查询结果
     */
    private function processUserData($list, $params, $redis)
    {
        if (empty($list)) return [];

        $prefix = env('redis_prefix');
        $occupation = $redis->hgetall($prefix . 'global_select_code');
        $userIds = array_column($list, 'user_id');
        $photoStats = $this->getUserPhotoStats($userIds);
        $avatarImages = $this->getUserAvatarImages($userIds);
        $followedUsers = Db::table('follow')
            ->where('from_id', $params['user_id'])
            ->whereIn('to_id', $userIds)
            ->pluck('to_id')
            ->toArray();

        // 处理每条用户数据（保留原逻辑，删除去重）
        foreach ($list as &$user) {
            $this->processUserItem($user, $params, $redis, $prefix, $occupation, $photoStats, $avatarImages);
            $user['have_follow'] = in_array($user['user_id'], $followedUsers) ? '1' : '0';
        }

        return $list;
    }

    /**
     * 保留原用户数据处理逻辑（头像、在线状态等）
     */
    private function processUserItem(&$user, $params, $redis, $prefix, $occupation, $photoStats, $avatarImages)
    {
        // 别名处理
        $alias_name = $redis->hget("{$prefix}alias_user_{$params['user_id']}", "{$user['user_id']}");
        $user['alias_name'] = $alias_name === false ? '' : $alias_name;

        // 头像处理
        $user['avatar'] = get_avatar($user['avatar']);
        $user['avatar_arr'] = [$user['avatar']];
        foreach ($avatarImages[$user['user_id']] ?? [] as $image) {
            $url = get_avatar($image);
            if ($url && !in_array($url, $user['avatar_arr'])) {
                $user['avatar_arr'][] = $url;
            }
        }

        // 基础字段补空
        $user['country'] = $user['country'] ?? '';
        $user['master_city'] = $user['master_city'] ?? '';
        $user['point_city'] = $user['point_city'] ?? '';
        $user['bio'] = $user['bio'] ?? '';

        // 职业处理
        if (!$user['occupation']) {
            $user['occupation'] = $user['occupation_arr'] = '';
        } else {
            $user['occupation_arr'] = strtr($user['occupation'], $occupation);
        }

        // 关系意向处理，供推荐卡片直接展示真实资料
        if (!$user['relation']) {
            $user['relation'] = $user['relation_arr'] = '';
        } else {
            $relation = [];
            foreach (explode(',', $user['relation']) as $item) {
                if (isset($occupation[$item])) {
                    $relation[] = $occupation[$item];
                }
            }
            $user['relation_arr'] = implode('、', $relation);
        }

        // 年龄计算
        if (!$user['birthday']) {
            $user['age'] = 0;
            $user['birthday'] = '';
        } else {
            $user['age'] = get_age($user['birthday']);
        }

        // 距离处理
        $user['height'] = $user['height'] ?: '';
        $user['weight'] = $user['weight'] ?: '';
        $user['lng'] = $user['lng'] ?: '';
        $user['lat'] = $user['lat'] ?: '';
        $user['distance'] = $user['distance'] ?? '';

        if ($user['forever_on'] == 1) {
            $nums = rand(0, 1500) / 100;
            $user['distance_str'] = sprintf("%.2f", $nums) . 'km';
            $user['point_city'] = $params['point_city'] ?? '';
        } else {
            $user['distance_str'] = $user['distance'] === null ? '无' :
                ($user['distance_hide'] == '1' ? sprintf("%.2f", $user['distance'] / 1000) . ' km' : '保密');
        }


        $user['on_line_text'] = $user['gender'] == 2 ? $user['on_line'] : 1;
        // 在线状态处理
        $on_line = $redis->get($prefix . 'on_line_' . $user['user_id']);
        if (!$on_line) {
            $global_online = $redis->hget($prefix . 'global_online', strval($user['user_id']));
            if (!$global_online) {
                $userInfo = self::query()->where('id', $user['user_id'])->first();
                $global_online = ($userInfo && $userInfo['online_time']) ? $userInfo['online_time'] : time();
                $redis->hset($prefix . 'global_online', strval($user['user_id']), strval($global_online));
            }
            $user['on_line'] = last_time($global_online);
            $redis->setex($prefix . 'on_line_' . $user['user_id'], 180, 1);
        } else {
            $user['on_line'] = \Hyperf\Translation\trans('params.online');  
        }

        // 女生在线状态强制显示
        if ($params['gender'] == 2) {
            $user['on_line'] = \Hyperf\Translation\trans('params.online');
        }

        // 照片/视频数量
        $user['video_count'] = $user['image_count'] = 0;
        foreach ($photoStats as $stat) {
            if ($stat['user_id'] == $user['user_id']) {
                $user[$stat['file_type'] == '1' ? 'image_count' : 'video_count'] = $stat['num'];
            }
        }
    }

    /**
     * 保留原距离计算SQL
     */
    private function getDistanceSelectRaw($lat, $lng)
    {
        return "ROUND(6378.138*2*ASIN(SQRT(POW(SIN(({$lat}*PI()/180-lat*PI()/180)/2),2)+COS({$lat}*PI()/180)*COS(lat*PI()/180)*POW(SIN(({$lng}*PI()/180-lng*PI()/180)/2),2)))*1000) AS distance";
    }

    /**
     * 保留原用户照片统计逻辑
     */
    private function getUserPhotoStats($uids)
    {
        return Db::table('photo')
            ->whereIn('user_id', $uids)
            ->groupBy('user_id', 'file_type')
            ->select(Db::raw('count(id) as num,user_id,file_type'))
            ->get()
            ->toArray();
    }

    private function getUserAvatarImages($uids): array
    {
        if (empty($uids)) {
            return [];
        }

        $rows = Db::table('photo')
            ->whereIn('user_id', $uids)
            ->where('status', '2')
            ->where('type_status', '1')
            ->where('file_type', '1')
            ->orderBy('id', 'desc')
            ->select('user_id', 'image')
            ->get()
            ->toArray();

        $result = [];
        foreach ($rows as $row) {
            $uid = $row['user_id'];
            if (!isset($result[$uid])) {
                $result[$uid] = [];
            }
            if (count($result[$uid]) < 5) {
                $result[$uid][] = $row['image'];
            }
        }

        return $result;
    }


    // ---------------------- 以下为原模型其他方法，完全保留不变 ----------------------
    public static function vip_update_user($user_id, $month, $unit, $trans, $vip_type)
    {
        $user = self::query()->select('id', 'vip_end_time', 'is_vip', 'vip_type')->find($user_id);

        if ($user->is_vip == 'two') return;

        $fir = $user->vip_end_time <= time() ? time() : $user->vip_end_time;

        if ($month >= 1200 && $unit == 'month') {
            $user->vip_end_time = 0;
            $user->is_vip = 'two';
        } else {
            $end_time = $unit == 'month'
                ? strtotime('+' . $month . ' month', $fir)
                : strtotime('+' . $month . ' day', $fir);
            $user->vip_end_time = $end_time;
            $user->translation_num += $trans;
            $user->is_vip = 'one';
        }

        $user->vip_type = $vip_type;
        $user->save();
    }

    public static function money($money, $user_id, $memo, $status = '1')
    {
        return Db::transaction(function () use ($money, $user_id, $memo, $status) {
            $user = self::query()->where('id', $user_id)->select('id', 'money')->lockForUpdate()->first();
            if (!$user || bccomp((string)$money, '0', 2) === 0) {
                return false;
            }

            $before = (string)$user->money;
            $after = bcadd($before, (string)$money, 2);
            self::query()->where('id', $user_id)->update(['money' => $after]);

            return Db::table('user_money_log')->insertGetId([
                'user_id' => $user_id, 'money' => $money, 'before' => $before,
                'after' => $after, 'memo' => $memo, 'status' => $status, 'createtime' => time()
            ]);
        });
    }

    public static function score($score, $user_id, $memo, $type = 1, $endtime = 0, $is_jubao = 2, $from_uid = 0, $log_id = 0)
    {
        return Db::transaction(function () use ($score, $user_id, $memo, $type, $endtime, $is_jubao, $from_uid, $log_id) {
            $user = self::query()->where('id', $user_id)
                ->select('id', 'score', 'from_score', 'ice_score')
                ->lockForUpdate()
                ->first();

            if (!$user || $score == 0) {
                return false;
            }

            $before = $after = 0;
            switch ($type) {
                case 1:
                    $before = $user->from_score;
                    $cha = $user->from_score + $score;
                    if ($cha > 0) {
                        $from_score = $cha;
                        $after_score = $user->score;
                    } else {
                        $from_score = 0;
                        $after_score = $user->score + $cha;
                    }
                    $after = $from_score;
                    self::query()->where('id', $user_id)->update(['score' => $after_score, 'from_score' => $from_score]);
                    break;
                case 2:
                    $before = $user->ice_score;
                    $after = $user->ice_score + $score;
                    self::query()->where('id', $user_id)->update(['ice_score' => $after]);
                    break;
                case 3:
                    $before = $user->score;
                    $after = $user->score + $score;
                    self::query()->where('id', $user_id)->update(['score' => $after]);
                    break;
                default:
                    throw new \InvalidArgumentException('invalid score type');
            }

            return Db::table('user_score_log')->insertGetId([
                'user_id' => $user_id, 'score' => $score, 'before' => $before, 'after' => $after,
                'memo' => $memo, 'createtime' => time(), 'type' => $type, 'endtime' => $endtime,
                'is_jubao' => $is_jubao, 'from_uid' => $from_uid, 'log_id' => $log_id, 'is_ice' => 2
            ]);
        });
    }

    public static function getUserId()
    {
        do {
            $num = mt_rand(10000, 99999);
        } while (self::query()->where('id', $num)->exists());

        return $num;
    }

    public function getAvatarAttribute($val)
    {
        return get_avatar($val);
    }

}
