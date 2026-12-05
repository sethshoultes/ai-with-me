#!/usr/bin/env bash
# Harness for bin/size-check.sh: a tree under budget, one over each budget, and a stray file.
set -euo pipefail

SCRIPT="$(cd "$(dirname "$0")/.." && pwd)/bin/size-check.sh"
T=$(mktemp -d)
trap 'rm -rf "${T:?}"' EXIT
pass=0 fail=0

lines() { local f="$1" n="$2"; mkdir -p "$(dirname "$f")"; : > "$f"; for _ in $(seq 1 "$n"); do echo x >> "$f"; done; }
tree() {
	rm -rf "${T:?}/src"
	lines "$T/src/OAuth/A.php" 30
	lines "$T/src/Plugin.php" 10
	lines "$T/src/Abilities/B.php" 20
	lines "$T/src/Blocks/C.php" 5
}
check() { # name, expected exit code, expected text in the output, args...
	local name="$1" want="$2" text="$3"; shift 3
	local out rc=0
	out=$(bash "$SCRIPT" --root "$T" "$@" 2>&1) || rc=$?
	if [ "$rc" = "$want" ] && [[ "$out" == *"$text"* ]]; then pass=$((pass + 1)); echo "ok   - $name"
	else fail=$((fail + 1)); echo "FAIL - $name (rc $rc, want $want): $out"; fi
}

tree
check "under budget passes" 0 "core 40/40" --core-max 40 --defaults-max 25
check "defaults counted" 0 "defaults 25/25" --core-max 40 --defaults-max 25
check "core over budget fails" 1 "core 40/39" --core-max 39 --defaults-max 25
check "defaults over budget fails" 1 "defaults 25/24" --core-max 40 --defaults-max 24
lines "$T/src/Other.php" 1
check "a file in neither list fails" 1 "src/Other.php" --core-max 40 --defaults-max 25
tree
lines "$T/src/Store/D.php" 3
lines "$T/src/Connection.php" 2
check "Store and Connection count as core" 0 "core 45/45" --core-max 45 --defaults-max 25
check "a missing src fails" 1 "no src" --root "$T/nowhere"

echo "pass=$pass fail=$fail"
[ "$fail" = 0 ]
