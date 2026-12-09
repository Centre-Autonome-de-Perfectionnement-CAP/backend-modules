<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Modèle de message par événement, modifiable par l'admin (NOT-01). */
class ModeleMessage extends Model
{
    protected $table = 'modele_messages';

    protected $guarded = ['id'];

    protected $casts = ['critique' => 'boolean'];
}
