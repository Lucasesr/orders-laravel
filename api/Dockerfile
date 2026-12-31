# Imagem única para api, worker e init. Dependências entram na imagem, sem bind mount do vendor.
FROM php:8.4-cli-bookworm
# pcntl: sinais (SIGTERM) no worker e no relay. redis (phpredis) fixado em 6.4.0; as ferramentas de build saem na mesma camada.
RUN apt-get update \
 && apt-get install -y --no-install-recommends unzip libzip-dev curl $PHPIZE_DEPS \
 && docker-php-ext-install pdo_mysql pcntl \
 && pecl install redis-6.4.0 \
 && docker-php-ext-enable redis \
 && apt-get purge -y --auto-remove $PHPIZE_DEPS \
 && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --prefer-dist --no-scripts --no-progress
COPY . .
RUN composer dump-autoload --optimize --no-interaction \
 && chmod -R a+rwX storage bootstrap/cache
RUN mkdir -p /shared && chmod 1777 /shared
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
# PHP_CLI_SERVER_WORKERS permite atender requisições em paralelo (testes de concorrência).
ENV PHP_CLI_SERVER_WORKERS=8
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
