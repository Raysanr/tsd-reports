<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A reward choice for hitting the daily target (2026-12-02). */
class TargetReward extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'note', 'daily_stock', 'team', 'active', 'sort_order'];

    protected $casts = ['active' => 'boolean', 'daily_stock' => 'integer'];
}
