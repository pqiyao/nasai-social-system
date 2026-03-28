<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $photo_id 
 * @property int $user_id 
 */
class PhotoLog extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'photo_log';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'photo_id' => 'integer', 'user_id' => 'integer'];
}
