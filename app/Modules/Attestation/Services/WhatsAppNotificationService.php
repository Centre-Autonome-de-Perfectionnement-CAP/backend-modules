<?php

namespace App\Modules\Attestation\Services;

/**
 * Textes WhatsApp du module Attestation.
 *
 * Aucun envoi direct au pont WhatsApp ici : l'envoi passe par la file
 * commune (Notifier, SendNotificationJob). QuittanceController utilise
 * quittanceMessage() comme légende du PDF de quittance.
 *
 * Règles : aucun emoji, mise en forme WhatsApp (*gras*, _italique_).
 */
class WhatsAppNotificationService
{
    private const ETAB = 'CAP-EPAC';

    /** Texte du message quittance (légende du PDF envoyé par la file WhatsApp commune). */
    public function quittanceMessage(string $quittanceNumber, string $reference, string $nomEtudiant): string
    {
        return implode("\n\n", [
            '*' . self::ETAB . "*\n_Quittance générée_",
            "Bonjour {$nomEtudiant},",
            'Votre quittance a été générée avec succès.',
            "*Quittance :* n° {$quittanceNumber}\n*Demande :* {$reference}",
            "Elle vous a également été envoyée par e-mail.",
        ]);
    }
}
