# Imagem SGAPref (Prefeitura de Pereira Barreto)
# Compila o código deste repositório e acrescenta o modo "standalone"
# (supervisord + cron + consumer do Messenger), como a imagem oficial
# novosga/novosga:*-standalone.
#
# Build (na raiz do repositório):
#   docker build -f docker/standalone/Dockerfile -t sgapref:latest --build-arg GIT_COMMIT=$(git rev-parse HEAD) .

FROM alpine/openssl AS cert

RUN mkdir /jwt \
    && openssl genrsa -out /jwt/private.pem 2048 \
    && openssl rsa -in /jwt/private.pem -pubout -out /jwt/public.pem


FROM mangati/frankenphp:1.13-php8.5-alpine AS runtime

ARG COMPOSER_AUTH
ARG GIT_COMMIT=dev

ENV COMPOSER_CACHE_DIR=/tmp/
ENV APP_ENV=prod
ENV APP_DEBUG=0
ENV MERCURE_PUBLIC_URL="/.well-known/mercure"
ENV MERCURE_URL="http://127.0.0.1:8080/.well-known/mercure"

COPY --chown=65534:65534 . /app
COPY --from=cert --chown=65534:65534 /jwt /app/config/jwt
COPY etc/Caddyfile /etc/frankenphp/Caddyfile
COPY etc/php.ini $PHP_INI_DIR/php.ini

USER 65534

RUN echo "APP_BUILD_NUMBER=$GIT_COMMIT" >> .env.local \
    && composer install --no-dev --optimize-autoloader \
    && composer dump-autoload --no-dev --classmap-authoritative \
    && composer dump-env prod

EXPOSE 8080


FROM runtime AS standalone

USER root

ENV LANGUAGE=pt_BR \
    NOVOSGA_NOPRIORITY_NAME="Normal" \
    NOVOSGA_NOPRIORITY_DESCRIPTION="Serviço normal" \
    NOVOSGA_PRIORITY_NAME="Prioridade" \
    NOVOSGA_PRIORITY_DESCRIPTION="Serviço prioritário" \
    NOVOSGA_PLACE_NAME="Guichê"

ENV SUPERCRONIC_URL=https://github.com/aptible/supercronic/releases/download/v0.2.33/supercronic-linux-amd64 \
    SUPERCRONIC_SHA1SUM=71b0d58cc53f6bd72cf2f293e09e294b79c666d8 \
    SUPERCRONIC=supercronic-linux-amd64

RUN apk add --no-cache supervisor curl \
    && curl -fsSLO "$SUPERCRONIC_URL" \
    && echo "${SUPERCRONIC_SHA1SUM}  ${SUPERCRONIC}" | sha1sum -c - \
    && chmod +x "$SUPERCRONIC" \
    && mv "$SUPERCRONIC" "/usr/local/bin/${SUPERCRONIC}" \
    && ln -s "/usr/local/bin/${SUPERCRONIC}" /usr/local/bin/supercronic

# Extensão LDAP (login pelo AD) e CA interna do AD (PMPB AD Control Center CA)
RUN install-php-extensions ldap
COPY docker/standalone/certs/pmpb-ad-ca.crt /usr/local/share/ca-certificates/pmpb-ad-ca.crt
RUN update-ca-certificates

COPY docker/standalone/start.sh docker/standalone/consumer.sh /usr/local/bin/
COPY docker/standalone/config/supervisord.conf /etc/supervisord.conf
COPY docker/standalone/config/crontab /etc/crontab
RUN chmod 755 /usr/local/bin/start.sh /usr/local/bin/consumer.sh

USER nobody

CMD ["start.sh"]
