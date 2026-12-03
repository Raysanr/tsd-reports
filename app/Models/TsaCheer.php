<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An admin's cheer to one TSA (2026-12-03). Unseen until it plays on her screen. */
class TsaCheer extends Model
{
    protected $fillable = ['tsa_shift_id', 'sender_id', 'sender_name', 'message', 'seen_at'];

    protected $casts = ['seen_at' => 'datetime'];

    public function tsa(): BelongsTo
    {
        return $this->belongsTo(TsaShift::class, 'tsa_shift_id')->withTrashed();
    }
}
