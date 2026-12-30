#!/usr/bin/env bash
# Contract tests for the generic app bridge on a local WordPress site (never production).
# WP_PATH is the site's WordPress folder. WP_CMD is the WP-CLI command (default: wp); for a Local site, run this from
# Local's site shell, or point WP_CMD at a wrapper that sets the site's MySQL socket.
# Installs bridge/wpe-app-bridge.php as a must-use plugin there if it exists, then runs each scenario in two phases
# (prepare, check). The fake app intercepts HTTP inside WordPress; nothing leaves the machine. Options are removed after.
set -uo pipefail
cd "$(dirname "$0")/../.."
SITE="${WP_PATH:?Set WP_PATH to the WordPress folder of a local test site}"
wp() { "${WP_CMD:-wp}" --path="$SITE" "$@" 2>&1 | grep -v -i -e deprecated; }

if [ -f bridge/wpe-app-bridge.php ]; then
  cp bridge/wpe-app-bridge.php "$SITE/wp-content/mu-plugins/wpe-app-bridge.php"
fi

all=""
for scenario in main collision; do
  for phase in prepare check; do
    out="$(wp eval-file test/bridge/tests.php "$phase" "$scenario")"
    echo "$out" | grep -v '^RESULT'
    all="$all"$'\n'"$out"
  done
done
pass=$(echo "$all" | grep -c '^PASS')
fail=$(echo "$all" | grep -c '^FAIL')
echo "RESULT $pass/$((pass + fail))"
[ "$pass" -gt 0 ] && [ "$fail" -eq 0 ]
