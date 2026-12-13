#!/usr/bin/env bash
# AeroDrop — lancement (Linux / macOS).
set -e
cd "$(dirname "$0")/aerodrop"
PHP="${PHP:-php}"
[ -x php/php ] && PHP=php/php
command -v "$PHP" >/dev/null || { echo "PHP est introuvable : installez-le (ex. sudo apt install php-cli)."; exit 1; }
export AERODROP_PORT="${AERODROP_PORT:-47800}"
mkdir -p data
"$PHP" bin/discovery.php &
DISC=$!
trap 'kill $DISC 2>/dev/null' EXIT INT TERM
echo
echo "  AeroDrop est lancé. Laissez ce terminal ouvert (Ctrl+C pour arrêter)."
echo "  Interface : http://localhost:$AERODROP_PORT"
echo
if [ -z "$AERODROP_NO_BROWSER" ]; then
    ( sleep 1; xdg-open "http://localhost:$AERODROP_PORT" >/dev/null 2>&1 || open "http://localhost:$AERODROP_PORT" >/dev/null 2>&1 || true ) &
fi
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}" "$PHP" -d post_max_size=64M -d memory_limit=512M \
    -d max_execution_time=0 -d display_errors=0 -S "0.0.0.0:$AERODROP_PORT" -t public public/index.php 2> data/server.log
