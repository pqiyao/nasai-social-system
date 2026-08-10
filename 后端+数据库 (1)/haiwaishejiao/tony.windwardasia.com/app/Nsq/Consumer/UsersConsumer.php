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
use GuzzleHttp\Client;
use Hyperf\Guzzle\CoroutineHandler;
use GuzzleHttp\HandlerStack;
use Hyperf\Nsq\Nsq;
use App\Service\ChatDeliveryService;
use App\Service\ChatService;

#[Consumer(topic: 'users', channel: 'haiwaishejiao', name: 'UsersConsumer', nums: 1)]
class UsersConsumer extends AbstractConsumer
{
    private $redis;
    private $prefix;
    private $client;
    private $chatService;
    private $chatDeliveryService;

    public function __construct()
    {
        $container = ApplicationContext::getContainer();
        $this->redis = $container->get(RedisFactory::class)->get('default');
        $this->prefix = env('redis_prefix');

        $this->client = new Client([
            'handler' => HandlerStack::create(new CoroutineHandler()),
            'timeout' => 5,
            'swoole' => [
                'timeout' => 5,
                'socket_buffer_size' => 1024 * 1024 * 2,
            ],
        ]);

        $this->chatService = $container->get(ChatService::class);
        $this->chatDeliveryService = $container->get(ChatDeliveryService::class);
    }

    public function isEnable(): bool
    {
        return true;
    }

    public function consume(Message $payload): ?string
    {
        $arr = json_decode($payload->getBody(), true);
        if (!is_array($arr) || empty($arr['action'])) {
            return Result::DROP;
        }
        $arr['_nsq_message_id'] = $payload->getMessageId();

        $actions = [
            'city_lnglat' => fn() => $this->city_lnglat($arr),
            'head_upload' => fn() => $this->head_upload($arr),
            'photo_upload' => fn() => $this->photo_upload($arr),
            'imgs_upload' => fn() => $this->imgs_upload($arr),
            'hellow_project' => fn() => $this->hellow_project($arr),
            'hellow_user' => fn() => $this->hellow_user($arr),
            'visit_user' => fn() => $this->visit_user($arr)
        ];

        if (isset($actions[$arr['action']])) {
            try {
                $actions[$arr['action']]();
            } catch (\Throwable $e) {
                if (in_array($arr['action'], ['hellow_project', 'hellow_user'], true)) {
                    error_log(sprintf(
                        'NSQ auto greeting failed action=%s attempt=%d error=%s',
                        $arr['action'],
                        (int)$payload->getAttempts(),
                        mb_substr($e->getMessage(), 0, 300, 'UTF-8')
                    ));
                    return (int)$payload->getAttempts() >= 8 ? Result::DROP : Result::REQUEUE;
                }
                throw $e;
            }
        }

        return Result::ACK;
    }
    
    public function city_lnglat($arr)
    {
        $name = $arr['point_city'];
        $user_id = $arr['user_id'];

        $response = $this->client->get('https://restapi.amap.com/v3/geocode/geo', [
            'query' => ['address' => $name, 'key' => amap_server_key()],
        ]);

        if ($response->getStatusCode() !== 200) {
            return;
        }

        $data = json_decode($response->getBody()->getContents(), true);

        if (!isset($data['geocodes'][0]['location'])) {
            return;
        }

        $location_parts = explode(',', $data['geocodes'][0]['location']);
        $lng_lat = rand_lnglat($location_parts[0], $location_parts[1]);

        if ($lng_lat['lng'] && $lng_lat['lat']) {
            Db::table('user')->where('id', $user_id)->update([
                'master_city' => $name,
                'lng' => $lng_lat['lng'],
                'lat' => $lng_lat['lat'],
                'point_province' => $data['geocodes'][0]['province']
            ]);
        }
    }

    public function head_upload($arr)
    {
        $user_id = $arr['user_id'];
        $head = $arr['head'];
        $imgs = '';

        if (!empty($arr['imgs'])) {
            $img_list = explode(',', $arr['imgs']);
            $img_arr = array_map(function ($img) {
                return strpos($img, '.') === 0 ? substr($img, 1) : $img;
            }, $img_list);
            $imgs = implode(',', $img_arr);
        }

        if (strpos($head, '.') === 0) {
            $head = substr($head, 1);
        }

        $this->client->get(env('uri') . "api/index/upload_head?user_id={$user_id}&head={$head}&imgs={$imgs}");
    }
    public function photo_upload($arr)
    {
        $user_id = $arr['user_id'];
        $imgs = explode(',', $arr['imgs']);

        $img_arr = array_map(function ($img) {
            return strpos($img, '.') === 0 ? substr($img, 1) : $img;
        }, $imgs);

        $imgs_str = implode(',', $img_arr);
        $this->client->get(env('uri') . "api/index/upload_photo?user_id={$user_id}&imgs={$imgs_str}");
    }

