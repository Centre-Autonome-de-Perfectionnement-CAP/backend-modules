<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lien devoir ↔ classe, avec effectif figé à la validation (PRO-02). */
class DevoirClasse extends Model
{
    protected $table = 'devoir_classes';

    protected $guarded = ['id'];

    protected $casts = ['effectif' => 'integer'];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
