<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property string $status 
 * @property string $name 
 * @property string $old_price 
 * @property string $now_price 
 * @property string $unit 
 * @property int $month 
 * @property int $weigh 
 * @property int $switch 
 */
class Vip extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'vip';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'month' => 'integer', 'weigh' => 'integer', 'switch' => 'integer'];
}
