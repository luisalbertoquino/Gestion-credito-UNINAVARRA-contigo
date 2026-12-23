#!/usr/bin/env bash
#
# Despliegue de UNINAVARRA Contigo. Uso (como webmaster, SIN sudo):  ./deploy.sh
#
# Dueños esperados:
#   código, .git, vendor, node_modules, public/build -> webmaster
#   storage y bootstrap/cache                        -> www-data
#   .env                                             -> webmaster:www-data 640

set -Eeuo pipefail

APP_USER="webmaster"
WEB_USER="www-data"
BRANCH="main"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

paso()  { printf '\n==> %s\n' "$*"; }
error() { printf '\nERROR: %s\n' "$*" >&2; }
como_web() { sudo -u "$WEB_USER" "$@"; }
artisan()  { como_web php artisan "$@"; }

en_mantenimiento=0
al_fallar() {
    local codigo=$? linea=$1
    trap - ERR
    error "el despliegue falló en la línea ${linea} (código ${codigo})."
    if [ "$en_mantenimiento" -eq 1 ]; then
        echo "El sitio queda EN MANTENIMIENTO. Corrige el problema y repite ./deploy.sh" >&2
        echo "Para levantarlo sin repetir: sudo -u ${WEB_USER} php artisan up" >&2
    fi
    exit "$codigo"
}

verificaciones() {
    paso "Verificaciones previas"

    if [ "$(id -u)" -eq 0 ]; then
        error "no ejecutes este script como root ni con sudo."; exit 1
    fi
    if [ "$(id -un)" != "$APP_USER" ]; then
        error "ejecútalo como ${APP_USER}."; exit 1
    fi
    if ! php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'; then
        error "se necesita PHP 8.3 o superior (hay $(php -r 'echo PHP_VERSION;'))."; exit 1
    fi
    if [ ! -f .env ]; then
        error "no existe .env en ${APP_DIR}."; exit 1
    fi

    local ajenos
    ajenos="$(find . \
        \( -path ./storage -o -path ./bootstrap/cache -o -path ./public/storage -o -path ./.env \) -prune \
        -o ! -user "$APP_USER" -print)"
    if [ -n "$ajenos" ]; then
        error "hay archivos que no son de ${APP_USER}:"
        head -n 20 <<< "$ajenos" >&2
        exit 1
    fi

    local dir
    for dir in storage storage/logs storage/framework/{cache,sessions,views} bootstrap/cache; do
        if ! como_web test -w "$dir"; then
            error "${WEB_USER} no puede escribir en ${dir}."; exit 1
        fi
    done
}

main() {
    cd "$APP_DIR"
    verificaciones
    trap 'al_fallar $LINENO' ERR

    paso "Activar mantenimiento"
    # La página 503 se genera de antemano (--render): se sirve sin cargar vendor,
    # así que nadie ve errores mientras Composer reemplaza las dependencias.
    # Si ya está abajo no se repite: la primera vez, el código recién descargado
    # todavía no es compatible con el vendor anterior.
    if como_web test -f storage/framework/down; then
        echo "El sitio ya estaba en mantenimiento."
    else
        artisan down --render="errors::503" --retry=60
    fi
    en_mantenimiento=1

    paso "Descargar cambios"
    git pull --ff-only origin "$BRANCH"

    paso "Borrar cachés de la versión anterior"
    como_web bash -c 'rm -f bootstrap/cache/{config,events,packages,services}.php bootstrap/cache/routes-*.php'

    paso "Dependencias PHP"
    composer install --no-dev --prefer-dist --optimize-autoloader --no-scripts --no-interaction
    artisan package:discover

    paso "Frontend"
    npm ci
    npm run build

    paso "Migraciones"
    artisan migrate --force

    paso "Cachés"
    artisan optimize:clear
    artisan config:cache
    artisan route:cache
    artisan view:cache
    como_web chmod 640 bootstrap/cache/config.php

    paso "Desactivar mantenimiento"
    artisan up
    en_mantenimiento=0

    paso "Despliegue terminado: $(git log -1 --format='%h %s')"
}

main "$@"
exit
