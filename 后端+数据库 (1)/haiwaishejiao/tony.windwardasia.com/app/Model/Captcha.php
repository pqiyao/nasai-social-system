<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Db;
use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id
 * @property string $title
 * @property string $image
 * @property string $url
 * @property int $on_switch
 * @property int $weigh
 */
class Captcha extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'captcha';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'code' => 'varchar', 'code_url' => 'varchar'];


    /**
     * 校验验证码
     *
     * @param int $mobile 手机号
     * @param int $code 验证码
     * @param string $event 事件
     * @return  boolean
     */
    public static function check($code, $code_id)
    {
        $captchaInfo = self::where('id', $code_id)->where('code', $code)->first();
        if ($captchaInfo) {
            return true;
        } else {
            return false;
        }
    }

}
