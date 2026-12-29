FROM ghcr.io/thedevs-cz/php:8.5 AS assets

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader

# npm needs vendor/ first: the Symfony UX packages are `file:vendor/symfony/…` dependencies
COPY package.json package-lock.json webpack.config.js ./
RUN npm ci

COPY assets ./assets
RUN NODE_ENV=production npm run build


FROM ghcr.io/thedevs-cz/php:8.5 AS prod

ENV APP_ENV="prod" \
    APP_DEBUG=0 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0

RUN rm $PHP_INI_DIR/conf.d/*php-ext-xdebug.ini && ! php -m | grep -qi xdebug

COPY --link .docker/php.ini /usr/local/etc/php/conf.d/zz-ceskakruta.ini
COPY --link --chmod=755 .docker/on-startup.sh /docker-entrypoint.d/

COPY --from=assets /app/vendor ./vendor
COPY . .
COPY --from=assets /app/public/build ./public/build

# With the application code present: optimized autoloader and the scripts (cache warmup, bundle assets).
# var/ is made writable in the same layer that fills it: a chmod in a layer of its own would store the whole cache
# twice, and one at container start is slow (and not possible with cap_drop: ALL, see .docker/on-startup.sh).
RUN composer install --no-dev --no-interaction --classmap-authoritative \
    && mkdir -p public/upload var/log \
    && chmod -R 777 var

ARG APP_VERSION
ENV SENTRY_RELEASE="${APP_VERSION}"
