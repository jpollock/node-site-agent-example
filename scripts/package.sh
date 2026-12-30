#!/usr/bin/env bash
# Zip the app for a WP Engine Headless deploy: one top-level folder named after the app. APP_NAME sets the name.
set -euo pipefail
cd "$(dirname "$0")/.."
APP="${APP_NAME:-site-organizer}"
rm -rf dist && mkdir -p "dist/$APP"
cp -R package.json .wpengine.yaml server.mjs lib "dist/$APP/"
(cd dist && zip -qr "$APP.zip" "$APP")
echo "dist/$APP.zip"
