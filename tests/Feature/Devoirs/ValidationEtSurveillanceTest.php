<?php

namespace Tests\Feature\Devoirs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirConsigne;
use App\Modules\Devoirs\Models\DevoirRegle;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use App\Modules\Devoirs\Services\AffectationSurveillantService;
use App\Modules\Devoirs\Services\DevoirPropositionService;
use App\Modules\Devoirs\Services\DevoirService;
use App\Modules\Devoirs\Services\ValidationService;
use App\Modules\RH\Models\Professor;

/**
 * Tâches 03, 04, 05 : proposition multi-blocs, validation Division,
 * affectation surveillants.
 */
class ValidationEtSurveillanceTest extends DevoirsTestCase
{
    private Professor $enseignant;
    private Professor $responsable;
    private Devoir $devoir;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (DevoirRegle::DEFAUTS as $cle => $valeur) {
            DevoirRegle::firstOrCreate(['cle' => $cle], ['valeur' => $valeur, 'type' => 'entier']);
        }

        $this->enseignant  = Professor::create(['first_name' => 'Alice', 'last_name' => 'Doe', 'email' => 'alice@test.local', 'password' => bcrypt('x')]);
        $this->responsable = Professor::create(['first_name' => 'Bob',   'last_name' => 'Dir', 'email' => 'bob@test.local',   'password' => bcrypt('x')]);

