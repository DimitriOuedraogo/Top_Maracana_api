# Top Maracana API

API REST de gestion de tournois de football, construite avec Laravel 12 et PHP 8.2.

## Fonctionnalités

- Gestion complète du cycle de vie des compétitions (inscription → groupes → matchs → knockout → terminé)
- Authentification JWT par numéro de téléphone + code secret, codes de vérification par SMS
- Génération automatique des groupes et du planning (Round-Robin)
- Gestion des matchs : buts, cartons, tirs au but
- Phase knockout (demi-finales, finale)
- Classements dynamiques mis à jour en temps réel
- Statistiques : meilleur buteur, meilleur joueur, meilleur gardien
- Upload de fichiers : affiches, logos, photos d'identité
- Documentation Swagger intégrée

---

## Prérequis

- PHP >= 8.2
- Composer
- MySQL
- Node.js & npm

---

## Installation

```bash
# 1. Cloner le projet
git clone https://github.com/DimitriOuedraogo/Top_Maracana_api.git
cd top_maracana_api

# 2. Installer les dépendances PHP
composer install

# 3. Installer les dépendances Node
npm install

# 4. Configurer l'environnement
cp .env.example .env
php artisan key:generate

# 5. Configurer la base de données dans .env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=top_maracana_api
DB_USERNAME=root
DB_PASSWORD=

# 6. Générer la clé JWT
php artisan jwt:secret

# 7. Exécuter les migrations
php artisan migrate

# 8. (Optionnel) Peupler la base de données
php artisan db:seed

# 9. Rendre les fichiers publics accessibles (logos d'équipe, affiches)
php artisan storage:link
```

> Sous Windows, `storage:link` crée une jonction (pas besoin de terminal administrateur).
> Sans ce lien, `GET /storage/...` ne trouve pas les fichiers.

---

## Lancement

```bash
# Démarrer tous les processus en parallèle (serveur, queue, logs, assets)
npm run dev

# Ou démarrer uniquement le serveur Laravel
php artisan serve
```

L'API est disponible sur `http://localhost:8000/api`.

### Processus indispensables

En local **comme sur Render**, quatre processus doivent tourner en même temps :

| Processus | Commande | Sans lui |
|---|---|---|
| API | `php artisan serve` | rien ne fonctionne |
| Worker de file d'attente | `php artisan queue:work` | **aucune notification de lancement** d'un Maracana, **aucun événement temps réel** (Reverb) ; les tâches s'accumulent dans la table `jobs` |
| Temps réel | `php artisan reverb:start` | pas de mise à jour en direct dans l'app |
| Planificateur | `php artisan schedule:work` | **aucun rappel de match** (`matches:send-reminders`, toutes les 5 minutes) |

- `queue:work` garde le code en mémoire : le relancer après chaque modification du code ou du `.env`
  (en développement, `php artisan queue:listen` recharge le code à chaque tâche).
- Sur Render, le worker est un service à part (*Background Worker*) avec la même image et la
  commande `php artisan queue:work --tries=3` : le Dockerfile ne lance que l'API.
- Planificateur en production : un autre *Background Worker* avec la même image et la commande
  `php artisan schedule:work`, ou un cron qui lance `php artisan schedule:run` chaque minute.
  Les rappels passent aussi par la file d'attente : le worker doit tourner.

### Notifications push (Firebase Cloud Messaging)

Sans configuration Firebase, **aucun push n'est envoyé** (les notifications restent visibles dans
l'app via `GET /api/notifications`). Pour les activer, en local comme en production :

1. [Console Firebase](https://console.firebase.google.com) → le projet de l'app mobile →
   ⚙️ **Paramètres du projet** → onglet **Comptes de service** → **Générer une nouvelle clé privée**.
   Un fichier JSON est téléchargé : c'est une **clé secrète**, ne jamais la commiter ni la partager.
2. Le copier dans `storage/app/firebase-credentials.json` (ce dossier est ignoré par git).
3. Dans `.env` : l'identifiant du projet (« ID du projet » dans les paramètres, aussi présent
   dans le JSON sous `project_id`) :

   ```env
   FIREBASE_PROJECT_ID=mon-projet-firebase
   FIREBASE_CREDENTIALS=firebase-credentials.json   # relatif à storage/app, ou chemin absolu
   FIREBASE_ANDROID_CHANNEL=maracana_channel        # canal déclaré par l'app Android
   ```

4. `php artisan config:clear`, puis relancer `php artisan queue:work`.

Chaque push contient un bloc `notification`, `android.priority = high` et le canal
`maracana_channel` : il s'affiche même **app fermée**. Les envois et les erreurs sont journalisés
dans `storage/logs/laravel.log` (`FCM envoyé` / `FCM send failed` / `FCM error`).

Sur Render : ajouter le fichier JSON comme *Secret File* nommé `firebase-credentials.json`, puis
`FIREBASE_CREDENTIALS=/etc/secrets/firebase-credentials.json` et `FIREBASE_PROJECT_ID` dans les
variables d'environnement, **sur l'API et sur le worker**.

### Mise à jour de la production : commandes à lancer une fois

Le conteneur lance `php artisan migrate --force` à son démarrage. Juste après le déploiement
(shell Render), **avant que les organisateurs utilisent le centre de match** :

```bash
# 1. Scores saisis sans buteurs : le score se calcule désormais à partir des buts.
php artisan matches:backfill-goals            # diagnostic seulement, ne modifie rien
php artisan matches:backfill-goals --apply    # crée les buts « non attribués » manquants
#    Les matchs signalés « à examiner » (plus de buts que le score) ne sont jamais modifiés :
#    les corriger à la main dans le centre de match.

# 2. Dates de fin calculées par le planificateur
php artisan competitions:refresh-end-dates
```

3. **Code secret et empreinte** : laisser `CONFIRM_ACTIONS=false` tant que la version de l'app qui
envoie `X-Confirm-Pin` / `X-Device-Token` n'est pas publiée (sinon l'ancienne app reçoit 428 sur
les saisies de match), puis passer à `CONFIRM_ACTIONS=true`.

