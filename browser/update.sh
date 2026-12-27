#!/bin/sh
# Pose dans le Dockerfile la version stable de Chromium du jour et l'image de base du jour.
#
# À passer chaque semaine, puis : ./tests/check.py. Chromium corrige des failles à ce rythme, et celles
# d'hier sont publiques : une version ancienne est le premier risque de ce service.
#
# L'empreinte prouve que chaque construction reprend exactement l'archive reçue ici. Elle ne prouve pas que
# cette archive est honnête : l'éditeur ne publie pas d'empreinte à comparer, seule la connexion chiffrée à
# son site en répond.
set -eu
cd "$(dirname "$0")"

# Une réponse inattendue ne doit atteindre ni une adresse, ni la commande qui écrit le Dockerfile.
expect() {
    if [ "$(printf '%s' "$2" | wc -l)" -ne 0 ] || ! printf '%s\n' "$2" | grep -Eqx "$1"; then
        echo "Réponse inattendue, rien n'est changé." >&2
        exit 1
    fi
}

version=$(curl -fsS https://googlechromelabs.github.io/chrome-for-testing/LATEST_RELEASE_STABLE)
expect '[0-9.]+' "$version"
base=$(docker buildx imagetools inspect python:3.14-slim --format '{{.Manifest.Digest}}')
expect 'sha256:[0-9a-f]{64}' "$base"

archive=$(mktemp)
trap 'rm -f "$archive"' EXIT
curl -fsS -o "$archive" "https://storage.googleapis.com/chrome-for-testing-public/$version/linux64/chrome-headless-shell-linux64.zip"
sum=$(sha256sum "$archive" | cut -d ' ' -f 1)

sed -i -e "s/^ARG CHROMIUM_VERSION=.*/ARG CHROMIUM_VERSION=$version/" \
    -e "s/^ARG CHROMIUM_SHA256=.*/ARG CHROMIUM_SHA256=$sum/" \
    -e "s/^FROM python:3.14-slim@[^ ]*/FROM python:3.14-slim@$base/" Dockerfile
echo "Chromium $version, image de base $base"
