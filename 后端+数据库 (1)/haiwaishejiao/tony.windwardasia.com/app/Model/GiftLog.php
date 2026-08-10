<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $from_id 
 * @property int $to_id 
 * @property int $gift_id 
 * @property int $num 
 * @property int $gift_price 
 * @property int $total_price 
 * @property string $actual_money 
 * @property int $createtime 
 */
class GiftLog extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'gift_log';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'from_id' => 'integer', 'to_id' => 'integer', 'gift_id' => 'integer', 'num' => 'integer', 'gift_price' => 'integer', 'total_price' => 'integer', 'createtime' => 'integer'];
}
