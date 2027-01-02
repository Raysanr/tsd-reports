<?php

namespace App\Models;

use App\Support\DataSet;
use Illuminate\Database\Eloquent\Model;

/** One problem the system noticed about itself — see App\Support\SystemAlerts. */
class SystemAlert extends Model
{
    protected $fillable = ['key', 'title', 'detail', 'count', 'first_at', 'last_at', 'alerted_at', 'resolved_at'];

    protected $casts = [
        'count'       => 'integer',
        'first_at'    => 'datetime',
        'last_at'     => 'datetime',
        'alerted_at'  => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /** Always the main database, also while on a Partners page. */
    public function getConnectionName()
    {
        return DataSet::mainConnection();
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('resolved_at')->whereNotNull('alerted_at');
    }
}
