#!/usr/bin/env bash

set -e

ENVIRONMENT="${APP_ENV:-dev}"

# Links and forms are signed with it, the value in .env is public
if [[ "$ENVIRONMENT" == "prod" && ( -z "$APP_SECRET" || "$APP_SECRET" == "dummy" ) ]]; then
    echo "APP_SECRET is not set" >&2
    exit 1
fi

if [[ "$ENVIRONMENT" == "dev" ]]
then
    echo "== Clearing cache and installing composer =="
    # Delete temp, it might be incompatible with current changes
    rm -rf var/cache/*
    mkdir -p var/log

    # Always have up to date dependencies
    composer install --no-interaction
fi

wait-for-it ${DATABASE_HOST:-postgres}:${DATABASE_PORT:-5432} --timeout=30

if [[ "$SKIP_DATABASE_MIGRATIONS" != "true" ]]; then
    bin/console doctrine:migrations:migrate -v --allow-no-migration --all-or-nothing --no-interaction
else
    echo "== Skipping database migrations =="
fi

# Only in dev, where var/ is a bind mount. In the image var/ gets its permissions at build time (Dockerfile):
# production runs with cap_drop: ALL and a recursive chmod would copy the whole cache into the container's layer.
if [[ "$ENVIRONMENT" == "dev" ]]; then
    echo "== Setting 777 permission to var/ =="
    mkdir -p var/cache
    chmod -R 777 var
fi
