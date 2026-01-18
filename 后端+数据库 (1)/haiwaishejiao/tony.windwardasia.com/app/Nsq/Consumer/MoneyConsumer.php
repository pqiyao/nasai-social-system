<?php

declare(strict_types=1);

namespace App\Nsq\Consumer;

use Hyperf\Nsq\AbstractConsumer;
use Hyperf\Nsq\Annotation\Consumer;
use Hyperf\Nsq\Message;
use Hyperf\Nsq\Result;
use Hyperf\Redis\RedisFactory;
use Hyperf\Context\ApplicationContext;
use Hyperf\DbConnection\Db;
use App\Model\User as UserModel;

#[Consumer(topic: 'money', channel: 'haiwaishejiao', name: 'MoneyConsumer', nums: 1)]
class MoneyConsumer extends AbstractConsumer
{
    private $redis;
    private $prefix;
    private $partner_rates;

    public function __construct()
    {
        $container = ApplicationContext::getContainer();
        $this->redis = $container->get(RedisFactory::class)->get('default');
        $this->prefix = env('redis_prefix');
        $this->partner_rates = Db::table('partner_level')->pluck('rate', 'id');
    }

    public function isEnable(): bool
    {
        return true;
    }

    public function consume(Message $payload): ?string
    {
        $arr = json_decode($payload->getBody(), true);
        if (!is_array($arr) || ($arr['action'] ?? '') !== 'parent_get_money') {
            return Result::ACK;
        }

        $this->consumeCommission($arr);
        return Result::ACK;
    }

    private function consumeCommission(array $arr): void
    {
        $eventId = trim((string)($arr['event_id'] ?? ''));
        if ($eventId === '') {
            $this->parent_get_money($arr);
            return;
        }

        Db::transaction(function () use ($arr, $eventId) {
            $exists = Db::table('payment_event_log')
                ->where('provider', 'internal_outbox')
                ->where('event_id', $eventId)
                ->exists();
            if ($exists) {
                return;
            }

            try {
                Db::table('payment_event_log')->insert([
                    'provider' => 'internal_outbox',
                    'event_id' => $eventId,
                    'event_type' => 'commission',
                    'order_sn' => str_starts_with($eventId, 'commission:') ? substr($eventId, 11) : '',
                    'external_id' => '',
                    'status' => 'processing',
                    'error_message' => '',
                    'payload' => json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'received_at' => time(),
                    'processed_at' => 0,
                    'createtime' => time(),
                    'updatetime' => time(),
                ]);
            } catch (\Throwable $e) {
                if (Db::table('payment_event_log')
                    ->where('provider', 'internal_outbox')
                    ->where('event_id', $eventId)
                    ->exists()) {
                    return;
                }
                throw $e;
            }

            $this->parent_get_money($arr);
            Db::table('payment_event_log')
                ->where('provider', 'internal_outbox')
                ->where('event_id', $eventId)
                ->update([
                    'status' => 'processed',
                    'processed_at' => time(),
                    'updatetime' => time(),
                ]);
        });
    }

    public function parent_get_money($arr)
    {
        $eventId = trim((string)($arr['event_id'] ?? ''));
        $orderSn = str_starts_with($eventId, 'commission:') ? substr($eventId, 11) : '';
        if ($orderSn !== '' && Db::table('payment_risk_hold')
            ->where('order_sn', $orderSn)
            ->whereIn('status', ['open', 'lost', 'manual_review'])
            ->exists()) {
            return;
        }

        $config = $this->redis->hmget($this->prefix . 'global_config', ['money_rate', 'pu_parent_rate']);
        $money_rate = (float)($config['money_rate'] ?? $this->configValue('money_rate'));
        $normalParentRate = (float)($config['pu_parent_rate'] ?? $this->configValue('pu_parent_rate'));
        $num = (float)($arr['num'] ?? 0);
        $userId = (int)($arr['user_id'] ?? 0);
        if ($money_rate <= 0 || $num <= 0 || $userId <= 0) {
            return;
        }

        $user = Db::table('user')->where('user.id', $userId)
            ->leftJoin('user as b', 'b.id', '=', 'user.p_user')
            ->select('user.id', 'user.p_user', 'b.is_vip', 'b.partner_id', 'b.is_partner', 'b.partner_status', 'b.p_user as pp_user')
            ->first();

        if (!$user) {
            return;
        }
        $user = (array)$user;
        if (empty($user['p_user'])) {
            return;
        }

        $msg = $this->getTypeMessage((string)($arr['type'] ?? ''), $userId);
        $eventId = trim((string)($arr['event_id'] ?? ''));
        $orderSn = str_starts_with($eventId, 'commission:') ? substr($eventId, 11) : '';

        if ($user['partner_id'] && $user['is_partner'] && $user['partner_status'] == '2') {
            $this->processPartnerReward($user, $num, $money_rate, $msg, $orderSn);
        } else {
            $this->processNormalReward($user, $num, $money_rate, $normalParentRate, $msg, $orderSn);
        }
    }

