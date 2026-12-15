#!/bin/sh
echo "Starting pre-flight check..."

echo -n "Database url: "
if [ -z "$DATABASE_URL" ]; then
    echo "\nDefina a variável DATABASE_URL (ex.: mysql://user:pass@db:3306/novosga?charset=utf8mb4&serverVersion=8.4.0)"
    exit 1
fi
echo "Ok"

bin/console cache:clear --no-debug --no-warmup
bin/console cache:warmup

# Espera o banco aceitar conexões
until bin/console -q dbal:run-sql "select version()" > /dev/null 2>&1; do
    echo "Waiting for database...";
    sleep 5;
done

echo "Database is up, configuring schema"

set -xe

# Instala/atualiza o schema do banco
bin/console novosga:install

echo "Setup done! Starting application"
exec /usr/bin/supervisord -c /etc/supervisord.conf
