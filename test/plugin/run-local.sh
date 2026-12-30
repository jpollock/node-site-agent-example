#!/usr/bin/env bash
# Contract tests for the companion plugin on a local WordPress site (never production).
# WP_PATH is the site's WordPress folder. WP_CMD is the WP-CLI command (default: wp); for a Local site, run this from
# Local's site shell, or point WP_CMD at a wrapper that sets the site's MySQL socket.
# Installs wordpress/site-organizer.php as a must-use plugin there, then runs tests.php from the repo root.
set -uo pipefail
cd "$(dirname "$0")/../.."
SITE="${WP_PATH:?Set WP_PATH to the WordPress folder of a local test site}"
wp() { "${WP_CMD:-wp}" --path="$SITE" "$@" 2>&1 | grep -v -i -e deprecated; }

mkdir -p "$SITE/wp-content/mu-plugins/site-organizer/profiles"
cp wordpress/site-organizer.php "$SITE/wp-content/mu-plugins/site-organizer.php"
cp profiles/*.json "$SITE/wp-content/mu-plugins/site-organizer/profiles/"
out="$(wp eval-file test/plugin/tests.php)"
echo "$out"
echo "$out" | grep -qE '^RESULT [1-9][0-9]*/' && echo "$out" | grep -q '^RESULT \([0-9]*\)/\1$' && ! echo "$out" | grep -q '^FAIL'
