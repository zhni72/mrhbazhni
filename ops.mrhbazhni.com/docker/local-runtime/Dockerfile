FROM composer@sha256:5190d9b445add2fa26090108273cb1ef1e1af98175201c737b85b3c4f90fbf7c

RUN apk add --no-cache icu-libs icu-data-full \
    && apk add --no-cache --virtual .ops-runtime-build-deps $PHPIZE_DEPS icu-dev \
    && docker-php-ext-install -j2 pdo_mysql intl \
    && apk del .ops-runtime-build-deps \
    && php -r 'exit(extension_loaded("pdo_mysql") && extension_loaded("intl") ? 0 : 1);'

WORKDIR /app