En **développement uniquement**, pour les comptes créés avant le code secret :
`php artisan users:dev-pin` donne le code `1234` à tous les comptes (à changer à la connexion,
`must_change_pin = true`). La commande refuse de tourner en production.

Faire une **sauvegarde de la base** avant (snapshot Render). Les deux commandes peuvent être
relancées sans risque : elles ne refont rien si tout est déjà à jour.

### Tester depuis un téléphone avec ngrok

Deux tunnels : l'API (port 8000) et Reverb (port 8080).

```bash
ngrok http 8000   # API      → https://xxxx.ngrok-free.app
ngrok http 8080   # Reverb   → https://yyyy.ngrok-free.app (wss, port 443)
```

- **Fichiers publics (logos, affiches)** : les URL renvoyées par l'API suivent automatiquement
  l'adresse par laquelle la requête arrive (`https://xxxx.ngrok-free.app/storage/...`).
  Rien à configurer, même quand l'URL ngrok change.
- **Événements temps réel et autres traitements en file d'attente** : ils n'ont pas de requête
  HTTP et utilisent `APP_URL`. Pour que les logos qu'ils contiennent soient accessibles depuis
  le téléphone, mettre l'URL ngrok de l'API dans `.env`, puis relancer le worker :

  ```bash
  # .env
  APP_URL=https://xxxx.ngrok-free.app

  php artisan config:clear
  php artisan queue:work   # à relancer après chaque changement de .env
  ```

- Côté app, ajouter l'en-tête `ngrok-skip-browser-warning: true` aux requêtes.

---

## Documentation Swagger

La documentation interactive est accessible à :

```
http://localhost:8000/api/documentation
```

Elle est générée automatiquement en environnement de développement (`L5_SWAGGER_GENERATE_ALWAYS=true`).

---

## Version de l'API et format des erreurs

Toutes les routes sont sous **`/api/v1`** (ex. `POST /api/v1/auth/login`). Un changement incompatible
passera par `/api/v2`, sans casser les versions de l'app déjà installées.
L'autorisation des canaux temps réel reste `POST /api/broadcasting/auth`.

⚠️ **Alias temporaire** : `/api/...` (sans version) répond encore, le temps que l'app passe à `/api/v1`.
Il est à supprimer dans `bootstrap/app.php` **avant la publication de l'app**.
Swagger : `L5_SWAGGER_BASE_PATH=/api/v1` dans le `.env` (local et production).

Toutes les erreurs ont le même format :

```json
{ "success": false, "code": "not_found", "message": "Compétition introuvable." }
```

- codes précis quand l'app doit réagir (`invalid_pin`, `settings_locked`, `sms_limit_reached`…) ;
- sinon un code selon le statut : `bad_request` (400), `forbidden` (403), `not_found` (404),
  `method_not_allowed` (405), `conflict` (409), `unprocessable` (422) ;
- `validation_failed` (422) avec `errors.{champ}`, `unauthenticated` (401), `too_many_requests` (429) ;
- `server_error` (500) : message générique hors mode debug, le détail est dans `storage/logs/laravel.log`.

Un identifiant mal formé (`/api/v1/competitions/abc`) donne `404 not_found`.

---

## Authentification

L'API utilise des tokens **JWT** transmis dans le header :

```
Authorization: Bearer <token>
```

### Flux d'authentification

Plus de mot de passe : connexion par **numéro de téléphone + code secret à 4 chiffres**. Les codes à
6 chiffres partent **par SMS** dans deux cas seulement : vérification du numéro à l'inscription et
code secret oublié.

1. `POST /api/auth/register` `{name, phone, role, pin}` — inscription, un seul SMS de vérification
2. `POST /api/auth/verify-phone` `{phone, code, device_name}` — **session** (connecté, téléphone reconnu)
3. `POST /api/auth/login` `{phone, pin, device_token?, device_name}` :
   bon code secret → **session** sur n'importe quel téléphone, sans SMS. Avec le `device_token` d'un
   appareil du compte, c'est le même appareil (jeton renouvelé, empreinte conservée) ; sinon, nouvel appareil.
   Numéro pas encore vérifié : `403 phone_not_verified`, **sans SMS** (le code se redemande par `resend-verification`).
4. Utiliser `access_token` dans toutes les requêtes protégées
5. Empreinte (facultatif) : `POST /api/auth/biometric/enable` `{device_token?, device_name}` avec
   `X-Confirm-Pin` → `{device_token}`. Ensuite seulement, `POST /api/auth/biometric` et `X-Device-Token`
   fonctionnent sur cet appareil (sinon `401`/`403 device_invalid`). `DELETE /api/auth/biometric`
   `{device_token}` la retire.

**Numéro** (`phone`) : « 70 12 34 56 », « 70123456 », « +22670123456 » ou « 0022670123456 », toujours
enregistré en `+22670123456`. Pays et premiers chiffres autorisés : `config/phone.php` (Burkina Faso,
8 chiffres commençant par 0, 5, 6 ou 7). Invalide : `422 validation_failed`, `errors.phone`.

**Session** : `{access_token, token_type, expires_in, user {id, name, phone, phone_verified_at, email, role, has_pin, must_change_pin, created_at}, device_token, device_id}`.
Le `device_token` (jeton du téléphone, stocké hashé) est **renouvelé à chaque session** :
l'app enregistre celui reçu (connexion suivante, empreinte, `X-Device-Token`).

Toutes les erreurs ont un champ `code` (`invalid_pin` + `attempts_left`, `pin_locked` + `retry_after`,
`device_invalid`, `phone_not_verified`, `invalid_code`, `code_expired`, `validation_failed`,
`too_many_requests`, `sms_limit_reached`, `sms_unavailable`…).
5 mauvais codes secrets (connexion, changement de code ou confirmation) bloquent le code 15 minutes.

