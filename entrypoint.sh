#!/bin/bash
set -e

DATA_DIR="/var/www/html/data"

# Ensure required data subdirectories exist (host bind-mount may be empty)
for dir in attic cache index locks media media_attic media_meta meta pages tmp log; do
  mkdir -p "${DATA_DIR}/${dir}"
done

# Copy default pages if pages dir is empty (first run)
if [ -d "/docker-defaults/pages" ] && [ -z "$(find "${DATA_DIR}/pages" -name '*.txt' -print -quit)" ] && \
   [ -z "$(find "${DATA_DIR}/media" -type f ! -name .gitkeep -print -quit)" ]; then
  cp -rn /docker-defaults/pages/. "${DATA_DIR}/pages/"
  cp -rn /docker-defaults/media/. "${DATA_DIR}/media/"
fi

# Fix ownership for www-data
chown -R www-data:www-data "$DATA_DIR"

exec apache2-foreground
