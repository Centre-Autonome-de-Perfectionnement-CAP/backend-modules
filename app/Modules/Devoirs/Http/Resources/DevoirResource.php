<?php

namespace App\Modules\Devoirs\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DevoirResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'uuid'              => $this->uuid,
            'intitule'          => $this->intitule,
            'type'              => $this->type,
            'nature'            => $this->nature,
            'ponderation'       => $this->ponderation,
            'statut'            => $this->statut,
            'date'              => $this->date?->format('Y-m-d'),
            'heure_debut'       => $this->heure_debut?->format('H:i'),
            'duree_minutes'     => $this->duree_minutes,
            'date_ouverture'    => $this->date_ouverture?->toISOString(),
            'date_limite'       => $this->date_limite?->toISOString(),
            'motif_refus'       => $this->motif_refus,
            'session_commune'   => $this->session_commune,

            // Snapshots figés (INT-03) — lisibles même si le module source est indisponible
            'matiere'           => ['id' => $this->matiere_id, 'libelle' => $this->matiere_libelle],
            'enseignant'        => ['id' => $this->enseignant_id, 'nom' => $this->enseignant_nom],
            'salle'             => $this->whenLoaded('salles', fn () => $this->salles->map(fn ($s) => [
                'id' => $s->room_id, 'date' => $s->date?->format('Y-m-d'),
                'heure_debut' => substr((string) $s->heure_debut, 0, 5),
                'statut' => $s->statut,
            ])),

            'classes' => $this->whenLoaded('classes', fn () => $this->classes->map(fn ($c) => [
                'id' => $c->class_group_id, 'effectif' => $c->effectif,
            ])),

            'surveillances' => $this->whenLoaded('surveillances', fn () => $this->surveillances->map(fn ($s) => [
                'agent_id' => $s->agent_id, 'agent_type' => $s->agent_type,
                'role' => $s->role_surveillance, 'statut' => $s->statut,
            ])),

            'historique' => $this->whenLoaded('historique', fn () => $this->historique->map(fn ($h) => [
                'statut_apres' => $h->statut_apres, 'role' => $h->role_utilise,
                'motif' => $h->motif, 'le' => $h->created_at?->toISOString(),
            ])),

            'effectif_total' => $this->whenLoaded('classes', fn () => $this->effectifTotal()),
            'created_at'     => $this->created_at?->toISOString(),
        ];
    }
}
