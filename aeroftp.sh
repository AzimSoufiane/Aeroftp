#!/usr/bin/env bash
# AeroFTP — lancement (Linux / macOS).
set -e
cd "$(dirname "$0")/aeroftp"
PHP="${PHP:-php}"
[ -x php/php ] && PHP=php/php
command -v "$PHP" >/dev/null || { echo "PHP est introuvable : installez-le (ex. sudo apt install php-cli)."; exit 1; }
export AEROFTP_PORT="${AEROFTP_PORT:-47800}"
mkdir -p data
"$PHP" bin/discovery.php &
DISC=$!
"$PHP" bin/ftp-worker.php & # client FTP / FTPS / SFTP ; affiche ce qui manque et s'arrête si PHP n'a pas les extensions
FTP=$!
trap 'kill $DISC $FTP 2>/dev/null' EXIT INT TERM
echo
echo "  AeroFTP est lancé. Laissez ce terminal ouvert (Ctrl+C pour arrêter)."
echo "  Interface : http://localhost:$AEROFTP_PORT"
echo
if [ -z "$AEROFTP_NO_BROWSER" ]; then
    ( sleep 1; xdg-open "http://localhost:$AEROFTP_PORT" >/dev/null 2>&1 || open "http://localhost:$AEROFTP_PORT" >/dev/null 2>&1 || true ) &
fi
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}" "$PHP" -d post_max_size=64M -d enable_post_data_reading=0 -d memory_limit=512M \
    -d max_execution_time=0 -d display_errors=0 -S "0.0.0.0:$AEROFTP_PORT" -t public public/index.php 2> data/server.log
