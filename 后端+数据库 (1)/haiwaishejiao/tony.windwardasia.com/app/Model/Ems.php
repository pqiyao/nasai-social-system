<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Db;
use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property string $event 
 * @property string $email
 * @property string $code 
 * @property int $times 
 * @property int $createtime
 */
class Ems extends Model{

    /**
     * The table associated with the model.
     */
    protected ?string $table = 'ems';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = ['event'];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'times' => 'integer', 'createtime' => 'integer'];

    protected static $expire = 120;
    protected static $maxCheckNums = 10;



    /**
     * 校验并消费验证码
     *
     * @param int    $email 邮箱
     * @param int    $code  验证码
     * @param string $event 事件
     * @return  boolean
     */
    public static function check($email, $code, $event = 'default')
    {
        $time = time() - self::$expire;
        $ems = self::where(['email' => $email, 'event' => $event])
            ->orderBy('id', 'DESC')
            ->first();
        if ($ems) {
            if ($ems['createtime'] > $time && $ems['times'] <= self::$maxCheckNums) {
                $correct = hash_equals((string)$ems['code'], (string)$code);
                if (!$correct) {
                    Db::table('ems')->where(['id' => $ems['id'], 'event' => $event])->update(['times'=>$ems->times + 1]);
                    return false;
                } else {
                    return Db::table('ems')
                        ->where('id', $ems['id'])
                        ->where('email', $email)
                        ->where('event', $event)
                        ->where('code', (string)$ems['code'])
                        ->where('createtime', '>', $time)
                        ->where('times', '<=', self::$maxCheckNums)
                        ->delete() === 1;
                }
            } else {
                // 过期则清空该邮箱验证码
                self::flush($email, $event);
                return false;
            }
        } else {
            return false;
        }
    }

    public static function flush($email, $event = 'default')
    {
        self::where(['email' => $email, 'event' => $event])->delete();
        return true;
    }
}
