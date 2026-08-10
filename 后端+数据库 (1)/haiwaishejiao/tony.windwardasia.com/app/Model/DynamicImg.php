<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $dynamic_id 
 * @property int $user_id 
 * @property string $image 
 * @property string $source_type 
 * @property string $is_qualified 
 */
class DynamicImg extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'dynamic_img';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'dynamic_id' => 'integer', 'user_id' => 'integer'];
}
