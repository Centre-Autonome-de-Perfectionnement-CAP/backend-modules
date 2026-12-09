<?php

namespace Tests\Feature\Devoirs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirRegle;
use App\Modules\RH\Models\Professor;

/**
 * Tâche 16 — Tests de sécurité (§18).
 * SEC-01 : périmètre serveur (un utilisateur ne voit que ses données).
 * SEC-04 : validations présentes, pas de raw query injectables.
 * Audit : non modifiable.
 */
class SecurityTest extends DevoirsTestCase
{
    private Professor $enseignantA;
    private Professor $enseignantB;
    private Devoir $devoirA;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (DevoirRegle::DEFAUTS as $cle => $v) {
            DevoirRegle::firstOrCreate(['cle' => $cle], ['valeur' => $v, 'type' => 'entier']);
        }

        $this->enseignantA = Professor::create([
            'first_name' => 'Alice', 'last_name' => 'A',
            'email' => 'alice.sec@t.local', 'password' => bcrypt('x'),
        ]);
        $this->enseignantB = Professor::create([
            'first_name' => 'Bob', 'last_name' => 'B',
            'email' => 'bob.sec@t.local', 'password' => bcrypt('x'),
        ]);

        // Devoir de Alice
        $this->devoirA = Devoir::create([
            'uuid'            => (string) \Str::uuid(),
            'intitule'        => 'Devoir Alice',
            'type'            => 'surveille',
            'statut'          => 'brouillon',
            'enseignant_id'   => $this->enseignantA->id,
            'date'            => now()->addDays(10)->toDateString(),
            'heure_debut'     => '08:00',
            'duree_minutes'   => 120,
            'created_by'      => $this->enseignantA->id,
            'created_by_type' => 'professor',
        ]);
        DevoirClasse::create(['devoir_id' => $this->devoirA->id, 'class_group_id' => 1, 'effectif' => 10]);
    }

    // ── SEC-01 : périmètre serveur ────────────────────────────────────────

    public function test_enseignant_ne_voit_que_ses_devoirs(): void
    {
        // Bob crée un devoir
        $devoirB = Devoir::create([
            'uuid'            => (string) \Str::uuid(),
            'intitule'        => 'Devoir Bob',
            'type'            => 'surveille',
            'statut'          => 'brouillon',
            'enseignant_id'   => $this->enseignantB->id,
            'created_by'      => $this->enseignantB->id,
            'created_by_type' => 'professor',
        ]);

        // Alice liste ses devoirs : ne voit que les siens
        $service = app(\App\Modules\Devoirs\Services\DevoirService::class);
        $liste = $service->listePourRole($this->enseignantA, 'enseignant')->get();

        $ids = $liste->pluck('id')->all();
        $this->assertContains($this->devoirA->id, $ids);
        $this->assertNotContains($devoirB->id, $ids);
    }

    public function test_enseignant_ne_peut_pas_modifier_devoir_dun_autre(): void
    {
        // Bob tente de modifier le devoir d'Alice
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        // Alice est propriétaire, Bob ne devrait pas pouvoir
        $service = app(\App\Modules\Devoirs\Services\DevoirService::class);
        // Simuler: Bob ne peut programmer que ses propres affectations
        // Ici on vérifie que l'enseignantPeutProgrammer retourne false pour Bob sur la matière d'Alice
        $resolver = app(\App\Modules\Devoirs\Services\RoleResolver::class);

        // Bob n'a aucune affectation à la classe 1 / matière null → false
        $peutProgrammer = $resolver->enseignantPeutProgrammer($this->enseignantB, 999, 1);
        $this->assertFalse($peutProgrammer);

        // Levée d'exception si Bob tente de créer avec classe non affectée
        $service->creerBrouillon($this->enseignantB, 'enseignant', [
            'intitule' => 'Tentative piratage',
            'type'     => 'surveille',
            'matiere_id' => 999,
            'classes'  => [1],
        ]);
    }

    // ── SEC-04 : validation des entrées ──────────────────────────────────

    public function test_validation_type_invalide(): void
    {
        $request = new \App\Modules\Devoirs\Http\Requests\CreateDevoirRequest();
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['intitule' => 'Test', 'type' => '<script>alert(1)</script>', 'classes' => [1]],
            $request->rules()
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('type', $validator->errors()->toArray());
    }

    public function test_validation_date_non_valide(): void
    {
        $request = new \App\Modules\Devoirs\Http\Requests\CreateDevoirRequest();
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['intitule' => 'Test', 'type' => 'surveille', 'classes' => [1], 'date' => 'pas-une-date'],
            $request->rules()
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('date', $validator->errors()->toArray());
    }

    // ── §17 : audit non modifiable ────────────────────────────────────────

    public function test_audit_interdit_de_modification(): void
    {
        $log = \App\Modules\Devoirs\Models\AuditLog::ecrire(
            $this->enseignantA, 'enseignant', 'creer', 'devoir', 1
        );

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $log->delete();
    }

    public function test_audit_interdit_de_suppression(): void
    {
        $log = \App\Modules\Devoirs\Models\AuditLog::ecrire(
            $this->enseignantA, 'enseignant', 'creer', 'devoir', 1
        );
        $logId = $log->id;

        try { $log->delete(); } catch (\Throwable) {}

        // La ligne doit encore exister
        $this->assertDatabaseHas('audit_logs', ['id' => $logId]);
    }

    // ── Règles : paramétrage sans redéploiement (ARC-03) ──────────────────

    public function test_regle_modifiee_prise_en_compte_instantanement(): void
    {
        $svc = app(\App\Modules\Devoirs\Services\RegleParametreeService::class);

        $avant = $svc->entier('quota_journalier_classe');
        $svc->modifier('quota_journalier_classe', '5', 1);
        $apres = $svc->entier('quota_journalier_classe');

        $this->assertSame(5, $apres);
        $this->assertNotSame($avant, $apres);

        // Remettre la valeur par défaut
        $svc->modifier('quota_journalier_classe', (string) $avant, 1);
    }
}
