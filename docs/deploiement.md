# Déploiement sur le VPS

Serveur : VPS OVH, Ubuntu 26.04, `maracana-bf.duckdns.org`, code dans `/var/www/Top_Maracana_api`.
Déjà fait : mises à jour, UFW (22, 80, 443), fail2ban, SSH par clé, nginx, PHP 8.5-FPM, Composer, Git.

Les commandes se tapent **sur le serveur** (`ssh vps_ubuntu`), sauf mention « sur le PC ».
Les fichiers de configuration sont dans `deploy/`.

| Qui | Rôle |
|---|---|
| `ubuntu` | propriétaire du code : `git`, `composer`, édition du `.env` |
| `www-data` | fait tourner l'application : PHP-FPM, file d'attente, Reverb, planificateur |

Règle : toute commande `artisan` qui écrit des fichiers se lance avec `sudo -u www-data php artisan …`
(sauf `key:generate` et `jwt:secret`, qui modifient le `.env`).

## 1. PostgreSQL à la place de MySQL

Le projet est développé et testé (249 tests) sur PostgreSQL. Sur MySQL, les migrations n'ont jamais été
exécutées et le verrou qui empêche deux demandes de SMS simultanées pour le même numéro n'existe pas.
La base MySQL étant encore vide, on change maintenant.

```bash
sudo apt update
sudo apt install -y postgresql php8.5-pgsql supervisor
sudo systemctl disable --now mysql          # libère la mémoire ; « sudo apt purge mysql-server » pour le retirer

sudo -u postgres createuser --pwprompt maracana     # demande le mot de passe de la base (2 fois)
sudo -u postgres createdb -O maracana maracana
sudo systemctl restart php8.5-fpm
```

## 2. Mettre le code à jour

`composer update` a été lancé directement sur le serveur : son `composer.lock` diffère du dépôt.
Le dépôt contient maintenant un `composer.lock` compatible PHP 8.5 et sans faille connue.

```bash
cd /var/www/Top_Maracana_api
git status                       # composer.lock apparaît « modified »
git checkout -- composer.lock    # on revient à la version du dépôt
git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
```

## 3. Droits sur les fichiers

```bash
sudo usermod -aG www-data ubuntu
sudo chown -R ubuntu:www-data /var/www/Top_Maracana_api
sudo find storage bootstrap/cache -type d -exec chmod 2775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
chmod +x deploy/deploy.sh deploy/backup-db.sh
```

Se déconnecter puis se reconnecter en SSH pour que le groupe `www-data` soit pris en compte.

## 4. Le fichier `.env`

```bash
cd /var/www/Top_Maracana_api
cp deploy/env.production.example .env
chmod 640 .env
nano .env
```

À remplir dans `nano` (les autres valeurs sont déjà bonnes) :

| Variable | Valeur |
|---|---|
| `DB_PASSWORD` | le mot de passe choisi à l'étape 1, entre guillemets |
| `REVERB_APP_ID` | 6 chiffres au choix |
| `REVERB_APP_KEY` | résultat de `openssl rand -hex 16` |
| `REVERB_APP_SECRET` | résultat d'un second `openssl rand -hex 16` |
| `AQILAS_API_TOKEN` | le token AQILAS (ou `SMS_DRIVER=log` en attendant). Les SMS ne partent que pour la vérification du numéro à l'inscription et le code secret oublié : la connexion sur un nouveau téléphone n'en envoie plus. |
| `SUPPORT_PHONE`, `SUPPORT_EMAIL` | le contact affiché dans l'app |

Puis les deux clés générées par Laravel :

```bash
php artisan key:generate --force
php artisan jwt:secret --force
```

`APP_KEY` chiffre notamment les secrets Google Authenticator des admins : ne plus jamais le changer.

## 5. La clé Firebase (notifications push)

Sur le PC, dans le dossier du projet :

```powershell
scp storage\app\firebase-credentials.json vps_ubuntu:/var/www/Top_Maracana_api/storage/app/
```

Sur le serveur :

```bash
sudo chown ubuntu:www-data storage/app/firebase-credentials.json
chmod 640 storage/app/firebase-credentials.json
```

## 6. Base de données, premier admin, caches

```bash
cd /var/www/Top_Maracana_api
sudo -u www-data php artisan migrate --force
php artisan storage:link                              # sans sudo : public/ appartient à ubuntu
sudo -u www-data php artisan l5-swagger:generate
sudo -u www-data php artisan optimize

sudo -u www-data php artisan admin:create ton@adresse.com --name="Ton nom"
```

`admin:create` demande le mot de passe (12 caractères minimum en production). Ne **pas** lancer
`db:seed` : les seeders créent des données de test.

## 7. PHP

```bash
sudo tee /etc/php/8.5/fpm/conf.d/99-maracana.ini > /dev/null <<'EOF'
upload_max_filesize = 8M
post_max_size = 10M
memory_limit = 256M
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 192
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
EOF
sudo systemctl restart php8.5-fpm
```

