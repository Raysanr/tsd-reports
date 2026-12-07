<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A reward choice for hitting the daily target (2026-12-02), or for an
 *  N-day streak on target (kind = streak, 2026-12-07). */
class TargetReward extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'note', 'daily_stock', 'team', 'active', 'sort_order', 'kind', 'streak_days'];

    protected $casts = ['active' => 'boolean', 'daily_stock' => 'integer', 'streak_days' => 'integer'];

    protected $attributes = ['kind' => 'daily'];

    public const DAILY = 'daily';

    public const STREAK = 'streak';
}
