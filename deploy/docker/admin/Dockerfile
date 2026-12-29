FROM php:7.4-fpm-bullseye

ENV TZ=Asia/Shanghai
ARG APT_MIRROR=

RUN set -ex \
    && if [ -n "$APT_MIRROR" ]; then \
        sed -i \
          -e "s|http://deb.debian.org/debian|${APT_MIRROR}/debian|g" \
          -e "s|http://security.debian.org/debian-security|${APT_MIRROR}/debian-security|g" \
          -e "s|http://deb.debian.org/debian-security|${APT_MIRROR}/debian-security|g" \
          /etc/apt/sources.list; \
      fi \
    && apt-get update -o Acquire::Retries=5 \
    && apt-get install -y --no-install-recommends \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libonig-dev \
        libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli bcmath gd zip pcntl \
    && pecl install redis-5.3.7 \
    && docker-php-ext-enable redis \
    && { \
        echo "upload_max_filesize=128M"; \
        echo "post_max_size=128M"; \
        echo "memory_limit=512M"; \
        echo "max_execution_time=120"; \
        echo "date.timezone=${TZ}"; \
        echo "user_ini.filename="; \
        echo "open_basedir="; \
    } > /usr/local/etc/php/conf.d/99-ucooo.ini \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

WORKDIR /var/www/html
