# Planification des matchs — spécification

Cette spécification décrit **exactement** comment le calendrier d'un maracana est calculé.
Elle est implémentée à deux endroits qui doivent rester identiques :

- **backend** : `app/Services/Scheduling/` (référence) ;
- **app mobile** : aperçu de la date de fin pendant la saisie du formulaire.

Les cas de référence sont dans [`tests/Fixtures/schedule-cases.json`](../tests/Fixtures/schedule-cases.json).
Les deux implémentations doivent produire **exactement** les mêmes résultats sur tous ces cas
(dates, heures, ordre des matchs). Toute modification de règle se fait des deux côtés,
puis le fichier est régénéré avec `php artisan schedule:generate-cases` (jamais à la main).

Le backend reste la référence : après création ou modification, l'app affiche la `end_date`
renvoyée par l'API. Le calcul local ne sert qu'à l'aperçu avant l'envoi.

---

## 1. Entrées

| Donnée | Description |
|---|---|
| `max_teams` | 4, 8, 16 ou 32 |
| `start_date` | date de début (`AAAA-MM-JJ`) |
| `days` | jours de match, **0 = dimanche, 1 = lundi … 6 = samedi** |
| `time_slots` | heures de début des créneaux (`HH:MM`) |
| `matches_per_day` | 1 à 6 |
| `knockout_matches_per_day` | matchs par jour en phase finale : 1 à `matches_per_day`, ou `null` (ou absent) pour garder la même limite. Ignoré pour 4 équipes |
| `has_third_place` | petite finale (3e place) : `true` ou `false` (absent = `false`). Ignoré pour 4 équipes |

**Date de départ du calcul** = `start_date`, ou **demain** si `start_date` est aujourd'hui ou déjà passée
(le backend applique la même règle). Les cas de référence fournissent directement cette date de départ.

Normalisation avant tout calcul :
- `days` : doublons retirés, peu importe l'ordre ;
- `time_slots` : on ne garde que `HH:MM`, doublons retirés, **triés par ordre croissant** ;
- **capacité par jour** = `min(matches_per_day, nombre de créneaux)` ;
- **capacité par jour en phase finale** = `min(knockout_matches_per_day ?? capacité par jour, capacité par jour)`.

## 2. Groupes

- Les équipes sont réparties en groupes de 4 : 4 → 1 groupe, 8 → 2, 16 → 4, 32 → 8.
- Pour l'estimation, les équipes sont fictives : groupe `g` (à partir de 1), équipe `t` (de 1 à 4)
  → identifiant `G{g}T{t}` (ex. `G2T3`).

## 3. Matchs de groupe (tous contre tous)

Pour chaque groupe, dans l'ordre des groupes, chaque équipe rencontre chacune des suivantes :

```
pour i de 0 à n-2 :
    pour j de i+1 à n-1 :
        match(équipe[i], équipe[j])     // équipe[i] = domicile
```

Groupe de 4 (T1..T4) → `T1-T2, T1-T3, T1-T4, T2-T3, T2-T4, T3-T4` (6 matchs).
La liste globale = matchs du groupe 1, puis du groupe 2, etc. **Cet ordre compte.**

## 4. Placement (fonction `plan`)

