<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirConsigne;
use App\Modules\Devoirs\Models\DevoirModele;
use App\Modules\Devoirs\Models\DevoirSalle;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Proposition multi-blocs avec auto-save (PRO-04), duplication
 * depuis modèle (PRO-03), session commune (PRO-04 bis), récurrence
 * (PRO-05). Chaque appel de sauvegarde de bloc est idempotent.
 */
class DevoirPropositionService
{
    public function __construct(
        private readonly DevoirService $devoirService,
        private readonly SujetConfidentialiteService $sujetService,
    ) {
    }

    // ── Blocs ─────────────────────────────────────────────────────────────

    /**
     * Sauvegarde d'un bloc du formulaire (auto-save PRO-04).
     * Les champs non fournis sont préservés (merge partiel).
     */
    public function sauvegarderBloc(Devoir $devoir, string $bloc, array $donnees, object $auteur): Devoir
    {
        $champsDuBloc = $this->champsDuBloc($bloc);
        $update = array_intersect_key($donnees, array_flip($champsDuBloc));

        if (!empty($update)) {
            $devoir->update($update);
        }

        // Bloc "rattachement" : sync des classes
        if ($bloc === 'rattachement' && isset($donnees['classes'])) {
            $this->devoirService->modifier($devoir, $auteur, 'enseignant', ['classes' => $donnees['classes']]);
        }

        // Bloc "lieu" : réservation souhaitée
        if ($bloc === 'lieu' && isset($donnees['salle_id'])) {
            $this->mettreAJourSalle($devoir, (int) $donnees['salle_id']);
        }

        // Bloc "consignes"
        if ($bloc === 'consignes') {
            DevoirConsigne::updateOrCreate(
                ['devoir_id' => $devoir->id],
                array_intersect_key($donnees, array_flip([
                    'documents_autorises', 'calculatrice', 'materiel',
                    'barème', 'consignes_particulieres', 'formats_depot',
                    'accepter_tardifs', 'penalite_retard',
                ]))
            );
        }

        return $devoir->fresh(['classes', 'salles', 'consigne']);
    }

    /**
     * Reprise de la saisie : retourne l'état de tous les blocs.
     */
    public function etatBlocs(Devoir $devoir): array
    {
        $devoir->load(['classes', 'salles', 'consigne']);

        return [
            'identification' => [
                'intitule'    => $devoir->intitule,
                'type'        => $devoir->type,
                'nature'      => $devoir->nature,
                'ponderation' => $devoir->ponderation,
            ],
            'rattachement' => [
                'annee_academique_id' => $devoir->annee_academique_id,
                'semestre'            => $devoir->semestre,
                'matiere_id'          => $devoir->matiere_id,
                'enseignant_id'       => $devoir->enseignant_id,
                'classes'             => $devoir->classes->pluck('class_group_id'),
            ],
            'calendrier' => [
                'date'           => $devoir->date?->format('Y-m-d'),
                'heure_debut'    => $devoir->heure_debut?->format('H:i'),
                'duree_minutes'  => $devoir->duree_minutes,
                'date_ouverture' => $devoir->date_ouverture?->toISOString(),
                'date_limite'    => $devoir->date_limite?->toISOString(),
            ],
            'lieu' => [
                'salle_id' => $devoir->salles->first()?->room_id,
                'statut'   => $devoir->salles->first()?->statut,
            ],
            'consignes' => $devoir->consigne?->toArray() ?? [],
            'sujet_depose' => $devoir->sujets()->exists(),
        ];
    }

    // ── Duplication et modèles (PRO-03) ──────────────────────────────────

    /**
     * Dupliquer depuis un modèle existant ou depuis un devoir passé.
     */
    public function depuisModele(int $modeleId, object $auteur, string $role): Devoir
    {
        $modele = DevoirModele::findOrFail($modeleId);
        $contenu = $modele->contenu;

        return $this->devoirService->creerBrouillon($auteur, $role, array_merge($contenu, [
            'intitule' => ($contenu['intitule'] ?? 'Devoir') . ' (depuis modèle)',
            'classes'  => $contenu['classes'] ?? [],
        ]));
    }

