# =====================================================================
#  Imagen propia FD Expres · AP04
# =====================================================================

FROM wordpress:cli AS wpcli

# ---------------------------------------------------------------------
# Imagen final. 
FROM wordpress:php8.3-apache

LABEL org.opencontainers.image.title="fdexpres-cms" \
      org.opencontainers.image.description="WordPress de FD Expres con el plugin de análisis de sentimiento" \
      org.opencontainers.image.version="1.0.0" \
      org.opencontainers.image.authors="Faiver, Daniel y Elian (ASIXc2C)"

COPY --chown=www-data:www-data plugin/fdexpres-sentiment /usr/src/wordpress/wp-content/plugins/fdexpres-sentiment

# Copiamos WP-CLI desde la etapa auxiliar y nuestro script de arranque.
COPY --from=wpcli /usr/local/bin/wp /usr/local/bin/wp
COPY fdx-entrypoint.sh /usr/local/bin/fdx-entrypoint.sh

RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
 && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf \
 && grep -q '^Listen 8080$' /etc/apache2/ports.conf \
 && grep -q '<VirtualHost \*:8080>' /etc/apache2/sites-available/000-default.conf \
 && sed -i 's/\r$//' /usr/local/bin/fdx-entrypoint.sh \
 && chmod 755 /usr/local/bin/fdx-entrypoint.sh /usr/local/bin/wp \
 && find /usr/src/wordpress/wp-content/plugins/fdexpres-sentiment -type d -exec chmod 755 {} + \
 && find /usr/src/wordpress/wp-content/plugins/fdexpres-sentiment -type f -exec chmod 644 {} +

USER www-data

EXPOSE 8080

ENTRYPOINT ["fdx-entrypoint.sh"]
CMD ["apache2-foreground"]
