#!/bin/bash
# Corre las pruebas en MySQL, como producción (las normales usan SQLite y no ven errores de tipo de columna).
# Usa 2 bases aparte (más grupos a la vez dejan a Docker sin memoria) y un usuario que solo puede tocar esas bases: nunca la base local `ventas`.
set -uo pipefail
cd "$(dirname "$0")/.."
GRUPOS=2
CLAVE=$(openssl rand -hex 16)
SALIDA=$(mktemp -d)
trap 'rm -rf "$SALIDA"' EXIT

SQL="CREATE USER IF NOT EXISTS 'pruebas'@'%'; ALTER USER 'pruebas'@'%' IDENTIFIED BY '$CLAVE';"
for i in $(seq $GRUPOS); do
  SQL="$SQL CREATE DATABASE IF NOT EXISTS ventas_pruebas_$i; GRANT ALL ON ventas_pruebas_$i.* TO 'pruebas'@'%';"
done
echo "$SQL" | docker exec -i ventas-mysql-1 sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot' || exit 1

for i in $(seq $GRUPOS); do
  CLASES=$(ls tests/Feature/*Test.php tests/Unit/*Test.php | xargs -n1 basename | sed 's/\.php$//' | awk -v i="$i" -v n="$GRUPOS" 'NR%n==i-1' | paste -sd'|' -)
  docker exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_PORT=3306 -e DB_DATABASE="ventas_pruebas_$i" -e DB_USERNAME=pruebas -e DB_PASSWORD="$CLAVE" \
    ventas-app php artisan test --compact --colors=never --filter="\\\\($CLASES)::" > "$SALIDA/$i.txt" 2>&1 &
  PIDS[$i]=$!
done
FALLO=0
for i in $(seq $GRUPOS); do wait "${PIDS[$i]}" || FALLO=1; done
for i in $(seq $GRUPOS); do grep -q FAILED "$SALIDA/$i.txt" && cat "$SALIDA/$i.txt"; grep "Tests:" "$SALIDA/$i.txt" || { cat "$SALIDA/$i.txt"; FALLO=1; }; done
exit $FALLO
