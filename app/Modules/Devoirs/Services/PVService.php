<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirEmargement;
use App\Modules\Devoirs\Models\DevoirPV;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Génération et validation du procès-verbal (SUR-11 à SUR-15).
 * Numéro unique PV-AAAA-XXXX et QR de vérification (DOC-04).
 * Export PDF via DomPDF (pattern PdfService du module Core).
 */
class PVService
{
    // ── Génération (SUR-11) ───────────────────────────────────────────────

    public function generer(Devoir $devoir, array $donnees, object $auteur, string $role): DevoirPV
    {
        $devoir->load(['classes', 'salles', 'surveillances', 'emargements', 'incidents']);

        $presents = $devoir->emargements->where('statut', 'present')->count();
        $absents  = $devoir->emargements->where('statut', 'absent')->count();
        $retards  = $devoir->emargements->where('statut', 'retard')->count();

        $pv = DevoirPV::updateOrCreate(
            ['devoir_id' => $devoir->id],
            [
                'numero'           => $this->genererNumero(),
                'debut_reel'       => $donnees['debut_reel'] ?? null,
                'fin_reelle'       => $donnees['fin_reelle'] ?? now(),
                'presents'         => $presents,
                'absents'          => $absents,
                'retards'          => $retards,
                'copies_ramassees' => $donnees['copies_ramassees'] ?? 0,
                'observations'     => $donnees['observations'] ?? null,
                'statut'           => 'brouillon',
                'qr_token'         => Str::random(40),
            ]
        );

        AuditLog::ecrire($auteur, $role, 'generer_pv', 'devoir_pv', $pv->id);

        return $pv;
    }

    // ── Validation (SUR-12) ───────────────────────────────────────────────

    /**
     * Validation par le surveillant principal (confirmation d'identité
     * via le token Sanctum = preuve de connexion = signature numérique).
     */
    public function valider(DevoirPV $pv, object $surveillantPrincipal, string $role): DevoirPV
    {
        $pv->update([
            'statut'    => 'valide',
            'valide_le' => now(),
            'valide_par' => $surveillantPrincipal->id,
        ]);

        AuditLog::ecrire($surveillantPrincipal, $role, 'valider_pv', 'devoir_pv', $pv->id);

        return $pv->fresh();
    }

    /**
     * Confirmation de présence par un surveillant appui (SUR-12).
     */
    public function confirmerPresenceAppui(DevoirPV $pv, int $agentId): DevoirPV
    {
        $confirmations = $pv->confirmations_appui ?? [];
        $confirmations[$agentId] = now()->toISOString();

        $pv->update(['confirmations_appui' => $confirmations]);

        return $pv->fresh();
    }

    // ── Export PDF (SUR-13, DOC-04) ───────────────────────────────────────

    /**
     * Génère le PDF du PV via DomPDF (même pattern que les autres modules).
     * Retourne le contenu binaire du PDF.
     */
    public function exporterPdf(DevoirPV $pv): string
    {
        $pv->load(['devoir.classes', 'devoir.salles', 'devoir.emargements', 'devoir.incidents', 'devoir.surveillances']);

        $html = view('devoirs.pv', ['pv' => $pv, 'devoir' => $pv->devoir])->render();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a4', 'portrait');

        return $pdf->output();
    }

    // ── Vérification QR (DOC-04) ──────────────────────────────────────────

    /**
     * Vérifie l'authenticité d'un PV par son token QR.
     * Route publique : GET /api/devoirs/pv/verifier/{token}
     */
    public function verifier(string $token): ?array
    {
        $pv = DevoirPV::where('qr_token', $token)->with('devoir')->first();

        if (!$pv) {
            return null;
        }

        return [
            'numero'    => $pv->numero,
            'statut'    => $pv->statut,
            'valide_le' => $pv->valide_le?->toISOString(),
            'devoir'    => [
                'intitule'  => $pv->devoir->intitule,
                'date'      => $pv->devoir->date?->format('d/m/Y'),
                'matiere'   => $pv->devoir->matiere_libelle,
                'enseignant' => $pv->devoir->enseignant_nom,
            ],
        ];
    }

