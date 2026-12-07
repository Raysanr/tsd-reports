<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A TSA's reward pick for one day (2026-12-02). One daily and one streak
 *  pick per TSA per day (kind, 2026-12-07). */
class TargetRewardClaim extends Model
{
    protected $fillable = ['tsa_shift_id', 'target_reward_id', 'claim_date', 'given_at', 'given_by', 'kind'];

    protected $attributes = ['kind' => 'daily'];

    protected $casts = ['claim_date' => 'date', 'given_at' => 'datetime'];

    public function reward(): BelongsTo
    {
        return $this->belongsTo(TargetReward::class, 'target_reward_id')->withTrashed();
    }

    public function tsa(): BelongsTo
    {
        return $this->belongsTo(TsaShift::class, 'tsa_shift_id')->withTrashed();
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by');
    }
}
