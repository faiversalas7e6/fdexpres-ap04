#!/bin/sh
#  Script de arranque de la imagen fdexpres-cms
# =====================================================================
set -e

WP_PATH=/var/www/html
export WP_CLI_CACHE_DIR=/tmp/wp-cli-cache

(
  intentos=0
  while [ "$intentos" -lt 360 ]; do            # 360 x 5 s = 30 minutos como máximo
    if wp --path="$WP_PATH" core is-installed >/dev/null 2>&1; then
      if wp --path="$WP_PATH" plugin activate fdexpres-sentiment >/dev/null 2>&1; then
        echo "[fdx] Plugin fdexpres-sentiment activado"
      else
        echo "[fdx] AVISO: no se ha podido activar el plugin (¿está en la imagen?)"
      fi
      exit 0
    fi
    intentos=$((intentos + 1))
    sleep 5
  done
  echo "[fdx] AVISO: WordPress no se ha instalado en 30 minutos; activa el plugin a mano con wp plugin activate"
) &

exec docker-entrypoint.sh "$@"
