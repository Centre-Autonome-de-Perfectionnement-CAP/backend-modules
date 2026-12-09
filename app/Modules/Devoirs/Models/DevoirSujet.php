<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sujet d'un devoir, chiffré au repos, consultation journalisée (PRO-06, SEC-03). */
class DevoirSujet extends Model
{
    protected $table = 'devoir_sujets';

    protected $guarded = ['id'];

    protected $casts = [
        'taille'   => 'integer',
        'chiffre'  => 'boolean',
        'ouvert_le' => 'datetime',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
