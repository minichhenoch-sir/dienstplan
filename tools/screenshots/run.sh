#!/usr/bin/env bash
# Erzeugt die App-Store-Screenshots: frische Test-Nextcloud (SQLite, PHP-eigener Webserver),
# App aus diesem Repo einspielen, erfundene Testdaten anlegen, Bilder aufnehmen.
#
# Aufruf: tools/screenshots/run.sh [Zielordner]   (Standard: screenshots/)
# Braucht: php (mit sqlite, gd, zip, intl, mbstring, curl, xml), curl, python3 mit playwright.
# Umgebung: NC_VERSION (Standard latest-35), CHROME (Pfad zu Chrome, sonst Playwright-Chromium).
set -euo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
OUT="${1:-$REPO/screenshots}"
mkdir -p "$OUT" && OUT="$(cd "$OUT" && pwd)"   # absolut, weil unten in den Nextcloud-Ordner gewechselt wird
NC_VERSION="${NC_VERSION:-latest-35}"
WORK="$(mktemp -d)"
PORT=8089
PW='Test-Admin-2026'
trap 'kill $(cat "$WORK/server.pid" 2>/dev/null) 2>/dev/null || true; rm -rf "$WORK"' EXIT

echo "== Nextcloud $NC_VERSION laden"
if [ -n "${NC_TAR:-}" ]; then tar xjf "$NC_TAR" -C "$WORK"; else curl -sSfL "https://download.nextcloud.com/server/releases/$NC_VERSION.tar.bz2" | tar xj -C "$WORK"; fi
NC="$WORK/nextcloud"

echo "== App einspielen"
mkdir -p "$NC/apps/dienstplan"
tar -C "$REPO" --exclude=.git --exclude=.github --exclude=screenshots --exclude=tools -cf - . | tar -C "$NC/apps/dienstplan" -xf -

echo "== Nextcloud installieren"
cd "$NC"
php occ maintenance:install --database sqlite --admin-user admin --admin-pass "$PW" --data-dir "$WORK/data" >/dev/null
php occ config:system:set trusted_domains 1 --value="localhost:$PORT" >/dev/null
php occ config:system:set default_language --value=de >/dev/null
php occ config:system:set default_locale --value=de_DE >/dev/null
php occ config:system:set default_timezone --value=Europe/Berlin >/dev/null
php occ app:disable firstrunwizard >/dev/null 2>&1 || true
php occ app:enable dienstplan

php -S "localhost:$PORT" -t "$NC" >"$WORK/server.log" 2>&1 &
echo $! >"$WORK/server.pid"
for i in $(seq 1 30); do curl -sf "http://localhost:$PORT/status.php" >/dev/null && break; sleep 1; done

echo "== Testdaten anlegen"
python3 "$REPO/tools/screenshots/seed.py" "http://localhost:$PORT" admin "$PW"

echo "== Screenshots aufnehmen"
python3 "$REPO/tools/screenshots/shoot.py" "http://localhost:$PORT" "$PW" "$OUT" ${CHROME:+"$CHROME"}
