#!/usr/bin/env bash
set -euo pipefail
umask 077
for archivo in scripts/*respaldo*.php api/respaldo/*.php respaldo/respaldo.php .github/respaldos/prueba.php; do
  php -l "$archivo"
done
node .github/respaldos/interfaz.cjs

# Clúster de prueba privado, enlazado únicamente a la interfaz de loopback.
export PRUEBA_VMM
PRUEBA_VMM=$(mktemp -d /tmp/vmm-XXXXXXXX)
export PGHOST=127.0.0.1 PGUSER=vmmtest PGSSLMODE=require
export PGPORT PGPASSWORD
PGPORT=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
PGPASSWORD=$(openssl rand -hex 24)
printf '%s\n' "$PGPASSWORD" > "$PRUEBA_VMM/password"
unset PGDATABASE PGHOSTADDR PGSERVICE PGOPTIONS VMM_STORAGE_KEY VMM_PG_DUMP
limpiar() {
  pg_ctl -D "$PRUEBA_VMM/data" -m immediate -w stop >/dev/null 2>&1 || true
  rm -rf -- "$PRUEBA_VMM"
}
trap limpiar EXIT
initdb --username=vmmtest --auth=scram-sha-256 --pwfile="$PRUEBA_VMM/password" -D "$PRUEBA_VMM/data" >/dev/null
openssl req -new -x509 -nodes -newkey rsa:2048 -days 1 -subj /CN=localhost \
  -out "$PRUEBA_VMM/data/server.crt" -keyout "$PRUEBA_VMM/data/server.key" 2>/dev/null
pg_ctl -D "$PRUEBA_VMM/data" -l "$PRUEBA_VMM/pg.log" -o "-c listen_addresses=127.0.0.1 -c ssl=on -c unix_socket_directories='' -p $PGPORT" -w start || { cat "$PRUEBA_VMM/pg.log"; exit 1; }
createdb origen
createdb destino
php .github/respaldos/prueba.php
psql -X -d destino -v ON_ERROR_STOP=1 -f "$PRUEBA_VMM/restaurar.sql" >/dev/null
test "$(psql -X -d destino -Atc 'SELECT nombre FROM public.usuario WHERE id_usuario=1')" = "Ejemplo"
echo 'OK. Restauración verificada en una segunda base temporal.'
