# Structure de la base de données — Top Maracana API

## Vue d'ensemble

Le système gère des tournois de football de type Maracana. Un organisateur crée des compétitions, les managers inscrivent leurs équipes avec une sélection de joueurs, et l'organisateur valide ou refuse les inscriptions avant le lancement automatique des groupes et matchs.

---

## Tables principales

### `users`
Comptes utilisateurs. Deux rôles possibles : `organizer` et `team_manager`.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| name | string | Nom complet |
| email | string unique nullable | Admins : identifiant de connexion. Autres comptes : e-mail facultatif, rempli seulement après vérification du code |
| password | string nullable | Plus utilisé (connexion par code secret) |
| role | enum | `organizer`, `team_manager` ou `admin` |
| admin_role | string(30) nullable | Admins seulement : `competitions` (Administrateur Maracanas). Le principal est désigné par `ADMIN_PRINCIPAL_EMAIL` |
| email_verified_at | timestamp nullable | Date de vérification de l'e-mail (seule une adresse vérifiée reçoit des e-mails) |
| pending_email | string nullable | Adresse en cours de vérification (`POST /auth/email`) |
| email_code | string nullable | Hash du code à 6 chiffres envoyé à `pending_email` |
| email_code_expires_at | timestamp nullable | Expiration de ce code (15 minutes) |
| email_code_sent_at | timestamp nullable | Dernier envoi (60 s entre deux codes) |
| email_verification_code | string nullable | Code OTP de vérification |
| email_verification_expires_at | timestamp nullable | Expiration du code OTP |
| password_reset_code | string nullable | Code OTP « code secret oublié » (non connecté) |
| password_reset_expires_at | timestamp nullable | Expiration du code reset |
| pin_hash | string nullable | Hash du code secret à 4 chiffres (connexion et confirmation des actions sensibles) |
| must_change_pin | boolean | Code provisoire à changer (commande de développement `users:dev-pin`) |
| pin_failed_attempts | tinyint | Mauvais codes secrets consécutifs (blocage à 5) |
| pin_locked_until | timestamp nullable | Code secret bloqué jusqu'à cette date (15 minutes) |
| pin_reset_code | string nullable | Hash du code e-mail « code secret oublié » |
| pin_reset_expires_at | timestamp nullable | Expiration de ce code (10 minutes) |
| created_at / updated_at | timestamp | |

---

### `user_devices`

Téléphones connectés au compte. Un bon code secret ouvre une session sur n'importe quel téléphone, sans SMS. L'empreinte (connexion et confirmation des actions) ne fonctionne que sur un appareil où elle a été activée avec le code secret. Le jeton est renouvelé à chaque session et n'est jamais stocké en clair.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire (`device_id`) |
| user_id | uuid FK | Propriétaire (suppression en cascade) |
| name | string(100) | Nom de l'appareil |
| token_hash | string(64) unique | SHA-256 du jeton d'appareil |
| biometric_enabled_at | timestamp nullable | Empreinte activée sur cet appareil (null : connexion par code secret uniquement) |
| last_used_at | timestamp nullable | Dernière connexion ou confirmation |
| revoked_at | timestamp nullable | Révoqué (téléphone oublié, ou réinitialisation du code secret) |
| created_at / updated_at | timestamp | |

---

