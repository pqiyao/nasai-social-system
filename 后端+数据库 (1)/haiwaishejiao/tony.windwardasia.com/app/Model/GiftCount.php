<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $user_id 
 * @property int $gift_id 
 * @property int $num 
 * @property int $total_price 
 * @property string $be_send 
 */
class GiftCount extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'gift_count';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'user_id' => 'integer', 'gift_id' => 'integer', 'num' => 'integer', 'total_price' => 'integer'];
}
