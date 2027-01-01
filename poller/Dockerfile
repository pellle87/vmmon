FROM php:8.3-cli-alpine
RUN apk add --no-cache tzdata ca-certificates iputils \
 && adduser -D -u 10001 poller
WORKDIR /app
COPY poller.php /app/
USER poller
ENV TZ=UTC
HEALTHCHECK --interval=60s --timeout=10s --start-period=30s CMD php /app/poller.php --health
CMD ["php", "/app/poller.php"]
