<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Affectation d'un surveillant (principal ou appui) à un devoir (§10.1). */
class DevoirSurveillance extends Model
{
    public const STATUTS = ['assignee', 'acceptee', 'empechement', 'remplacee', 'liberee'];

    public const ROLES = ['principal', 'appui'];

    protected $table = 'devoir_surveillances';

    protected $guarded = ['id'];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }

    /** Le surveillant est-il libéré (remplacé, empêché) ? */
    public function estLibere(): bool
    {
        return in_array($this->statut, ['empechement', 'remplacee', 'liberee'], true);
    }
}
