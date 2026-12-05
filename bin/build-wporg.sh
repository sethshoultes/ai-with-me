#!/usr/bin/env bash
# Makes the wordpress.org build: bin/build-wporg.sh <src> <out>
#
# Copies <src> to <out>, then removes the own update system, which wordpress.org's guidelines forbid
# (Plugin Check: plugin_updater_detected): the Update URI header, the line marked aiwm-self-update in
# ai-with-me.php, src/Updates/, and the readme's "Update checks" paragraph. It fails unless each matched exactly once.
set -euo pipefail

fail() { echo "build-wporg: $*" >&2; exit 1; }

[ "$#" -eq 2 ] || fail "usage: bin/build-wporg.sh <src> <out>"
SRC=${1%/}
OUT=${2%/}
[ -f "$SRC/ai-with-me.php" ] || fail "$SRC/ai-with-me.php not found"
[ ! -e "$OUT" ] || fail "$OUT already exists"

MAIN="$OUT/ai-with-me.php"
README="$OUT/readme.txt"
cp -R "$SRC" "$OUT"

cut_once() { # <file> <description> <grep -E pattern>
	local n
	[ -f "$1" ] || fail "$1 not found"
	n=$(grep -cE -- "$3" "$1" || true)
	[ "$n" -eq 1 ] || fail "expected exactly one $2 in $(basename "$1"), found $n"
	grep -vE -- "$3" "$1" >"$1.tmp"
	mv "$1.tmp" "$1"
}

cut_once "$MAIN" "Update URI header" '^[[:space:]]*\*[[:space:]]*Update URI:'
cut_once "$MAIN" "aiwm-self-update line" '// aiwm-self-update$'
cut_once "$README" "Update checks paragraph" '^\*\*Update checks\.\*\*'
awk 'NF || !blank { print } { blank = !NF }' "$README" >"$README.tmp" # The cut paragraph's blank lines would otherwise meet.
mv "$README.tmp" "$README"

[ -d "$OUT/src/Updates" ] || fail "src/Updates/ not found"
rm -rf "${OUT:?}/src/Updates"

if grep -qE 'Update URI|aiwm-self-update|src/Updates|Updates\\' "$MAIN"; then
	fail "ai-with-me.php still names the update system"
fi
if grep -q 'ai-with-me\.com' "$README"; then
	fail "readme.txt still names ai-with-me.com"
fi
echo "build-wporg: $OUT"
