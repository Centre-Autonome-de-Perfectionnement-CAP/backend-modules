<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Consignes d'un devoir : documents, matériel, barème, formats (§7, §11). */
class DevoirConsigne extends Model
{
    protected $table = 'devoir_consignes';

    protected $guarded = ['id'];

    protected $casts = [
        'documents_autorises' => 'boolean',
        'calculatrice'        => 'boolean',
        'accepter_tardifs'    => 'boolean',
        'formats_depot'       => 'array',
        'penalite_retard'    => 'integer',
    ];

    public function devoir(): BelongsTo
    {
        return $this->belongsTo(Devoir::class);
    }
}
