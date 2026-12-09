<?php

namespace App\Modules\Devoirs\Services;

/**
 * Résultat d'un passage du moteur de règles (§8).
 *
 * - blocage : la soumission est impossible, message explicite REG-02
 * - alerte  : la soumission est possible mais signalée (ex. enseignant occupé)
 * - derogation_possible : le blocage peut être levé par le Resp. Division (REG-03)
 */
class ResultatControle
{
    /** @var array<int, array{code: string, message: string, derogation: bool, creneaux?: array}> */
    private array $blocages = [];

    /** @var array<int, array{code: string, message: string}> */
    private array $alertes = [];

    /** @var array<int, array{date: string, heure_debut: string, duree: int, salle_id: ?int}> */
    private array $creneauxProposes = [];

    public function __construct(private readonly RegleParametreeService $regles)
    {
    }

    public function blocage(string $code, string $message, bool $derogationPossible = false): self
    {
        $this->blocages[] = compact('code', 'message') + ['derogation' => $derogationPossible];
        return $this;
    }

    public function alerte(string $code, string $message): self
    {
        $this->alertes[] = compact('code', 'message');
        return $this;
    }

    public function creneaux(array $creneaux): self
    {
        $this->creneauxProposes = $creneaux;
        return $this;
    }

    public function estValide(): bool
    {
        return $this->blocages === [];
    }

    public function aDerogations(): bool
    {
        foreach ($this->blocages as $b) {
            if ($b['derogation']) {
                return true;
            }
        }
        return false;
    }

    public function blocages(): array
    {
        return $this->blocages;
    }

    public function alertes(): array
    {
        return $this->alertes;
    }

    /** Le résultat sérialisé, enrichi des 3 créneaux compatibles (REG-04). */
    public function toArray(): array
    {
        return [
            'valide'      => $this->estValide(),
            'blocages'    => $this->blocages,
            'alertes'     => $this->alertes,
            'creneaux'    => $this->creneauxProposes,
            'derogation'  => $this->aDerogations(),
        ];
    }
}