### `competitions`
Représente un tournoi Maracana créé par un organisateur.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| organizer_id | uuid FK | Référence vers `users.id` |
| name | string | Nom du tournoi |
| location | string | Lieu du tournoi |
| start_date | date | Date de début |
| end_date | date nullable | Date de fin **calculée par le backend** : estimée tant que les matchs ne sont pas générés, puis date du dernier match (voir docs/planification.md) |
| max_teams | integer | Nombre d'équipes : 4, 8, 16 ou 32 (groupes de 4) |
| players_per_team | integer | Nombre de joueurs requis par sélection |
| registration_fee | decimal nullable | Frais d'inscription |
| prize_description | text nullable | **Déprécié** : ancien format texte des récompenses (`1er: 500 000 FCFA \| 2e: …`), régénéré automatiquement à partir de `prizes` + `prize_notes` pour les anciennes versions de l'app. À supprimer quand toutes les apps seront à jour |
| prizes | json nullable | Récompenses structurées : liste de `{type: rank\|top_scorer\|best_player\|best_goalkeeper, rank: 1-3\|null, amount: FCFA\|null, item: texte\|null}` (10 max) |
| prize_notes | text nullable | Informations libres sur les récompenses (500 caractères max) |
| age_min | integer nullable | Âge minimum des joueurs |
| age_max | integer nullable | Âge maximum des joueurs |
| poster_image | string nullable | Chemin du fichier affiche |
| matches_per_day | integer | Matchs planifiés par jour (1 à 6, au plus le nombre de créneaux) |
| status | enum | `draft` / `pending_review` / `registration_open` / `full` / `ongoing` / `finished` / `failed` |
| is_verified | boolean | Compétition vérifiée par admin (mise à true à l'approbation) |
| creation_key | string nullable | Idempotency-Key de la création (unique par organisateur) |
| draft_touched_at | timestamp nullable | Dernière activité du brouillon (expiration après 10 jours) |
| draft_warning_sent_at | timestamp nullable | Organisateur prévenu de la suppression prochaine |
| submitted_at / reviewed_at | timestamp nullable | Dernier envoi pour validation / dernière décision |
| submissions_count | smallint | Envois pour validation |
| rejections_count | smallint | Refus comptés (au-delà de 5 renvois : `failed`) |
| rejection_reason / rejection_message / rejection_step / rejected_at | nullable | Dernier refus (motif, précisions, étape à corriger) |
| failed_at | timestamp nullable | Refusé définitivement |
| winner_id | uuid FK nullable | Référence vers `teams.id` |
| top_scorer_id | uuid FK nullable | Référence vers `players.id` |
| best_player_id | uuid FK nullable | Référence vers `players.id` |
| best_goalkeeper_id | uuid FK nullable | Référence vers `players.id` |
| created_at / updated_at | timestamp | |

**Cycle de vie du statut :**
```
draft → registration_open → full → ongoing → finished                 (validation désactivée)
draft ⇄ pending_review → registration_open → full → ongoing → finished (validation activée)
                       ↘ failed (1 envoi + 5 renvois refusés)
```

---

### `competition_reviews`

Décisions sur les Maracanas envoyés pour validation (historique affiché dans le tableau de bord).

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Maracana (suppression en cascade) |
| admin_id | uuid FK nullable | Admin ; null pour le refus automatique (date de début arrivée) |
| decision | string | `approved`, `rejected` ou `failed` |
| reason / message / step | nullable | Motif, précisions, étape à corriger |
| created_at | timestamp | |

---

### `competition_days`
Jours de la semaine disponibles pour les matchs d'une compétition.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Référence vers `competitions.id` |
| day_of_week | integer | 0 = Dimanche, 1 = Lundi, …, 6 = Samedi |

---

### `competition_time_slots`
Créneaux horaires disponibles pour les matchs.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Référence vers `competitions.id` |
| start_time | time | Heure de début |
| end_time | time | Heure de fin |

---

### `teams`
Représente l'équipe permanente d'un manager. Indépendante de toute compétition — une équipe peut s'inscrire à plusieurs tournois.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| manager_id | uuid FK | Référence vers `users.id` |
| name | string | Nom de l'équipe |
| logo | string nullable | Chemin du fichier logo |
| created_at / updated_at | timestamp | |

---

### `players`
Effectif général d'une équipe. Tous les joueurs enregistrés, indépendamment des compétitions.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| team_id | uuid FK | Référence vers `teams.id` |
| full_name | string | Nom complet |
| birth_date | date | Date de naissance (YYYY-MM-DD) |
| is_goalkeeper | boolean | Est gardien de but |
| created_at / updated_at | timestamp | |

---

### `registrations`
Représente l'inscription d'une équipe à une compétition.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Référence vers `competitions.id` |
| team_id | uuid FK | Référence vers `teams.id` |
| status | enum | `pending` / `approved` / `rejected` |
| rejection_reason | string nullable | Motif du refus en cours : `incomplete_team` / `missing_goalkeeper` / `age_not_compliant` / `competition_full` / `other` (null : refus sans motif). Vidé à la réinscription |
| rejection_message | text nullable | Précisions de l'organisateur (500 caractères max, obligatoires si `other`) |
| rejected_at | timestamp nullable | Date du refus |
| payment_status | string nullable | Statut du paiement |
| receipt_file | string nullable | Justificatif de paiement |
| created_at / updated_at | timestamp | |

**Cycle de vie :**
```
pending → approved (organisateur valide)
        → rejected (organisateur refuse)
```

---

### `registration_players` ← NOUVELLE TABLE
Table pivot entre une inscription et les joueurs **sélectionnés** pour cette compétition. Permet à une équipe d'avoir un effectif général plus large que le nombre requis par tournoi.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire (généré par MySQL UUID()) |
| registration_id | uuid FK | Référence vers `registrations.id` |
| player_id | uuid FK | Référence vers `players.id` |
| created_at / updated_at | timestamp | |

**Contrainte unique :** `(registration_id, player_id)`

---

### `groups`
Groupes générés automatiquement quand une compétition est pleine.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Référence vers `competitions.id` |
| name | string | Nom du groupe (ex: "Groupe A") |

---

### `group_team`
Pivot entre groupes et équipes, avec statistiques de classement.

| Colonne | Type | Description |
|---|---|---|
| group_id | uuid FK | Référence vers `groups.id` |
| team_id | uuid FK | Référence vers `teams.id` |
| played | integer | Matchs joués |
| win | integer | Victoires |
| draws | integer | Matchs nuls |
| losses | integer | Défaites |
| goals_for | integer | Buts marqués |
| goals_against | integer | Buts encaissés |
| goal_difference | integer | Différence de buts |
| points | integer | Points au classement |

---

### `game_matches`
Matchs planifiés ou joués.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| competition_id | uuid FK | Référence vers `competitions.id` |
| group_id | uuid FK nullable | Référence vers `groups.id` (null si knockout) |
| home_team_id | uuid FK | Équipe domicile |
| away_team_id | uuid FK | Équipe extérieur |
| round_type | enum | `group` / `round_of_16` / `quarter` / `semi` / `final` |
| match_date | date | Date réelle du match |
| week_number | integer | Semaine (1 = les 7 premiers jours à partir de start_date) |
| day_of_week | integer | Jour du match (0 = dimanche … 6 = samedi) |
| match_time | time | Heure du match |
| status | enum | `scheduled` / `ongoing` (démarré) / `played` (clôturé) / `postponed` |
| started_at | timestamp nullable | Coup d'envoi (chronomètre continu : la minute en cours en découle) |

---

### `match_results`
Score d'un match, **recalculé à partir des buts** à chaque ajout ou suppression (pas de saisie libre), et tirs au but.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| match_id | uuid FK unique | Référence vers `game_matches.id` |
| home_score | integer | Score domicile |
| away_score | integer | Score extérieur |
| home_penalty_score | integer nullable | Tirs au but domicile |
| away_penalty_score | integer nullable | Tirs au but extérieur |
| status | enum | `played` |

---

### `match_goals`
Buts marqués dans un match.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| match_id | uuid FK | Référence vers `game_matches.id` |
| team_id | uuid FK | Équipe **à qui le but compte** (pour un contre son camp : l'adversaire du joueur) |
| player_id | uuid FK nullable | Buteur (null : but non attribué) ; pour un contre son camp, le joueur qui l'a marqué |
| own_goal | boolean | But contre son camp (exclu du classement des buteurs) |
| minute | integer nullable | Minute du but (null : but reconstitué ou résultat saisi sans les minutes) |

---

### `match_cards`
Cartons distribués dans un match.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| match_id | uuid FK | Référence vers `game_matches.id` |
| player_id | uuid FK | Joueur sanctionné |
| team_id | uuid FK | Équipe du joueur |
| card_type | enum | `yellow` / `red` |
| minute | integer nullable | Minute du carton (null : résultat saisi sans les minutes) |

---

### `match_corrections`
Trace des corrections faites sur un match déjà clôturé.

| Colonne | Type | Description |
|---|---|---|
| id | uuid | Clé primaire |
| match_id | uuid FK | Référence vers `game_matches.id` |
| user_id | uuid FK nullable | Organisateur qui a corrigé |
| action | string | `event_added` / `event_removed` / `result_replaced` |
| event | json | L'événement ajouté ou supprimé (`id`, `type`, `minute`, `player`, `team_id`, `own_goal`), ou `{type: "result", score, penalties}` pour un résultat remplacé d'un coup |
| score_before / score_after | json | `{ home, away }` avant et après |
| created_at | timestamp | Date de la correction |

---

## Relations

```
User (organizer) (1) ──── (N) Competition
User (manager)   (1) ──── (N) Team

Team             (1) ──── (N) Player           ← effectif général
Team             (1) ──── (N) Registration      ← inscriptions à des compétitions

Competition      (1) ──── (N) Registration
Registration     (N) ──── (N) Player            ← via registration_players
                                                   (sélection pour ce tournoi)

Competition      (1) ──── (N) Group
Group            (N) ──── (N) Team              ← via group_team (avec stats)
Competition      (1) ──── (N) GameMatch
GameMatch        (1) ──── (1) MatchResult
GameMatch        (1) ──── (N) MatchGoal
GameMatch        (1) ──── (N) MatchCard
```

---

## Changement majeur — Juillet 2026

### Avant
- Une équipe était directement liée à une compétition via `competition_id` sur la table `teams`
- Lors de l'inscription, le backend validait que `team.players.count == competition.players_per_team`
- Une équipe ne pouvait participer qu'à une seule compétition

### Après
- `competition_id` retiré de `teams` — une équipe est une entité permanente et indépendante
- L'équipe a un effectif général (`players`) sans limite de nombre
- Lors de l'inscription (`POST /competitions/{id}/register`), le manager envoie `player_ids` : la sélection exacte pour ce tournoi
- Le backend valide que `player_ids.count == competition.players_per_team`, que tous les joueurs appartiennent à l'équipe, et que les contraintes d'âge et de gardien sont respectées sur la sélection
- Une même équipe peut s'inscrire à plusieurs compétitions avec des compositions différentes
- La table `registration_players` stocke la sélection par inscription
