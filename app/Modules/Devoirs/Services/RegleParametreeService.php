<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\DevoirRegle;
use Illuminate\Support\Facades\Cache;

/**
 * Lecture des paramètres du moteur de règles, avec cache.
 * Aucune valeur n'est écrite en dur dans le code (REG-01, ARC-03) :
 * chaque contrôle interroge ce service.
 */
class RegleParametreeService
{
    private const CACHE_KEY = 'devoirs:regles';
    private const CACHE_TTL = 300; // 5 min — invalidé à chaque écriture

    /** @var array<string, DevoirRegle>|null */
    private ?array $charge = null;

    public function entier(string $cle, ?int $defaut = null): int
    {
        $regle = $this->charger()[$cle] ?? null;

        if (!$regle) {
            if ($defaut !== null) {
                return $defaut;
            }
            // Valeur par défaut connue, sinon 0 (règle absente = pas de contrainte).
            return isset(DevoirRegle::DEFAUTS[$cle]) ? (int) DevoirRegle::DEFAUTS[$cle] : 0;
        }

        return $regle->valeurInt();
    }

    public function booleen(string $cle): bool
    {
        $regle = $this->charger()[$cle] ?? null;

        return $regle ? $regle->valeurBool() : filter_var(DevoirRegle::DEFAUTS[$cle] ?? '0', FILTER_VALIDATE_BOOL);
    }

    public function valeur(string $cle): string
    {
        return $this->charger()[$cle]?->valeur ?? (string) (DevoirRegle::DEFAUTS[$cle] ?? '');
    }

    /**
     * Modification d'une règle par l'admin, avec historique (REG-01).
     * Retourne false si la règle n'est pas modifiable.
     */
    public function modifier(string $cle, string $nouvelleValeur, int $adminId): bool
    {
        $regle = DevoirRegle::where('cle', $cle)->first();

        if (!$regle || !$regle->modifiable) {
            return false;
        }

        $avant = $regle->valeur;
        $regle->update(['valeur' => $nouvelleValeur]);

        \App\Modules\Devoirs\Models\DevoirRegleHistorique::create([
            'devoir_regle_id' => $regle->id,
            'valeur_avant'    => $avant,
            'valeur_apres'    => $nouvelleValeur,
            'modifiee_par'    => $adminId,
        ]);

        Cache::forget(self::CACHE_KEY);
        $this->charge = null;

        return true;
    }

    /** S'assure que toutes les règles par défaut existent en base. */
    public function peuplerDefauts(): void
    {
        foreach (DevoirRegle::DEFAUTS as $cle => $valeur) {
            DevoirRegle::firstOrCreate(
                ['cle' => $cle],
                ['valeur' => $valeur, 'type' => 'entier', 'modifiable' => true],
            );
        }
        Cache::forget(self::CACHE_KEY);
        $this->charge = null;
    }

    /** @return array<string, DevoirRegle> */
    private function charger(): array
    {
        if ($this->charge !== null) {
            return $this->charge;
        }

        $this->charge = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            $defauts = collect();
            foreach (DevoirRegle::DEFAUTS as $cle => $valeur) {
                $defauts->put($cle, new DevoirRegle(['cle' => $cle, 'valeur' => $valeur]));
            }

            return DevoirRegle::all()->keyBy('cle')
                ->union($defauts) // les règles présentes écrasent les défauts
                ->all();
        });

        return $this->charge;
    }
}
