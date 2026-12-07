<?php

namespace App\Models;

use App\Support\DataSet;
use Illuminate\Database\Eloquent\Model;

/** An admin's cheer to a partner TSA (2026-12-07). Always on the main DB,
 *  even while a request is switched to the partners one. Undelivered until
 *  the partner app pulls it into its own tsa_cheers. */
class PartnerCheer extends Model
{
    protected $fillable = ['partner', 'source_tsa_id', 'partners_tsa_id', 'tsa_name', 'sender_id', 'sender_name', 'message', 'delivered_at'];

    protected $casts = ['delivered_at' => 'datetime'];

    public function getConnectionName()
    {
        return DataSet::mainConnection();
    }
}
