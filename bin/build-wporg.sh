#!/usr/bin/env bash
# Makes the wordpress.org build: bin/build-wporg.sh <src> <out>
#
# Copies <src> to <out>, then removes the own update system, which wordpress.org's guidelines forbid
# (Plugin Check: plugin_updater_detected): the Update URI header, the line marked aiwm-self-update in
# ai-with-me.php, and src/Updates/. It fails unless each matched exactly once.
set -euo pipefail

fail() { echo "build-wporg: $*" >&2; exit 1; }

[ "$#" -eq 2 ] || fail "usage: bin/build-wporg.sh <src> <out>"
SRC=${1%/}
OUT=${2%/}
[ -f "$SRC/ai-with-me.php" ] || fail "$SRC/ai-with-me.php not found"
[ ! -e "$OUT" ] || fail "$OUT already exists"

MAIN="$OUT/ai-with-me.php"
cp -R "$SRC" "$OUT"

cut_once() { # <description> <grep -E pattern>
	local n
	n=$(grep -cE -- "$2" "$MAIN" || true)
	[ "$n" -eq 1 ] || fail "expected exactly one $1 in ai-with-me.php, found $n"
	grep -vE -- "$2" "$MAIN" >"$MAIN.tmp"
	mv "$MAIN.tmp" "$MAIN"
}

cut_once "Update URI header" '^[[:space:]]*\*[[:space:]]*Update URI:'
cut_once "aiwm-self-update line" '// aiwm-self-update$'

[ -d "$OUT/src/Updates" ] || fail "src/Updates/ not found"
rm -rf "${OUT:?}/src/Updates"

if grep -qE 'Update URI|aiwm-self-update|src/Updates|Updates\\' "$MAIN"; then
	fail "ai-with-me.php still names the update system"
fi
echo "build-wporg: $OUT"
