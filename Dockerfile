FROM php:8.2-apache

# Install required PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
    libonig-dev \
    && docker-php-ext-install pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

# Ensure only the PHP-compatible Apache MPM is enabled
# Explicitly remove all enabled MPM configurations

RUN set -eux; \
    find /etc/apache2/mods-enabled -maxdepth 1 \
      \( -name 'mpm_*.load' -o -name 'mpm_*.conf' \) -delete; \
    a2enmod mpm_prefork rewrite headers; \
    echo "=== ENABLED MPM CONFIGURATION ==="; \
    ls -la /etc/apache2/mods-enabled/mpm_* || true; \
    echo "=== LOADED APACHE MODULES ==="; \
    apache2ctl -M; \
    echo "=== APACHE CONFIGURATION TEST ==="; \
    apache2ctl configtest


# Configure Apache and protect private uploads
RUN printf '%s\n' \
    '<Directory /var/www/html>' \
    '    Options FollowSymLinks' \
    '    AllowOverride All' \
    '    Require all granted' \
    '</Directory>' \
    '<Directory /var/www/html/uploads/private>' \
    '    Require all denied' \
    '</Directory>' \
    > /etc/apache2/conf-available/finditback.conf \
    && a2enconf finditback

WORKDIR /var/www/html

COPY . /var/www/html/

# Create upload directories
RUN mkdir -p \
    uploads/avatars \
    uploads/ids \
    uploads/private/id_documents \
    uploads/private/claim_evidence \
    && chown -R www-data:www-data uploads \
    && chmod -R 750 uploads

# Configure Railway port and volume permissions
CMD ["bash", "-lc", "set -eux; find /etc/apache2/mods-enabled -maxdepth 1 \\( -name 'mpm_*.load' -o -name 'mpm_*.conf' \\) -delete; a2enmod mpm_prefork; echo '=== STARTUP MPM MODULES ==='; apache2ctl -M; echo '=== STARTUP CONFIG TEST ==='; apache2ctl configtest; PORT=${PORT:-8080}; mkdir -p uploads/avatars uploads/ids uploads/private/id_documents uploads/private/claim_evidence; chown www-data:www-data uploads uploads/avatars uploads/ids uploads/private uploads/private/id_documents uploads/private/claim_evidence; chmod 750 uploads uploads/avatars uploads/ids uploads/private uploads/private/id_documents uploads/private/claim_evidence; sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -i \"s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/\" /etc/apache2/sites-available/000-default.conf; apache2-foreground"]

