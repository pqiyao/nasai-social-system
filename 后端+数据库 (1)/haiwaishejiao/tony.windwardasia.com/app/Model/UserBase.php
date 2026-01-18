<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $user_id 
 * @property int $great_num 
 * @property int $visit_num 
 * @property int $comment_num 
 * @property int $follow_num 
 * @property int $fans_num 
 * @property int $dynamic_num 
 */
class UserBase extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'user_base';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['user_id' => 'integer', 'great_num' => 'integer', 'visit_num' => 'integer', 'comment_num' => 'integer', 'follow_num' => 'integer', 'fans_num' => 'integer', 'dynamic_num' => 'integer'];
}
