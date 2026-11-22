FROM composer@sha256:5190d9b445add2fa26090108273cb1ef1e1af98175201c737b85b3c4f90fbf7c

RUN apk add --no-cache --virtual .c4b-build-deps $PHPIZE_DEPS \
    && docker-php-ext-install -j2 pdo_mysql \
    && apk del .c4b-build-deps

WORKDIR /app
