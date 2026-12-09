<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Batch de synchronisation hors ligne, idempotent par client_uuid (SUR-14, PWA-05). */
class SyncOffline extends Model
{
    public const ETATS = ['recu', 'applique', 'conflit'];

    protected $table = 'sync_offline';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'charge_utile' => 'array',
        'recu_le'      => 'datetime',
    ];
}
