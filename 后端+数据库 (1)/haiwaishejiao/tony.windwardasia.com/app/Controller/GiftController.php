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
use App\Model\Gift;
use App\Model\GiftLog;
use App\Model\GiftCount;
use App\Service\ChatDeliveryService;
use App\Service\ChatService;
use App\Service\PaymentOutboxService;

use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

#[AutoController]
#[Middlewares([TokenMiddleware::class])]
class GiftController extends AbstractController
{
    #[Inject]
    private Redis $redis;
    #[Inject]
    private ChatService $chatService;
    #[Inject]
    private ChatDeliveryService $chatDeliveryService;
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
    private function validateNumericParam($value, string $errorKey = 'params.codeError'): int
    {
        $normalized = trim((string)$value);
        if ($normalized === '' || !preg_match('/^\d+$/', $normalized)) {
            throw new \Exception(\Hyperf\Translation\trans($errorKey));
        }
        $parsed = (int)$normalized;
        if ($parsed <= 0) {
            throw new \Exception(\Hyperf\Translation\trans($errorKey));
        }
        return $parsed;
    }

    /**
     * 获取分页参数
     */
    private function getPaginationParams(RequestInterface $req, int $defaultLimit = 10): array
    {
        $page = $req->input('page', '1');
        return [
            'page' => is_num($page) ? (int) $page : 1,
            'limit' => $defaultLimit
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

    private function updateGiftCount($user_id, $gift_id, $num, $total, $be_send): void
    {
        $inserted = Db::table('gift_count')->insertOrIgnore([
            'user_id' => $user_id,
            'gift_id' => $gift_id,
            'num' => $num,
            'total_price' => $total,
            'be_send' => $be_send
        ]);
        if ((int)$inserted === 0) {
            $query = Db::table('gift_count')
                ->where('user_id', $user_id)
                ->where('gift_id', $gift_id)
                ->where('be_send', $be_send);
            $query->increment('num', $num);
            $query->increment('total_price', $total);
        }
    }

    /**
     * 处理多语言名称
     */
    private function processLanguageName(array &$item, string $lang): void
    {
        switch ($lang) {
            case 'zh-hk':
                $item['name'] = $item['hk_name'];
                break;
            case 'ko':
                $item['name'] = $item['ko_name'];
                break;
            case 'ja':
                $item['name'] = $item['ja_name'];
                break;
            case 'en':
                $item['name'] = $item['en_name'];
                break;
            case 'de':
                $item['name'] = $item['de_name'];
                break;
            case 'fr':
                $item['name'] = $item['fr_name'];
                break;
        }
    }

    /**
     * 获取用户别名
     */
    private function getUserAlias(int $user_id, int $target_id): string
    {
        $prefix = env('redis_prefix');
        $alias_name = $this->redis->hget("{$prefix}alias_user_{$user_id}", "{$target_id}");
        return $alias_name === false ? '' : $alias_name;
    }

    /**
     * 处理礼物日志列表
     */
    private function processGiftLogList(array $list, int $user_id, string $lang): array
    {
        if (empty($list)) {
            return [];
        }

        // 处理语言和图片
        foreach ($list as &$item) {
            $this->processLanguageName($item, $lang);
            if (isset($item['image'])) {
                $item['image'] = get_avatar($item['image']);
            }
        }

        // 收集用户ID
        $ids = [];
        foreach ($list as $item) {
            if ($item['from_id'] == $user_id) {
                $ids[] = $item['to_id'];
            } else {
                $ids[] = $item['from_id'];
            }
        }

        // 获取用户昵称
        $nicknames = User::query()->whereIn('id', $ids)->pluck('nickname', 'id');

        // 处理每个记录
        foreach ($list as &$item) {
            $item['createtime_attr'] = date('Y-m-d H:i:s', $item['createtime']);

            if ($item['from_id'] == $user_id) {
                $item['nickname'] = $nicknames[$item['to_id']] ?? '';
                $item['text'] = \Hyperf\Translation\trans('params.send') . $item['name'] . \Hyperf\Translation\trans('params.pay') . $item['total_price'] . \Hyperf\Translation\trans('params.diamond');
                $item['alias_name'] = $this->getUserAlias($user_id, $item['to_id']);
            } else {
                $item['nickname'] = $nicknames[$item['from_id']] ?? '';
                $item['text'] = \Hyperf\Translation\trans('params.get') . $item['name'] . \Hyperf\Translation\trans('params.earnings') . $item['actual_money'] . \Hyperf\Translation\trans('params.commission');
                $item['alias_name'] = $this->getUserAlias($user_id, $item['from_id']);
            }
        }

        return $list;
    }

    //礼物列表
    public function all_gift_list(RequestInterface $req)
    {
        $pagination = $this->getPaginationParams($req, 100);
        $kind = $req->input('kind', '1');
        $header = $req->getHeaders();
        $lang = $header['accept-language'][0] ?? 'zh-cn';

        $list = Gift::query()
            ->where('on_switch', 1)
            ->where('kind', $kind)
            ->select('id', 'name', 'image', 'file', 'price', 'ko_name', 'ja_name', 'de_name', 'fr_name', 'hk_name', 'en_name')
            ->orderBy('weigh', 'desc')
            ->offset(($pagination['page'] - 1) * $pagination['limit'])
            ->limit($pagination['limit'])
            ->get();

        if ($list->isEmpty()) {
            return success('', []);
        }

        $list = $list->toArray();
        foreach ($list as &$item) {
            $this->processLanguageName($item, $lang);
            $item['image'] = get_avatar($item['image']);
            $item['file'] = get_avatar($item['file']);
        }

        return success('', $list);
    }


    //赠送礼物
    public function send_gift(RequestInterface $req)
    {
        $quotaReserved = false;
        $user_id = 0;
        try {
            $user_id = $this->validateUser();
            $gift_id = $this->validateNumericParam($req->input('gift_id', ''), 'params.giftError');
            $friend_id = $this->validateNumericParam($req->input('friend_id', ''), 'params.getGiftError');
            $num = $this->validateNumericParam($req->input('num', '1'));
            if ($num <= 0) {
                throw new \InvalidArgumentException('invalid gift quantity');
            }
            $requestId = trim((string)$req->input('request_id', ''));
            if ($requestId === '') {
                $requestId = 'gift_' . $user_id . '_' . bin2hex(random_bytes(16));
            }
            if (strlen($requestId) > 80 || !preg_match('/^[a-zA-Z0-9_.:-]+$/', $requestId)) {
                throw new \InvalidArgumentException('invalid gift request id');
            }
            if ($user_id === $friend_id) {
                return error('invalid receiver', (object)[]);
            }

            $gift = Db::table('gift')->where('id', $gift_id)->where('on_switch', 1)->first();
            if (!$gift) {
                return error(\Hyperf\Translation\trans('params.giftNotExist'), (object)[]);
            }
            $gift = (array)$gift;
            $price = (int)($gift['price'] ?? 0);
            if ($price <= 0 || $num > intdiv(PHP_INT_MAX, $price)) {
                throw new \InvalidArgumentException('invalid gift total');
            }
            $total = $price * $num;

            $existingGift = Db::table('gift_log')
                ->where('from_id', $user_id)
                ->where('request_id', $requestId)
                ->first();
            if ($existingGift) {
                return success(Hyperf\Translation\trans('params.success'), [
                    'gift_log_id' => (int)((array)$existingGift)['id'],
                    'request_id' => $requestId,
                    'deduplicated' => true,
                ]);
            }

            $quotaReserved = $this->chatService->reserveSendQuota($user_id, $friend_id, 'liwu');

            $result = Db::transaction(function () use ($user_id, $friend_id, $gift_id, $num, $gift, $total, $requestId) {
                $existing = Db::table('gift_log')
                    ->where('from_id', $user_id)
                    ->where('request_id', $requestId)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return [
                        'gift_log_id' => (int)((array)$existing)['id'],
                        'request_id' => $requestId,
                        'deduplicated' => true,
                        'chat_message' => [],
                    ];
                }

                // Lock both asset rows in a deterministic order. Otherwise two
                // users sending gifts to each other can deadlock on opposite
                // lock order (sender -> receiver vs receiver -> sender).
                $lockIds = [$user_id, $friend_id];
                sort($lockIds, SORT_NUMERIC);
                $lockedUsers = [];
                foreach ($lockIds as $lockId) {
                    $locked = Db::table('user')->where('id', $lockId)->lockForUpdate()->first();
                    if (!$locked) {
                        throw new \RuntimeException(\Hyperf\Translation\trans('params.otherEmpty'));
                    }
                    $lockedUsers[$lockId] = (array)$locked;
                }
                $sender = $lockedUsers[$user_id];
                $receiver = $lockedUsers[$friend_id];
                if (!$sender || !$receiver) {
                    throw new \RuntimeException(\Hyperf\Translation\trans('params.otherEmpty'));
                }
                $score = (int)($sender['score'] ?? 0);
                $beforeMoney = (float)($receiver['money'] ?? 0);
                if ($total > $score) {
                    throw new \RuntimeException(\Hyperf\Translation\trans('params.balanceError'), 10005);
                }

                $rate = (float)$this->redis->hget((string)env('redis_prefix', '') . 'global_config', 'money_rate');
                if ($rate <= 0) {
                    $rate = (float)$this->redis->hget('global_config', 'money_rate');
                }
                $money = $total * $rate * 0.01;
                $now = time();

                Db::table('user')->where('id', $user_id)->decrement('score', $total);
                if (bccomp(strval($money), '0', 2) === 1) {
                    Db::table('user')->where('id', $friend_id)->increment('money', $money);
                }

                Db::table('user_score_log')->insert([
                    'user_id' => $user_id,
                    'score' => -$total,
                    'before' => $score,
                    'after' => $score - $total,
                    'memo' => '送礼物',
                    'createtime' => $now,
                ]);
                Db::table('user_money_log')->insert([
                    'user_id' => $friend_id,
                    'money' => $money,
                    'before' => $beforeMoney,
                    'after' => $beforeMoney + $money,
                    'memo' => '收到礼物提成',
                    'createtime' => $now,
                ]);
                $giftLogId = (int)Db::table('gift_log')->insertGetId([
                    'from_id' => $user_id,
                    'to_id' => $friend_id,
                    'gift_id' => $gift_id,
                    'num' => $num,
                    'gift_price' => $gift['price'],
                    'total_price' => $total,
                    'kind' => $gift['kind'] ?? 0,
                    'request_id' => $requestId,
                    'createtime' => $now,
                    'actual_money' => $money
                ]);

                $this->updateGiftCount($friend_id, $gift_id, $num, $total, '2');
                $this->updateGiftCount($user_id, $gift_id, $num, $total, '1');

                $outboxOrderSn = 'GIFT' . $giftLogId;
                $dedupeKey = 'commission:gift:' . $giftLogId;
                $this->paymentOutbox->enqueue($dedupeKey, $outboxOrderSn, 'commission', 'money', [
                    'event_id' => $dedupeKey,
                    'action' => 'parent_get_money',
                    'user_id' => $user_id,
                    'num' => $total,
                    'type' => 'send_gift',
                ]);

                $message = $this->chatService->createTrustedMessage(
                    $user_id,
                    $friend_id,
                    'liwu',
                    'gift_log_' . $giftLogId,
                    [
                        'gift_id' => $gift_id,
                        'gift_log_id' => $giftLogId,
                        'num' => $num,
                        'price' => $gift['price'],
                        'total_price' => $total,
                        'kind' => $gift['kind'] ?? 0,
                        'name' => (string)($gift['name'] ?? ''),
                        'imageUrl' => get_avatar((string)($gift['image'] ?? '')),
                        'svgaUrl' => get_avatar((string)($gift['file'] ?? '')),
                    ],
                    '送你一个礼物',
                    ['source' => 'gift_send']
                );

                return [
                    'score' => $score - $total,
                    'gift_log_id' => $giftLogId,
                    'request_id' => $requestId,
                    'outbox_order_sn' => $outboxOrderSn,
                    'chat_message' => $message,
                ];
            });
            $quotaReserved = false;

            if (!empty($result['deduplicated'])) {
                return success(\Hyperf\Translation\trans('params.success'), $result);
            }

            try {
                $this->paymentOutbox->dispatch((string)$result['outbox_order_sn'], 10);
            } catch (\Throwable $e) {
                error_log('gift commission dispatch deferred: ' . $e->getMessage());
            }

            if (empty($result['chat_message']['_deduplicated'])) {
                try {
                    $this->chatDeliveryService->deliverMessage($result['chat_message']);
                } catch (\Throwable $e) {
                }
            }

            return success(\Hyperf\Translation\trans('params.success'), $result);
        } catch (\Exception $e) {
            if ($quotaReserved) {
                $this->chatService->releaseSendQuota($user_id);
            }
            // A concurrent retry can win the unique (sender, request_id)
            // insert between the pre-check and the transaction. Treat that
            // race as the same successful idempotent request.
            $existingAfterRace = $user_id > 0 && isset($requestId)
                ? Db::table('gift_log')->where('from_id', $user_id)->where('request_id', $requestId)->first()
                : null;
            if ($existingAfterRace) {
                return success(\Hyperf\Translation\trans('params.success'), [
                    'gift_log_id' => (int)((array)$existingAfterRace)['id'],
                    'request_id' => $requestId,
                    'deduplicated' => true,
                ]);
            }
            return $this->handleException($e);
        }

    }


    //与我有关的礼物统计
    public function gift_count(RequestInterface $req)
    {
        $be_send = $req->input('be_send', '1');
        $uid = $req->input('uid', '1');
        $header = $req->getHeaders();
        $lang = $header['accept-language'][0] ?? 'zh-cn';

        if (!in_array($be_send, ['1', '2'])) {
            $be_send = '1';
        }

        $list = GiftCount::query()
            ->where('user_id', $uid)
            ->where('be_send', $be_send)
            ->leftJoin('gift', 'gift.id', '=', 'gift_count.gift_id')
            ->select('name', 'image', 'num', 'ko_name', 'ja_name', 'hk_name', 'en_name', 'de_name', 'fr_name', 'price')
            ->get();

        if ($list->isEmpty()) {
            return success('', []);
        }

        $list = $list->toArray();
        foreach ($list as &$item) {
            $this->processLanguageName($item, $lang);
            $item['image'] = get_avatar($item['image']);
        }

        return success('', $list);
    }

    //我的收礼物记录 []
    public function gift_log_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);
            $header = $req->getHeaders();
            $lang = $header['accept-language'][0] ?? 'zh-cn';

