#!/usr/bin/env bash
# Redéploiement : à lancer sur le serveur, avec l'utilisateur ubuntu, depuis n'importe où.
#   /var/www/Top_Maracana_api/deploy/deploy.sh
# Le code appartient à ubuntu ; l'application tourne sous www-data (PHP-FPM, file d'attente, Reverb, cron).
set -euo pipefail

APP=/var/www/Top_Maracana_api
ARTISAN="sudo -u www-data php $APP/artisan"
cd "$APP"

echo "→ Code"
git pull --ff-only

echo "→ Dépendances"
composer install --no-dev --optimize-autoloader --no-interaction

echo "→ Base de données"
$ARTISAN migrate --force

echo "→ Caches"
php artisan storage:link --force > /dev/null   # public/ appartient à ubuntu
$ARTISAN l5-swagger:generate
$ARTISAN optimize

echo "→ Redémarrage des processus"
sudo systemctl reload php8.5-fpm
$ARTISAN queue:restart
sudo supervisorctl restart maracana-reverb

echo "→ Vérification"
curl -fsS -o /dev/null -w "  /up : %{http_code}\n" https://maracana-bf.duckdns.org/up || echo "  /up ne répond pas : voir storage/logs"
sudo supervisorctl status | sed 's/^/  /'
