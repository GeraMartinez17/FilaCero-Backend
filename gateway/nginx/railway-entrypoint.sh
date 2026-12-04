#!/bin/sh
set -eu

: "${PORT:?Railway must provide PORT}"
: "${USUARIOS_HOST:?Set USUARIOS_HOST to the Usuarios Railway hostname and port}"
: "${TURNOS_HOST:?Set TURNOS_HOST to the Turnos Railway hostname and port}"
: "${NOTIFICACIONES_HOST:?Set NOTIFICACIONES_HOST to the Notificaciones Railway hostname and port}"

envsubst '${PORT} ${USUARIOS_HOST} ${TURNOS_HOST} ${NOTIFICACIONES_HOST}' \
    < /etc/nginx/railway.conf.template \
    > /etc/nginx/conf.d/default.conf

exec "$@"
