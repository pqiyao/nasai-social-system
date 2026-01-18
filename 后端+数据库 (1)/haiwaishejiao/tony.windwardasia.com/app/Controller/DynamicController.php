<?php

declare(strict_types=1);

namespace App\Controller;

use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\DbConnection\Db;
use Hyperf\HttpServer\Annotation\Middlewares;
use App\Middleware\Auth\TokenMiddleware;
use Hyperf\Context\Context;

use App\Model\User;
use App\Model\Dynamic as DynamicModel;
use App\Model\DynamicImg;
use App\Model\DynamicComments;
use App\Model\DynamicCmt;
use App\Model\DynamicGreat;
use App\Model\Follow;
use App\Model\Visit;

use Hyperf\Redis\Redis;
use Hyperf\Di\Annotation\Inject;


#[AutoController]
#[Middlewares([TokenMiddleware::class])]
class DynamicController extends AbstractController
{
    #[Inject]
    private Redis $redis;

    /**
     * 验证用户登录状态
     */
    private function validateUser(): int
    {
        $user_id = (int) Context::get('user_id', 0);
        if (!$user_id) {
            throw new \Exception(\Hyperf\Translation\trans('params.loginError'), 10001);
        }
        return $user_id;
    }

    /**
     * 粉丝和访客记录属于 VIP 权益，接口层必须再次校验，不能只依赖前端入口。
     */
    private function validateVipUser(): int
    {
        $userId = $this->validateUser();
        $user = Db::table('user')
            ->where('id', $userId)
            ->select('is_vip', 'vip_end_time')
            ->first();
        $row = is_object($user) ? get_object_vars($user) : (array) $user;
        $vipState = (string) ($row['is_vip'] ?? 'three');
        $vipEndTime = (int) ($row['vip_end_time'] ?? 0);
        $isVip = $vipState === 'two' || ($vipState === 'one' && $vipEndTime > time());

        if (!$isVip) {
            throw new \Exception('该功能仅对VIP会员开放', 10005);
        }

        return $userId;
    }

    /**
     * 验证并获取分页参数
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
     * 统一错误处理
     */
    private function handleException(\Exception $e)
    {
        $code = $e->getCode() ?: null;
        return error($e->getMessage(), null, $code);
    }

