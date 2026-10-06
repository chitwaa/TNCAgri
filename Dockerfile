FROM php:8.2-apache

# pdo_mysql: the app talks to MySQL (db4free.net) exclusively via PDO.
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers

# Let .htaccess files (already in the repo) actually take effect.
RUN printf '<Directory /var/www/html>\n    AllowOverride All\n</Directory>\n' \
    > /etc/apache2/conf-available/allow-override.conf \
    && a2enconf allow-override

# Keep the same relative layout as local XAMPP (C:\xampp\htdocs\projects\ffms-backend / ffms-frontend)
# so the frontend's hardcoded API_BASE ("/projects/ffms-backend/api") needs no code changes.
COPY ffms-backend/  /var/www/html/projects/ffms-backend/
COPY ffms-frontend/ /var/www/html/projects/ffms-frontend/

# Root landing page: send "/" straight to the app instead of Apache's default page.
RUN printf '<?php header("Location: /projects/ffms-frontend/login.php"); exit;\n' \
    > /var/www/html/index.php \
    && rm -f /var/www/html/index.html

# Writable upload dirs (Render's free filesystem is ephemeral — this only survives until the next restart/deploy).
RUN mkdir -p /var/www/html/projects/ffms-backend/api/uploads/photos \
    && chown -R www-data:www-data /var/www/html/projects/ffms-backend/api/uploads

# Sprout (Gemini) and photo diagnosis can take 10-30 s, and a remote database adds latency to every query.
RUN printf 'max_execution_time=120\nmemory_limit=256M\npost_max_size=12M\nupload_max_filesize=10M\n' \
    > /usr/local/etc/php/conf.d/ffms.ini \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

# Render injects $PORT and expects the app to listen on it.
RUN sed -i 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:${PORT}>/' /etc/apache2/sites-available/000-default.conf

ENV PORT=80
EXPOSE 80
