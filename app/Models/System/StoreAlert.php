<?php

namespace App\Models\System;

use Hyn\Tenancy\Traits\UsesSystemConnection;
use Illuminate\Database\Eloquent\Model;

/** Un problema abierto (o ya resuelto) de una tienda. Ver StoreAlertService. */
class StoreAlert extends Model
{
    use UsesSystemConnection;

    protected $table = 'store_alerts';

    protected $guarded = ['id'];

    protected $casts = [
        'notify'           => 'boolean',
        'urgent'           => 'boolean',
        'first_seen_at'    => 'datetime',
        'last_seen_at'     => 'datetime',
        'resolved_at'      => 'datetime',
        'last_notified_at' => 'datetime',
    ];

    public function scopeOpen($q)
    {
        return $q->whereNull('resolved_at');
    }
}