    public function imgs_upload($arr)
    {
        $imgs = $arr['imgs'];
        $this->client->get(env('uri') . 'api/index/imgs_upload?imgs=' . $imgs);
    }
    public function hellow_project($arr)
    {
        $plan = $this->greetingPlan($arr);

        $container = ApplicationContext::getContainer();
        $nsq = $container->get(Nsq::class);
        foreach ($plan as $item) {
            $nsq->publish('users', json_encode($item['message']), (int)$item['delay']);
        }
    }
    public function hellow_user($arr)
    {
        $clientMsgId = (string)($arr['client_msg_id'] ?? '');
        if ($clientMsgId === '') {
            $clientMsgId = $this->greetingMessageId(
                (string)($arr['_nsq_message_id'] ?? ''),
                (int)$arr['from_id'],
                (int)$arr['to_id'],
                0
            );
        }
        $this->send_msg($arr['from_id'], $arr['to_id'], $arr['con'], $clientMsgId);
    }

    private function send_msg($from_id, $to_id, $data, string $clientMsgId)
    {
        $message = $this->chatService->createTrustedMessage(
            (int)$from_id,
            (int)$to_id,
            'text',
            $clientMsgId,
            ['text' => (string)$data],
            (string)$data,
            ['source' => 'nsq_auto_greeting']
        );

        if (empty($message['_deduplicated'])) {
            $this->chatDeliveryService->deliverMessage($message);
        }
    }

    private function greetingMessageId(string $sourceId, int $fromId, int $toId, int $index): string
    {
        return 'auto_greeting_' . substr(hash('sha256', $sourceId . ':' . $fromId . ':' . $toId . ':' . $index), 0, 48);
    }

    private function greetingPlan(array $arr): array
    {
        $sourceId = (string)($arr['_nsq_message_id'] ?? '');
        $cacheKey = $this->prefix . 'auto_greeting_plan:' . $sourceId;
        $cached = $this->redis->get($cacheKey);
        if ($cached) {
            $plan = json_decode((string)$cached, true);
            if (is_array($plan)) {
                return $plan;
            }
        }

        $times = mt_rand(3, 5);
        $userIds = Db::table('user')
            ->where('point_city', $arr['city'])
            ->where('forever_on', '1')
            ->inRandomOrder()
            ->limit($times)
            ->pluck('id')
            ->toArray();
        $key = $arr['gender'] == '2' ? 'greeting_x' : 'greeting_y';
        $delays = rand_time_point(0, 3600, count($userIds));
        sort($delays);
        $plan = [];
        foreach ($userIds as $index => $fromId) {
            $plan[] = [
                'delay' => (int)($delays[$index] ?? 0),
                'message' => [
                    'action' => 'hellow_user',
                    'from_id' => (int)$fromId,
                    'to_id' => (int)$arr['user_id'],
                    'con' => (string)$this->redis->srandmember($this->prefix . $key),
                    'client_msg_id' => $this->greetingMessageId($sourceId, (int)$fromId, (int)$arr['user_id'], $index),
                ],
            ];
        }
        $this->redis->setex($cacheKey, 172800, json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $plan;
    }

    public function visit_user($arr)
    {
        $user_id = $arr['from_id'];
        $uid = $arr['to_id'];
        $current_time = time();

        $existing_visit = Db::table('visit')
            ->where('from_id', $user_id)
            ->where('to_id', $uid)
            ->first();

        if ($existing_visit) {
            Db::table('visit')->where('id', $existing_visit['id'])->update([
                'createtime' => $current_time,
                'total_num' => $existing_visit['total_num'] + 1
            ]);
        } else {
            Db::table('visit')->insert([
                'from_id' => $user_id,
                'to_id' => $uid,
                'createtime' => $current_time,
                'total_num' => 1
            ]);
        }

        Db::table('user_base')->where('user_id', $uid)->increment('visit_num', 1);
    }
}
