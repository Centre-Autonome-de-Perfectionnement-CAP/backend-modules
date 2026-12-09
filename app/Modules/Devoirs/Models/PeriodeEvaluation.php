<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Fenêtre d'évaluation ouverte par l'administrateur (Tableau 7). */
class PeriodeEvaluation extends Model
{
    protected $table = 'periode_evaluations';

    protected $guarded = ['id'];

    protected $casts = [
        'date_debut' => 'date',
        'date_fin'   => 'date',
        'active'     => 'boolean',
    ];
}
