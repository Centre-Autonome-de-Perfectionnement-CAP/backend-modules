<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Procès-verbal de surveillance, n° unique + QR (SUR-11 à SUR-15, DOC-04). */
class DevoirPV extends Model
{
    public const STATUTS = ['brouillon', 'valide', 'transmis'];

    protected $table = 'devoir_pvs';

    protected $guarded = ['id'];

    protected $casts = [
        'debut_reel'          => 'datetime',
        'fin_reelle'          => 'datetime',
        'valide_le'           => 'datetime',
        'confirmations_appui' => 'array',
        'presents'            => 'integer',
        'absents'             => 'integer',
        'retards'             => 'integer',
        'copies_ramassees'    => 'integer',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
