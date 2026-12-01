FROM php:8.3-cli-alpine

RUN set -eux; \
    if ! php -m | grep -qi '^pdo_sqlite$'; then \
        if command -v apk >/dev/null 2>&1; then \
            apk add --no-cache sqlite-dev; \
        elif command -v apt-get >/dev/null 2>&1; then \
            apt-get update; \
            apt-get install -y --no-install-recommends libsqlite3-dev; \
            rm -rf /var/lib/apt/lists/*; \
        fi; \
        docker-php-ext-install pdo_sqlite; \
    fi

WORKDIR /app

COPY . /app

ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8081

CMD ["php", "-d", "display_errors=0", "-d", "log_errors=1", "-S", "0.0.0.0:8081", "-t", "public", "public/router.php"]
