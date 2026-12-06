#!/usr/bin/env bash
# Seam 3: prints the core and default-feature PHP line counts and fails over budget.
#   bin/size-check.sh [--core-max N] [--defaults-max N] [--root DIR]
# Core is the five parts the architecture names (1.2); the defaults are the four default features. A file under src/
# in neither list fails, so new code is always counted somewhere. Raising a budget is a decision stated in its PR.
set -euo pipefail

# +22 for the AI Catalog (#152): the coding standard puts each keyed array value on its own line.
CORE_MAX=7581
DEFAULTS_MAX=2000
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
while [ "$#" -gt 0 ]; do
	case "$1" in
		--core-max) CORE_MAX="$2"; shift 2 ;;
		--defaults-max) DEFAULTS_MAX="$2"; shift 2 ;;
		--root) ROOT="$2"; shift 2 ;;
		*) echo "size-check: unknown argument $1" >&2; exit 2 ;;
	esac
done
[ -d "$ROOT/src" ] || { echo "size-check: no src/ under $ROOT" >&2; exit 1; }

core=0 defaults=0 stray=()
while IFS= read -r -d '' f; do
	rel="${f#"$ROOT"/}"
	n=$(wc -l < "$f")
	case "$rel" in
		src/OAuth/*|src/Http/*|src/Mcp/*|src/Admin/*|src/Updates/*|src/Store/*|src/Plugin.php|src/Schema.php|src/Features.php|src/ToolsFile.php|src/Connection.php)
			core=$((core + n)) ;;
		src/Abilities/*|src/Blocks/*)
			defaults=$((defaults + n)) ;;
		*) stray+=("$rel") ;;
	esac
done < <(find "$ROOT/src" -type f -name '*.php' -print0)

echo "core $core/$CORE_MAX"
echo "defaults $defaults/$DEFAULTS_MAX"
rc=0
if [ "${#stray[@]}" -gt 0 ]; then
	echo "size-check: in neither core nor the default features: ${stray[*]}" >&2
	rc=1
fi
[ "$core" -le "$CORE_MAX" ] || { echo "size-check: core is over its budget" >&2; rc=1; }
[ "$defaults" -le "$DEFAULTS_MAX" ] || { echo "size-check: the default features are over their budget" >&2; rc=1; }
exit "$rc"