    // ── Sync offline (SUR-14, PWA-05) ────────────────────────────────────

    /**
     * Rejoue un batch de données hors ligne (émargements + incidents + PV).
     * Idempotent par client_uuid. Priorité au surveillant principal
     * en cas de conflit (PWA-06).
     */
    public function syncOffline(array $batch, object $auteur, string $role): array
    {
        $resultats = [];

        foreach ($batch as $item) {
            $uuid = $item['client_uuid'] ?? null;
            if (!$uuid) {
                continue;
            }

            // Idempotence : déjà traité ?
            $existing = \App\Modules\Devoirs\Models\SyncOffline::where('client_uuid', $uuid)->first();
            if ($existing && $existing->etat === 'applique') {
                $resultats[] = ['uuid' => $uuid, 'etat' => 'deja_applique'];
                continue;
            }

            try {
                $etat = $this->appliquerItemSync($item, $auteur, $role);
                $resultats[] = ['uuid' => $uuid, 'etat' => $etat];

                \App\Modules\Devoirs\Models\SyncOffline::updateOrCreate(
                    ['client_uuid' => $uuid],
                    [
                        'devoir_id'      => $item['devoir_id'] ?? 0,
                        'utilisateur_id' => $auteur->id,
                        'utilisateur_type' => $this->typeAuteur($auteur),
                        'charge_utile'   => $item,
                        'etat'           => $etat,
                        'recu_le'        => now(),
                    ]
                );
            } catch (\Throwable $e) {
                $resultats[] = ['uuid' => $uuid, 'etat' => 'erreur', 'detail' => $e->getMessage()];
            }
        }

        return $resultats;
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function genererNumero(): string
    {
        $annee = now()->format('Y');
        $seq   = str_pad((string) (DevoirPV::whereYear('created_at', $annee)->count() + 1), 4, '0', STR_PAD_LEFT);

        return "PV-{$annee}-{$seq}";
    }

    private function appliquerItemSync(array $item, object $auteur, string $role): string
    {
        $type    = $item['type'] ?? null;
        $devoirId = $item['devoir_id'] ?? null;

        if (!$devoirId) {
            return 'ignore';
        }

        $devoir = Devoir::find($devoirId);
        if (!$devoir) {
            return 'ignore';
        }

        return match ($type) {
            'emargement' => $this->syncEmargement($devoir, $item, $auteur, $role),
            'incident'   => $this->syncIncident($devoir, $item, $auteur),
            'cloture'    => $this->syncCloture($devoir, $item, $auteur, $role),
            default      => 'ignore',
        };
    }

    private function syncEmargement(Devoir $d, array $item, object $a, string $r): string
    {
        app(EmargementService::class)->emarger($d, $item['pointages'] ?? [], $a, $r);
        return 'applique';
    }

    private function syncIncident(Devoir $d, array $item, object $a): string
    {
        $d->incidents()->create([
            'type'                => $item['incident_type'] ?? 'interruption',
            'heure_incident'      => $item['heure'] ?? now()->format('H:i'),
            'apprenants_concernes' => $item['apprenants'] ?? null,
            'description'         => $item['description'] ?? '',
            'saisi_par'           => $a->id,
        ]);
        return 'applique';
    }

    private function syncCloture(Devoir $d, array $item, object $a, string $r): string
    {
        if ($d->statut === 'en_cours') {
            app(EmargementService::class)->cloturer($d, $item, $a, $r);
        }
        return 'applique';
    }

    private function typeAuteur(object $a): string
    {
        return match (true) {
            $a instanceof \App\Models\User                 => 'user',
            $a instanceof \App\Modules\RH\Models\Professor => 'professor',
            default                                        => 'personal_information',
        };
    }
}
