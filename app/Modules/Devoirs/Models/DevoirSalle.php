<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Réservation de salle pour un devoir surveillé (ARC-02). */
class DevoirSalle extends Model
{
    public const STATUTS = ['souhaitee', 'reservee', 'liberee'];

    protected $table = 'devoir_salles';

    protected $guarded = ['id'];

    protected $casts = [
        'date'              => 'date',
        'capacite_requise' => 'integer',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
