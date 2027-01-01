# VM Monitor container image. One image, four roles chosen by the command: web (nginx + php-fpm), worker, recv (traps/syslog), zabbix.
# Debian trixie ships OpenSSL 3.5: post-quantum TLS (X25519MLKEM768) for outgoing connections and ML-DSA for signed updates
FROM php:8.3-fpm-trixie
RUN apt-get update && apt-get install -y --no-install-recommends \
      nginx tini libsnmp-dev libzip-dev snmp iputils-ping fping curl unzip openssl mariadb-client ca-certificates util-linux \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql snmp zip sockets pcntl opcache \
 && rm -rf /var/lib/apt/lists/* \
 && ln -sf /dev/stdout /var/log/nginx/access.log && ln -sf /dev/stderr /var/log/nginx/error.log
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-vmmon.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-vmmon.ini
COPY docker/entrypoint.sh /docker-entrypoint.sh
COPY docker/healthcheck.sh /healthcheck.sh
COPY vmmon/ /var/www/vmmon/
RUN chmod +x /docker-entrypoint.sh /healthcheck.sh && chown -R www-data:www-data /var/www/vmmon && mkdir -p /data && chown www-data:www-data /data
ENV VMMON_CONTAINER=1 TZ=UTC
WORKDIR /var/www/vmmon
VOLUME /data
EXPOSE 80 162/udp 514/udp 514/tcp 2055/udp 6343/udp 10051
HEALTHCHECK --interval=30s --timeout=10s --start-period=120s --retries=3 CMD ["/healthcheck.sh"]
ENTRYPOINT ["/usr/bin/tini","--","/docker-entrypoint.sh"]
CMD ["web"]
