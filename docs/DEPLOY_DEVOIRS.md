# Déploiement du module CAP Devoirs

## Contrainte fondamentale

La base de données est **existante**. On ne joue **jamais** `php artisan migrate`
sans chemin ciblé. La suite historique contient des migrations MySQL-only
qui ne peuvent pas tourner sur SQLite (dev) ou qui risquent de casser une
base déjà en production.

## Commande de déploiement (production)

### Étape 0 — Vérification préalable (toujours faire avant)

```bash
# S'assurer que les tables du module n'existent pas déjà (première installation)
php artisan tinker --execute="
\$tables = ['devoirs','devoir_classes','devoir_sujets','devoir_consignes',
  'devoir_salles','devoir_surveillances','devoir_emargements','devoir_incidents',
  'devoir_pvs','devoir_depots','devoir_derogations','devoir_statut_historiques',
  'devoir_modeles','devoir_regles','devoir_regle_historiques','periode_evaluations',
  'interims','fermetures','modele_messages','preference_notifications',
  'notifications','push_subscriptions','sync_offline','audit_logs'];
foreach(\$tables as \$t) {
  if(\Schema::hasTable(\$t)) echo \"⚠️  Existe déjà : \$t\n\";
}
echo 'Vérification terminée.';
"
```

Si des tables existent déjà (migration partielle échouée), nettoyez-les **avant** de migrer :

```bash
php artisan tinker --execute="
\$tables = ['devoirs','devoir_classes','devoir_sujets','devoir_consignes',
  'devoir_salles','devoir_surveillances','devoir_emargements','devoir_incidents',
  'devoir_pvs','devoir_depots','devoir_derogations','devoir_statut_historiques',
  'devoir_modeles','devoir_regles','devoir_regle_historiques','periode_evaluations',
  'interims','fermetures','modele_messages','preference_notifications',
  'notifications','push_subscriptions','sync_offline','audit_logs'];
\DB::statement('SET FOREIGN_KEY_CHECKS=0;');
foreach(\$tables as \$t) {
  if(\Schema::hasTable(\$t)) { \Schema::drop(\$t); echo \"Supprimé : \$t\n\"; }
}
\DB::statement('SET FOREIGN_KEY_CHECKS=1;');
echo 'Nettoyage terminé.';
"
```

### Étape 1 — Migration

```bash
php artisan migrate \
  --path=app/Modules/Devoirs/database/migrations \
  --force
```

✅ Attendu : `2026_12_08_000001_create_devoirs_tables ... DONE`

Si vous voyez `FAIL`, consultez le message d'erreur :
- `Table 'xxx' already exists` → reprenez l'étape 0 (nettoyage)
- `Identifier name too long` → version du code non à jour, vérifiez le fichier de migration

### Étape 2 — Seeder

```bash
php artisan db:seed --class=DevoirsSeeder --force
```

✅ Attendu : 14 règles + 10 modèles de messages insérés.

### Étape 3 — Vérification post-migration

```bash
php artisan tinker --execute="
echo 'Tables OK : ' . implode(', ', array_filter(
  ['devoirs','devoir_pvs','audit_logs','preference_notifications'],
  fn(\$t) => \Schema::hasTable(\$t)
));
echo PHP_EOL . 'Règles : ' . \App\Modules\Devoirs\Models\DevoirRegle::count();
echo PHP_EOL . 'Messages : ' . \App\Modules\Devoirs\Models\ModeleMessage::count();
"
```

✅ Attendu : 4 tables listées, 14 règles, 10 messages.

### Étape 4 — Build frontend, queue, Swagger

```bash
# Dans app-cap-frontend/
npm run build

# Dans app-cap/
npm run build

# Redémarrer la file de travaux
php artisan queue:restart
supervisorctl reread && supervisorctl update

# Documentation API
php artisan l5-swagger:generate
```

### Étape 5 — Test fumée

```bash
# Vérifier que les routes répondent (sans token = 401 attendu)
curl -s -o /dev/null -w "%{http_code}" https://votre-domaine.com/api/devoirs
# Doit retourner : 401
```

## Rollback

```bash
# Supprimer toutes les tables du module proprement
php artisan tinker --execute="
\$tables = ['devoirs','devoir_classes','devoir_sujets','devoir_consignes',
  'devoir_salles','devoir_surveillances','devoir_emargements','devoir_incidents',
  'devoir_pvs','devoir_depots','devoir_derogations','devoir_statut_historiques',
  'devoir_modeles','devoir_regles','devoir_regle_historiques','periode_evaluations',
  'interims','fermetures','modele_messages','preference_notifications',
  'notifications','push_subscriptions','sync_offline','audit_logs'];
\DB::statement('SET FOREIGN_KEY_CHECKS=0;');
foreach(\$tables as \$t) {
  if(\Schema::hasTable(\$t)) { \Schema::drop(\$t); echo \"Supprimé : \$t\n\"; }
}
\DB::statement('SET FOREIGN_KEY_CHECKS=1;');
echo 'Rollback terminé.';
"
# Supprimer la ligne dans la table migrations
\DB::table('migrations')->where('migration', '2026_12_08_000001_create_devoirs_tables')->delete();
```

> **Pourquoi ne pas utiliser `migrate:rollback` ?**
> Laravel `migrate:rollback` ne cible pas un chemin spécifique sur une base existante
> sans risquer d'annuler d'autres migrations. La suppression directe des tables est
> plus sûre sur une base de production partagée.

## Variables d'environnement à ajouter (.env)

```
# Push Web (tâche 15)
VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
VAPID_SUBJECT=mailto:admin@cap-epac.online

# Feature flag (point à confirmer 9)
# acces_apprenant est géré via devoir_regles (seeder), pas via .env
```

Générer les clés VAPID (une seule fois) :
```bash
php artisan tinker --execute="
  \$keys = \Minishlink\WebPush\VAPID::createVapidKeys();
  echo 'Public:  ' . \$keys['publicKey'] . PHP_EOL;
  echo 'Private: ' . \$keys['privateKey'] . PHP_EOL;
"
```

## Checklist avant mise en production

- [ ] `php artisan migrate --path=app/Modules/Devoirs/database/migrations --force` (sans erreur)
- [ ] `php artisan db:seed --class=DevoirsSeeder --force` (14 règles + 10 modèles)
- [ ] `php artisan l5-swagger:generate` (doc API à jour)
- [ ] Build Vite frontend sans erreur
- [ ] `php artisan queue:restart` + Supervisor reload
- [ ] Test fumée : `GET /api/devoirs` → 401 (non auth), 200 (avec token)
- [ ] VAPID keys configurées en .env
- [ ] Service Worker `/apprenant-sw.js` servi avec `Cache-Control: no-cache`
- [ ] Vérifier que le seeder `DevoirsSeeder` est dans `database/seeders/DatabaseSeeder.php` (optionnel)
