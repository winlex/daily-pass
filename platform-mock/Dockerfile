FROM php:8.3-cli

RUN set -eux; \
    if ! php -m | grep -qi '^pdo_sqlite$'; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libsqlite3-dev; \
        docker-php-ext-install pdo_sqlite; \
        rm -rf /var/lib/apt/lists/*; \
    fi

WORKDIR /app

COPY . /app

ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8081

CMD ["php", "-d", "display_errors=0", "-d", "log_errors=1", "-S", "0.0.0.0:8081", "-t", "public", "public/router.php"]
