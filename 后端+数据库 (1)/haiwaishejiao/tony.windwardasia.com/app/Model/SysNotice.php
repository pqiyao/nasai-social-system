<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $user_id 
 * @property string $title 
 * @property string $content 
 * @property string $msg_status 
 * @property int $createtime 
 */
class SysNotice extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'sys_notice';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'user_id' => 'integer', 'createtime' => 'integer'];
}