### SMS : envoi et limites

Chaque SMS est payant (`config/sms.php`) :
- code valable **15 minutes**, 5 essais ; codes stockés hashés ;
- **2 minutes** minimum entre deux SMS au même numéro → `429 too_many_requests` + `retry_after` ;
- **3 SMS par numéro et par 24 h**, tous motifs confondus → `429 sms_limit_reached` + `retry_after` ;
- par adresse IP (`SMS_PER_IP_PER_HOUR`) → `429 too_many_requests` ;
- plafond global par jour (`SMS_DAILY_LIMIT`) → `503 sms_unavailable` et alerte `critical` dans le journal ;
- « code oublié » : même réponse et mêmes limites que le numéro ait un compte ou non (demande comptée, rien d'envoyé).

Les demandes sont journalisées dans la table `sms_messages` (sans le texte, qui contient le code).
Pilote choisi par `SMS_DRIVER` : `log` (par défaut) écrit le SMS dans `storage/logs/laravel.log` et
**n'envoie rien** ; le pilote de l'agrégateur viendra ensuite. Les SMS partent en file d'attente :
en local, le code n'apparaît dans le journal qu'avec `php artisan queue:work` lancé.

⚠️ Ne pas déployer en production avec `SMS_DRIVER=log` : personne ne recevrait de code.

### SMS par AQILAS

`SMS_DRIVER=aqilas` envoie les SMS par l'agrégateur AQILAS (`app/Services/AqilasSmsService.php`).
Configuration dans le `.env` (jamais dans le code ni dans un commit) :

```
AQILAS_API_TOKEN=...                 # fourni par AQILAS
AQILAS_BASE_URL=https://www.aqilas.com/api/v1
AQILAS_SENDER_ID=MARACANA            # une fois validé par AQILAS
AQILAS_CREDIT_ALERT_THRESHOLD=5000   # alerte sous ce crédit (XOF)
```

1. `php artisan aqilas:sender-id MARACANA` : demande du Sender ID (3 à 11 caractères), validé à la main par AQILAS ;
2. une fois validé : `AQILAS_SENDER_ID`, puis `SMS_DRIVER=aqilas` ;
3. `php artisan aqilas:credit` : solde du compte.

- Chaque SMS transmis est tracé dans `sms_logs` (coût, statut de remise, réponse brute, match ou équipe concerné).
  Les codes de vérification y sont masqués (`ton code est ••••••`).
- `aqilas:sync-statuses` (toutes les 10 min) met à jour les statuts `PENDING` des envois de moins de 48 h ;
  `aqilas:credit` (toutes les heures) alerte une fois par jour sous le seuil (journal `critical` + notification
  aux comptes `admin`). Les deux nécessitent `schedule:work`.
- Les envois ne sont **jamais retentés** (un SMS relancé serait payé deux fois) ; les lectures (crédit, statuts) le sont.
- Notifications SMS aux managers, **désactivées par défaut** (chaque SMS est payant, les push sont gratuits) :
  `SMS_NOTIFY_CONVOCATION` (premier match et tours de phase finale), `SMS_NOTIFY_REMINDER` (veille à 18h),
  `SMS_NOTIFY_RESULT` (résultat). Textes en alphabet GSM-7, un seul SMS (`App\Support\SmsText`).
- Les tests n'envoient jamais de vrai SMS : toute requête HTTP non simulée échoue (`Http::preventStrayRequests()`).

**Comptes créés avant le passage au téléphone** : `php artisan users:set-phone {email} {phone}`
leur donne un numéro déjà vérifié (aucun SMS envoyé), en local comme en production.

### E-mail de l'organisateur et e-mails envoyés

L'e-mail est **facultatif** : l'organisateur crée son compte et utilise l'app sans. Tant qu'il n'a pas d'e-mail
vérifié, `GET /auth/me` renvoie `email_prompt: true` (comptes organisateurs, ou qui ont au moins un Maracana) et
l'app affiche un bandeau « Ajoute ton e-mail » qui mène à Mon profil.

1. `POST /auth/email {email}` : envoie un code à 6 chiffres à l'adresse (valable 15 minutes, 60 s entre deux codes,
   5 codes par jour et par compte comme par adresse). L'adresse attend dans `pending_email` ; elle n'est enregistrée
   sur le compte qu'après la vérification, et l'ancienne reste active jusque-là.
2. `POST /auth/email/verify {code}` : 5 essais, puis `code_invalidated`. L'adresse devient celle du compte
   (`email_verified: true`) ; une ancienne adresse vérifiée reçoit « Ton e-mail a été changé ».
3. `DELETE /auth/email` : retire l'adresse, plus aucun e-mail.

Jamais l'adresse d'un autre compte, admins compris, ni `ADMIN_PRINCIPAL_EMAIL` (`409 email_taken`) ;
un compte admin ne change pas son e-mail depuis l'app (`403 forbidden`).

**E-mails à une adresse vérifiée** (`App\Services\UserMailer`), en plus de la notification :
demande bien reçue (à chaque envoi pour validation), Maracana validé / à corriger / refusé définitivement / supprimé,
brouillon bientôt supprimé, Maracana masqué / réaffiché / suspendu / repris, message de l'équipe aux participants,
match reporté / reprogrammé / forfait / annulé par l'admin, avertissement. Inscriptions, rappels et résultats
restent en notification seulement. Envoi par la file d'attente (`php artisan queue:work`) : une erreur d'envoi
n'annule jamais l'action.

**Modèle commun** (`App\Mail\SimpleMail`, vues `mail/simple` et `mail/simple-text`) pour tous les e-mails, admins compris :
l'objet dit ce qui s'est passé ; « Salut Prénom, » puis la nouvelle ; trois phrases courtes au plus ; détails dans
un encadré ; une carte blanche de 560 px au plus sur fond crème, pleine largeur sur téléphone, mode sombre géré,
police du système (Satoshi ne se distribue pas). **Pas de bouton « Ouvrir l'app » en v1** : il faudra des liens
d'app (Android App Links) sur le vrai nom de domaine ; la dernière phrase dit quoi faire dans l'app.

