<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal d'audit immuable (§17) : aucune ligne ne peut être modifiée
 * ni supprimée, y compris par l'administrateur. Modèle en insertion
 * seule — pas d'update, pas de delete, pas de updated_at.
 */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'audit_logs';

    protected $guarded = [];

    protected $fillable = [
        'auteur_type', 'auteur_id', 'role_utilise', 'action',
        'ressource', 'ressource_id', 'motif', 'appareil', 'ip',
    ];

    protected static function booted(): void
    {
        // Garde supplémentaire côté modèle : l'audit est append-only.
        static::updating(fn () => abort(403, 'Le journal d\'audit est immuable.'));
        static::deleting(fn () => abort(403, 'Le journal d\'audit est immuable.'));
    }

    public static function ecrire(
        object $auteur,
        string $roleUtilise,
        string $action,
        string $ressource,
        ?int $ressourceId = null,
        ?string $motif = null,
        ?string $appareil = null,
        ?string $ip = null,
    ): self {
        return static::create([
            'auteur_type'  => class_basename($auteur),
            'auteur_id'    => $auteur->id,
            'role_utilise' => $roleUtilise,
            'action'       => $action,
            'ressource'    => $ressource,
            'ressource_id' => $ressourceId,
            'motif'        => $motif,
            'appareil'     => $appareil,
            'ip'           => $ip,
        ]);
    }
}
