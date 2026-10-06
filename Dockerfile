FROM php:8.2-apache-bookworm

# The demo database (MariaDB, the same engine the app was built on) runs inside this container, so hosting needs
# no outside database account. pdo_mysql is how PHP talks to it (or to any external MySQL when DB_HOST is set).
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends mariadb-server mariadb-client \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers

# Let .htaccess files (already in the repo) actually take effect.
RUN printf '<Directory /var/www/html>\n    AllowOverride All\n</Directory>\n' \
    > /etc/apache2/conf-available/allow-override.conf \
    && a2enconf allow-override

# Keep the same relative layout as local XAMPP (C:\xampp\htdocs\projects\ffms-backend / ffms-frontend)
# so the frontend's hardcoded API_BASE ("/projects/ffms-backend/api") needs no code changes.
COPY ffms-backend/  /var/www/html/projects/ffms-backend/
COPY ffms-frontend/ /var/www/html/projects/ffms-frontend/

# The SQL seeds are only for the start-up script: move them out of the web root.
RUN mkdir -p /opt/ffms \
    && cp /var/www/html/projects/ffms-backend/database/deploy_all.sql \
          /var/www/html/projects/ffms-backend/database/demo_seed.sql /opt/ffms/ \
    && rm -f /var/www/html/projects/ffms-backend/database/*.sql

COPY docker/bringup.php /opt/ffms/bringup.php
# QA self-test (inactive unless a docker/SELFTEST marker file is committed; the glob may match nothing)
COPY docker/selftest.php docker/selftest_gets.json docker/selftest_flows.json docker/SELFTEST* /opt/ffms/
COPY docker/entrypoint.sh /usr/local/bin/ffms-entrypoint.sh
RUN chmod +x /usr/local/bin/ffms-entrypoint.sh

# Root landing page: send "/" straight to the app instead of Apache's default page.
RUN printf '<?php header("Location: /projects/ffms-frontend/login.php"); exit;\n' \
    > /var/www/html/index.php \
    && rm -f /var/www/html/index.html

# Writable upload dirs (Render's free filesystem is ephemeral: this only lasts until the next restart/deploy).
RUN mkdir -p /var/www/html/projects/ffms-backend/api/uploads/photos \
    && chown -R www-data:www-data /var/www/html/projects/ffms-backend/api/uploads
# The API folder must be writable by Apache so the sign-in secret fallback (api/.jwt_secret) can be saved.
RUN chown www-data:www-data /var/www/html/projects/ffms-backend/api

# Sprout (Gemini) and photo diagnosis can take 10-30 s.
RUN printf 'max_execution_time=120\nmemory_limit=256M\npost_max_size=12M\nupload_max_filesize=10M\n' \
    > /usr/local/etc/php/conf.d/ffms.ini \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

# 512 MB has to hold Apache, PHP and MariaDB together: cap the number of PHP workers.
RUN printf '<IfModule mpm_prefork_module>\n    StartServers 2\n    MinSpareServers 1\n    MaxSpareServers 3\n    MaxRequestWorkers 8\n    MaxConnectionsPerChild 500\n</IfModule>\n' \
    > /etc/apache2/conf-available/ffms-mpm.conf \
    && a2enconf ffms-mpm

# Render injects $PORT and expects the app to listen on it.
RUN sed -i 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:${PORT}>/' /etc/apache2/sites-available/000-default.conf

ENV PORT=80
EXPOSE 80
ENTRYPOINT ["/usr/local/bin/ffms-entrypoint.sh"]
CMD ["apache2-foreground"]