### Rôles utilisateurs

| Rôle | Description |
|------|-------------|
| `admin` | Accès complet |
| `organizer` | Crée et gère les compétitions |
| `team_manager` | Crée et gère les équipes |

---

## Tableau de bord admin (`/admin`)

Panneau web [Filament](https://filamentphp.com) dans le même projet : `http://localhost:8000/admin`.

**Connexion** : e-mail + mot de passe (6 caractères minimum, `ADMIN_PASSWORD_MIN_LENGTH`). Réservé aux comptes
`admin` non bloqués ; aucun admin ne se crée depuis l'app. ⚠️ Avant la mise en production : `ADMIN_MFA=true`
(Google Authenticator obligatoire, configuré à la première connexion) et un mot de passe plus long.

**Deux types d'admin** :

- **Administrateur principal** : le compte dont l'e-mail est `ADMIN_PRINCIPAL_EMAIL` (fixé dans le `.env` du serveur,
  modifiable seulement là). Il a accès à tout et gère les autres admins (menu Administration → Administrateurs : ajouter,
  nouveau mot de passe, désactiver, réactiver, supprimer). Il n'est jamais modifiable depuis le tableau de bord.
  Si `ADMIN_PRINCIPAL_EMAIL` est vide, tous les admins ont tous les droits (une alerte le signale).
- **Administrateur Maracanas** (`users.admin_role = competitions`) : tout ce qui concerne les Maracanas
  (validation, compétitions, matchs, inscriptions, corrections, organisateurs et équipes en lecture, signalements).
  Pas d'accès au groupe Administration (Tous les comptes, Administrateurs, Système, Journal des actions) ; pas d'actions
  de compte sur les organisateurs ; seules les alertes Maracanas s'affichent.

```bash
php artisan admin:create ton@email.com --name="Ton nom"   # demande le mot de passe ; rôle Administrateur Maracanas, sauf l'e-mail ADMIN_PRINCIPAL_EMAIL
```

**Apparence** : design system v2 de l'app (`docs/design-system.md` du dépôt Flutter) : police Satoshi (copie téléchargée sur fontshare.com dans `public/fonts/satoshi`, licence ITF FFL : **dépôt à garder privé**), vert de marque et neutres chauds, icônes de l'app (`resources/svg/maracana`, `mrc-…`), mode Système / Clair / Sombre (menu du profil).

**Menu simplifié** : 5 entrées pour l'administrateur Maracanas ; l'administrateur principal a en plus le groupe « Administration ».
Matchs du jour, Inscriptions, Corrections de résultats et Équipes ne sont plus dans le menu mais restent accessibles par les liens
(tuile « Matchs du jour » de l'accueil, fiche d'un Maracana, clic sur une équipe…). Pas de suivi en direct en version 1 :
l'organisateur saisit le score après le match (le mode direct, `ADMIN_LIVE_MODE`, reste éteint).

