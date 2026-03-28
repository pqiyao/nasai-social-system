<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $good_id 
 * @property string $order_sn 
 * @property int $user_id 
 * @property string $amount 
 * @property string $payamount 
 * @property int $diamond 
 * @property string $paytype 
 * @property int $paytime 
 * @property string $memo 
 * @property int $createtime 
 * @property int $updatetime 
 * @property string $status 
 */
class RechargeOrder extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'recharge_order';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'good_id' => 'integer', 'user_id' => 'integer', 'diamond' => 'integer', 'paytime' => 'integer', 'createtime' => 'integer', 'updatetime' => 'integer'];
}