`opcache.validate_timestamps = 0` : PHP ne relit plus les fichiers à chaque requête. Le script de
redéploiement recharge PHP-FPM pour prendre en compte le nouveau code.

## 8. nginx

```bash
sudo cp deploy/nginx/maracana.conf /etc/nginx/sites-available/maracana
sudo ln -sf /etc/nginx/sites-available/maracana /etc/nginx/sites-enabled/maracana
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
curl -s http://maracana-bf.duckdns.org/up | head -c 200      # doit répondre (page « Application up »)
```

## 9. HTTPS

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d maracana-bf.duckdns.org --redirect --agree-tos -m ton@adresse.com
sudo certbot renew --dry-run          # le renouvellement automatique fonctionne
curl -s -o /dev/null -w "%{http_code}\n" https://maracana-bf.duckdns.org/up     # 200
```

## 10. File d'attente et Reverb (Supervisor)

```bash
sudo cp deploy/supervisor/maracana.conf /etc/supervisor/conf.d/maracana.conf
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status
```

Attendu : `maracana-queue:maracana-queue_00`, `_01` et `maracana-reverb` en `RUNNING`.
Reverb n'écoute que sur `127.0.0.1:8080` ; nginx le relaie en `wss://maracana-bf.duckdns.org/app/…`
(pas de port à ouvrir dans UFW).

## 11. Planificateur et sauvegardes (cron)

```bash
sudo install -d -m 2750 -o postgres -g ubuntu /var/backups/maracana
sudo cp deploy/cron/maracana /etc/cron.d/maracana
sudo chmod 644 /etc/cron.d/maracana

sudo -u postgres /var/www/Top_Maracana_api/deploy/backup-db.sh     # essai : crée une sauvegarde
ls -lh /var/backups/maracana
```

- Chaque minute : `schedule:run` (rappels de match, statuts et crédit AQILAS).
- Chaque nuit à 02:15 : sauvegarde de la base, 14 jours conservés.

La sauvegarde d'OVH ne garde que 24 h et reste chez OVH. Une fois par semaine, **sur le PC** :

```powershell
scp "vps_ubuntu:/var/backups/maracana/*.sql.gz" D:\sauvegardes-maracana\
```

Restaurer une sauvegarde : `gunzip -c fichier.sql.gz | sudo -u postgres psql maracana`.

## 12. Vérifier

| Quoi | Comment | Attendu |
|---|---|---|
| Application | `https://maracana-bf.duckdns.org/up` | page verte |
| API | `curl https://maracana-bf.duckdns.org/api/v1/competitions` | JSON |
| Tableau de bord | `https://maracana-bf.duckdns.org/admin` | connexion, puis QR code Google Authenticator |
| Santé | menu « Système » → onglet Santé du tableau de bord | file d'attente et planificateur au vert |
| `.env` protégé | `curl -I https://maracana-bf.duckdns.org/.env` | 403 |
| Journaux | `tail -n 50 storage/logs/laravel-$(date +%F).log` | pas d'erreur |

## 13. Redéployer

Après chaque `git push` sur `main` :

```bash
/var/www/Top_Maracana_api/deploy/deploy.sh
```

Il fait : `git pull`, `composer install`, migrations, caches, rechargement de PHP-FPM, de la file
d'attente et de Reverb, puis affiche l'état.

Les nouvelles migrations passent par ce script. Celle de la connexion sans SMS
(`2026_12_10_000001_device_biometric_without_sms`) laisse les téléphones déjà connectés, mais
l'empreinte y est désactivée : chaque utilisateur la réactive dans l'app avec son code secret.

## 14. L'app Flutter

Dans le `.env` de l'app :

```
API_BASE_URL=https://maracana-bf.duckdns.org/api/v1
REVERB_HOST=https://maracana-bf.duckdns.org
REVERB_APP_KEY=<la même valeur que REVERB_APP_KEY du serveur>
APP_ENV=production
```

- `REVERB_HOST` avec `https://` : l'app se connecte alors en `wss://` sur le port 443 (`REVERB_PORT` est ignoré).
- `android/app/src/main/AndroidManifest.xml` : passer `android:usesCleartextTraffic` à `false` pour la version publiée.
- Build : `flutter build appbundle --release` (Play Store) ou `flutter build apk --release`.

## À savoir avant de publier l'app

- **Domaine** : `maracana-bf.duckdns.org` sera écrit dans l'app publiée. Changer de domaine plus tard oblige
  tous les utilisateurs à mettre l'app à jour. Prendre le vrai nom de domaine **avant** la publication.
- **Alias `/api`** : à supprimer une fois l'app passée à `/api/v1` (voir `bootstrap/app.php`).
- **Documentation Swagger** : `/api/documentation` est publique. Pour la fermer, ajouter dans le bloc
  `server` de nginx : `location /api/documentation { deny all; }` et `location /docs { deny all; }`.
- **`CONFIRM_ACTIONS`** : à `false` tant que l'app n'envoie pas `X-Confirm-Pin` / `X-Device-Token`.
