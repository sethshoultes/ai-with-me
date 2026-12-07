#!/usr/bin/env bash
# Makes the wordpress.org build: bin/build-wporg.sh <src> <out>
#
# Copies <src> to <out>, then removes the own update system, which wordpress.org's guidelines forbid
# (Plugin Check: plugin_updater_detected): the Update URI header, the line marked aiwm-self-update in
# ai-with-me.php and in uninstall.php, uninstall.php's update-floor prefix, src/Updates/, and the readme's
# "Update checks" paragraph. It fails unless each matched exactly once, or if the readme header's name or Stable tag is wrong.
set -euo pipefail

fail() { echo "build-wporg: $*" >&2; exit 1; }

[ "$#" -eq 2 ] || fail "usage: bin/build-wporg.sh <src> <out>"
SRC=${1%/}
OUT=${2%/}
[ -f "$SRC/ai-with-me.php" ] || fail "$SRC/ai-with-me.php not found"
[ ! -e "$OUT" ] || fail "$OUT already exists"

MAIN="$OUT/ai-with-me.php"
README="$OUT/readme.txt"
UNINSTALL="$OUT/uninstall.php"
cp -R "$SRC" "$OUT"

cut_once() { # <file> <description> <grep -E pattern>
	local n
	[ -f "$1" ] || fail "$1 not found"
	n=$(grep -cE -- "$3" "$1" || true)
	[ "$n" -eq 1 ] || fail "expected exactly one $2 in $(basename "$1"), found $n"
	grep -vE -- "$3" "$1" >"$1.tmp"
	mv "$1.tmp" "$1"
}

VERSION=$(sed -nE '/^[[:space:]]*\*[[:space:]]*Version:/{s/^[^:]*:[[:space:]]*([^[:space:]]+).*$/\1/p;q;}' "$SRC/ai-with-me.php")
[ -n "$VERSION" ] || fail "no Version header in ai-with-me.php"

cut_once "$MAIN" "Update URI header" '^[[:space:]]*\*[[:space:]]*Update URI:'
cut_once "$MAIN" "aiwm-self-update line" '// aiwm-self-update$'
cut_once "$README" "Update checks paragraph" '^\*\*Update checks\.\*\*'
awk 'NF || !blank { print } { blank = !NF }' "$README" >"$README.tmp" # The cut paragraph's blank lines would otherwise meet.
mv "$README.tmp" "$README"

# Uninstall stops clearing the update floors, which only the updater writes.
cut_once "$UNINSTALL" "aiwm-self-update line" '// aiwm-self-update$'
FLOOR="'aiwm_update_floor_', "
n=$( { grep -oF -- "$FLOOR" "$UNINSTALL" || true; } | wc -l | tr -d ' ')
[ "$n" -eq 1 ] || fail "expected exactly one ${FLOOR%, } prefix in uninstall.php, found $n"
sed "s/$FLOOR//" "$UNINSTALL" >"$UNINSTALL.tmp"
mv "$UNINSTALL.tmp" "$UNINSTALL"

[ -d "$OUT/src/Updates" ] || fail "src/Updates/ not found"
rm -rf "${OUT:?}/src/Updates"

if grep -qE 'Update URI|aiwm-self-update|src/Updates|Updates\\' "$MAIN"; then
	fail "ai-with-me.php still names the update system"
fi
# The readme names ai-with-me.com as an outside service (the phone app), so the check is on the update wording itself.
if grep -qiE 'update check|newest version|new version from' "$README"; then
	fail "readme.txt still describes an update check"
fi
if grep -q 'update_floor' "$UNINSTALL"; then
	fail "uninstall.php still names the update floor"
fi
# wordpress.org reads the plugin's name and its released version from the readme header.
[ "$(head -n1 "$README")" = "=== AI With Me ===" ] || fail "readme.txt does not start with === AI With Me ==="
TAG=$(sed -nE '/^Stable tag:/{s/^Stable tag:[[:space:]]*([^[:space:]]+).*$/\1/p;q;}' "$README")
[ "$TAG" = "$VERSION" ] || fail "readme.txt Stable tag '$TAG' is not the plugin's Version $VERSION"
echo "build-wporg: $OUT"
