<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Journal des envois avec état et tentatives (NOT-03). */
class Notification extends Model
{
    public const ETATS = ['envoye', 'remis', 'lu', 'echoue'];

    protected $table = 'notifications';

    protected $guarded = ['id'];

    protected $casts = [
        'payload'    => 'array',
        'tentatives' => 'integer',
    ];
}
