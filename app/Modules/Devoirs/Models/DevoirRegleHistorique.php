<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historique des modifications de règles (REG-01). */
class DevoirRegleHistorique extends Model
{
    protected $table = 'devoir_regle_historiques';

    protected $guarded = ['id'];

    public function regle(): BelongsTo
    {
        return $this->belongsTo(DevoirRegle::class, 'devoir_regle_id');
    }
}
