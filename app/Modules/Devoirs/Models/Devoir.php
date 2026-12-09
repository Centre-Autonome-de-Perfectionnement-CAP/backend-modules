<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Devoir — entité centrale du module CAP Devoirs.
 *
 * Cycle de vie (Tableau 5) :
 * brouillon → soumis → valide|rejete → planifie → en_cours → termine → cloture
 * (+ reporte / annule après validation).
 * Chaque transition est journalisée dans devoir_statut_historiques
 * avec auteur, date, rôle et motif (DEV-01).
 */
class Devoir extends Model {
    use SoftDeletes;

    public const STATUTS = [
        'brouillon', 'soumis', 'valide', 'rejete', 'planifie',
        'en_cours', 'termine', 'cloture', 'reporte', 'annule',
    ];

    public const TYPES = ['surveille', 'non_surveille'];

    public const NATURES = ['devoir', 'composition', 'controle_continu', 'travail'];

    /** Transitions autorisées et rôles habilités (Tableau 5, §5.2). */
    public const TRANSITIONS = [
        'brouillon' => ['soumis'],
        'soumis'    => ['valide', 'rejete', 'brouillon'],
        'valide'    => ['planifie', 'reporte', 'annule', 'rejete'],
        'rejete'    => ['brouillon'],                       // VAL-07 : corriger et resoumettre
        'planifie'  => ['en_cours', 'reporte', 'annule'],
        'en_cours'  => ['termine'],
        'termine'   => ['cloture'],
        'cloture'   => [],
        'reporte'   => ['planifie', 'annule'],
        'annule'    => [],
    ];

    protected $table = 'devoirs';

    protected $guarded = ['id'];

    protected $casts = [
        'date'               => 'date',
        'date_ouverture'      => 'datetime',
        'date_limite'         => 'datetime',
        'contre_proposition'  => 'array',
        'session_commune'     => 'boolean',
        'snapshot_at'         => 'date',
        'ponderation'         => 'integer',
        'duree_minutes'       => 'integer',
        'semestre'            => 'integer',
        'heure_debut'         => 'datetime:H:i',
    ];

    // ── Relations ────────────────────────────────────────────────────────

    public function classes(): HasMany
    {
        return $this->hasMany(DevoirClasse::class, 'devoir_id');
    }

    public function sujets(): HasMany
    {
        return $this->hasMany(DevoirSujet::class, 'devoir_id');
    }

    public function consigne(): HasOne
    {
        return $this->hasOne(DevoirConsigne::class, 'devoir_id');
    }

    public function salles(): HasMany
    {
        return $this->hasMany(DevoirSalle::class, 'devoir_id');
    }

    public function surveillances(): HasMany
    {
        return $this->hasMany(DevoirSurveillance::class, 'devoir_id');
    }

    public function emargements(): HasMany
    {
        return $this->hasMany(DevoirEmargement::class, 'devoir_id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(DevoirIncident::class, 'devoir_id');
    }

    public function pv(): HasOne
    {
        return $this->hasOne(DevoirPV::class, 'devoir_id');
    }

    public function depots(): HasMany
    {
        return $this->hasMany(DevoirDepot::class, 'devoir_id');
    }

    public function derogations(): HasMany
    {
        return $this->hasMany(DevoirDerogation::class, 'devoir_id');
    }

    public function historique(): HasMany
    {
        return $this->hasMany(DevoirStatutHistorique::class, 'devoir_id')
            ->orderByDesc('created_at');
    }

    // ── Aides ────────────────────────────────────────────────────────────

    public function estSurveille(): bool
    {
        return $this->type === 'surveille';
    }

    public function transitionPossible(string $vers): bool
    {
        return in_array($vers, self::TRANSITIONS[$this->statut] ?? [], true);
    }

    /** Statuts verrouillant les éléments essentiels (DEV-02). */
    public function estVerrouille(): bool
    {
        return in_array($this->statut, ['planifie', 'en_cours', 'termine', 'cloture'], true);
    }

    /** Effectif total multi-classes (PRO-02). */
    public function effectifTotal(): int
    {
        return (int) $this->classes()->sum('effectif');
    }
}