| Menu | Page | Contenu |
|---|---|---|
| — | Accueil | Comme l'accueil de l'app : « Bonjour / Bonsoir » + nom, tuiles « Maracanas à valider » et « Matchs du jour » (→ Matchs, onglet Aujourd'hui), 4 chiffres (inscriptions ouvertes, en cours, brouillons, signalements), liste « À valider » (les plus urgents d'abord, EN RETARD en rouge), alertes restantes |
| — | Maracanas | Non publié (brouillon, en attente, échoué) : **Récapitulatif** de tout ce que l'organisateur a saisi (affiche en grand, infos, équipes, planning et créneaux, récompenses) + **planning prévu** phase par phase et jour par jour (même calcul que l'app), Approuver / Refuser / Supprimer. Publié : fiche comme dans l'app : Aperçu (palmarès, statistiques, buteurs), Groupes, Phase finale (tableau), Infos, Historique ; vérifier, masquer, **suspendre / reprendre**, **écrire aux participants** (notification, SMS en option) |
| — | Matchs | Résultats à saisir / Aujourd'hui / Tous ; décisions en cas de litige : reporter, reprogrammer, forfait (3-0), annuler (poules) |
| — | Signalements | Signalements envoyés depuis l'app : traiter ou rejeter (le signaleur est prévenu) |
| — | Organisateurs | Leurs Maracanas et leur **indice de confiance** (tournois menés à bien, abandonnés, corrections, signalements, sanctions) ; actions de compte : principal seulement |
| Administration | Tous les comptes | Recherche nom / numéro / e-mail ; **avertir, suspendre (1, 3, 7, 30 jours ou définitivement), lever**, historique des sanctions ; support (code secret, téléphones, numéro, compteur SMS) |
| Administration | Administrateurs | Ajouter un administrateur Maracanas, nouveau mot de passe, désactiver, réactiver, supprimer |
| Administration | Système | Onglets **Santé** (file d'attente, planificateur, SMS non remis, tâches en échec : relancer sauf SMS de code, supprimer), **SMS** (chaque SMS transmis à AQILAS : statut, coût, erreur) et **Activité** (utilisateurs, tournois, SMS, courbes 30 jours, activité récente) |
| Administration | Journal des actions | Qui a fait quoi, quand, sur quel élément (lecture seule) |

Hors menu : **Matchs du jour** (`/admin/matchs-du-jour`, résultats à saisir par Maracana en cours), **Inscriptions** (toutes, en attente depuis plus de 3 jours), **Corrections de résultats** (score avant → après, organisateurs qui corrigent le plus), **Équipes** (capitaine, joueurs, parcours, matchs, buteurs, historique).

Décisions côté API (codes d'erreur) :
- compte suspendu : `403 account_blocked` (+ `blocked_until` pour une suspension temporaire, levée automatiquement ; `support { phone, email }` si `SUPPORT_PHONE` / `SUPPORT_EMAIL` sont renseignés) ;
- Maracana suspendu : `422 competition_suspended` (inscriptions, matchs, réglages) ; il reste visible (`suspended_at`, `suspended_reason`) ;
- match perdu par forfait : `422 match_forfeited` ; match annulé (statut `cancelled`) : `422 match_cancelled` ;
- l'organisateur reprogramme un match reporté : `PATCH /api/v1/matches/{id}/schedule` `{match_date, match_time}` ;
- signalements : `POST /api/v1/competitions/{id}/reports` et `/api/v1/teams/{id}/reports` `{reason, message?}`
  (`409 already_reported`, `422 cannot_report_own`).

Seuils d'alerte : `config/admin.php`. Le suivi du planificateur repose sur le dernier passage enregistré par
chaque tâche (`routes/console.php`) : sans `schedule:work`, la page Santé et le bandeau le signalent.

Effets côté API :
- **compte bloqué** : `403 account_blocked` sur toute requête avec son jeton, à la connexion, à l'empreinte ;
  « code oublié » lui répond comme à un numéro inconnu (aucun SMS) ;
- **compétition masquée** : absente de `GET /competitions`, `GET /competitions/{id}` en 404 sauf pour son organisateur.

Les fichiers CSS / JS de Filament (`public/css|js/filament`) ne sont pas versionnés : `composer install`
les génère (`filament:upgrade`), sinon `php artisan filament:assets`.

---

## Endpoints

### Authentification

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| POST | `/api/v1/auth/register` | — | Inscription (`name`, `phone`, `role`, `pin`) : un SMS |
| POST | `/api/v1/auth/login` | — | Connexion (`phone`, `pin`, `device_token?`, `device_name`) → session |
| POST | `/api/v1/auth/verify-phone` | — | Vérification du numéro (`phone`, `code`, `device_name`) → session |
| POST | `/api/v1/auth/resend-verification` | — | Renvoi du code de vérification par SMS (`phone`) |
| POST | `/api/v1/auth/forgot-password` | — | Code secret oublié : code par SMS (`phone`), même réponse pour un numéro inconnu |
| POST | `/api/v1/auth/verify-reset-code` | — | Vérification du code de réinitialisation (`phone`, `code`) |
| POST | `/api/v1/auth/reset-password` | — | Nouveau code secret (`phone`, `code`, `pin`, `device_name`) → session, autres téléphones révoqués |
| POST | `/api/v1/auth/biometric` | — | Connexion par empreinte (`device_token`, empreinte activée) → session |
| POST | `/api/v1/auth/biometric/enable` | ✅ | Activer l'empreinte (`device_token?`, `device_name`, `X-Confirm-Pin` obligatoire) → `device_token` |
| DELETE | `/api/v1/auth/biometric` | ✅ | Retirer l'empreinte de cet appareil (`device_token`) → 204 |
| POST | `/api/v1/auth/logout` | ✅ | Déconnexion |
| POST | `/api/v1/auth/refresh` | ✅ | Rafraîchir le token |
| GET | `/api/v1/auth/me` | ✅ | Profil connecté |
| PATCH | `/api/v1/auth/device-token` | ✅ | Enregistrer le token FCM |
| POST | `/api/v1/auth/pin` | ✅ | Changer son code secret (`current_pin`, `pin`) |
| POST | `/api/v1/auth/pin/forgot` | ✅ | Code secret oublié (connecté) : code par SMS |
| POST | `/api/v1/auth/pin/reset` | ✅ | Nouveau code secret avec le code SMS (`code`, `pin`) |
| DELETE | `/api/v1/auth/devices/current` | ✅ | Oublier ce téléphone (`X-Device-Token`) |
| POST | `/api/v1/auth/email` | ✅ | Ajouter ou changer son e-mail (`email`) : code à 6 chiffres envoyé à l'adresse |
| POST | `/api/v1/auth/email/resend` | ✅ | Renvoyer un code à l'e-mail en attente |
| POST | `/api/v1/auth/email/verify` | ✅ | Vérifier l'e-mail (`code`) |
| DELETE | `/api/v1/auth/email` | ✅ | Retirer son e-mail |

#### Actions sensibles (confirmation)

Supprimer une compétition, accepter / refuser une inscription, désigner les prix et toutes les
saisies de match (`start`, `events`, `goals`, `cards`, `close`, `result`, `penalties`) exigent
le header `X-Confirm-Pin: 1234` ou `X-Device-Token: <jeton>`. Erreurs (champ `code`) :
`428 confirmation_required`, `403 pin_not_set`, `403 invalid_pin` (`attempts_left`),
`423 pin_locked` (`retry_after`, 15 minutes après 5 erreurs), `403 device_invalid`.
Activé seulement si `CONFIRM_ACTIONS=true`.

### Compétitions

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| GET | `/api/v1/competitions` | — | Liste des compétitions publiques |
| GET | `/api/v1/competitions/{id}` | — | Détails (brouillon, en attente, échoué : 404 sauf pour l'organisateur) |
| GET | `/api/v1/competitions/{id}/groups` | — | Groupes et équipes |
| GET | `/api/v1/competitions/{id}/matches` | — | Matchs par semaine |
| GET | `/api/v1/competitions/{id}/knockout` | — | Phase knockout |
| GET | `/api/v1/competitions/{id}/statistics` | — | Statistiques |
| GET | `/api/v1/competitions/{id}/stats` | — | Total des cartons (`yellow_cards`, `red_cards`) |
| GET | `/api/v1/competitions/{id}/scorers` | — | Classement des buteurs (`?limit=`, 3 par défaut, 50 au maximum) |
| GET | `/api/v1/competitions/{id}/teams` | — | Équipes approuvées |
| GET | `/api/v1/competitions/my` | ✅ | Mes compétitions (tous les états) + `meta` (`review_required`, `drafts_count`, `drafts_limit`, `max_resubmits`, `min_days_before_start`) |
| POST | `/api/v1/competitions` | ✅ | Créer le brouillon (étape 1, ou corps complet) ; en-tête `Idempotency-Key` facultatif |
| PUT | `/api/v1/competitions/{id}/steps/{1\|2\|3}` | ✅ | Enregistrer une étape complète du brouillon |
| POST | `/api/v1/competitions/{id}/submit` | ✅ | Envoyer pour validation (→ `pending_review`, ou `registration_open` si la validation est désactivée) |
| POST | `/api/v1/competitions/{id}/withdraw` | ✅ | Retirer la demande (→ brouillon) |
| POST | `/api/v1/competitions/{id}` | ✅ | Modifier (brouillon seulement quand la validation est activée) |
| POST | `/api/v1/competitions/{id}/publish` | ✅ | Ancienne app : publier (draft → registration_open) ; `422 app_update_required` si la validation est activée |
| POST | `/api/v1/competitions/{id}/poster` | ✅ | Uploader l'affiche |
| DELETE | `/api/v1/competitions/{id}/poster` | ✅ | Retirer l'affiche |
| DELETE | `/api/v1/competitions/{id}` | ✅ | Supprimer (code secret exigé seulement une fois publié) |
| POST | `/api/v1/competitions/{id}/generate-knockout` | ✅ | Générer le knockout |
| POST | `/api/v1/competitions/{id}/next-round` | ✅ | Prochain tour knockout |

#### Validation des Maracanas (`COMPETITION_REVIEW_REQUIRED=true`)

Aucun Maracana n'est visible ni ouvert aux inscriptions sans l'approbation d'un admin (tableau de bord,
onglet « À valider »). Réglages : `config/competitions.php`.

- **Brouillon** créé à la fin de l'étape 1, enregistré étape par étape (`completed_step` calculé d'après le
  contenu : jours + créneaux pour l'étape 2, 1er et 2e prix pour l'étape 3). Supprimé après 10 jours sans
  activité (organisateur prévenu 2 jours avant, `draft_expiring`). 5 brouillons + en attente au maximum.
- **Envoi** (`/submit`) : étapes complètes, début au moins 3 jours après l'envoi. Réponse promise sous
  24 h (`review.due_at`, colonne « Répondre avant », alerte rouge une fois dépassée). **En attente** : ni
  modification ni nouvel envoi ; retrait possible (`/withdraw`) ou suppression.
- **Décision** : approuvé (inscriptions ouvertes, badge vérifié) ou refusé avec un motif (de nouveau un
  brouillon). Après 1 envoi + 5 renvois refusés : **échoué**, définitif. Toujours en attente le jour du
  début : refus automatique `start_date_passed`, non compté.
- Champs renvoyés à l'organisateur seulement : `completed_step`, `draft_expires_at`, `review`
  (`submitted_at`, `due_at`, `reviewed_at`, `submissions_count`, `resubmits_left`, `max_resubmits`, `rejection`, `failed_at`).
- Notifications : `competition_approved`, `competition_rejected`, `competition_failed`, `draft_expiring`, `competition_deleted`.
- **Suppression par un admin** (brouillon ou en attente seulement, bouton « Supprimer » de la fiche) : motif obligatoire
  (doublon, fictif ou trompeur, contenu inapproprié, test, autre + précision), journalisée, affiche effacée. Le Maracana
  disparaît partout ; l'organisateur reçoit `competition_deleted` (données : `competition_id`, `competition_name`,
  `reason`, `message`) et l'app ne doit pas ouvrir la fiche.
