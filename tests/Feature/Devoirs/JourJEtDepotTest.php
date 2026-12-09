<?php

namespace Tests\Feature\Devoirs;

use App\Modules\Devoirs\Jobs\RappelEcheanceJob;
use App\Modules\Devoirs\Jobs\RelancerPushNonLusJob;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirConsigne;
use App\Modules\Devoirs\Models\DevoirEmargement;
use App\Modules\Devoirs\Models\DevoirRegle;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use App\Modules\Devoirs\Services\DepotService;
use App\Modules\Devoirs\Services\EmargementService;
use App\Modules\Devoirs\Services\NotificationDispatcher;
use App\Modules\Devoirs\Services\PVService;
use App\Modules\RH\Models\Professor;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Tâches 06, 07, 08 : Jour J, PV, dépôts non surveillés, notifications.
 */
class JourJEtDepotTest extends DevoirsTestCase
{
    private Professor $surveillant;
    private Professor $enseignant;
    private Devoir $devoir;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (DevoirRegle::DEFAUTS as $cle => $v) {
            DevoirRegle::firstOrCreate(['cle' => $cle], ['valeur' => $v, 'type' => 'entier']);
        }

        $this->enseignant  = Professor::create(['first_name' => 'Ens', 'last_name' => 'A', 'email' => 'ens.jj@t.local', 'password' => bcrypt('x')]);
        $this->surveillant = Professor::create(['first_name' => 'Sur', 'last_name' => 'B', 'email' => 'sur.jj@t.local', 'password' => bcrypt('x')]);

        $this->devoir = Devoir::create([
            'uuid'            => (string) \Str::uuid(),
            'intitule'        => 'Examen JJ',
            'type'            => 'surveille',
            'statut'          => 'planifie',
            'date'            => now()->toDateString(),
            'heure_debut'     => '08:00',
            'duree_minutes'   => 120,
            'enseignant_id'   => $this->enseignant->id,
            'created_by'      => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $this->devoir->id, 'class_group_id' => 1, 'effectif' => 2]);

