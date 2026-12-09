<?php

namespace App\Modules\Devoirs\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Paramètre du moteur de règles, jamais en dur (REG-01, ARC-03).
 * Toute modification écrit une ligne devoir_regle_historiques.
 */
class DevoirRegle extends Model
{
    public const DEFAUTS = [
        // Quotas (points à confirmer 6, 7, 8 du cahier)
        'quota_journalier_classe'      => '1',    // max devoirs surveillés / jour / classe
        'quota_hebdo_classe'           => '3',    // max / semaine / classe
        'delai_min_jours'              => '7',    // délai minimal de programmation
        'ratio_surveillants'           => '30',   // 1 surveillant pour N apprenants
        'plafond_surveillant_semaine'  => '3',    // max surveillances / agent / semaine
        'duree_min_minutes'           => '30',
        'duree_max_minutes'            => '240',
        'plafond_non_surveille_semaine' => '2',   // NSV-07
        // Comportements
        'enseignant_surveil_propre_devoir' => '0',
        'acces_apprenant'              => '1',    // point à confirmer 9
        'delai_decision_heures'        => '72',  // VAL-05
        'relance_push_heures'          => '12',  // NOT-04
        'duree_conservation_depots_mois' => '24', // NSV-06
        'duree_conservation_pv_ans'    => '10',
    ];

    protected $table = 'devoir_regles';

    protected $guarded = ['id'];

    protected $casts = [
        'modifiable' => 'boolean',
    ];

    public function valeurInt(): int
    {
        return (int) $this->valeur;
    }

    public function valeurBool(): bool
    {
        return in_array($this->valeur, ['1', 'true', 'oui'], true);
    }
}