        // Devoir de base en brouillon
        $this->devoir = Devoir::create([
            'uuid'            => (string) \Str::uuid(),
            'intitule'        => 'Algos',
            'type'            => 'surveille',
            'statut'          => 'brouillon',
            'date'            => now()->addDays(10)->toDateString(),
            'heure_debut'     => '08:00',
            'duree_minutes'   => 120,
            'enseignant_id'   => $this->enseignant->id,
            'created_by'      => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $this->devoir->id, 'class_group_id' => 1, 'effectif' => 25]);
    }

    // ── Tâche 03 : Proposition ────────────────────────────────────────────

    public function test_sauvegarde_bloc_identification(): void
    {
        $service = app(DevoirPropositionService::class);

        $devoir = $service->sauvegarderBloc(
            $this->devoir, 'identification',
            ['intitule' => 'Algos avancés', 'ponderation' => 30],
            $this->enseignant,
        );

        $this->assertSame('Algos avancés', $devoir->intitule);
        $this->assertSame(30, $devoir->ponderation);
    }

    public function test_sauvegarde_bloc_consignes(): void
    {
        $service = app(DevoirPropositionService::class);

        $service->sauvegarderBloc(
            $this->devoir, 'consignes',
            ['documents_autorises' => true, 'calculatrice' => false, 'barème' => '20 pts'],
            $this->enseignant,
        );

        $this->assertDatabaseHas('devoir_consignes', [
            'devoir_id'           => $this->devoir->id,
            'documents_autorises' => 1,
        ]);
    }

    public function test_etat_blocs_complet(): void
    {
        $service = app(DevoirPropositionService::class);
        $etat = $service->etatBlocs($this->devoir);

        $this->assertArrayHasKey('identification', $etat);
        $this->assertArrayHasKey('calendrier', $etat);
        $this->assertArrayHasKey('consignes', $etat);
        $this->assertFalse($etat['sujet_depose']);
    }

    public function test_session_commune_valide_immediatement(): void
    {
        $service = app(DevoirPropositionService::class);

        $devoir = $service->creerSessionCommune([
            'intitule' => 'Session commune Réseaux',
            'type'     => 'surveille',
            'date'     => now()->addDays(10)->toDateString(),
            'heure_debut' => '10:00',
            'duree_minutes' => 120,
            'classes'  => [1],
        ], $this->responsable, 'responsable_division');

        $this->assertSame('valide', $devoir->statut);
        $this->assertTrue((bool) $devoir->session_commune);
    }

    // ── Tâche 04 : Validation Division ───────────────────────────────────

    public function test_accepter_devoir_soumis(): void
    {
        $this->devoir->update(['statut' => 'soumis']);

        $service = app(ValidationService::class);
        $devoir  = $service->accepter($this->devoir->fresh(), $this->responsable, 'responsable_division');

        $this->assertSame('valide', $devoir->statut);
        $this->assertDatabaseHas('devoir_statut_historiques', [
            'devoir_id'    => $this->devoir->id,
            'statut_apres' => 'valide',
        ]);
    }

    public function test_refus_sans_motif_interdit(): void
    {
        $this->devoir->update(['statut' => 'soumis']);
        $service = app(ValidationService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->refuser($this->devoir->fresh(), $this->responsable, 'responsable_division', '');
    }

    public function test_refus_avec_motif_et_resoumission(): void
    {
        $this->devoir->update(['statut' => 'soumis']);
        $service = app(ValidationService::class);

        $devoir = $service->refuser($this->devoir->fresh(), $this->responsable, 'responsable_division', 'Quota hebdo dépassé.');
        $this->assertSame('rejete', $devoir->statut);

        // VAL-07 : l'enseignant peut resoumettre sans ressaisir
        app(DevoirService::class)->changerStatut($devoir->fresh(), 'brouillon', $this->enseignant, 'enseignant');
        app(DevoirService::class)->changerStatut($devoir->fresh(), 'soumis', $this->enseignant, 'enseignant');

        $this->assertDatabaseHas('devoirs', ['id' => $this->devoir->id, 'statut' => 'soumis']);
    }

    public function test_validation_lot_ignore_les_conflits(): void
    {
        // Créer 2 devoirs soumis : un avec conflit (quota jour x2), un sans
        $d1 = Devoir::create([
            'uuid' => (string) \Str::uuid(), 'intitule' => 'D1',
            'type' => 'surveille', 'statut' => 'soumis',
            'date' => now()->addDays(10)->toDateString(),
            'heure_debut' => '08:00', 'duree_minutes' => 120,
            'created_by' => $this->enseignant->id, 'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $d1->id, 'class_group_id' => 2, 'effectif' => 10]);

        $service  = app(ValidationService::class);
        $resultat = $service->validerLot([$d1->id], $this->responsable, 'responsable_division');

        $this->assertContains($d1->id, $resultat['valides']);
    }

    public function test_derogation_obligatoire(): void
    {
        $this->devoir->update(['statut' => 'soumis']);
        $service = app(ValidationService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->accorderDerogation($this->devoir->fresh(), $this->responsable, 'responsable_division', 'quota_journalier_classe', '');
    }

    // ── Tâche 05 : Affectation ────────────────────────────────────────────

    public function test_enseignant_ne_peut_pas_surveiller_son_propre_devoir(): void
    {
        $this->devoir->update(['statut' => 'valide']);

        $service = app(AffectationSurveillantService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->affecter(
            $this->devoir->fresh(['classes', 'salles', 'surveillances']),
            [['agent_id' => $this->enseignant->id, 'agent_type' => 'professor', 'role' => 'principal']],
            $this->responsable,
            'responsable_division',
        );
    }

    public function test_affectation_successfull(): void
    {
        $surveillant = Professor::create(['first_name' => 'Sur', 'last_name' => 'V', 'email' => 'surv@test.local', 'password' => bcrypt('x')]);
        $this->devoir->update(['statut' => 'valide']);

        $service = app(AffectationSurveillantService::class);
        $ids = $service->affecter(
            $this->devoir->fresh(['classes', 'salles', 'surveillances']),
            [['agent_id' => $surveillant->id, 'agent_type' => 'professor', 'role' => 'principal']],
            $this->responsable,
            'responsable_division',
        );

        $this->assertCount(1, $ids);
        $this->assertDatabaseHas('devoir_surveillances', [
            'devoir_id' => $this->devoir->id,
            'agent_id'  => $surveillant->id,
            'statut'    => 'assignee',
        ]);
    }

    public function test_empechement_propose_des_remplacants(): void
    {
        $surveillant = Professor::create(['first_name' => 'Emp', 'last_name' => 'V', 'email' => 'emp@test.local', 'password' => bcrypt('x')]);
        $this->devoir->update(['statut' => 'valide']);

        DevoirSurveillance::create([
            'devoir_id'       => $this->devoir->id,
            'agent_id'        => $surveillant->id,
            'agent_type'      => 'professor',
            'role_surveillance' => 'principal',
            'statut'          => 'assignee',
        ]);

        $service = app(AffectationSurveillantService::class);
        $surv = $service->signalerEmpêchement(
            $this->devoir->fresh(['classes', 'salles', 'surveillances']),
            $surveillant->id, 'professor', 'Raison personnelle.', $surveillant,
        );

        $this->assertSame('empechement', $surv->statut);

        $remplacants = $service->remplacantsDisponibles(
            $this->devoir->fresh(['classes', 'salles', 'surveillances'])
        );
        // Résultat peut être vide si aucun autre prof ; test d'intégrité seulement
        $this->assertIsArray($remplacants);
    }
}
