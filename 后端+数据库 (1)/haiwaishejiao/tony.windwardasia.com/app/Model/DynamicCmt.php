<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;
use Hyperf\DbConnection\Db;
use Hyperf\Utils\ApplicationContext;

/**
 * @property int $id
 * @property int $comments_id
 * @property int $dynamic_id
 * @property int $user_id
 * @property int $to_user
 * @property string $comments
 * @property int $createtime
 */
class DynamicCmt extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'dynamic_cmt';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = [
        'id' => 'integer',
        'comments_id' => 'integer',
        'dynamic_id' => 'integer',
        'user_id' => 'integer',
        'to_user' => 'integer',
        'createtime' => 'integer'
    ];

    public bool $timestamps = false;

    /**
     * 回复评论
     */
    public static function comment_cmt($user_id, $to_user, $cmt_id, $comments)
    {
        // 检查评论是否存在
        $comment = Db::table('dynamic_comments')->where('id', $cmt_id)->first();
        if (!$comment) {
            return ['msg' => \Hyperf\Translation\trans('params.feedDelete'), 'code' => 0];
        }
        $comment = (array)$comment;
        $dynamicId = (int)$comment['dynamic_id'];
        $targetUserId = (int)$to_user;
        $commentOwnerId = (int)$comment['user_id'];
        if ($targetUserId !== $commentOwnerId) {
            $targetParticipated = Db::table('dynamic_cmt')
                ->where('comments_id', $cmt_id)
                ->where('user_id', $targetUserId)
                ->exists();
            if (!$targetParticipated) {
                return ['msg' => \Hyperf\Translation\trans('params.userEmpty'), 'code' => 0];
            }
        }

        // 插入回复
        $add = [
            'comments_id' => $cmt_id,
            'dynamic_id' => $dynamicId,
            'user_id' => $user_id,
            'to_user' => $targetUserId,
            'comments' => $comments,
            'createtime' => time()
        ];

        try {
            Db::transaction(function () use ($add, $cmt_id, $user_id, $targetUserId, $dynamicId) {
                $replyId = (int)Db::table('dynamic_cmt')->insertGetId($add);
                Db::table('dynamic_comments')->where('id', $cmt_id)->increment('cmt_num', 1);

                if ($targetUserId > 0 && $targetUserId !== (int)$user_id) {
                    Db::table('dynamic_notice')->insert([
                        'from_id' => (int)$user_id,
                        'to_id' => $targetUserId,
                        'type' => 'cmt',
                        'source_id' => $replyId,
                        'dynamic_id' => $dynamicId,
                        'createtime' => time(),
                    ]);
                }
            });

            return ['msg' => \Hyperf\Translation\trans('params.success'), 'code' => 1];
        } catch (\Throwable $e) {
            return ['msg' => \Hyperf\Translation\trans('params.error'), 'code' => 0];
        }
    }

    /**
     * 获取某评论的回复列表
     */
    public static function cmt_list($comments_id, $page, $limit)
    {
        $list = self::query()
            ->leftJoin('user', 'user.id', '=', 'dynamic_cmt.user_id')
            ->leftJoin('user as to_user', 'to_user.id', '=', 'dynamic_cmt.to_user')
            ->where('comments_id', $comments_id)
            ->select(
                'dynamic_cmt.id as cmt_id',
                'dynamic_cmt.user_id',
                'dynamic_cmt.to_user',
                'dynamic_cmt.comments',
                'dynamic_cmt.createtime',
                'user.nickname',
                'user.avatar',
                'user.is_vip',
                'user.is_auth',
                'user.girl_switch',
                'to_user.nickname as to_nickname',
                'to_user.avatar as to_avatar'
            )
            ->orderBy('dynamic_cmt.id', 'desc')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get();

        if ($list) {
            $list = $list->toArray();
            
            foreach ($list as $index => $item) {
                $list[$index]['avatar'] = get_avatar($item['avatar']);
                $list[$index]['to_avatar'] = get_avatar($item['to_avatar']);
                $list[$index]['time_date'] = date('Y-m-d H:i', $item['createtime']);
            }
        } else {
            $list = [];
        }

        return ['list' => $list];
    }
}
