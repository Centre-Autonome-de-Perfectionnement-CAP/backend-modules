<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dérogation accordée par le Resp. Division sur une règle (REG-03). */
class DevoirDerogation extends Model
{
    protected $table = 'devoir_derogations';

    protected $guarded = ['id'];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
