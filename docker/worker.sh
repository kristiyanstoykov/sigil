#!/bin/sh
# The Messenger worker (ADR-015): builds data exports and runs the scheduled
# sweeps - temporary downloads, overdue signature requests, retention. Same
# image and code as the app; the app's entrypoint installs vendor/ and migrates
# (compose starts the worker after it).
set -e

ENV="${APP_ENV:-dev}"

# Its own var/ (an anonymous volume that survives a recreate): prod never
# checks its cache for freshness, so start from a clean one like the app does.
rm -rf "var/cache/$ENV"
php bin/console cache:warmup --no-interaction

# After a host reboot every container starts at once; consuming before the
# database is up would only crash and restart.
until php bin/console dbal:run-sql --no-interaction "SELECT 1" >/dev/null 2>&1; do
    echo "==> Waiting for the database..."
    sleep 3
done

# Its var/ has no certificates: re-export them from the tokens (the app's bootstrap
# made them), so the sweep can seal receipts with their B-LTA timestamp (ADR-016).
# Under the bootstrap's lock: after a reboot the app runs the same commands at the same time.
LOCK="$(dirname "${KRYOPTIC_CONF:-/var/lib/kryoptic/token.conf}")/.provision.lock"
for c in "sigil:ca:init --if-missing" "sigil:seal:init --if-missing" "sigil:tsa:init"; do
    flock "$LOCK" php bin/console $c --no-interaction -q || echo "  !! $c failed - receipts sealed by the sweep will fail"
done

trap 'kill -TERM "$child" 2>/dev/null; wait "$child"; exit 0' TERM INT

echo "==> Messenger worker ($ENV)"
# Each run exits after an hour or 400 MB so a leak cannot grow forever; the loop
# starts the next one, and a crashed run is retried after a pause.
while :; do
    php bin/console messenger:consume async scheduler_temp_download scheduler_signing scheduler_retention \
        --time-limit=3600 --memory-limit=400M --no-interaction -v &
    child=$!
    wait "$child" || sleep 5
done
