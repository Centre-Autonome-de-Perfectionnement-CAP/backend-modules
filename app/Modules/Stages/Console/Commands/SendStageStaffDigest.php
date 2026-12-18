<?php

namespace App\Modules\Stages\Console\Commands;

use App\Modules\Stages\Services\StageNotifier;
use Illuminate\Console\Command;

/**
 * Récapitulatif WhatsApp du personnel des stages : un seul message par
 * personne, avec les notifications mises de côté depuis le précédent
 * (planifié à 10h, 13h et 17h45 les jours ouvrés).
 */
class SendStageStaffDigest extends Command
{
    protected $signature = 'stages:send-staff-digest';

    protected $description = 'Envoie le récapitulatif WhatsApp des notifications de stage au personnel (un message par personne)';

    public function handle(StageNotifier $notifier): int
    {
        $sent = $notifier->sendStaffDigest();
        $this->info("Récapitulatifs envoyés : {$sent}");

        return self::SUCCESS;
    }
}
