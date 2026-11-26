#!/bin/sh
#  Script de arranque de la imagen fdexpres-cms
#  Por qué no se activa al construir la imagen: "activado" se guarda en
#  la base de datos, y al construir no hay base de datos ni WordPress
#  instalado. Por eso lo hacemos al arrancar el contenedor.
# =====================================================================
set -e

WP_PATH=/var/www/html
# Caché de WP-CLI en /tmp: www-data no puede escribir en su carpeta home.
export WP_CLI_CACHE_DIR=/tmp/wp-cli-cache

# Bloque en segundo plano (el & del final): espera a que se complete la
# instalación de WordPress (el asistente web) y entonces activa el plugin.
# Así no bloquea el arranque de Apache.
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

# Lanzamos el arranque OFICIAL de la imagen de WordPress con el comando
# recibido (apache2-foreground). "exec" hace que Apache sustituya a este
# script y reciba directamente las señales de parada.
exec docker-entrypoint.sh "$@"
