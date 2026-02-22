<?php

namespace app\common\library;

use think\Db;
use think\Exception;

/**
 * 虚拟币 / 人工核账收款配置（支付链接或收款码）。
 */
class CryptoPaymentConfig
{
    public const GROUP = 'crypto_payment';

    public static function ensure(): void
    {
        $configs = [
            [
                'name' => 'crypto_pay_enabled',
                'title' => '启用虚拟币收款',
                'tip' => '开启后 APP/H5 收银台显示「虚拟币支付」入口，用户转账后由客服人工核账。',
                'type' => 'radio',
                'value' => '0',
                'content' => '{"0":"关闭","1":"开启"}',
            ],
            [
                'name' => 'crypto_pay_type',
                'title' => '展示方式',
                'tip' => '支付链接：跳转外部页；收款码：展示二维码图片，可长按保存。',
                'type' => 'radio',
                'value' => 'link',
                'content' => '{"link":"支付链接","qrcode":"收款码图片"}',
            ],
            [
                'name' => 'crypto_pay_title',
                'title' => '收款方式名称',
                'tip' => '如 USDT-TRC20、BTC、银行转账等，展示给用户。',
                'type' => 'string',
                'value' => 'USDT',
            ],
            [
                'name' => 'crypto_pay_link',
                'title' => '支付链接',
                'tip' => '展示方式为「支付链接」时必填，须以 http:// 或 https:// 开头。',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'crypto_pay_qrcode',
                'title' => '收款码图片',
                'tip' => '展示方式为「收款码图片」时必填，建议上传清晰二维码。',
                'type' => 'image',
                'value' => '',
            ],
            [
                'name' => 'crypto_pay_remark',
                'title' => '用户提示文案',
                'tip' => '展示在收款页，说明金额、链类型、转账后联系客服等。',
                'type' => 'text',
                'value' => '请按订单金额转账，转账完成后请联系客服并提供订单号，人工核账后到账。',
            ],
        ];

        foreach ($configs as $config) {
            self::upsertConfig($config);
        }

        self::ensureConfigGroupLabel();
    }

    /**
     * 保存前校验虚拟币收款配置。
     *
     * @param array $row POST row/a
     * @throws Exception
     */
    public static function validateBeforeSave(array $row): void
    {
        if (!array_key_exists('crypto_pay_enabled', $row)) {
            return;
        }

        $enabled = (string)($row['crypto_pay_enabled'] ?? '0') === '1';
        if (!$enabled) {
            return;
        }

        $type = strtolower(trim((string)($row['crypto_pay_type'] ?? 'link')));
        if (!in_array($type, ['link', 'qrcode'], true)) {
            throw new Exception('虚拟币展示方式无效');
        }

        if ($type === 'link') {
            $link = trim((string)($row['crypto_pay_link'] ?? ''));
            if ($link === '') {
                $link = trim((string)Db::name('config')->where('name', 'crypto_pay_link')->value('value'));
            }
            if ($link === '' || !preg_match('#^https?://#i', $link)) {
                throw new Exception('启用虚拟币收款且选择支付链接时，须填写有效的 http(s) 支付链接');
            }
        }

        if ($type === 'qrcode') {
            $qrcode = trim((string)($row['crypto_pay_qrcode'] ?? ''));
            if ($qrcode === '') {
                $qrcode = trim((string)Db::name('config')->where('name', 'crypto_pay_qrcode')->value('value'));
            }
            if ($qrcode === '') {
                throw new Exception('启用虚拟币收款且选择收款码时，须上传收款码图片');
            }
        }
    }

    private static function ensureConfigGroupLabel(): void
    {
        $row = Db::name('config')->where('name', 'configgroup')->find();
        if (!$row) {
            return;
        }

        $value = $row['value'] ?? '';
        $groups = [];
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $groups = $decoded;
            }
        }
        if (!is_array($groups)) {
            $groups = [];
        }
        if (!isset($groups[self::GROUP])) {
            $groups[self::GROUP] = '虚拟币收款';
            Db::name('config')->where('name', 'configgroup')->update([
                'value' => json_encode($groups, JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    private static function upsertConfig(array $config): void
    {
        $name = $config['name'];
        $exists = Db::name('config')->where('name', $name)->find();
        $payload = [
            'group' => self::GROUP,
            'title' => $config['title'],
            'tip' => $config['tip'],
            'type' => $config['type'],
            'content' => $config['content'] ?? '',
        ];

        if ($exists) {
            Db::name('config')->where('name', $name)->update($payload);
            if (($exists['value'] === '' || $exists['value'] === null) && ($config['value'] ?? '') !== '') {
                Db::name('config')->where('name', $name)->update(['value' => $config['value']]);
            }
            return;
        }

        Db::name('config')->insert([
            'name' => $name,
            'group' => self::GROUP,
            'title' => $config['title'],
            'tip' => $config['tip'],
            'type' => $config['type'],
            'visible' => '',
            'value' => $config['value'] ?? '',
            'content' => $config['content'] ?? '',
            'rule' => '',
            'extend' => '',
            'setting' => '',
        ]);
    }
}
