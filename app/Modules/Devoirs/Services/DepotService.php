<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirDepot;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dépôt d'un travail par un apprenant pour un devoir non surveillé.
 * NSV-02 : accusé horodaté ; NSV-03 : retards ; NSV-04 : rapport ;
 * NSV-06 : stockage chiffré ; SEC-05 : contrôle type/taille.
 */
class DepotService
{
    private const DISK     = 'local';
    private const REP      = 'devoirs/depots';
    private const TYPES_OK = ['pdf', 'doc', 'docx', 'odt', 'jpg', 'jpeg', 'png', 'zip', 'tar', 'gz'];
    private const TAILLE_MAX_MO = 50;

    public function __construct(
        private readonly RegleParametreeService $regles,
    ) {
    }

    // ── Dépôt (NSV-02) ────────────────────────────────────────────────────

    public function deposer(Devoir $devoir, UploadedFile $fichier, int $apprenantId, object $auteur): DevoirDepot
    {
        $this->validerFichier($fichier, $devoir);
        $this->validerAcces($devoir, $apprenantId);

        $tardif    = $this->estTardif($devoir);
        $penalite  = null;

        // NSV-03 : refus ou pénalité selon règle de l'enseignant
        if ($tardif) {
            $consigne = $devoir->consigne;
            if ($consigne && !$consigne->accepter_tardifs) {
                throw ValidationException::withMessages([
                    'fichier' => ['La date limite est dépassée et les dépôts tardifs ne sont pas acceptés (NSV-03).'],
                ]);
            }
            $penalite = $consigne?->penalite_retard;
        }

        // Chiffrement au repos (NSV-06)
        $contenu      = file_get_contents($fichier->getRealPath());
        $nomFichier   = Str::uuid() . '.enc';
        $chemin       = self::REP . '/' . $nomFichier;
        Storage::disk(self::DISK)->put($chemin, encrypt($contenu));

        $depot = DevoirDepot::create([
            'uuid'             => (string) Str::uuid(),
            'devoir_id'        => $devoir->id,
            'apprenant_id'     => $apprenantId,
            'chemin_stockage'  => $chemin,
            'nom_original'     => $fichier->getClientOriginalName(),
            'taille'           => $fichier->getSize(),
            'mime_type'        => $fichier->getMimeType() ?? 'application/octet-stream',
            'tardif'           => $tardif,
            'penalite_appliquee' => $penalite,
            'depot_le'         => now(),
            'accuse_numero'    => $this->genererAccuse($devoir),
        ]);

        AuditLog::ecrire($auteur, 'apprenant', 'deposer_travail', 'devoir_depot', $depot->id);

        return $depot;
    }

    // ── Accusé de réception (NSV-02) ──────────────────────────────────────

    public function accuse(DevoirDepot $depot): array
    {
        return [
            'numero'       => $depot->accuse_numero,
            'devoir_id'    => $depot->devoir_id,
            'apprenant_id' => $depot->apprenant_id,
            'fichier'      => $depot->nom_original,
            'taille'       => $depot->taille,
            'depose_le'    => $depot->depot_le->toISOString(),
            'tardif'       => $depot->tardif,
            'penalite'     => $depot->penalite_appliquee,
        ];
    }

    // ── Rapport de dépôt (NSV-04) ─────────────────────────────────────────

    public function rapport(Devoir $devoir): array
    {
        $devoir->load(['classes', 'depots']);

        // Tous les apprenants des classes concernées
        $apprenantIds = collect();
        foreach ($devoir->classes as $dc) {
            $ids = \App\Modules\Inscription\Models\StudentGroup::where('class_group_id', $dc->class_group_id)->pluck('student_id');
            $apprenantIds = $apprenantIds->merge($ids);
        }
        $apprenantIds = $apprenantIds->unique()->values();

        $deposants   = $devoir->depots->pluck('apprenant_id');
        $absents     = $apprenantIds->diff($deposants)->values();
        $tardifs     = $devoir->depots->where('tardif', true)->pluck('apprenant_id');

        return [
            'devoir_id'   => $devoir->id,
            'echéance'    => $devoir->date_limite?->toISOString(),
            'total'       => $apprenantIds->count(),
            'deposants'   => $deposants->count(),
            'absents'     => $absents->count(),
            'tardifs'     => $tardifs->count(),
            'liste_absents' => $absents->all(),
            'liste_tardifs' => $tardifs->all(),
        ];
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function validerFichier(UploadedFile $f, Devoir $devoir): void
    {
        $ext     = strtolower($f->getClientOriginalExtension());
        $tailleMo = $f->getSize() / 1024 / 1024;

        $formatsAutorises = $devoir->consigne?->formats_depot ?? self::TYPES_OK;

        if (!in_array($ext, $formatsAutorises, true)) {
            throw ValidationException::withMessages([
                'fichier' => ["Format non autorisé ({$ext}). Formats acceptés : " . implode(', ', $formatsAutorises) . ' (SEC-05).'],
            ]);
        }

        if ($tailleMo > self::TAILLE_MAX_MO) {
            throw ValidationException::withMessages([
                'fichier' => ["Fichier trop lourd ({$tailleMo} Mo). Maximum : " . self::TAILLE_MAX_MO . ' Mo (SEC-05).'],
            ]);
        }
    }

    private function validerAcces(Devoir $devoir, int $apprenantId): void
    {
        // Vérifier que l'apprenant est bien dans une des classes du devoir.
        // Tolérant si la table student_groups est absente (INT-04 : module
        // Inscription indisponible).
        try {
            $classIds = $devoir->classes->pluck('class_group_id');
            if ($classIds->isEmpty()) {
                return; // aucune classe associée : pas de restriction
            }

            $inscrit = \App\Modules\Inscription\Models\StudentGroup::whereIn('class_group_id', $classIds)
                ->where('student_id', $apprenantId)
                ->exists();

            abort_unless($inscrit, 403, 'Vous n\'êtes pas inscrit dans une classe concernée par ce devoir.');
        } catch (\Illuminate\Database\QueryException $e) {
            // Table absente (INT-04) : on laisse passer
        }
    }

    private function estTardif(Devoir $devoir): bool
    {
        return $devoir->date_limite !== null && now()->gt($devoir->date_limite);
    }

    private function genererAccuse(Devoir $devoir): string
    {
        $seq = str_pad((string) ($devoir->depots()->count() + 1), 4, '0', STR_PAD_LEFT);
        return 'DEP-' . $devoir->id . '-' . $seq . '-' . now()->format('YmdHis');
    }
}
