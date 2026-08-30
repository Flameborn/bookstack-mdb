# Test-runner image able to talk to MySQL, PostgreSQL and SQLite.
# Used by dev/docker/multidb/docker-compose.yml to run the cross-database
# test suites locally in the same shape as CI.
FROM php:8.3-cli

RUN apt-get update && \
    apt-get install -y \
        git \
        zip \
        unzip \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libldap2-dev \
        libpng-dev \
        libpq-dev \
        libsqlite3-dev \
        libzip-dev \
        default-mysql-client \
        postgresql-client \
        sqlite3 \
        wait-for-it && \
    rm -rf /var/lib/apt/lists/*

RUN git config --system --add safe.directory /app

RUN docker-php-ext-configure ldap --with-libdir="lib/$(gcc -dumpmachine)" && \
    docker-php-ext-configure gd --with-freetype --with-jpeg && \
    docker-php-ext-install -j$(nproc) pdo_mysql pdo_pgsql pdo_sqlite gd ldap zip

RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" && \
    sed -i 's/memory_limit = 128M/memory_limit = 512M/g' "$PHP_INI_DIR/php.ini"

WORKDIR /app
