<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property string $title 
 * @property string $image 
 * @property string $url 
 * @property int $on_switch 
 * @property int $weigh 
 */
class Banner extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'banner';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'on_switch' => 'integer', 'weigh' => 'integer'];
}