    /**
     * Sauvegarder le devoir courant comme modèle (PRO-03).
     */
    public function sauvegarderCommeModele(Devoir $devoir, string $nom, bool $partage, object $auteur): DevoirModele
    {
        return DevoirModele::create([
            'nom'          => $nom,
            'enseignant_id' => $devoir->enseignant_id,
            'partage'      => $partage,
            'contenu'      => [
                'intitule'      => $devoir->intitule,
                'type'          => $devoir->type,
                'nature'        => $devoir->nature,
                'ponderation'   => $devoir->ponderation,
                'duree_minutes' => $devoir->duree_minutes,
                'matiere_id'    => $devoir->matiere_id,
                'classes'       => $devoir->classes->pluck('class_group_id')->all(),
            ],
        ]);
    }

    // ── Récurrence (PRO-05) ───────────────────────────────────────────────

    /**
     * Génère une proposition de brouillon par date (chacune contrôlée
     * individuellement). Retourne les IDs créés.
     *
     * @param  array<int, array{date: string, heure_debut?: string}> $occurrences
     * @return array<int, int>
     */
    public function creerRecurrence(Devoir $source, array $occurrences, object $auteur, string $role): array
    {
        $ids = [];

        foreach ($occurrences as $occ) {
            $nouveau = $this->devoirService->creerBrouillon($auteur, $role, [
                'intitule'            => $source->intitule,
                'type'                => $source->type,
                'nature'              => $source->nature,
                'ponderation'         => $source->ponderation,
                'annee_academique_id' => $source->annee_academique_id,
                'semestre'            => $source->semestre,
                'matiere_id'          => $source->matiere_id,
                'enseignant_id'       => $source->enseignant_id,
                'division_id'         => $source->division_id,
                'date'                => $occ['date'],
                'heure_debut'         => $occ['heure_debut'] ?? $source->heure_debut?->format('H:i'),
                'duree_minutes'       => $source->duree_minutes,
                'classes'             => $source->classes->pluck('class_group_id')->all(),
            ]);
            $ids[] = $nouveau->id;
        }

        AuditLog::ecrire($auteur, $role, 'recurrence', 'devoir', $source->id, count($occurrences) . ' occurrences créées');

        return $ids;
    }

    // ── Session commune (PRO-04) ──────────────────────────────────────────

    /**
     * Resp. Division crée directement : validation implicite (PRO-04).
     */
    public function creerSessionCommune(array $donnees, object $responsable, string $role): Devoir
    {
        $devoir = $this->devoirService->creerBrouillon($responsable, $role, array_merge($donnees, [
            'session_commune' => true,
        ]));

        // Transition directe brouillon → validé (validation implicite)
        $this->devoirService->changerStatut($devoir, 'soumis', $responsable, $role);
        $this->devoirService->changerStatut($devoir, 'valide', $responsable, $role);

        return $devoir->fresh();
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function champsDuBloc(string $bloc): array
    {
        return match ($bloc) {
            'identification' => ['intitule', 'type', 'nature', 'ponderation'],
            'rattachement'   => ['annee_academique_id', 'semestre', 'matiere_id', 'enseignant_id', 'division_id'],
            'calendrier'     => ['date', 'heure_debut', 'duree_minutes', 'date_ouverture', 'date_limite'],
            'lieu'           => [], // géré par mettreAJourSalle
            'consignes'      => [], // géré via DevoirConsigne
            default          => [],
        };
    }

    private function mettreAJourSalle(Devoir $devoir, int $roomId): void
    {
        if (!$devoir->date || !$devoir->heure_debut || !$devoir->duree_minutes) {
            return;
        }

        $heureDebut = $devoir->heure_debut->format('H:i');
        $heureFin   = Carbon::parse($heureDebut)->addMinutes($devoir->duree_minutes)->format('H:i');

        DevoirSalle::updateOrCreate(
            ['devoir_id' => $devoir->id],
            [
                'room_id'          => $roomId,
                'date'             => $devoir->date,
                'heure_debut'      => $heureDebut,
                'heure_fin'        => $heureFin,
                'capacite_requise' => $devoir->effectifTotal(),
                'statut'           => 'souhaitee',
            ]
        );
    }
}