- E-mail « Maracana à valider » (ou « Renvoi à valider ») à chaque envoi : à l'administrateur principal et aux
  administrateurs Maracanas actifs, un e-mail chacun, par la file d'attente (`ADMIN_REVIEW_EMAILS`, `MAIL_*` : Gmail en
  production, voir `deploy/env.production.example`). Bouton « Ouvrir le Maracana dans le tableau de bord ».
- Tâche planifiée : `competitions:review-maintenance` (toutes les heures).
- Validation désactivée (par défaut, ancienne app) : `/submit` et `/publish` ouvrent directement les
  inscriptions, sans limite ni expiration des brouillons.

### Équipes

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| GET | `/api/v1/teams` | — | Liste des équipes |
| GET | `/api/v1/teams/{id}` | — | Détails |
| GET | `/api/v1/teams/my` | ✅ | Mes équipes avec inscriptions |
| GET | `/api/v1/teams/{id}/stats` | ✅ | Buts et cartons des joueurs sur tous les tournois (capitaine) |
| POST | `/api/v1/teams` | ✅ | Créer une équipe |
| POST | `/api/v1/teams/{id}` | ✅ | Modifier |
| DELETE | `/api/v1/teams/{id}` | ✅ | Supprimer |

### Inscriptions

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| POST | `/api/v1/competitions/{id}/register` | ✅ | Inscrire une équipe avec sélection de joueurs |
| GET | `/api/v1/competitions/{id}/registrations` | ✅ | Liste des inscriptions (organisateur) |
| PATCH | `/api/v1/registrations/{id}/approve` | ✅ | Approuver une inscription |
| PATCH | `/api/v1/registrations/{id}/reject` | ✅ | Refuser une inscription |

### Groupes

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| GET | `/api/v1/groups` | — | Liste des groupes |
| GET | `/api/v1/groups/{id}` | — | Détails |
| GET | `/api/v1/groups/{id}/matches` | — | Matchs du groupe |

### Matchs

| Méthode | Endpoint | Auth | Description |
|---------|----------|------|-------------|
| GET | `/api/v1/matches` | — | Liste des matchs |
| GET | `/api/v1/matches/{id}` | — | Détails |
| POST | `/api/v1/matches/{id}/goals` | ✅ | Ajouter un but |
| POST | `/api/v1/matches/{id}/cards` | ✅ | Ajouter un carton |
| POST | `/api/v1/matches/{id}/close` | ✅ | Clôturer le match |
| POST | `/api/v1/matches/{id}/penalties` | ✅ | Scores des tirs au but |

