ARG PHP_VERSION=8.5.12
FROM php:${PHP_VERSION}-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends sphinxsearch python3 util-linux procps \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install mysqli \
    && install -d -o www-data -g www-data -m 0700 /var/lib/sphinx/index /var/lib/sphinx/var/log /var/lib/sphinx/var/run
COPY config/sphinx/STOPWORDS /var/lib/sphinx/STOPWORDS
USER www-data
WORKDIR /var/www/public
CMD ["searchd", "--nodetach", "--config", "/etc/sphinx/opencats.conf"]