    //发布动态
    public function add_dynamic(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();

            // 获取并验证参数
            $content = $req->input('content', '');
            $location = $req->input('location', '');
            $imgs = $req->input('img', '');
            $lng = $req->input('lng', '');
            $lat = $req->input('lat', '');

            // 验证内容长度
            if (mb_strlen($content, 'utf8') > 500) {
                return error(\Hyperf\Translation\trans('params.wordTooLong'));
            }

            // 验证内容不能为空
            if (empty($imgs) && empty($content)) {
                return error(\Hyperf\Translation\trans('params.contentError'));
            }

            // 处理图片
            $img_list = [];
            $source_type = '0';
            if (!empty($imgs)) {
                $img_list = $this->processImages($imgs, $req);
                $source_type = $req->input('source_type');
                if (!in_array($source_type, ['1', '2'])) {
                    return error(\Hyperf\Translation\trans('params.chooseVideo'));
                }
            }

            // 创建动态记录
            $dynamic_id = $this->createDynamic($user_id, $content, $location, $lng, $lat, $source_type);

            // 插入图片记录
            if (!empty($img_list)) {
                $this->insertDynamicImages($dynamic_id, $user_id, $img_list, $source_type);
            }

            // 处理Redis配置
            $this->handleRedisConfig($dynamic_id);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), '');
    }

    /**
     * 处理图片列表
     */
    private function processImages(string $imgs, RequestInterface $req): array
    {
        if (strpos($imgs, ',') !== false) {
            $img_list = explode(',', $imgs);
            if (count($img_list) > 9) {
                throw new \Exception(\Hyperf\Translation\trans('params.fileTooMore'));
            }
        } else {
            $img_list = [$imgs];
        }
        return $img_list;
    }

    /**
     * 创建动态记录
     */
    private function createDynamic(int $user_id, string $content, string $location, string $lng, string $lat, string $source_type): int
    {
        $data = [
            'user_id' => $user_id,
            'content' => $content,
            'have_source' => $source_type,
            'location' => $location,
            'lat' => $lat,
            'lng' => $lng,
            'status' => '1',
            'createtime' => time()
        ];

        $dynamic_id = Db::table('dynamic')->insertGetId($data);
        Db::table('user_base')->where('user_id', $user_id)->increment('dynamic_num', 1);

        return $dynamic_id;
    }

    /**
     * 插入动态图片
     */
    private function insertDynamicImages(int $dynamic_id, int $user_id, array $img_list, string $source_type): void
    {
        $data = [];
        foreach ($img_list as $image) {
            $data[] = [
                'dynamic_id' => $dynamic_id,
                'user_id' => $user_id,
                'image' => $image,
                'source_type' => $source_type
            ];
        }
        Db::table('dynamic_img')->insert($data);
    }

    /**
     * 处理Redis配置
     */
    private function handleRedisConfig(int $dynamic_id): void
    {
        $prefix = env('redis_prefix');
        $config = $this->redis->hmget($prefix . 'global_config', ['global_dynamic_great', 'global_dynamic_cmt']);

        if ($config['global_dynamic_great']) {
            $this->redis->rpush($prefix . 'crontab_dynamic_great', (string) $dynamic_id);
            $this->redis->setex($prefix . 'dynamic_greating_' . $dynamic_id, 86400, '1');
        }

        if ($config['global_dynamic_cmt']) {
            $this->redis->rpush($prefix . 'crontab_dynamic_cmt', (string) $dynamic_id);
            $this->redis->setex($prefix . 'dynamic_cmting_' . $dynamic_id, 86400, '1');
        }
    }


    //我的朋友圈列表
    public function dynamic_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            // 获取筛选参数
            $filters = $this->getDynamicListFilters($req, $user_id);

            // 验证位置参数
            if (!empty($filters['my_city']) && (!$filters['lng'] || !$filters['lat'])) {
                return error(\Hyperf\Translation\trans('params.postingError'));
            }

            $dynamicModel = new DynamicModel();
            $list = $dynamicModel->dynamic_list(
                $user_id,
                $pagination['page'],
                $pagination['limit'],
                $filters['to_id'],
                $filters['key_word'],
                $filters['gender'],
                $filters['hot_top'],
                $filters['my_city'],
                $filters['city_name'],
                $filters['my_follow'],
                $filters['follow_me'],
                $filters['lng'],
                $filters['lat']
            );

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    /**
     * 获取动态列表筛选参数
     */
    private function getDynamicListFilters(RequestInterface $req, int $user_id): array
    {
        $gender = $req->input('gender', '');
        if (empty($gender)) {
            $prefix = env('redis_prefix', '');
            $serviceId = $this->redis->hGet($prefix . 'global_config', 'set_customer_service');
            if ($serviceId != $user_id) {
                $userGender = Db::table('user')->where('id', $user_id)->value('gender');
                $gender = $userGender == 0 ? 2 : ($userGender == 1 ? 2 : 1);
            } else {
                $gender = '';
            }
        }

        return [
            'key_word' => $req->input('key_word', ''),
            'to_id' => $req->input('to_id', ''),
            'my_follow' => $req->input('my_follow', ''),
            'follow_me' => $req->input('follow_me', ''),
            'my_city' => $req->input('my_city', ''),
            'gender' => $gender,
            'hot_top' => $req->input('hot_top', ''),
            'city_name' => $req->input('city_name', ''),
            'lng' => $req->input('lng', '0.0'),
            'lat' => $req->input('lat', '0.0'),
        ];
    }


    //详情
    public function dynamic_info(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id', ''));

            $dynamicModel = new DynamicModel();
            $list = $dynamicModel->dynamic_info($user_id, $dynamic_id);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list ?: (object)[]);
    }


    //评论帖子
    public function cmt_dynamic(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id', ''));
            $comments = $this->validateCommentContent($req->input('comments', ''));

            $result = DynamicComments::comment_dynamic($user_id, $dynamic_id, $comments);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result['code'] == 1
            ? success($result['msg'], '')
            : error($result['msg'], '');
    }

    /**
     * 验证评论内容
     */
    private function validateCommentContent(string $comments, int $maxLength = 300): string
    {
        if (empty($comments)) {
            throw new \Exception(\Hyperf\Translation\trans('params.wordEmpty'));
        }

        if (mb_strlen($comments, 'utf8') > $maxLength) {
            throw new \Exception(\Hyperf\Translation\trans('params.wordTooLong'));
        }

        return $comments;
    }

    //回复评论
    public function comment_cmt(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $cmt_id = $this->validateNumericParam($req->input('cmt_id', ''));
            $to_user = $this->validateNumericParam($req->input('to_user_id', ''));
            $comments = $this->validateCommentContent($req->input('comments', ''));

            $result = DynamicCmt::comment_cmt($user_id, $to_user, $cmt_id, $comments);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result['code'] == 1
            ? success($result['msg'], '')
            : error($result['msg'], '');
    }

    //点赞帖子
    public function great_dynamic(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id', ''));

            $result = DynamicComments::great_dynamic($user_id, $dynamic_id);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result['code'] == 1
            ? success($result['msg'], '')
            : error($result['msg'], '');
    }

    //关注某人
    public function follow_user(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $friend_id = $this->validateNumericParam($req->input('friend_id', ''));

            if ($user_id == $friend_id) {
                return error(\Hyperf\Translation\trans('params.error'));
            }

            $only_follow = $req->input('only_follow', 0);
            $msg = Follow::follow_user($user_id, $friend_id, (string)$only_follow === '1');

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success($msg, '');
    }

    //某贴的评论列表
    public function dynamic_comments_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id', ''));

            $list = DynamicComments::comments_list($user_id, $dynamic_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }


    //某评论的回复列表
    public function dynamic_cmt_list(RequestInterface $req)
    {
        try {
            $pagination = $this->getPaginationParams($req);
            $comments_id = $this->validateNumericParam($req->input('comments_id', ''));

            $list = DynamicCmt::cmt_list($comments_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //某帖子的点赞列表
    public function dynamic_great_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id', ''));

            $list = DynamicGreat::dynamic_great_list($user_id, $dynamic_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //某人的点赞列表
    public function dynamic_user_great_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $list = DynamicGreat::dynamic_user_great_list($user_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //我关注的列表
    public function focuson_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $list = Follow::focuson_list(['from_id' => $user_id], $pagination['page'], $pagination['limit'], 'to_id');

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //我的粉丝
    public function fans_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateVipUser();
            $pagination = $this->getPaginationParams($req);

            $list = Follow::focuson_list(['to_id' => $user_id], $pagination['page'], $pagination['limit'], 'from_id');

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }


    //我看过的人
    public function visit_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateVipUser();
            $pagination = $this->getPaginationParams($req);

            $list = Visit::visit_list($user_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    //来访人员
    public function visit_me_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateVipUser();
            $pagination = $this->getPaginationParams($req);

            $list = Visit::me_visit_list($user_id, $pagination['page'], $pagination['limit']);

            // 过滤无效用户
            if ($list) {
                $list = $this->filterValidUsers($list);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }

    /**
     * 过滤有效用户
     */
    private function filterValidUsers(array $list): array
    {
        $validList = [];
        foreach ($list as $item) {
            $user = Db::table('user')->where('id', $item['user_id'])->first();
            if ($user) {
                $validList[] = $item;
            }
        }
        return $validList;
    }


    //帖子图片列表
    public function dynamic_img_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $friend_id = $req->input('friend_id', '');
            $where = [
                'a.user_id' => is_num($friend_id) ? (int) $friend_id : $user_id,
                'b.is_qualified' => '1'
            ];

            $list = DynamicModel::img_list($where, $user_id, $pagination['page'], $pagination['limit']);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), $list);
    }


    //举报帖子
    public function report_dynamic(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id'));

            // 检查是否已举报
            $exists = Db::table('dynamic_report')
                ->where('user_id', $user_id)
                ->where('dynamic_id', $dynamic_id)
                ->exists();

            if ($exists) {
                $result = true; // 已举报，视为成功
            } else {
                // 插入举报记录
                $result = Db::table('dynamic_report')->insert([
                    'user_id' => $user_id,
                    'dynamic_id' => $dynamic_id,
                    'createtime' => time()
                ]);
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result
            ? success(\Hyperf\Translation\trans('params.success'), '')
            : error(\Hyperf\Translation\trans('params.error'), '');
    }

    //删除回复
    public function delete_cmt(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $cmt_id = $this->validateNumericParam($req->input('cmt_id', ''));

            $user = Db::table('dynamic_cmt as a')
                ->join('dynamic_comments b', 'a.comments_id=b.id', 'left')
                ->join('dynamic c', 'c.id=a.dynamic_id', 'left')
                ->where('a.id', $cmt_id)
                ->select([
                    'b.user_id as p_user',
                    'a.user_id',
                    'c.user_id as pp_user',
                    'a.to_user',
                ])
                ->first();

            $user = $user ? (array) $user : [];

            if (empty($user)) {
                return error(\Hyperf\Translation\trans('params.userEmpty'));
            }

            if (!in_array($user_id, [$user['p_user'], $user['user_id'], $user['pp_user'], $user['to_user']])) {
                return error(\Hyperf\Translation\trans('params.error'), '');
            }

            $result = Db::table('dynamic_cmt')->where('id', $cmt_id)->delete();

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result !== false
            ? success(\Hyperf\Translation\trans('params.success'), '')
            : error(\Hyperf\Translation\trans('params.error'), '');
    }


    //删除评论
    public function delete_comments(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $content_id = $this->validateNumericParam($req->input('content_id', ''));

            $user = Db::table('dynamic_comments as a')
                ->join('dynamic b', 'b.id=a.dynamic_id', 'left')
                ->where('a.id', $content_id)
                ->select(['b.user_id as p_user', 'a.user_id'])
                ->first();

            $user = $user ? (array) $user : [];
            if (empty($user)) {
                return error(\Hyperf\Translation\trans('params.userEmpty'));
            }

            if (!in_array($user_id, [$user['p_user'], $user['user_id']])) {
                return error(\Hyperf\Translation\trans('params.error'), '');
            }

            $result = Db::table('dynamic_comments')->where('id', $content_id)->delete();

            if ($result !== false) {
                Db::table('dynamic_cmt')->where('comments_id', $content_id)->delete();
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return $result !== false
            ? success(\Hyperf\Translation\trans('params.success'), '')
            : error(\Hyperf\Translation\trans('params.error'), '');
    }


    //删除帖子
    public function delete_dynamic(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $dynamic_id = $this->validateNumericParam($req->input('dynamic_id'));

            // 获取动态信息并验证权限
            $info = Db::table('dynamic')
                ->where('id', $dynamic_id)
                ->select('user_id', 'have_source', 'great_num', 'comments_num')
                ->first();

            if (!$info) {
                return error(\Hyperf\Translation\trans('params.userEmpty'));
            }
            $info = (array) $info;

            if ($info['user_id'] != $user_id) {
                return error(\Hyperf\Translation\trans('params.error'));
            }

            // 执行删除操作
            $this->deleteDynamicAndRelated($dynamic_id, $user_id, $info);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), '');
    }

    /**
     * 删除动态及相关数据
     */
    private function deleteDynamicAndRelated(int $dynamic_id, int $user_id, array $info): void
    {
        // 删除主记录
        $result = Db::table('dynamic')->where('id', $dynamic_id)->delete();

        if ($result === false) {
            throw new \Exception(\Hyperf\Translation\trans('params.error'));
        }

        // 删除相关数据
        Db::table('dynamic_comments')->where('dynamic_id', $dynamic_id)->delete();
        Db::table('dynamic_great')->where('dynamic_id', $dynamic_id)->delete();
        Db::table('dynamic_img')->where('dynamic_id', $dynamic_id)->delete();

        // 更新用户统计
        Db::table('user_base')->where('user_id', $user_id)->decrement('dynamic_num', 1);

        if ($info['great_num'] > 0) {
            Db::table('user_base')->where('user_id', $user_id)->decrement('great_num', $info['great_num']);
        }

        if ($info['comments_num'] > 0) {
            Db::table('user_base')->where('user_id', $user_id)->decrement('comment_num', $info['comments_num']);
        }
    }


    //评论我的
    public function cmt_me(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);

            $num = Db::table('dynamic_notice')->where('to_id', $user_id)->count();

            if ($num > 0) {
                $list = $this->getCommentNoticeList(
                    $user_id,
                    $pagination['page'],
                    $pagination['limit']
                );
                $list = $this->processCommentNoticeList($list);
                $page_num = ceil($num / $pagination['limit']);
            } else {
                $list = [];
                $page_num = 1;
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success(\Hyperf\Translation\trans('params.success'), [
            'num' => $num,
            'page_num' => $page_num,
            'limit' => $pagination['limit'],
            'list' => $list
        ]);
    }

    /**
     * 获取评论通知列表
     */
    private function getCommentNoticeList(int $user_id, int $page, int $limit): array
    {
        return Db::table('dynamic_notice as a')
            ->join('dynamic b', 'b.id=a.dynamic_id', 'left')
            ->where('a.to_id', $user_id)
            ->select(['a.*', 'b.user_id as dynamic_user', 'b.content'])
            ->orderByDesc('a.id')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->toArray();
    }

    /**
     * 处理评论通知列表数据
     */
    private function processCommentNoticeList(array $list): array
    {
        if (empty($list)) {
            return [];
        }

        // 收集所有需要的ID
        $userIds = [];
        $cmtIds = [];
        $commentIds = [];
        $dynamicIds = [];

        foreach ($list as $item) {
            $userIds[] = $item['from_id'];
            $userIds[] = $item['to_id'];
            $userIds[] = $item['dynamic_user'];
            $dynamicIds[] = $item['dynamic_id'];

            // 收集评论ID
            if ($item['type'] === 'comments') {
                $commentIds[] = $item['source_id'];
            } elseif ($item['type'] === 'cmt') {
                $cmtIds[] = $item['source_id'];
            }
        }

        // 批量获取数据
        $users = $this->getUsersBatch(array_unique($userIds));
        $cmtData = !empty($cmtIds) ? Db::table('dynamic_cmt')->whereIn('id', $cmtIds)->pluck('comments', 'id')->toArray() : [];
        $commentData = !empty($commentIds) ? Db::table('dynamic_comments')->whereIn('id', $commentIds)->pluck('comments', 'id')->toArray() : [];
        $imageMap = [];
        if (!empty($dynamicIds)) {
            $imageRows = Db::table('dynamic_img')
                ->whereIn('dynamic_id', array_unique($dynamicIds))
                ->select(['dynamic_id', 'image'])
                ->orderBy('id')
                ->get()
                ->toArray();
            foreach ($imageRows as $imageRow) {
                $imageRow = (array) $imageRow;
                $dynamicId = (int) ($imageRow['dynamic_id'] ?? 0);
                if ($dynamicId && !isset($imageMap[$dynamicId])) {
                    $imageMap[$dynamicId] = (string) ($imageRow['image'] ?? '');
                }
            }
        }

        // 处理每个项目
        foreach ($list as $index => $item) {
            $image = $imageMap[(int) $item['dynamic_id']] ?? '';
            $item['image'] = $image !== '' ? get_avatar($image) : '';
            $item['last_time'] = last_time($item['createtime']);
            $list[$index] = $this->enrichCommentNoticeItem($item, $users, $cmtData, $commentData);
        }

        return $list;
    }

    /**
     * 批量获取用户信息
     */
    private function getUsersBatch(array $userIds): array
    {
        $rows = Db::table('user')
            ->whereIn('id', $userIds)
            ->select(['id', 'nickname', 'avatar'])
            ->get()
            ->toArray();

        $users = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $users[(int) $row['id']] = [
                'nickname' => (string) ($row['nickname'] ?? ''),
                'avatar' => (string) ($row['avatar'] ?? ''),
            ];
        }
        return $users;
    }

    /**
     * 丰富评论通知项目数据
     */
    private function enrichCommentNoticeItem(array $item, array $users, array $cmtData, array $commentData): array
    {
        // 添加用户信息
        $item['from_user_name'] = $users[$item['from_id']]['nickname'] ?? '';
        $item['from_user_avatar'] = get_avatar($users[$item['from_id']]['avatar'] ?? '');

        $item['to_user_name'] = $users[$item['to_id']]['nickname'] ?? '';
        $item['to_user_avatar'] = get_avatar($users[$item['to_id']]['avatar'] ?? '');

        $item['dynamic_user_name'] = $users[$item['dynamic_user']]['nickname'] ?? '';
        $item['dynamic_user_avatar'] = get_avatar($users[$item['dynamic_user']]['avatar'] ?? '');

        // 添加内容信息
        if ($item['type'] === 'comments') {
            $item['the_content'] = $commentData[$item['source_id']] ?? '';
            $item['comments_id'] = $item['source_id'];
            $item['cmt_id'] = '';
        } elseif ($item['type'] === 'cmt') {
            $item['the_content'] = $cmtData[$item['source_id']] ?? '';
            $item['cmt_id'] = $item['source_id'];
            $item['comments_id'] = '';
        }

        return $item;
    }
}
