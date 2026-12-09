<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dépôt d'un apprenant pour un devoir non surveillé (NSV-02). */
class DevoirDepot extends Model
{
    protected $table = 'devoir_depots';

    protected $guarded = ['id'];

    protected $casts = [
        'taille'            => 'integer',
        'tardif'            => 'boolean',
        'penalite_appliquee' => 'integer',
        'depot_le'          => 'datetime',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
