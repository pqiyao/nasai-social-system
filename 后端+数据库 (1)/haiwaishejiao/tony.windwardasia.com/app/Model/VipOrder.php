<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $user_id 
 * @property int $vip_id 
 * @property int $createtime 
 * @property string $status 
 * @property string $pay_type 
 * @property string $price 
 * @property int $month 
 * @property string $order_sn 
 * @property string $unit 
 * @property int $pay_time 
 * @property string $out_sn 
 */
class VipOrder extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'vip_order';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'user_id' => 'integer', 'vip_id' => 'integer', 'createtime' => 'integer', 'month' => 'integer', 'pay_time' => 'integer'];
}
