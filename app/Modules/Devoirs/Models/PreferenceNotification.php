<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/** Préférences de canal par utilisateur et événement (NOT-02). */
class PreferenceNotification extends Model
{
    protected $table = 'preference_notifications';

    protected $guarded = ['id'];

    protected $casts = ['canaux' => 'array'];
}
