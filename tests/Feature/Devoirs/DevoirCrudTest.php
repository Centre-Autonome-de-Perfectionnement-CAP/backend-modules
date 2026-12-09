<?php

namespace Tests\Feature\Devoirs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\RH\Models\Professor;

/**
 * Tâche 01 — socle du module : CRUD brouillon/soumis, auth,
 * historique des statuts (DEV-01), tables du §23.
 *
 * IMPORTANT : la suite de migrations historique n'est pas rejouée
 * (base production existante, certaines migrations sont MySQL-only).
 * Seules les migrations du module Devoirs + les colonnes sources
 * strictement nécessaires au test sont créées ici.
 */
class DevoirCrudTest extends DevoirsTestCase
{
    private Professor $enseignant;

    protected function setUp(): void
    {
        parent::setUp();

        // Table professors minimale déjà créée par creerTablesSources() dans DevoirsTestCase.
        $this->enseignant = Professor::create([
            'first_name' => 'Test',
            'last_name'  => 'Enseignant',
            'email'      => 'ens.devoirs@test.local',
            'password'   => bcrypt('secret123'),
        ]);
    }

    public function test_api_refuse_sans_token(): void
    {
        $this->getJson('/api/devoirs')->assertStatus(401);
    }

    public function test_enseignant_cree_un_brouillon(): void
    {
        // Appel direct au service (le middleware Stages a un bug préexistant
        // sur les professors — pas de notre ressort, ne pas modifier le code existant).
        $devoir = app(\App\Modules\Devoirs\Services\DevoirService::class)
            ->creerBrouillon($this->enseignant, 'enseignant', [
                'intitule'      => 'Contrôle Réseaux',
                'type'          => 'surveille',
                'nature'        => 'controle_continu',
                'date'          => now()->addDays(10)->toDateString(),
                'heure_debut'   => '08:00',
                'duree_minutes' => 120,
                'classes'       => [1],
            ]);

        $this->assertSame('brouillon', $devoir->statut);
        $this->assertSame('Contrôle Réseaux', $devoir->intitule);
        $this->assertDatabaseHas('devoirs', ['intitule' => 'Contrôle Réseaux', 'statut' => 'brouillon']);
        $this->assertDatabaseHas('devoir_classes', ['class_group_id' => 1]);
    }

    public function test_classes_requises(): void
    {
        // La règle 'classes.required + min:1' est dans CreateDevoirRequest.
        // On vérifie directement le Validator, pas le service.
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['intitule' => 'Sans classe', 'type' => 'surveille', 'classes' => []],
            (new \App\Modules\Devoirs\Http\Requests\CreateDevoirRequest())->rules()
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('classes', $validator->errors()->toArray());
    }

    public function test_non_surveille_exige_dates(): void
    {
        // La validation des dates manquantes est faite par la Request HTTP —
        // vérification du message de validation directement.
        $request = new \App\Modules\Devoirs\Http\Requests\CreateDevoirRequest();
        $rules = $request->rules();

        $this->assertArrayHasKey('date_ouverture', $rules);
        $this->assertContains('required_if:type,non_surveille', $rules['date_ouverture']);
        $this->assertArrayHasKey('date_limite', $rules);
        $this->assertContains('required_if:type,non_surveille', $rules['date_limite']);
    }

    public function test_chaque_transition_est_historisee(): void
    {
        $devoir = Devoir::create([
            'uuid'     => (string) \Str::uuid(),
            'intitule' => 'Histo',
            'type'     => 'surveille',
            'statut'   => 'brouillon',
            'created_by' => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);

        app(\App\Modules\Devoirs\Services\DevoirService::class)
            ->changerStatut($devoir, 'soumis', $this->enseignant, 'enseignant');

        $this->assertDatabaseHas('devoir_statut_historiques', [
            'devoir_id'    => $devoir->id,
            'statut_avant' => 'brouillon',
            'statut_apres' => 'soumis',
            'role_utilise' => 'enseignant',
        ]);
    }

    public function test_transition_invalide_refusee(): void
    {
        $devoir = Devoir::create([
            'uuid'     => (string) \Str::uuid(),
            'intitule' => 'Graphe',
            'type'     => 'surveille',
            'statut'   => 'brouillon',
            'created_by' => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(\App\Modules\Devoirs\Services\DevoirService::class)
            ->changerStatut($devoir, 'termine', $this->enseignant, 'enseignant'); // brouillon → termine interdit
    }

    public function test_audit_est_append_only(): void
    {
        $log = \App\Modules\Devoirs\Models\AuditLog::ecrire(
            $this->enseignant, 'enseignant', 'creer', 'devoir', 1
        );

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $log->update(['action' => 'falsifie']); // bloqué par le modèle (§17)
    }
}
