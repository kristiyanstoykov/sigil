#!/bin/sh
# Bring one Symfony environment to a working state, idempotently: schema, root
# wrapping key, CA, delivery seal, archive key, storage buckets. Run on every container
# start for dev (var/ is an anonymous volume, so the cert PEMs vanish on each
# recreate while the tokens survive on their named volume) and by hand for
# test - `docker compose exec app sh docker/bootstrap.sh test` - before a first
# local phpunit run. CI runs the same steps in ci.yml; keep them in lockstep.
set -e

ENV="${1:-dev}"
console() { php bin/console -e "$ENV" --no-interaction "$@"; }
# Token provisioning one process at a time: after a reboot the app and the worker
# start together, and two builds of one token destroy each other (ADR-016).
LOCK="$(dirname "${KRYOPTIC_CONF:-/var/lib/kryoptic/token.conf}")/.provision.lock"
provision() { flock "$LOCK" php bin/console -e "$ENV" --no-interaction "$@"; }

echo "==> [$ENV] Database schema"
console doctrine:database:create --if-not-exists
console doctrine:migrations:migrate --allow-no-migration

if [ "$ENV" != "test" ]; then
    # The test env wraps KEKs in-app (EnvRootKeyWrapper) and needs no token.
    echo "==> [$ENV] Root wrapping key (PKCS#11 token)"
    console sigil:root-key:init
fi

echo "==> [$ENV] Certificate authority and delivery seal"
provision sigil:ca:init --if-missing
provision sigil:seal:init --if-missing

# ADR-016: provisions (and after 3 years rotates) the ML-DSA archive TSA key.
# Outside test a failure must not keep the site down - signing refuses on its own.
echo "==> [$ENV] Archive timestamp authority"
if [ "$ENV" = "test" ]; then
    provision sigil:tsa:init
else
    provision sigil:tsa:init || echo "  !! archive TSA init failed - signing is refused until php bin/console sigil:tsa:init succeeds"
fi

# Every env, test included: the deletion tests archive real KEKs (ADR-015).
echo "==> [$ENV] Archive key (PKCS#11 token)"
provision sigil:archive:init

if [ "$ENV" != "test" ]; then
    # The active backend's bucket. A store still starting (MinIO) or a network
    # blip is not worth failing the boot for.
    echo "==> [$ENV] Object storage bucket"
    for i in 1 2 3 4 5; do
        console sigil:storage:init && break
        [ "$i" = 5 ] && echo "  (storage init failed - check the storage credentials, then run: php bin/console sigil:storage:init)" || sleep 2
    done
fi
