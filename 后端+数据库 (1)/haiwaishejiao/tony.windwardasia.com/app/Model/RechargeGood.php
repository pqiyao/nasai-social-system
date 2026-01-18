<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property string $lable 
 * @property string $price 
 * @property int $diamond 
 * @property int $zengsong_diamond 
 * @property int $on_switch 
 * @property int $weigh 
 */
class RechargeGood extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'recharge_good';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'diamond' => 'integer', 'zengsong_diamond' => 'integer', 'on_switch' => 'integer', 'weigh' => 'integer'];
}
