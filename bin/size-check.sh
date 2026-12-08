#!/usr/bin/env bash
# Seam 3: prints the core and default-feature PHP line counts and fails over budget.
#   bin/size-check.sh [--core-max N] [--defaults-max N] [--root DIR]
# Core is the five parts the architecture names (1.2); the defaults are the four default features. A file under src/
# in neither list fails, so new code is always counted somewhere. Raising a budget is a decision stated in its PR.
set -euo pipefail

# +22 for the AI Catalog (#152): the coding standard puts each keyed array value on its own line.
# +187 core and +434 defaults for settings through the connection (#177): a sixth default feature (src/Abilities/Settings.php,
# with its record and undo) and its gate in Connections, Features, Schema, Tokens, Menu and Consent.
# +11 core for a first-timer's Connect (#188, #191, #192): the Your AI apps box warns, with Site Health's fix, when AI apps
# can't find how to sign in (kept 10 minutes), and the plugin row links to Connect.
# +9 core for a real Reconnect (#228): it ends that connection, after a confirm, so the app signs in again through the
# Allow screen with memory; and Acts as names you, or the person with their login and role.
# +36 core, the lead's ruling: poppy.json for Seth's phone connect (#242) and, for Muse's eighth-read blockers (#237),
# Reconnect on every own row and Stop publishing with on-page asks (#243). Neither is trimmed.
# +47 core, the lead's ruling: Seth's Client ID fallback (Muse message 62). Muse's phone gets a Client ID to copy, on the
# Connect card and on the phone steps page its QR code opens (the designer's read): the site's own public client with
# Muse's callback, made once, never pruned, dropped by the last Disconnect all.
# 7874: three lines on the Memory tab make each note say which app saved it and whether that
# connection has ended, so a note's words and Your AI apps can't contradict each other.
# 7934 (+60), the lead's ruling: feature contract 4's 16-field stores, the per-scope Stores::locked and client_id on the
# connection, for the Tasks add-on; reviewed by Fable at 3d5b25cd, so not trimmed.
# 7950 (+16), the lead's ruling: Budget raised 7934 to 7950 for #331 (Team only for a Memory grant, tasks words for a
# Tasks-only grant).
CORE_MAX=7950
DEFAULTS_MAX=2434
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
