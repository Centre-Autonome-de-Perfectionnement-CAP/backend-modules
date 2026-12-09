<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Intérim du Responsable Division, période datée et journalisée (ACT-03, VAL-06). */
class Interim extends Model
{
    protected $table = 'interims';

    protected $guarded = ['id'];

    protected $casts = [
        'date_debut' => 'date',
        'date_fin'   => 'date',
    ];
}
