#!/bin/bash
# Baut das Auslieferungspaket.
# Aufruf: ./build.sh   -> dist/webspace-backup.zip
set -euo pipefail
cd "$(dirname "$0")"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

mkdir -p "$WORK/webspace-backup"
cp -R README.md agent backup "$WORK/webspace-backup/"

mkdir -p dist
ZIEL="$PWD/dist/webspace-backup.zip"
rm -f "$ZIEL"
(cd "$WORK" && zip -rq "$ZIEL" webspace-backup -x "*/.DS_Store")

echo "Gebaut: dist/webspace-backup.zip ($(du -h "$ZIEL" | cut -f1))"