            $list = GiftLog::query()
                ->select('from_id', 'to_id', 'gift_id', 'total_price', 'actual_money', 'name', 'createtime', 'ko_name', 'ja_name', 'hk_name', 'en_name', 'de_name', 'fr_name')
                ->leftJoin('gift', 'gift.id', '=', 'gift_log.gift_id')
                ->where(function ($sql) use ($user_id) {
                    $sql->where('from_id', $user_id)->orWhere('to_id', $user_id);
                })
                ->orderBy('gift_log.id', 'desc')
                ->offset(($pagination['page'] - 1) * $pagination['limit'])
                ->limit($pagination['limit'])
                ->get();

            if ($list->isEmpty()) {
                return success('', []);
            }

            $list = $this->processGiftLogList($list->toArray(), $user_id, $lang);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $list);
    }
    
    //我的收礼物记录 []
    public function gifts_log_list(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $pagination = $this->getPaginationParams($req);
            $header = $req->getHeaders();
            $lang = $header['accept-language'][0] ?? 'zh-cn';
            $type = $req->input('type');

            $list = GiftLog::query()
                ->leftJoin('gift', 'gift.id', '=', 'gift_log.gift_id')
                ->select('from_id', 'to_id', 'gift_id', 'total_price', 'actual_money', 'name', 'createtime', 'ko_name', 'ja_name', 'hk_name', 'en_name', 'de_name', 'fr_name', 'image')
                ->where(function ($sql) use ($user_id, $type) {
                    if ($type == 1) {
                        $sql->where('from_id', $user_id);
                    } else {
                        $sql->where('to_id', $user_id);
                    }
                    $sql->whereIn('gift_log.kind', [2, 3]);
                })
                ->orderBy('gift_log.id', 'desc')
                ->offset(($pagination['page'] - 1) * $pagination['limit'])
                ->limit($pagination['limit'])
                ->get();

            if ($list->isEmpty()) {
                return success('', []);
            }

            $list = $this->processGiftLogList($list->toArray(), $user_id, $lang);

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $list);
    }
    
    


    //我的有效人数和历史收益
    public function my_son_num(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();
            $info = User::query()
                ->where('id', $user_id)
                ->select('son_money', 'son_num', 'money', 'score', 'ice_score', 'from_score', 'son_score')
                ->first();

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $info);
    }

    //邀请排行榜
    public function son_desc(RequestInterface $req)
    {
        try {
            $user_id = $this->validateUser();

            $list = User::query()
                ->orderBy('son_money', 'desc')
                ->limit(10)
                ->select('id as user_id', 'nickname', 'avatar', 'son_money', 'son_num', 'partner_id', 'partner_status', 'is_partner')
                ->get();

            if ($list->isEmpty()) {
                return success('', []);
            }

            $partner_level = Db::table("partner_level")
                ->selectRaw("id,name")
                ->get()
                ->keyBy("id")
                ->toArray();

            foreach ($list as $index => &$item) {
                $item['avatar'] = get_avatar($item['avatar']);
                $item['sort'] = $index + 1;
                $item['alias_name'] = $this->getUserAlias($user_id, $item['user_id']);

                // 处理昵称脱敏
                $strlen = mb_strlen($item['nickname'], 'UTF-8');
                if ($strlen > 1) {
                    $firstStr = mb_substr($item['nickname'], 0, 1, 'UTF-8');
                    $lastStr = mb_substr($item['nickname'], -1, 1, 'UTF-8');
                    $item['nickname'] = $strlen == 2
                        ? $firstStr . str_repeat('*', max(0, $strlen - 1))
                        : $firstStr . str_repeat("*", max(0, $strlen - 2)) . $lastStr;
                }

                // 处理合伙人状态
                if ($item["is_partner"] == 1 && $item["partner_status"] == 2 && $item["partner_id"]) {
                    $item["partner_id_text"] = $partner_level[$item["partner_id"]]["name"] ?? \Hyperf\Translation\trans('params.expired');
                } else {
                    $item["partner_id_text"] = '--';
                }
            }

        } catch (\Exception $e) {
            return $this->handleException($e);
        }

        return success('', $list);
    }


}
