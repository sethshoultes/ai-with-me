#!/usr/bin/env bash
# zip-smoke.sh <zip>... : boot the exact built zips on a throwaway WordPress before anything is signed (docs/releasing.md).
#
# Each zip is unzipped as it ships, with no vendor/ from a dev checkout and no Composer autoloader, into a fresh wp-env
# with the MCP Adapter. Every zip's plugin must activate, and the front page and wp-admin's Plugins screen (signed in)
# must answer 200 with no "PHP Fatal" in the debug log. Pass core's zip and the add-on's together for an add-on.
# Memory 0.2.2 shipped a class its main file never required and fataled every request; this is the check that catches it.
#
# Needs Docker and wp-env (WP_ENV, or wp-env on PATH). Ports from ZIP_SMOKE_PORT (default 48930, tests one above).
# Exit 0 passed, 1 failed, 2 bad usage. The environment is destroyed either way.
set -euo pipefail

[ "$#" -ge 1 ] || { echo "usage: zip-smoke.sh <plugin-zip>..." >&2; exit 2; }
WP_ENV="${WP_ENV:-$(command -v wp-env || true)}"
[ -n "$WP_ENV" ] && [ -x "$WP_ENV" ] || { echo "zip-smoke: wp-env not found; set WP_ENV" >&2; exit 2; }
PORT="${ZIP_SMOKE_PORT:-48930}"
ADMIN_USER=admin       # wp-env's own local admin, on localhost only
ADMIN_PASS=password

dir="$(mktemp -d "${TMPDIR:-/tmp}/zip-smoke.XXXXXX")"
cleanup() {
  ( cd "$dir" && printf 'y\n' | "$WP_ENV" destroy >/dev/null 2>&1 ) || true
  rm -rf "${dir:?}"
}
trap cleanup EXIT

slugs=()
plugins='"https://downloads.wordpress.org/plugin/mcp-adapter.0.7.2.zip"'
for zip in "$@"; do
  [ -s "$zip" ] || { echo "zip-smoke: no zip at $zip" >&2; exit 2; }
  mkdir -p "$dir/unzipped"
  top="$(unzip -Z1 "$zip" | head -1 | cut -d/ -f1)"
  [ -n "$top" ] || { echo "zip-smoke: $zip is empty" >&2; exit 2; }
  unzip -q -o "$zip" -d "$dir/unzipped"
  [ ! -d "$dir/unzipped/$top/vendor" ] || echo "zip-smoke: note: $top ships a vendor/ of its own"
  slugs+=("$top")
  plugins="$plugins, \"./unzipped/$top\""
  echo "zip-smoke: $top from $(basename "$zip") ($(shasum -a 256 "$zip" | cut -c1-16))"
done

cat > "$dir/.wp-env.json" <<JSON
{
	"port": $PORT,
	"testsPort": $((PORT + 1)),
	"plugins": [ $plugins ],
	"config": { "WP_DEBUG": true, "WP_DEBUG_LOG": true, "WP_DEBUG_DISPLAY": false }
}
JSON

cd "$dir"
"$WP_ENV" start >"$dir/start.log" 2>&1 || { echo "zip-smoke: wp-env start failed"; tail -20 "$dir/start.log"; exit 1; }

fail=0
active="$("$WP_ENV" run cli wp plugin list --status=active --field=name 2>/dev/null || true)"
for s in "${slugs[@]}"; do
  if grep -qx "$s" <<<"$active"; then echo "active: $s"; else echo "NOT ACTIVE: $s"; fail=1; fi
done

base="http://localhost:$PORT"
front="$(curl -s -o /dev/null -w '%{http_code}' "$base/")"
jar="$dir/cookies"
curl -s -o /dev/null -c "$jar" "$base/wp-login.php"
curl -s -o /dev/null -b "$jar" -c "$jar" --data-urlencode "log=$ADMIN_USER" --data-urlencode "pwd=$ADMIN_PASS" \
  --data-urlencode "wp-submit=Log In" --data-urlencode "testcookie=1" "$base/wp-login.php"
admin="$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" "$base/wp-admin/plugins.php")"
echo "front page: $front"
echo "wp-admin/plugins.php (signed in): $admin"
[ "$front" = 200 ] || fail=1
[ "$admin" = 200 ] || fail=1

log="$("$WP_ENV" run cli cat wp-content/debug.log 2>/dev/null || true)"
fatals="$(grep -c 'PHP Fatal' <<<"$log" || true)"
echo "PHP Fatal lines in debug.log: $fatals"
if [ "$fatals" != 0 ]; then grep 'PHP Fatal' <<<"$log" | head -3; fail=1; fi

if [ "$fail" = 0 ]; then echo "zip-smoke: PASSED"; else echo "zip-smoke: FAILED"; fi
exit "$fail"
