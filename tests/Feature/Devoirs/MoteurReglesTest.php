<?php

namespace Tests\Feature\Devoirs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirRegle;
use App\Modules\Devoirs\Models\Fermeture;
use App\Modules\Devoirs\Services\MoteurReglesService;

/**
 * Tâche 02 — moteur de règles : chaque ligne du Tableau 7 couverte
 * par un test (REG-01 à REG-04).
 *
 * Seules les tables du module Devoirs sont créées (jamais de migrate
 * en masse : base production existante).
 */
class MoteurReglesTest extends DevoirsTestCase
{
    private MoteurReglesService $moteur;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (DevoirRegle::DEFAUTS as $cle => $valeur) {
            DevoirRegle::firstOrCreate(['cle' => $cle], ['valeur' => $valeur, 'type' => 'entier']);
        }

        $this->moteur = app(MoteurReglesService::class);
    }

    private function devoirSurveille(array $attrs = []): Devoir
    {
        $date = $attrs['date'] ?? now()->addDays(10)->toDateString();

        $devoir = Devoir::create(array_merge([
            'uuid'          => (string) \Str::uuid(),
            'intitule'      => 'Test moteur',
            'type'          => 'surveille',
            'statut'        => 'brouillon',
            'date'          => $date,
            'heure_debut'   => '08:00',
            'duree_minutes' => 120,
            'created_by'    => 1,
            'created_by_type' => 'professor',
        ], $attrs));

        DevoirClasse::create(['devoir_id' => $devoir->id, 'class_group_id' => 1, 'effectif' => 25]);

        return $devoir->fresh(['classes', 'salles', 'surveillances']);
    }

    public function test_bon_creneau_passe(): void
    {
        $resultat = $this->moteur->verifier($this->devoirSurveille());

        $this->assertTrue($resultat->estValide(), json_encode($resultat->toArray()));
    }

    public function test_duree_trop_courte_bloque(): void
    {
        $resultat = $this->moteur->verifier($this->devoirSurveille(['duree_minutes' => 20]));

        $this->assertTrue($resultat->blocages()[0]['code'] === 'duree_trop_courte');
    }

    public function test_quota_journalier_bloque_avec_derogation(): void
    {
        // Un devoir valide existe déjà ce jour-là pour la classe 1.
        $existant = $this->devoirSurveille();
        $existant->update(['statut' => 'valide']);

        $nouveau = $this->devoirSurveille(['heure_debut' => '14:00']);
        $resultat = $this->moteur->verifier($nouveau);

        $blocage = collect($resultat->blocages())->firstWhere('code', 'quota_journalier');
        $this->assertNotNull($blocage, 'Le quota journalier doit bloquer.');
        $this->assertTrue($blocage['derogation'], 'Quota journalier : dérogation possible (REG-03).');
    }

    public function test_delai_minimal_bloque_avec_derogation(): void
    {
        $resultat = $this->moteur->verifier(
            $this->devoirSurveille(['date' => now()->addDays(2)->toDateString()])
        );

        $blocage = collect($resultat->blocages())->firstWhere('code', 'delai_minimal');
        $this->assertNotNull($blocage);
        $this->assertTrue($blocage['derogation']);
        $this->assertStringContainsString('7 jours', $blocage['message']); // REG-02 : message explicite
    }

    public function test_jour_ferie_bloque(): void
    {
        $ferie = now()->addDays(11)->toDateString();
        Fermeture::create(['date' => $ferie, 'libelle' => 'Fête test']);

        $resultat = $this->moteur->verifier($this->devoirSurveille(['date' => $ferie]));

        $this->assertNotNull(collect($resultat->blocages())->firstWhere('code', 'jour_ferie'));
    }

    public function test_non_surveille_limite_avant_ouverture_bloque(): void
    {
        $devoir = Devoir::create([
            'uuid'           => (string) \Str::uuid(),
            'intitule'       => 'NSV inversé',
            'type'           => 'non_surveille',
            'statut'         => 'brouillon',
            'date_ouverture' => now()->addDays(10),
            'date_limite'    => now()->addDays(5), // avant l'ouverture
            'created_by'     => 1,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $devoir->id, 'class_group_id' => 1, 'effectif' => 25]);

        $resultat = $this->moteur->verifier($devoir->fresh(['classes', 'salles', 'surveillances']));

        $this->assertNotNull(collect($resultat->blocages())->firstWhere('code', 'date_limite_avant_ouverture'));
    }

    public function test_regles_modifiables_sans_code(): void
    {
        $service = app(\App\Modules\Devoirs\Services\RegleParametreeService::class);

        $this->assertTrue($service->modifier('quota_hebdo_classe', '4', 1));

        $this->assertSame(4, $service->entier('quota_hebdo_classe')); // ARC-03
        $this->assertDatabaseHas('devoir_regle_historiques', [
            'valeur_avant' => '3',
            'valeur_apres' => '4',
        ]);
    }

    public function test_blocage_propose_des_creneaux(): void
    {
        $ferie = now()->addDays(10)->toDateString();
        Fermeture::create(['date' => $ferie, 'libelle' => 'Fête']);

        $resultat = $this->moteur->verifier($this->devoirSurveille(['date' => $ferie]));

        $this->assertNotEmpty($resultat->toArray()['creneaux'], 'REG-04 : 3 créneaux proposés.');
        $this->assertLessThanOrEqual(3, count($resultat->toArray()['creneaux']));
    }
}
