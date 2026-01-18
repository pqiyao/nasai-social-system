<?php

declare(strict_types=1);

namespace App\Model;

use Hyperf\DbConnection\Model\Model;

/**
 * @property int $id 
 * @property int $user_id 
 * @property string $money 
 * @property string $before 
 * @property string $after 
 * @property string $memo 
 * @property int $createtime 
 */
class UserMoneyLog extends Model
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'user_money_log';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'user_id' => 'integer', 'createtime' => 'integer'];

    public function user() {
        return $this->belongsTo(User::class, "user_id");
    }
}
