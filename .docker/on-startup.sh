#!/usr/bin/env bash

set -e

ENVIRONMENT="${APP_ENV:-dev}"

if [[ "$ENVIRONMENT" == "dev" ]]
then
    echo "== Clearing cache and installing composer =="
    # Delete temp, it might be incompatible with current changes
    rm -rf var/cache/*
    mkdir -p var/log

    # Always have up to date dependencies
    composer install --no-interaction
fi

wait-for-it ${DATABASE_HOST:-mariadb}:${DATABASE_PORT:-3306} --timeout=15

# Only in dev, where var/ is a bind mount. In the image var/ gets its permissions at build time (Dockerfile):
# production runs with cap_drop: ALL and a recursive chmod would copy the whole cache into the container's layer.
if [[ "$ENVIRONMENT" == "dev" ]]; then
    echo "== Setting 777 permission to var/ =="
    mkdir -p var/cache
    chmod -R 777 var
fi