Entrées : la liste ordonnée des matchs à placer, une date de départ `from`, la capacité par jour
(§ 1 : celle de la phase finale pour un tour de phase finale, l'autre pour les matchs de groupe).

```
en_attente = liste des matchs (dans l'ordre)
équipes_du_jour = {}                         // date → équipes qui jouent ce jour-là

pour chaque date d de `from` à `from` + 139 jours (20 semaines) :
    si d.jourDeSemaine n'est pas dans days : continuer
    si en_attente est vide : arrêter

    ont_joué_la_veille = équipes_du_jour[d - 1 jour]   (vide si absent)
    jouent_aujourd_hui = []
    créneau = 0

    pour chaque match m de en_attente, dans l'ordre :
        si créneau >= capacité_par_jour : arrêter cette boucle
        si m.domicile ou m.extérieur est dans jouent_aujourd_hui : passer au match suivant
        si m.domicile ou m.extérieur est dans ont_joué_la_veille : passer au match suivant
        placer m le jour d, à l'heure time_slots[créneau]
        ajouter m.domicile et m.extérieur à jouent_aujourd_hui
        retirer m de en_attente
        créneau = créneau + 1

    équipes_du_jour[d] = jouent_aujourd_hui

si en_attente n'est pas vide : ERREUR « calendrier trop long » (le backend renvoie 422)
```

Règles qui en découlent :
- une équipe ne joue jamais deux fois le même jour ;
- une équipe ne joue jamais **deux jours calendaires de suite** (samedi puis dimanche, par exemple) ;
- un jour de match peut rester vide si toutes les équipes restantes ont joué la veille ;
- le premier match placé d'un jour prend le premier créneau (le plus tôt), le suivant le deuxième, etc.

## 5. Phase finale

Les 2 premiers de chaque groupe se qualifient. Tours selon le nombre de groupes :

| Équipes | Groupes | Tours (nombre de matchs) |
|---|---|---|
| 4 | 1 | aucun : le 1er du groupe gagne |
| 8 | 2 | `semi` (2), `final` (1) |
| 16 | 4 | `quarter` (4), `semi` (2), `final` (1) |
| 32 | 8 | `round_of_16` (8), `quarter` (4), `semi` (2), `final` (1) |

Chaque tour est placé avec la même fonction `plan`, à partir de :

```
from = (date du dernier match du tour précédent, ou de la phase de groupes) + 2 jours
```

(pas de match le lendemain du tour précédent), avec la capacité par jour de la phase finale :
seuls les N premiers créneaux horaires servent. Équipes fictives pour l'estimation :
`{tour}-{m}-home` et `{tour}-{m}-away`, `m` de 1 au nombre de matchs du tour (ex. `semi-2-away`).

**Petite finale** (`has_third_place`) : à partir de 8 équipes, le tour `third_place` (1 match, les perdants
des demies) est placé **dans le même appel à `plan` que la finale**, avec la liste `[third_place, final]` :
la petite finale passe donc d'abord. Si la capacité le permet, les deux matchs ont lieu le même jour, la petite
finale au premier créneau. Sinon, la petite finale a lieu sur le premier jour de match disponible et la finale
sur le suivant (les équipes sont différentes : la règle des deux jours de suite ne joue pas).
Équipes fictives : `third_place-1-home` et `third_place-1-away`.

En réel, un tour n'est généré qu'une fois le précédent terminé : le backend ajoute
« pas avant demain ». L'estimation ne tient pas compte de cette contrainte.

## 6. Résultat

- **date de fin estimée** = date du dernier match placé (finale, ou dernier match de groupe à 4 équipes) ;
- **nombre de matchs** = matchs de groupe + matchs de phase finale, petite finale comprise ;
- **nombre de journées** = nombre de dates distinctes utilisées.

## 7. Côté backend

| Moment | Calcul |
|---|---|
| Création, modification, publication | `end_date` = estimation (§ 1 à 6) à partir de la date de départ (§ 1) |
| Maracana complet (dernière équipe approuvée) | vrais matchs placés (§ 3-4) avec les vraies équipes, à partir de la date de départ (§ 1) ; si le calendrier a dû être décalé, `start_date` devient la date du premier match ; `end_date` = dernier match de groupe + tours de phase finale estimés |
| Dernier match d'une phase clôturé | le tour suivant est **créé automatiquement** avec les vraies équipes (premier tour : 1er groupe A contre 2e groupe B, 1er B contre 2e A… ; tours suivants : vainqueur du match 1 contre vainqueur du match 2…), placé au plus tôt 2 jours après le dernier match et pas avant demain ; `end_date` recalculée |
| Match nul en phase finale | le tour ne peut avancer qu'après la saisie des tirs au but (`POST /api/matches/{id}/penalties`), qui déclenche alors le tour suivant ou la fin de la compétition |
| Demies jouées et départagées, avec `has_third_place` | petite finale et finale **créées ensemble** ; `next_step` vaut `final` |
| Fin de la finale **et** de la petite finale si elle existe, dans n'importe quel ordre, toutes deux départagées (ou dernier match de groupe à 4 équipes) | compétition `finished`, vainqueur, 3e et récompenses individuelles |

Les réponses de `POST /api/matches/{id}/close` et `POST /api/matches/{id}/penalties` contiennent
`next_step` : `null` (rien de nouveau), le nom du tour créé (`round_of_16`, `quarter`, `semi`, `final`),
`awaiting_penalties` (match nul à départager) ou `finished`.

`knockout_matches_per_day` et `has_third_place` sont verrouillés dès le lancement (statut `ongoing` ou
`finished`) : une valeur différente est refusée (422, code `settings_locked`). Avant le lancement, ils
restent modifiables et `end_date` est recalculée.

Chaque match enregistré porte `match_date` (date réelle), `match_time`, et pour l'affichage :
`day_of_week` (0 = dimanche) et `week_number` (semaine 1 = les 7 premiers jours à partir de `start_date`).
