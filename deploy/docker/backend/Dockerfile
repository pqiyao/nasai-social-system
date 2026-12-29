FROM hyperf/hyperf:8.0-alpine-v3.16-swoole

ARG timezone=Asia/Shanghai

ENV TIMEZONE=${timezone} \
    APP_ENV=prod \
    SCAN_CACHEABLE=true

RUN set -ex \
    && php -v \
    && php -m \
    && php --ri swoole \
    && cd /etc/php* \
    && { \
        echo "upload_max_filesize=128M"; \
        echo "post_max_size=128M"; \
        echo "memory_limit=1G"; \
        echo "date.timezone=${TIMEZONE}"; \
    } | tee conf.d/99_overrides.ini \
    && ln -sf /usr/share/zoneinfo/${TIMEZONE} /etc/localtime \
    && echo "${TIMEZONE}" > /etc/timezone \
    && rm -rf /var/cache/apk/* /tmp/* /usr/share/man

WORKDIR /opt/www

COPY runtime/backend /opt/www

RUN set -ex \
	&& rm -rf runtime/container \
	&& mkdir -p runtime/logs public/uploads storage \
	&& chmod -R 777 runtime public/uploads storage || true

EXPOSE 9510

CMD ["php", "/opt/www/bin/hyperf.php", "start"]
