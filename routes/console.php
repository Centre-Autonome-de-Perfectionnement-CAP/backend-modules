<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('demandes:send-reminders')
    ->weekdays()
    ->dailyAt('10:00')
    ->timezone('Africa/Porto-Novo');

// Stages : relance (J+3) puis expiration (J+7) des propositions sans réponse.
// Tous les jours : ces messages vont aux demandeurs, pas au personnel.
Schedule::command('stages:process-deadlines')
    ->dailyAt('09:00')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(30);

// Stages : groupe WhatsApp annuel (ajout des stagiaires qui commencent,
// retrait une semaine après la fin).
Schedule::command('stages:process-activations')
    ->everyFifteenMinutes()
    ->withoutOverlapping(15);

// Stages : rapports (rappels aux stagiaires à 9h - le vendredi pour les rapports hebdomadaires -, récapitulatifs
// de fin de journée ouvrée au personnel : rapports journaliers, actions des superviseurs).
Schedule::command('stages:process-reports')
    ->dailyAt('09:00')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(30);
Schedule::command('stages:process-reports --digest')
    ->weekdays()
    ->dailyAt('17:45')
    ->timezone('Africa/Porto-Novo');
// Stages : commentaires de rapports, un message par rafale de 10 minutes.
Schedule::command('stages:process-reports --comments')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Stages : attestations (préparation à J-7, relances), jours ouvrés.
Schedule::command('stages:process-attestations')
    ->weekdays()
    ->dailyAt('08:15')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(30);

// Stages : messagerie (rappels WhatsApp groupés, effacement après 7 jours).
Schedule::command('stages:process-chat')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('stages:sync-whatsapp-group')
    ->dailyAt('10:30')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(60);

// Stages : notes de service, notes de fin et bulletins effacés après l'envoi
// (régénérés à la demande, l'envoi reste dans l'historique).
Schedule::call(fn () => app(\App\Modules\Stages\Services\StagePdfService::class)->purgeSentFiles())
    ->name('stages:purge-documents')
    ->dailyAt('03:20')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(30);

// Inscription : fichiers joints aux messages WhatsApp groupés, effacés après quelques jours.
Schedule::call(fn () => app(\App\Modules\Inscription\Services\WhatsAppBroadcastService::class)->purgeFiles())
    ->name('inscription:purge-diffusions')
    ->dailyAt('03:10')
    ->timezone('Africa/Porto-Novo')
    ->withoutOverlapping(30);

// Filet de sécurité des notifications : si aucun worker ne tourne (crash,
// redémarrage serveur), le scheduler vide la file chaque minute. Sans effet
// gênant quand les workers sont actifs (withoutOverlapping, arrêt à vide).
Schedule::command('queue:work --queue=default,emails --stop-when-empty --sleep=1 --tries=3 --timeout=85 --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Récapitulatif WhatsApp du personnel des stages : un message par personne.
foreach (['10:00', '13:00', '17:45'] as $time) {
    Schedule::command('stages:send-staff-digest')
        ->weekdays()
        ->dailyAt($time)
        ->timezone('Africa/Porto-Novo')
        ->withoutOverlapping(10);
}
