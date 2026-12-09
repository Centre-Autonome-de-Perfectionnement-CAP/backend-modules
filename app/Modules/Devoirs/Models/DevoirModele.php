<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Modèle de devoir, ex. « Contrôle de 2 heures » (PRO-03). */
class DevoirModele extends Model
{
    protected $table = 'devoir_modeles';

    protected $guarded = ['id'];

    protected $casts = [
        'contenu' => 'array',
        'partage' => 'boolean',
    ];
}
