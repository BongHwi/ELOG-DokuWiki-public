FROM php:8.2-apache

# Install GD extension (purging build-only -dev packages) and configure Apache + PHP
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpng-dev libjpeg-dev libfreetype6-dev \
        unzip wget curl; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" gd; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark unzip wget curl; \
    ldd "$(php -r 'echo ini_get("extension_dir");')"/*.so \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    # Apache rewrite for pretty URLs
    a2enmod rewrite; \
    sed -ri '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride[[:space:]]+None/AllowOverride All/' /etc/apache2/apache2.conf; \
    # Bind mounts replace DokuWiki's bundled .htaccess files. Enforce the same
    # privacy rule in Apache so it also applies to new or restored data volumes.
    printf '<Directory "/var/www/html/data">\n    AllowOverride None\n    Require all denied\n</Directory>\n<Directory "/var/www/html/conf">\n    AllowOverride None\n    Require all denied\n</Directory>\n' \
        > /etc/apache2/conf-available/elog-private.conf; \
    a2enconf elog-private; \
    # PHP configuration (50MB upload limit, suppress display errors in production)
    printf 'upload_max_filesize = 50M\npost_max_size = 55M\nmemory_limit = 256M\ndisplay_errors = Off\n' \
        > /usr/local/etc/php/conf.d/uploads.ini

# Install DokuWiki (pinned version: 2024-02-06b "Kaos"), plugins, Composer deps, and base config
WORKDIR /var/www/html
ENV DOKUWIKI_VERSION=2024-02-06b
RUN --mount=type=bind,source=plugins.conf,target=/tmp/plugins.conf \
    --mount=type=bind,source=install-plugins.sh,target=/tmp/install-plugins.sh \
    --mount=from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    set -eux; \
    wget -qO dokuwiki.tgz "https://download.dokuwiki.org/src/dokuwiki/dokuwiki-$DOKUWIKI_VERSION.tgz"; \
    tar xzf dokuwiki.tgz --strip-components=1; \
    cp .htaccess.dist .htaccess; \
    printf '\n<IfModule mod_rewrite.c>\nRewriteEngine on\nRewriteRule ^_media/(.*) lib/exe/fetch.php?media=$1 [QSA,L]\nRewriteRule ^_detail/(.*) lib/exe/detail.php?media=$1 [QSA,L]\nRewriteRule ^_export/([^/]+)/(.*) doku.php?do=export_$1&id=$2 [QSA,L]\nRewriteRule ^$ doku.php [L]\nRewriteCond %%{REQUEST_FILENAME} !-f\nRewriteCond %%{REQUEST_FILENAME} !-d\nRewriteRule (.*) doku.php?id=$1 [QSA,L]\nRewriteRule ^index.php$ doku.php\n</IfModule>\n' >> .htaccess; \
    rm -f install.php dokuwiki.tgz; \
    bash /tmp/install-plugins.sh; \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer --working-dir=/var/www/html/lib/plugins/commonmark install --no-dev --optimize-autoloader; \
    rm -rf /tmp/composer-cache; \
    # Apply ELOG configuration overlay on top of DokuWiki defaults
    { \
        echo '<?php'; \
        echo '// ELOG overlay configuration'; \
        echo "\$conf['title'] = 'E-Log';"; \
        echo "\$conf['template'] = 'elog';"; \
        echo "\$conf['useacl'] = 1;"; \
        echo "\$conf['superuser'] = '@admin';"; \
        echo "\$conf['autopasswd'] = 0;"; \
        echo "\$conf['defaultgroup'] = 'pending';"; \
        echo "\$conf['userewrite'] = '1';"; \
        echo "\$conf['useslash'] = 1;"; \
        echo "\$conf['uploadsize'] = '52428800';"; \
        echo "\$conf['savedir'] = '/var/www/html/data';"; \
        echo "\$conf['openregister'] = '1';"; \
        echo "\$conf['fulltext_minlen'] = '2';"; \
    } > /var/www/html/conf/local.php; \
    # Default ACL: @ALL can read, @admin has full access
    printf '*\t\t@ALL\t\t1\n*\t\t@admin\t\t255\n' > /var/www/html/conf/acl.auth.php; \
    touch /var/www/html/conf/users.auth.php; \
    chown -R www-data:www-data /var/www/html

# Install versioned frontend assets outside the bind-mounted template.
RUN --mount=type=bind,source=install-frontend-assets.sh,target=/tmp/install-frontend-assets.sh \
    set -eux; \
    bash /tmp/install-frontend-assets.sh /var/www/html; \
    chown -R www-data:www-data /var/www/html/lib/elog-assets

# Copy custom stylesheet, upload types, plugins, template, and sample content
COPY --chown=www-data:www-data conf/userstyle.css /var/www/html/conf/userstyle.css
COPY --chown=www-data:www-data conf/mime.local.conf.dist /var/www/html/conf/mime.local.conf
COPY --chown=www-data:www-data conf/elogtranslate.php.dist /var/www/html/conf/elogtranslate.php.dist
COPY --chown=www-data:www-data lib/plugins/elogguard /var/www/html/lib/plugins/elogguard
COPY --chown=www-data:www-data lib/plugins/elogtranslate /var/www/html/lib/plugins/elogtranslate
COPY --chown=www-data:www-data lib/tpl/elog /var/www/html/lib/tpl/elog
COPY --chown=www-data:www-data data/pages /docker-defaults/pages
COPY --chown=www-data:www-data data/media /docker-defaults/media
COPY --chown=www-data:www-data data/pages /var/www/html/data/pages
COPY --chown=www-data:www-data data/media /var/www/html/data/media

# Entrypoint ensures data directories exist on mounted volume
COPY --chmod=755 entrypoint.sh /usr/local/bin/entrypoint.sh

EXPOSE 80
ENTRYPOINT ["entrypoint.sh"]
