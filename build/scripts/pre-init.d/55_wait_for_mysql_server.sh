#!/usr/bin/env sh
# Wait for the database server to accept connections.
#
# mariadb-admin ping logs in as the Drupal user and disconnects cleanly, which
# leaves the server log free of "Aborted connection ... unauthenticated"
# warnings. It exits 0 when the server answers, including with "Access denied"
# (the Drupal user is absent until 60_install_drupal.sh creates it).

db_ping() {
  mariadb-admin ping \
    --connect-timeout=1 \
    --host="$DRUPAL_DB_HOSTNAME" \
    --port="$DRUPAL_DB_PORT" \
    --user="$DRUPAL_DB_USER" \
    --password="$DRUPAL_DB_PASSWORD" 2>&1
}

until PING_OUTPUT=$(db_ping); do
  PING_ERROR=$(echo "$PING_OUTPUT" | grep '^error:')
  echo -e "\t Waiting for database server on $DRUPAL_DB_HOSTNAME:$DRUPAL_DB_PORT... $PING_ERROR"
  sleep 1
done
