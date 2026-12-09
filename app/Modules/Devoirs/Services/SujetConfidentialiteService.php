<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirSujet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Dépôt et consultation du sujet d'un devoir.
 *
 * PRO-06 : le sujet est invisible des surveillants et des apprenants
 * jusqu'à l'heure d'ouverture paramétrée ; seuls l'enseignant et le
 * Resp. Division y ont accès.
 *
 * SEC-03 : chaque consultation est tracée dans audit_logs.
 * SEC-02 : fichier stocké chiffré (chemin opaque dans Storage::disk('local')).
 */
class SujetConfidentialiteService
{
    private const DISK = 'local';
    private const REP  = 'devoirs/sujets';

    /**
     * Déposer le sujet (ou le remplacer). Stockage chiffré.
     */
    public function deposer(Devoir $devoir, UploadedFile $fichier, object $auteur, string $role): DevoirSujet
    {
        // Supprimer l'ancien si existant
        $ancien = $devoir->sujets()->latest()->first();
        if ($ancien) {
            Storage::disk(self::DISK)->delete($ancien->chemin_stockage);
            $ancien->delete();
        }

        // Contenu chiffré
        $contenu     = file_get_contents($fichier->getRealPath());
        $contenuCrypt = encrypt($contenu);             // chiffrement Laravel (AES-256-CBC)
        $nomFichier  = Str::uuid() . '.enc';
        $chemin      = self::REP . '/' . $nomFichier;

        Storage::disk(self::DISK)->put($chemin, $contenuCrypt);

        $sujet = $devoir->sujets()->create([
            'chemin_stockage' => $chemin,
            'nom_original'    => $fichier->getClientOriginalName(),
            'taille'          => $fichier->getSize(),
            'empreinte_sha256' => hash('sha256', $contenu),
            'chiffre'         => true,
            'depose_par'      => $auteur->id,
        ]);

        AuditLog::ecrire($auteur, $role, 'deposer_sujet', 'devoir_sujet', $sujet->id);

        return $sujet;
    }

    /**
     * Accéder au contenu du sujet (déchiffré). Vérifie l'heure d'ouverture.
     * Lève une exception si accès non autorisé ou sujet non encore ouvert.
     *
     * @return array{nom: string, contenu: string, mime: string}
     */
    public function acceder(Devoir $devoir, object $auteur, string $role): array
    {
        $sujet = $devoir->sujets()->latest()->firstOrFail();

        // PRO-06 : heure d'ouverture pour non surveillé
        if ($devoir->type === 'non_surveille'
            && $devoir->date_ouverture
            && now()->lt($devoir->date_ouverture)
            && !in_array($role, ['enseignant', 'responsable_division', 'admin_service'], true)
        ) {
            abort(403, "Le sujet n'est pas encore accessible (ouverture le {$devoir->date_ouverture->format('d/m/Y H:i')}).");
        }

        // Accès restreint hors enseignant / Resp. Division (PRO-06)
        if (!in_array($role, ['enseignant', 'responsable_division', 'admin_service'], true)) {
            // Surveilleurs : accès à partir de l'heure de début du devoir
            if ($devoir->heure_debut && now()->lt($devoir->date->setTimeFromTimeString($devoir->heure_debut->format('H:i:s')))) {
                abort(403, 'Le sujet n\'est accessible qu\'à partir de l\'heure de début du devoir.');
            }
        }

        $contenuCrypt = Storage::disk(self::DISK)->get($sujet->chemin_stockage);
        if (!$contenuCrypt) {
            abort(500, 'Fichier sujet introuvable.');
        }

        $contenu = decrypt($contenuCrypt);

        // Journal de consultation (SEC-03)
        AuditLog::ecrire($auteur, $role, 'consulter_sujet', 'devoir_sujet', $sujet->id);

        // Marquer comme ouvert la première fois
        if (!$sujet->ouvert_le) {
            $sujet->update(['ouvert_le' => now()]);
        }

        return [
            'nom'     => $sujet->nom_original,
            'contenu' => base64_encode($contenu),
            'mime'    => $this->guessMime($sujet->nom_original),
        ];
    }

    private function guessMime(string $nom): string
    {
        $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'jpg', 'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            default => 'application/octet-stream',
        };
    }
}
