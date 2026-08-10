<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property string $name 
 * @property string $image 
 * @property string $file 
 * @property int $price 
 * @property int $on_switch 
 * @property int $weigh 
 */
class Gift extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'gift';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'price' => 'integer', 'on_switch' => 'integer', 'weigh' => 'integer'];
}