---

## Cycle de vie d'une compétition

```
registration_open
       │
       ▼  (quota d'équipes atteint → Event CompetitionFull)
     full  ──► Génération automatique des groupes (4 équipes/groupe, nommés A, B, C...)
       │        Génération automatique du planning Round-Robin
       ▼
    ongoing  ──► Saisie des résultats
       │          Mise à jour des classements
       │          Génération du knockout (demi-finales → petite finale si activée et finale)
       ▼
   finished
```

### Règles de classement

| Résultat | Points |
|----------|--------|
| Victoire | 3 pts |
| Nul | 1 pt |
| Défaite | 0 pt |

### Contraintes de planification

- Une équipe ne joue pas deux fois le même jour
- Une équipe ne joue pas deux jours consécutifs

---

## Structure du projet

```
app/
├── Http/
│   ├── Controllers/     # AuthController, CompetitionController, TeamController,
│   │                    # GroupController, MatchController, KnockoutController
│   └── Requests/        # Validation des requêtes entrantes
├── Models/              # User, Competition, Team, Player, Group,
│   │                    # GameMatch, MatchResult, MatchGoal, MatchCard,
│   │                    # Registration, CompetitionDay, CompetitionTimeSlot
├── Services/            # AuthService, CompetitionService, TeamService,
│   │                    # GroupService, MatchService, KnockoutService
├── Repositories/        # Couche d'accès aux données
├── Events/              # CompetitionFull
├── Listeners/           # Listeners d'événements
└── Mail/                # Emails de vérification et de reset

routes/
└── api.php              # Définition de toutes les routes

database/
├── migrations/          # 24 fichiers de migration
├── factories/           # Factories pour les tests
└── seeders/             # Seeders de données
```

---

## Variables d'environnement importantes

```env
APP_NAME=Laravel
APP_ENV=local
APP_URL=http://localhost

DB_CONNECTION=mysql
DB_DATABASE=top_maracana_api
DB_USERNAME=root
DB_PASSWORD=

MAIL_MAILER=smtp
MAIL_HOST=sandbox.smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=
MAIL_PASSWORD=

JWT_SECRET=        # Généré par : php artisan jwt:secret

CONFIRM_ACTIONS=false  # true : code secret / empreinte exigés sur les actions sensibles
ALLOW_FUTURE_RESULTS=false  # true : résultat accepté avant la date du match (simulation, sans effet en production)

L5_SWAGGER_GENERATE_ALWAYS=true
L5_SWAGGER_BASE_PATH=/api
```

---

## Tests

```bash
php artisan test
```

---

## Stack technique

| Outil | Version | Usage |
|-------|---------|-------|
| PHP | 8.2 | Langage principal |
| Laravel | 12 | Framework |
| tymon/jwt-auth | ^2.2 | Authentification JWT |
| darkaonline/l5-swagger | ^8.6 | Documentation Swagger |
| Laravel Reverb | — | Serveur WebSocket (port 8080) |
| MySQL | — | Base de données |
| Vite | 7.x | Build des assets |
| Tailwind CSS | 4.x | Styles frontend |
| Axios | 1.x | Requêtes HTTP |
| PHPUnit | — | Tests unitaires |

---

## Changelog

### 2026-08-03 — Notifications push FCM (Firebase Cloud Messaging)

**`PATCH /auth/device-token` — Nouveau endpoint pour enregistrer le token FCM**
- Raison : pour envoyer des notifications push sur le téléphone de l'utilisateur, le backend a besoin de son FCM token généré par l'app Flutter au démarrage.
- Body : `{ "fcm_token": "string" }` — Auth JWT requise.
- Fichier : `app/Http/Controllers/AuthController.php`, `routes/api.php`.

**Colonne `fcm_token` ajoutée sur la table `users`**
- Fichier : `database/migrations/2026_08_03_130746_add_fcm_token_to_users_table.php`.

**`FcmService` — Service d'envoi de notifications via l'API FCM HTTP v1**
- Utilise `google/auth` (OAuth2) pour obtenir un access token depuis le fichier de credentials Firebase (`storage/app/firebase-credentials.json`).
- Raison du choix HTTP v1 direct : le package `kreait/laravel-firebase` n'est pas compatible avec PHP 8.2 (requiert PHP 8.3+).
- Les erreurs Firebase n'interrompent pas la réponse API (try/catch + log).
- Fichier : `app/Services/FcmService.php`, `config/services.php`.

**3 notifications push déclenchées automatiquement**
- Nouvelle inscription → notifie l'**organisateur** : `"[Équipe] vient de s'inscrire à [Compétition]"`
- Inscription approuvée → notifie le **manager** : `"Votre équipe est validée pour [Compétition]"`
- Inscription refusée → notifie le **manager** : `"Votre inscription à [Compétition] a été refusée"`
- Fichier : `app/Services/RegistrationService.php`.

**Variables d'environnement ajoutées**
```env
FIREBASE_CREDENTIALS=firebase-credentials.json
FIREBASE_PROJECT_ID=maracana-app-14b85
```

---

### 2026-08-03 — Correction re-inscription après refus (500 → UPDATE)

**`POST /competitions/{id}/register` — Re-inscription possible après un refus**
- Avant : une inscription refusée (`status = rejected`) restait en base. Si l'équipe tentait de se réinscrire, un `INSERT` sur la même paire `(competition_id, team_id)` violait la contrainte `UNIQUE` → erreur 500.
- Après : le backend détecte l'inscription rejetée existante et fait un `UPDATE status = 'pending'` + `sync()` des nouveaux joueurs au lieu d'un `INSERT`.
- `sync()` remplace aussi les anciens joueurs dans la table `registration_players`, évitant un doublon dans la pivot.
- Fichier : `app/Services/RegistrationService.php`.

