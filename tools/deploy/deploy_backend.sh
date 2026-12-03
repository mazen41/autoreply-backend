set -u
cd /var/www/autoreply-backend || { echo "DEPLOY_FAILED cd"; exit 1; }
git pull --ff-only origin main || { echo "DEPLOY_FAILED pull"; exit 1; }
NEW=$(git rev-parse HEAD)
echo "$NEW" > storage/app/build-hash.txt && chown nazbizapi:nazbizapi storage/app/build-hash.txt || { echo "DEPLOY_FAILED hash write"; exit 1; }
echo "HEAD=$NEW"
php artisan queue:restart >/dev/null 2>&1
for v in 7.1 7.2 7.3 7.4 8.0 8.1 8.2 8.3 8.4 8.5; do
  systemctl restart php$v-fpm && echo "php$v-fpm restarted" || echo "php$v-fpm FAILED"
done
systemctl restart clp-php-fpm && echo "clp-php-fpm restarted" || echo "clp-php-fpm FAILED"
# horizon is NOT restarted: it belongs to DoneExpress (/home/doneexpress-store), not NazBiz
supervisorctl restart 'nazbiz-worker:*'
supervisorctl restart nazbiz-scheduler
sleep 10
TOKEN=$(grep '^HEALTH_TOKEN=' .env | head -1 | cut -d= -f2- | tr -d '"\r' | tr -d "'")
LIVE=$(curl -sS -m 20 -H "X-Health-Token: $TOKEN" https://api.nazbiz.io/health | sed -E 's/.*"git_hash":"([^"]+)".*/\1/')
echo "LIVE_HASH=$LIVE"
if [ "$LIVE" != "$NEW" ]; then echo "DEPLOY_FAILED stale hash live=$LIVE expected=$NEW"; exit 1; fi
echo "DEPLOY_OK $NEW"
echo "--- supervisor ---"; supervisorctl status
echo "--- php-fpm start times ---"; for v in 7.1 7.2 7.3 7.4 8.0 8.1 8.2 8.3 8.4 8.5; do echo -n "php$v: "; systemctl show -p ActiveEnterTimestamp php$v-fpm | cut -d= -f2; done