    private function processPartnerReward($user, $num, $money_rate, $msg, string $orderSn)
    {
        $rate = (float)($this->partner_rates[$user['partner_id']] ?? 0);
        $p_money = sprintf("%.2f", $num * $rate * $money_rate * 0.0001);

        if ($p_money <= 0) {
            return;
        }

        if (!UserModel::money($p_money, $user['p_user'], $msg, '3')) {
            throw new \RuntimeException('parent commission credit failed');
        }
        $this->recordCommissionGrant($orderSn, (int)$user['p_user'], $p_money);
        $this->updateSonMoney($user['p_user'], $p_money);

        $this->processGrandparentReward($user['p_user'], $num, $money_rate, $p_money, $msg, '3', $orderSn);
    }

    private function processNormalReward($user, $num, $money_rate, $pu_parent_rate, $msg, string $orderSn)
    {
        $rate = $pu_parent_rate;
        $p_money = sprintf("%.2f", $num * $rate * $money_rate * 0.0001);

        if ($p_money <= 0) {
            return;
        }

        if ($user['is_vip'] != 'one') {
            $p_money = 0;
            return;
        }

        if (!UserModel::money($p_money, $user['p_user'], $msg, '2')) {
            throw new \RuntimeException('parent commission credit failed');
        }
        $this->recordCommissionGrant($orderSn, (int)$user['p_user'], $p_money);
        $this->updateSonMoney($user['p_user'], $p_money);

        $this->processGrandparentReward($user['p_user'], $num, $money_rate, $p_money, $msg, '2', $orderSn);
    }

    private function processGrandparentReward($parent_id, $num, $money_rate, $parent_money, $msg, $type, string $orderSn)
    {
        $p_user = Db::table('user')->where('id', $parent_id)->value('p_user');

        if (!$p_user) {
            return;
        }

        $pp_user = Db::table('user')
            ->where('id', $p_user)
            ->select('id', 'partner_id', 'is_partner', 'partner_status', 'son_money')
            ->first();

        $pp_user = $pp_user ? (array)$pp_user : [];
        if (!($pp_user['partner_id'] && $pp_user['is_partner'] && $pp_user['partner_status'] == '2')) {
            return;
        }

        $rate = (float)($this->partner_rates[$pp_user['partner_id']] ?? 0);
        $pp_money = sprintf("%.2f", $num * $rate * $money_rate * 0.0001);
        $pp_money = bcsub($pp_money, strval($parent_money), 2);

        if ($pp_money > 0) {
            if (!UserModel::money($pp_money, $pp_user['id'], $msg, $type)) {
                throw new \RuntimeException('grandparent commission credit failed');
            }
            $this->recordCommissionGrant($orderSn, (int)$pp_user['id'], $pp_money);
            $this->updateSonMoney($pp_user['id'], $pp_money);
        }
    }

    private function updateSonMoney($user_id, $money)
    {
        $user = Db::table('user')->where('id', $user_id)->select('id', 'son_money')->lockForUpdate()->first();
        if (!$user) {
            throw new \RuntimeException('commission user missing');
        }
        $user = (array)$user;
        $currentMoney = (string)($user['son_money'] ?? '0');
        Db::table('user')->where('id', $user_id)->update([
            'son_money' => bcadd($currentMoney, (string)$money, 2),
        ]);
    }

    private function recordCommissionGrant(string $orderSn, int $userId, $amount): void
    {
        if ($orderSn === '' || $userId <= 0 || bccomp((string)$amount, '0', 2) <= 0) {
            return;
        }

        Db::table('payment_asset_ledger')->insert([
            'order_sn' => $orderSn,
            'asset_type' => 'commission',
            'user_id' => $userId,
            'amount' => $amount,
            'snapshot' => null,
            'status' => 'granted',
            'createtime' => time(),
            'reversed_at' => 0,
        ]);
    }

    private function getTypeMessage($type, $user_id)
    {
        $messages = [
            'send_gift' => '团队送礼物奖励-',
            'unlock_chatup' => '团队解锁私聊奖励-',
            'unlock_wx' => '团队解锁微信奖励-',
            'look_photo' => '团队查看相册奖励-',
            'video_online' => '团队视频通话奖励-',
            'voice_online' => '团队语音通话奖励-',
            'buy_vip' => '团队会员购买奖励-',
            'recharge' => '团队钻石购买奖励-'
        ];

        return ($messages[$type] ?? '团队奖励-') . $user_id;
    }

    private function configValue(string $name): string
    {
        $value = Db::table('config')->where('name', $name)->value('value');
        return $value === null ? '0' : (string)$value;
    }

}
