<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historique des transitions de statut, DEV-01 (auteur, date, rôle, motif). */
class DevoirStatutHistorique extends Model
{
    protected $table = 'devoir_statut_historiques';

    protected $guarded = ['id'];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
