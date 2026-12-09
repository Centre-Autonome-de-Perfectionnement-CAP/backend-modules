<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pointage d'un apprenant au devoir, alimente CAP Présence (SUR-08). */
class DevoirEmargement extends Model
{
    public const STATUTS = ['present', 'absent', 'retard'];

    protected $table = 'devoir_emargements';

    protected $guarded = ['id'];

    protected $casts = ['pointe_le' => 'datetime'];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
