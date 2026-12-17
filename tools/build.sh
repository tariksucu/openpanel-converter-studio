#!/usr/bin/env bash
set -euo pipefail

# Packages a clean installable OpenPanel 2.0.35+ plugin archive at:
#   dist/openpanel-converter-studio-<version>.tar.gz
# Contains a single top-level `converter-studio/` plugin directory ready for
# `/etc/openpanel/openpanel/plugins/converter-studio/`.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

VERSION="$(awk -F': ' '/^Version:/{print $2; exit}' "${ROOT_DIR}/readme.txt" | tr -d '[:space:]')"
if [[ -z "${VERSION}" ]]; then
    echo "Error: could not read Version header from readme.txt" >&2
    exit 1
fi

# actions.json carries the CLI inlined, refuse to package a stale one
php "${ROOT_DIR}/tools/build-actions.php" --check

DIST_DIR="${ROOT_DIR}/dist"
OUT_FILE="${DIST_DIR}/openpanel-converter-studio-${VERSION}.tar.gz"
PKG_FOLDER="converter-studio"

STAGING_DIR="$(mktemp -d)"
cleanup() {
    rm -rf "${STAGING_DIR}"
}
trap cleanup EXIT

PKG_DIR="${STAGING_DIR}/${PKG_FOLDER}"
mkdir -p "${DIST_DIR}" \
    "${PKG_DIR}/scripts" \
    "${PKG_DIR}/templates" \
    "${PKG_DIR}/static"

cp "${ROOT_DIR}/readme.txt" "${PKG_DIR}/readme.txt"
cp "${ROOT_DIR}/actions.json" "${PKG_DIR}/actions.json"
cp "${ROOT_DIR}/LICENSE" "${PKG_DIR}/LICENSE"
cp "${ROOT_DIR}/README.md" "${PKG_DIR}/README.md"
cp "${ROOT_DIR}/scripts/converter_cli.php" "${PKG_DIR}/scripts/converter_cli.php"
cp "${ROOT_DIR}/templates/index.html" "${PKG_DIR}/templates/index.html"
cp "${ROOT_DIR}/templates/settings.html" "${PKG_DIR}/templates/settings.html"
cp "${ROOT_DIR}/static/icon.svg" "${PKG_DIR}/static/icon.svg"
cp "${ROOT_DIR}/static/app.js" "${PKG_DIR}/static/app.js"

chmod 755 \
    "${PKG_DIR}" \
    "${PKG_DIR}/scripts" \
    "${PKG_DIR}/templates" \
    "${PKG_DIR}/static" \
    "${PKG_DIR}/scripts/converter_cli.php"

chmod 644 \
    "${PKG_DIR}/readme.txt" \
    "${PKG_DIR}/actions.json" \
    "${PKG_DIR}/LICENSE" \
    "${PKG_DIR}/README.md" \
    "${PKG_DIR}/templates/"*.html \
    "${PKG_DIR}/static/"*

tar --numeric-owner --owner=0 --group=0 -czf "${OUT_FILE}" -C "${STAGING_DIR}" "${PKG_FOLDER}"

echo "Built ${OUT_FILE}"
