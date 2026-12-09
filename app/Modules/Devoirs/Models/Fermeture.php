<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Jour férié ou fermeture de l'établissement (Tableau 7 : blocage). */
class Fermeture extends Model
{
    protected $table = 'fermetures';

    protected $guarded = ['id'];

    protected $casts = ['date' => 'date'];
}