---

### 2026-08-01 — Temps réel organisateur, upload affiche, corrections

**`POST /competitions/{id}/poster` — Nouveau endpoint d'upload d'affiche**
- Avant : modifier une compétition via `POST /competitions/{id}` re-validait tous les champs obligatoires, impossible d'envoyer juste l'image.
- Après : endpoint dédié qui accepte uniquement `poster_image` en `multipart/form-data`.
- Fichier : `app/Http/Controllers/CompetitionController.php`, `app/Services/CompetitionService.php`, `app/Http/Requests/Competitions/UploadPosterRequest.php`.

**URL des affiches (`poster_url`) — Dynamique selon le host de la requête**
- Avant : `APP_URL` (défini à `http://localhost` dans `.env`) était utilisé pour construire l'URL de l'affiche, ce qui retournait des URLs inaccessibles depuis ngrok ou un autre domaine.
- Après : `request()->getSchemeAndHttpHost()` est utilisé à la place, l'URL s'adapte automatiquement à l'hôte de la requête (ngrok, production, localhost).
- Fichier : `app/Models/Competition.php` → `getPosterUrlAttribute()`.

**`NewRegistration` — Événement temps réel lors d'une inscription d'équipe**
- Raison : l'organisateur doit être notifié immédiatement quand une équipe soumet une demande d'inscription, sans avoir à rafraîchir manuellement.
- Fonctionnement : à chaque appel réussi de `POST /competitions/{id}/register`, un événement est broadcasté sur le canal privé `private-organizer.{organizer_id}` via Laravel Reverb.
- Fichier : `app/Events/NewRegistration.php` (créé), `app/Services/RegistrationService.php`.

**`channels.php` — Correction de l'autorisation du canal `private-team.{id}`**
- Avant : `$user->team` utilisait une relation `hasOne` — seul le premier manager d'une équipe était reconnu, et un manager avec plusieurs équipes était refusé sur les autres.
- Après : `$user->teams()->where('id', $teamId)->exists()` — fonctionne pour n'importe quel nombre d'équipes.
- Ajout du canal `private-organizer.{organizerId}` pour les notifications d'inscription en temps réel.
- Fichier : `routes/channels.php`.

**`User::team()` → `User::teams()` — Relation corrigée**
- Raison : un manager peut gérer plusieurs équipes. La relation `hasOne` était incorrecte et bloquait l'autorisation des canaux WebSocket.
- Changement : `hasOne(Team::class, 'manager_id')` → `hasMany(Team::class, 'manager_id')`.
- Fichier : `app/Models/User.php`.

**`GET /teams/my` — Correction de l'ordre des routes (404)**
- Avant : la route `GET /teams/{id}` était enregistrée avant `GET /teams/my`, Laravel interprétait donc `"my"` comme un UUID et retournait "Équipe introuvable".
- Après : le groupe authentifié contenant `GET /teams/my` est déclaré avant la route publique `GET /teams/{id}`.
- Fichier : `routes/api.php`.

**`GET /teams/my` — Réponse enrichie avec inscriptions et joueurs sélectionnés**
- Raison : le mobile a besoin de savoir dans quelles compétitions chaque équipe est inscrite et quels joueurs ont été sélectionnés pour chaque inscription.
- La réponse inclut maintenant : `registrations[].competition`, `registrations[].players` (sélection par compétition), `registrations[].status`.
- Fichier : `app/Services/TeamService.php` → `getMyTeams()`.

---

### 2026-07-31 — Table pivot `registration_players` et sélection de joueurs par inscription

**Nouvelle table `registration_players`**
- Raison : lors d'une inscription à une compétition, l'équipe doit sélectionner exactement `players_per_team` joueurs parmi son effectif. Cette sélection est spécifique à chaque inscription (pas identique d'une compétition à l'autre).
- La table `registration_players` stocke le lien entre une inscription et les joueurs sélectionnés.
- Fichier : `database/migrations/2026_07_31_000001_create_registration_players_table.php`.

**`POST /competitions/{id}/register` — Champ `player_ids` requis**
- Avant : l'inscription enregistrait toute l'équipe sans distinction de joueurs.
- Après : le manager doit envoyer `player_ids` (tableau d'UUIDs) pour sélectionner exactement les joueurs qui participeront.
- Validations ajoutées : nombre exact de joueurs = `players_per_team`, tous les joueurs appartiennent à l'équipe, exactement 1 gardien dans la sélection, âges dans les limites de la compétition.
- Fichier : `app/Services/RegistrationService.php`, `app/Http/Controllers/RegistrationController.php`.

**Relations ajoutées : `Registration::players()` et `Player::registrations()`**
- Fichiers : `app/Models/Registration.php`, `app/Models/Player.php`.

---

### 2026-07-20 — Découplement des équipes et des compétitions

**Suppression de `competition_id` de la table `teams`**
- Avant : une équipe était directement liée à une seule compétition lors de sa création, ce qui empêchait de réutiliser une équipe dans plusieurs compétitions.
- Après : une équipe est une entité indépendante. L'inscription à une compétition se fait séparément via `POST /competitions/{id}/register`.
- Fichier : `database/migrations/2026_07_20_000001_remove_competition_id_from_teams_table.php`.

**`POST /teams` — Simplification de la création d'équipe**
- Avant : créer une équipe nécessitait un `competition_id` et validait les âges/slots de la compétition.
- Après : on crée simplement l'équipe avec ses joueurs. Pas de lien à une compétition.
- Fichiers : `app/Http/Requests/Teams/StoreTeamRequest.php`, `app/Services/TeamService.php`, `app/Repositories/TeamRepository.php`, `app/Models/Team.php`.

**`POST /competitions/{id}/register` — Nouveau endpoint d'inscription**
- Permet à un manager d'inscrire une de ses équipes à une compétition ouverte.
- Fichier : `routes/api.php`, `app/Http/Controllers/RegistrationController.php`.
