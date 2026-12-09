<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CAP Devoirs — structure de données principale (§23 du cahier des charges).
 *
 * Entités propres : Devoir, DevoirClasse, DevoirSujet, DevoirConsigne,
 * DevoirSalle, DevoirSurveillance, DevoirEmargement, DevoirIncident,
 * DevoirPV, DevoirDepot, DevoirDerogation, DevoirStatutHistorique,
 * DevoirModele, DevoirRegle (+ historique), PeriodeEvaluation, Interim,
 * PreferenceNotification, ModeleMessage, Notification, SyncOffline,
 * AuditLog, PushSubscription.
 *
 * Les tables n'ont PAS de clés étrangères vers les modules sources
 * (INT-04 : l'indisponibilité d'un module source ne doit pas bloquer
 * la consultation) : les références (classes, salles, matières,
 * enseignants) sont des colonnes indexées sans contrainte, à
 * l'exception des snapshots figés INT-03.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Devoir ────────────────────────────────────────────────────────
        Schema::create('devoirs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 36)->unique();

            // Rattachement (références modules sources, sans FK — INT-04)
            $t->unsignedBigInteger('annee_academique_id')->nullable()->index();
            $t->unsignedTinyInteger('semestre')->nullable();          // 1 | 2
            $t->unsignedBigInteger('matiere_id')->nullable()->index(); // course_elements.id
            $t->unsignedBigInteger('enseignant_id')->nullable()->index(); // professors.id
            $t->unsignedBigInteger('division_id')->nullable()->index();   // périmètre Resp. Division

            // Identification (Tableau 6)
            $t->string('intitule', 200);
            $t->string('type', 20)->default('surveille');    // surveille | non_surveille
            $t->string('nature', 30)->default('devoir');     // devoir | composition | controle_continu | travail
            $t->unsignedSmallInteger('ponderation')->nullable();

            // Calendrier
            $t->date('date')->nullable();
            $t->time('heure_debut')->nullable();
            $t->unsignedSmallInteger('duree_minutes')->nullable();
            $t->timestamp('date_ouverture')->nullable();   // sujet non surveillé (PRO-06)
            $t->timestamp('date_limite')->nullable();      // dépôt non surveillé

            // Décision (§9)
            $t->string('statut', 20)->default('brouillon')->index();
            // brouillon|soumis|valide|rejete|planifie|en_cours|termine|cloture|reporte|annule
            $t->text('motif_refus')->nullable();
            $t->json('contre_proposition')->nullable();     // créneau alternatif proposé
            $t->unsignedBigInteger('validated_by')->nullable(); // users.id

            // Snapshots figés à la validation (INT-03)
            $t->string('matiere_libelle', 200)->nullable();
            $t->string('enseignant_nom', 150)->nullable();
            $t->string('salle_libelle', 100)->nullable();
            $t->date('snapshot_at')->nullable();

            // Traçabilité
            $t->unsignedBigInteger('created_by')->nullable()->index();
            $t->string('created_by_type', 30)->nullable(); // user | professor | personal_information
            $t->boolean('session_commune')->default(false); // PRO-04

            $t->timestamps();
            $t->softDeletes();

            $t->index(['statut', 'date']);
            $t->index(['type', 'date']);
        });

        // ── DevoirClasse (devoir multi-classes, PRO-02) ───────────────────
        Schema::create('devoir_classes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('class_group_id')->index();
            $t->unsignedInteger('effectif')->default(0);  // figé à la validation
            $t->timestamps();
            $t->unique(['devoir_id', 'class_group_id']);
        });

        // ── DevoirSujet (chiffré, PRO-06 / SEC-03) ────────────────────────
        Schema::create('devoir_sujets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->string('chemin_stockage', 255);          // disque chiffré
            $t->string('nom_original', 255);
            $t->unsignedBigInteger('taille')->default(0);
            $t->string('empreinte_sha256', 64);
            $t->boolean('chiffre')->default(true);
            $t->timestamp('ouvert_le')->nullable();
            $t->unsignedBigInteger('depose_par')->nullable();
            $t->timestamps();
        });

        // ── DevoirConsigne (§7 bloc Consignes + §11 NSV-01) ───────────────
        Schema::create('devoir_consignes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->boolean('documents_autorises')->default(false);
            $t->boolean('calculatrice')->default(false);
            $t->string('materiel', 255)->nullable();
            $t->text('barème')->nullable();
            $t->text('consignes_particulieres')->nullable();
            $t->json('formats_depot')->nullable();       // document|image|archive
            $t->boolean('accepter_tardifs')->default(false); // NSV-03
            $t->unsignedSmallInteger('penalite_retard')->nullable(); // % (NSV-03)
            $t->timestamps();
        });

        // ── DevoirSalle (réservation, ARC-02) ─────────────────────────────
        Schema::create('devoir_salles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('room_id')->index();          // rooms (EDT)
            $t->date('date')->index();
            $t->time('heure_debut');
            $t->time('heure_fin');
            $t->unsignedInteger('capacite_requise')->default(0);
            $t->string('statut', 12)->default('souhaitee'); // souhaitee | reservee | liberee
            $t->timestamps();
            // Anti-doublon même en cas d'actions simultanées (REG-06, ARC-02)
            $t->unique(['room_id', 'date', 'heure_debut'], 'devoir_salle_unique_creneau');
        });

        // ── DevoirSurveillance (§10.1) ────────────────────────────────────
        Schema::create('devoir_surveillances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('agent_id')->index();          // professors.id ou users.id
            $t->string('agent_type', 20)->default('professor');   // professor | user
            $t->string('role_surveillance', 12)->default('appui'); // principal | appui
            $t->string('statut', 20)->default('assignee');
            // assignee|acceptee|empechement|remplacee|liberee
            $t->text('motif_empêchement')->nullable();
            $t->unsignedBigInteger('remplacant_par')->nullable(); // devoir_surveillances.id
            $t->timestamps();
            $t->unique(['devoir_id', 'agent_id']);
        });

        // ── DevoirEmargement (SUR-08) ─────────────────────────────────────
        Schema::create('devoir_emargements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('apprenant_id')->index();  // personal_information.id
            $t->string('statut', 10)->default('present');     // present | absent | retard
            $t->timestamp('pointe_le')->nullable();
            $t->string('methode', 12)->default('manuel');     // manuel | qr
            $t->unsignedBigInteger('surveillant_id')->nullable();
            $t->timestamps();
            $t->unique(['devoir_id', 'apprenant_id']);
        });

        // ── DevoirIncident (SUR-09) ───────────────────────────────────────
        Schema::create('devoir_incidents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->string('type', 30); // fraude_presumee|telephone|sortie|malaise|panne|interruption|conflit_signale
            $t->time('heure_incident');
            $t->json('apprenants_concernes')->nullable();
            $t->text('description');
            $t->string('piece_jointe', 255)->nullable();
            $t->unsignedBigInteger('saisi_par')->nullable();
            $t->boolean('dossier_suite')->default(false);    // SUR-15
            $t->timestamps();
        });

        // ── DevoirPV (SUR-11 à SUR-15) ───────────────────────────────────
        Schema::create('devoir_pvs', function (Blueprint $t) {
            $t->id();
            $t->string('numero', 20)->unique();               // PV-AAAA-XXXX (DOC-04)
            $t->unsignedBigInteger('devoir_id')->unique();
            $t->timestamp('debut_reel')->nullable();
            $t->timestamp('fin_reelle')->nullable();
            $t->unsignedInteger('presents')->default(0);
            $t->unsignedInteger('absents')->default(0);
            $t->unsignedInteger('retards')->default(0);
            $t->unsignedInteger('copies_ramassees')->default(0);
            $t->text('observations')->nullable();
            $t->string('statut', 12)->default('brouillon');  // brouillon|valide|transmis
            $t->timestamp('valide_le')->nullable();
            $t->unsignedBigInteger('valide_par')->nullable(); // surveillant principal
            $t->json('confirmations_appui')->nullable();     // SUR-12
            $t->string('qr_token', 40)->unique();             // DOC-04
            $t->timestamps();
        });

        // ── DevoirDepot (NSV-02) ──────────────────────────────────────────
        Schema::create('devoir_depots', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 36)->unique();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('apprenant_id')->index();
            $t->string('chemin_stockage', 255);              // chiffré (NSV-06)
            $t->string('nom_original', 255);
            $t->unsignedBigInteger('taille')->default(0);
            $t->string('mime_type', 100);
            $t->boolean('tardif')->default(false);           // NSV-03
            $t->unsignedSmallInteger('penalite_appliquee')->nullable();
            $t->timestamp('depot_le');
            $t->string('accuse_numero', 24)->unique();       // accusé horodaté
            $t->timestamps();
            $t->unique(['devoir_id', 'apprenant_id']);
        });

        // ── DevoirDerogation (REG-03) ────────────────────────────────────
        Schema::create('devoir_derogations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->string('regle_cle', 60)->index();
            $t->text('motif');
            $t->unsignedBigInteger('accordee_par')->nullable();
            $t->timestamps();
        });

        // ── DevoirStatutHistorique (DEV-01) ───────────────────────────────
        Schema::create('devoir_statut_historiques', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_id')->index();
            $t->string('statut_avant', 20)->nullable();
            $t->string('statut_apres', 20);
            $t->unsignedBigInteger('auteur_id');
            $t->string('auteur_type', 30);
            $t->string('role_utilise', 40);
            $t->text('motif')->nullable();
            $t->timestamps();
        });

        // ── DevoirModele (PRO-03) ─────────────────────────────────────────
        Schema::create('devoir_modeles', function (Blueprint $t) {
            $t->id();
            $t->string('nom', 120);
            $t->unsignedBigInteger('enseignant_id')->nullable()->index();
            $t->boolean('partage')->default(false);
            $t->json('contenu');                             // blocs du formulaire
            $t->timestamps();
        });

        // ── DevoirRegle + historique (REG-01, ARC-03) ─────────────────────
        Schema::create('devoir_regles', function (Blueprint $t) {
            $t->id();
            $t->string('cle', 60)->unique();
            $t->string('valeur', 100);
            $t->string('type', 12)->default('entier');   // entier|decimal|booleen|texte
            $t->text('description')->nullable();
            $t->boolean('modifiable')->default(true);
            $t->timestamps();
        });
        Schema::create('devoir_regle_historiques', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('devoir_regle_id')->index();
            $t->string('valeur_avant', 100);
            $t->string('valeur_apres', 100);
            $t->unsignedBigInteger('modifiee_par')->nullable();
            $t->timestamps();
        });

        // ── PeriodeEvaluation (Tableau 7 : fenêtres) ─────────────────────
        Schema::create('periode_evaluations', function (Blueprint $t) {
            $t->id();
            $t->string('libelle', 120);
            $t->date('date_debut');
            $t->date('date_fin');
            $t->unsignedBigInteger('division_id')->nullable()->index();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        // ── Interim (ACT-03, VAL-06) ─────────────────────────────────────
        Schema::create('interims', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('division_id')->index();
            $t->unsignedBigInteger('titulaire_id');
            $t->unsignedBigInteger('interimaire_id');
            $t->date('date_debut');
            $t->date('date_fin');
            $t->text('motif')->nullable();
            $t->unsignedBigInteger('cree_par')->nullable();
            $t->timestamps();
        });

        // ── Jours fériés / fermetures (Tableau 7) ─────────────────────────
        Schema::create('fermetures', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('libelle', 120);
            $t->timestamps();
        });

        // ── Notifications (§13) ──────────────────────────────────────────
        Schema::create('modele_messages', function (Blueprint $t) {
            $t->id();
            $t->string('evenement', 60)->unique();   // devoir_soumis, devoir_valide, ...
            $t->string('canal', 12)->default('push'); // push|whatsapp|email|sms
            $t->string('objet', 150)->nullable();
            $t->text('corps');                       // variables {{classe}}, {{date}}…
            $t->boolean('critique')->default(false); // NOT-06
            $t->timestamps();
        });
        Schema::create('preference_notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('utilisateur_id')->index();
            $t->string('utilisateur_type', 30);
            $t->string('evenement', 60);
            $t->json('canaux')->nullable();          // NOT-02
            $t->timestamps();
            // Nom court explicite : MySQL limite les identifiants à 64 caractères.
            $t->unique(['utilisateur_id', 'utilisateur_type', 'evenement'], 'pref_notif_unique');
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->string('evenement', 60)->index();
            $t->unsignedBigInteger('destinataire_id');
            $t->string('destinataire_type', 30);
            $t->string('canal', 12)->index();        // push|whatsapp|email|sms
            $t->string('adresse', 254)->nullable();
            $t->json('payload')->nullable();
            $t->string('etat', 12)->default('envoye'); // envoye|remis|lu|echoue
            $t->unsignedTinyInteger('tentatives')->default(0);
            $t->string('message_id', 80)->nullable(); // id WhatsApp/email
            $t->unsignedBigInteger('devoir_id')->nullable()->index();
            $t->timestamps();
        });
        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('utilisateur_id')->index();
            $t->string('utilisateur_type', 30);
            $t->string('endpoint', 500)->unique();
            $t->text('p256dh')->nullable();
            $t->text('auth')->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamps();
        });

        // ── SyncOffline (PWA-05, SUR-14) ─────────────────────────────────
        Schema::create('sync_offline', function (Blueprint $t) {
            $t->id();
            $t->string('client_uuid', 36)->unique();  // idempotence batch
            $t->unsignedBigInteger('devoir_id')->index();
            $t->unsignedBigInteger('utilisateur_id');
            $t->string('utilisateur_type', 30);
            $t->json('charge_utile');
            $t->string('etat', 12)->default('recu'); // recu|applique|conflit
            $t->string('conflit_detail', 255)->nullable();
            $t->timestamp('recu_le');
        });

        // ── AuditLog (§17 : append-only) ──────────────────────────────────
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('auteur_type', 30)->index();
            $t->unsignedBigInteger('auteur_id')->index();
            $t->string('role_utilise', 40);
            $t->string('action', 60)->index();
            $t->string('ressource', 40)->index();
            $t->unsignedBigInteger('ressource_id')->nullable();
            $t->text('motif')->nullable();
            $t->string('appareil', 255)->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            // Aucune colonne updated_at : le journal est immuable (§17).
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('sync_offline');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('preference_notifications');
        Schema::dropIfExists('modele_messages');
        Schema::dropIfExists('fermetures');
        Schema::dropIfExists('interims');
        Schema::dropIfExists('periode_evaluations');
        Schema::dropIfExists('devoir_regle_historiques');
        Schema::dropIfExists('devoir_regles');
        Schema::dropIfExists('devoir_modeles');
        Schema::dropIfExists('devoir_statut_historiques');
        Schema::dropIfExists('devoir_derogations');
        Schema::dropIfExists('devoir_depots');
        Schema::dropIfExists('devoir_pvs');
        Schema::dropIfExists('devoir_incidents');
        Schema::dropIfExists('devoir_emargements');
        Schema::dropIfExists('devoir_surveillances');
        Schema::dropIfExists('devoir_salles');
        Schema::dropIfExists('devoir_consignes');
        Schema::dropIfExists('devoir_sujets');
        Schema::dropIfExists('devoir_classes');
        Schema::dropIfExists('devoirs');
    }
};
