<?php

namespace Database\Seeders;

use App\Modules\Devoirs\Models\ModeleMessage;
use App\Modules\Devoirs\Services\RegleParametreeService;
use Illuminate\Database\Seeder;

/**
 * Règles par défaut du moteur (points à confirmer 6, 7, 8 du cahier)
 * et premiers modèles de messages (NOT-01).
 */
class DevoirsSeeder extends Seeder
{
    public function run(): void
    {
        // Règles paramétrées (REG-01, ARC-03) — idempotent.
        app(RegleParametreeService::class)->peuplerDefauts();

        // Modèles de messages par événement (NOT-01, Tableau 9).
        $modeles = [
            ['evenement' => 'devoir_soumis', 'canal' => 'push', 'objet' => null,
             'corps' => 'Un devoir de {{matiere}} pour {{classe}} a été soumis et attend votre validation.'],
            ['evenement' => 'devoir_valide', 'canal' => 'push',
             'corps' => 'Votre devoir de {{matiere}} ({{classe}}) du {{date}} a été validé.'],
            ['evenement' => 'devoir_rejete', 'canal' => 'push',
             'corps' => 'Votre devoir de {{matiere}} a été refusé. Motif : {{motif}}. Vous pouvez le corriger et le resoumettre.'],
            ['evenement' => 'devoir_publie', 'canal' => 'push',
             'corps' => 'Devoir de {{matiere}} le {{date}} à {{heure}}, salle {{salle}}. {{consignes}}'],
            ['evenement' => 'surveillance_assignee', 'canal' => 'whatsapp',
             'corps' => 'Vous êtes convoqué(e) comme surveillant du devoir {{matiere}} ({{classe}}) le {{date}} à {{heure}}, salle {{salle}}.'],
            ['evenement' => 'rappel_surveillance', 'canal' => 'whatsapp',
             'corps' => 'Rappel : surveillance du devoir {{matiere}} {{quand}}, salle {{salle}}.'],
            ['evenement' => 'devoir_reporte', 'canal' => 'whatsapp', 'critique' => true,
             'corps' => 'Devoir de {{matiere}} reporté : nouvelle date {{date}} à {{heure}}, salle {{salle}}. Motif : {{motif}}.'],
            ['evenement' => 'devoir_annule', 'canal' => 'whatsapp', 'critique' => true,
             'corps' => 'Le devoir de {{matiere}} du {{date}} est ANNULÉ. Motif : {{motif}}.'],
            ['evenement' => 'pv_disponible', 'canal' => 'email', 'objet' => 'PV du devoir {{matiere}}',
             'corps' => 'Le procès-verbal du devoir de {{matiere}} ({{classe}}) du {{date}} est disponible.'],
            ['evenement' => 'echeance_non_surveille', 'canal' => 'push',
             'corps' => 'Rappel : le travail de {{matiere}} est à rendre avant le {{date_limite}}.'],
        ];

        foreach ($modeles as $m) {
            ModeleMessage::firstOrCreate(
                ['evenement' => $m['evenement'], 'canal' => $m['canal']],
                [
                    'objet'   => $m['objet'] ?? null,
                    'corps'   => $m['corps'],
                    'critique' => $m['critique'] ?? false,
                ]
            );
        }
    }
}
