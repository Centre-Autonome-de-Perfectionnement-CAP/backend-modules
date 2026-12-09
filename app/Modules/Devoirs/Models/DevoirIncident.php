<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Incident saisi en direct le jour J (SUR-09), fraude → dossier de suite (SUR-15). */
class DevoirIncident extends Model
{
    public const TYPES = [
        'fraude_presumee', 'telephone', 'sortie', 'malaise',
        'panne', 'interruption', 'conflit_signale',
    ];

    protected $table = 'devoir_incidents';

    protected $guarded = ['id'];

    protected $casts = [
        'apprenants_concernes' => 'array',
        'dossier_suite'        => 'boolean',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