        DevoirSurveillance::create([
            'devoir_id'         => $this->devoir->id,
            'agent_id'          => $this->surveillant->id,
            'agent_type'        => 'professor',
            'role_surveillance' => 'principal',
            'statut'            => 'assignee',
        ]);
    }

    // ── Tâche 06 : Jour J ────────────────────────────────────────────────

    public function test_ouvrir_passe_en_cours(): void
    {
        $devoir = app(EmargementService::class)
            ->ouvrir($this->devoir->fresh(['classes', 'salles', 'surveillances']), $this->surveillant, 'surveillant');

        $this->assertSame('en_cours', $devoir->statut);
        $this->assertDatabaseHas('devoir_statut_historiques', [
            'devoir_id'    => $this->devoir->id,
            'statut_apres' => 'en_cours',
        ]);
    }

    public function test_emargement_enregistre_et_idempotent(): void
    {
        $this->devoir->update(['statut' => 'en_cours']);
        $service = app(EmargementService::class);

        $pointages = [
            ['apprenant_id' => 1, 'statut' => 'present', 'methode' => 'manuel'],
            ['apprenant_id' => 2, 'statut' => 'absent',  'methode' => 'manuel'],
        ];

        $ids1 = $service->emarger($this->devoir->fresh(['classes', 'emargements']), $pointages, $this->surveillant, 'surveillant');
        $ids2 = $service->emarger($this->devoir->fresh(['classes', 'emargements']), $pointages, $this->surveillant, 'surveillant');

        // Idempotent : toujours 2 lignes, pas 4
        $this->assertSame(2, DevoirEmargement::where('devoir_id', $this->devoir->id)->count());
        $this->assertCount(2, $ids1);
        $this->assertCount(2, $ids2);
    }

    public function test_cloture_genere_pv(): void
    {
        $this->devoir->update(['statut' => 'en_cours']);
        $emService = app(EmargementService::class);
        $pvService = app(PVService::class);

        $emService->emarger(
            $this->devoir->fresh(['classes', 'emargements']),
            [['apprenant_id' => 1, 'statut' => 'present']],
            $this->surveillant, 'surveillant'
        );

        $devoir = $emService->cloturer(
            $this->devoir->fresh(['classes', 'emargements']),
            ['copies_ramassees' => 1],
            $this->surveillant, 'surveillant'
        );
        $this->assertSame('termine', $devoir->statut);

        $pv = $pvService->generer($devoir->fresh(['classes', 'emargements', 'incidents', 'salles', 'surveillances']), ['copies_ramassees' => 1], $this->surveillant, 'surveillant');

        $this->assertNotNull($pv->numero);
        $this->assertStringStartsWith('PV-', $pv->numero);
        $this->assertNotNull($pv->qr_token);
    }

    public function test_pv_valide_par_surveillant_principal(): void
    {
        $this->devoir->update(['statut' => 'en_cours']);
        $emService = app(EmargementService::class);
        $pvService = app(PVService::class);

        $emService->cloturer($this->devoir->fresh(['classes', 'emargements']), ['copies_ramassees' => 0], $this->surveillant, 'surveillant');
        $pv = $pvService->generer($this->devoir->fresh(['classes', 'emargements', 'incidents', 'salles', 'surveillances']), [], $this->surveillant, 'surveillant');

        $pv = $pvService->valider($pv, $this->surveillant, 'surveillant');
        $this->assertSame('valide', $pv->statut);
        $this->assertNotNull($pv->valide_le);
    }

    public function test_sync_offline_idempotent(): void
    {
        $this->devoir->update(['statut' => 'en_cours']);
        $pvService = app(PVService::class);

        $batch = [[
            'client_uuid' => 'test-uuid-001',
            'type'        => 'emargement',
            'devoir_id'   => $this->devoir->id,
            'pointages'   => [['apprenant_id' => 1, 'statut' => 'present']],
        ]];

        $r1 = $pvService->syncOffline($batch, $this->surveillant, 'surveillant');
        $r2 = $pvService->syncOffline($batch, $this->surveillant, 'surveillant');

        $this->assertSame('applique', $r1[0]['etat']);
        $this->assertSame('deja_applique', $r2[0]['etat']);
        $this->assertSame(1, DevoirEmargement::where('devoir_id', $this->devoir->id)->count());
    }

    public function test_qr_verification(): void
    {
        $this->devoir->update(['statut' => 'termine']);
        $pvService = app(PVService::class);
        $pv = $pvService->generer(
            $this->devoir->fresh(['classes', 'emargements', 'incidents', 'salles', 'surveillances']),
            [], $this->surveillant, 'surveillant'
        );

        $info = $pvService->verifier($pv->qr_token);
        $this->assertNotNull($info);
        $this->assertSame($pv->numero, $info['numero']);
    }

    // ── Tâche 07 : Dépôts non surveillés ────────────────────────────────

    public function test_depot_cree_accuse_horodate(): void
    {
        Storage::fake('local');

        $devoirNSV = Devoir::create([
            'uuid'           => (string) \Str::uuid(),
            'intitule'       => 'Travail à rendre',
            'type'           => 'non_surveille',
            'statut'         => 'planifie',
            'date_ouverture' => now()->subHour(),
            'date_limite'    => now()->addDay(),
            'created_by'     => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $devoirNSV->id, 'class_group_id' => 1, 'effectif' => 2]);
        DevoirConsigne::create(['devoir_id' => $devoirNSV->id, 'accepter_tardifs' => false, 'formats_depot' => ['pdf', 'docx']]);

        // Inscrire l'apprenant id=1 dans la classe 1 pour le test d'accès
        \App\Modules\Inscription\Models\StudentGroup::firstOrCreate(
            ['class_group_id' => 1, 'student_id' => 1]
        );

        $fichier = UploadedFile::fake()->create('rapport.pdf', 100, 'application/pdf');
        $depot   = app(DepotService::class)->deposer($devoirNSV->fresh(['classes', 'consigne', 'depots']), $fichier, 1, $this->enseignant);

        $this->assertNotNull($depot->accuse_numero);
        $this->assertStringStartsWith('DEP-', $depot->accuse_numero);
        $this->assertFalse($depot->tardif);
        Storage::disk('local')->assertExists($depot->chemin_stockage);
    }

    public function test_depot_tardif_refuse_si_parametre(): void
    {
        Storage::fake('local');

        $devoirNSV = Devoir::create([
            'uuid'           => (string) \Str::uuid(),
            'intitule'       => 'Travail échu',
            'type'           => 'non_surveille',
            'statut'         => 'planifie',
            'date_ouverture' => now()->subDays(5),
            'date_limite'    => now()->subDay(), // date limite dépassée
            'created_by'     => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $devoirNSV->id, 'class_group_id' => 1, 'effectif' => 2]);
        DevoirConsigne::create(['devoir_id' => $devoirNSV->id, 'accepter_tardifs' => false]);

        // Inscrire l'apprenant pour que validerAcces() ne le bloque pas avant le test tardif
        \App\Modules\Inscription\Models\StudentGroup::firstOrCreate(
            ['class_group_id' => 1, 'student_id' => 1]
        );

        $fichier = UploadedFile::fake()->create('rapport.pdf', 100, 'application/pdf');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(DepotService::class)->deposer($devoirNSV->fresh(['classes', 'consigne', 'depots']), $fichier, 1, $this->enseignant);
    }

    public function test_rapport_depot_compte_absents(): void
    {
        $devoirNSV = Devoir::create([
            'uuid'           => (string) \Str::uuid(),
            'intitule'       => 'Rapport test',
            'type'           => 'non_surveille',
            'statut'         => 'termine',
            'date_limite'    => now()->subHour(),
            'created_by'     => $this->enseignant->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $devoirNSV->id, 'class_group_id' => 1, 'effectif' => 2]);

        $rapport = app(DepotService::class)->rapport($devoirNSV->fresh(['classes', 'depots']));

        $this->assertArrayHasKey('deposants', $rapport);
        $this->assertArrayHasKey('absents', $rapport);
        $this->assertSame(0, $rapport['deposants']);
    }

    // ── Tâche 08 : Notifications ─────────────────────────────────────────

    public function test_dispatcher_enregistre_journal(): void
    {
        Mail::fake();

        // Seeder du modèle message nécessaire au dispatcher (NOT-01)
        \App\Modules\Devoirs\Models\ModeleMessage::firstOrCreate(
            ['evenement' => 'devoir_valide', 'canal' => 'push'],
            ['corps' => 'Votre devoir de {{matiere}} a été validé.', 'critique' => false]
        );

        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->dispatch('devoir_valide', [
            'matiere' => 'Réseaux',
            'date'    => '12/12/2026',
        ], [
            ['id' => $this->enseignant->id, 'type' => 'professor', 'email' => 'ens.jj@t.local', 'phone' => null],
        ]);

        $this->assertDatabaseHas('notifications', [
            'evenement'       => 'devoir_valide',
            'destinataire_id' => $this->enseignant->id,
        ]);
    }

    public function test_rappel_surveillance_job_dispatchable(): void
    {
        Queue::fake();

        \App\Modules\Devoirs\Jobs\RappelSurveillanceJob::dispatch($this->devoir->id, 'j1');

        Queue::assertPushed(\App\Modules\Devoirs\Jobs\RappelSurveillanceJob::class);
    }

    public function test_rappel_echeance_job_dispatchable(): void
    {
        Queue::fake();

        RappelEcheanceJob::dispatch($this->devoir->id, 'rappel');

        Queue::assertPushed(RappelEcheanceJob::class);
    }

    public function test_relancer_push_non_lus_job_dispatchable(): void
    {
        Queue::fake();

        RelancerPushNonLusJob::dispatch();

        Queue::assertPushed(RelancerPushNonLusJob::class);
    }
}
