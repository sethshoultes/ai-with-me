#!/usr/bin/env bash
# Checks a built wordpress.org tree before it goes there: bin/check-wporg-build.sh <built-tree>
#
# Ported from sethshoultes/eventpresser-wordpress-plugin's bin/check-wporg-build.sh (its header matching, file:line
# output, bad/hits helpers and exit code), with AI With Me's never-ship list in place of EventPresser's relay items.
# The check is the backstop for bin/build-wporg.sh and .distignore: it fails, naming each file:line (or path), on
#   - the own update system: an Update URI header, src/Updates/, the aiwm-self-update marker, or signed-manifest
#     updater code (ai-with-me.com/updates, the manifest's key_id field, release key ids or public keys, the
#     AIWithMe\Updates namespace)
#   - test and dev material: tests/, .wp-env*, phpunit*, .phpcs*, composer.*, package*.json, node_modules/, bin/,
#     docs/, .github/, and anything under tools/ but the runtime *.tools.json tool definitions
#   - a main file whose Plugin URI and Author URI are the same
#   - a readme.txt that is missing, whose Stable tag is not a release version or not the main file's Version, that has
#     lost its == External services == section, or that still has the **Update checks.** paragraph
# Every file is read as text (grep -a), even one with a NUL byte, and headers are matched the way WordPress's
# get_file_data() reads them: any case, after an optional opening <?php tag and any of space, /, *, # and @.
# Exit 0 when clean, 1 on any FAIL, 2 on a usage error.
set -uo pipefail

[ "$#" -eq 1 ] || { echo "usage: check-wporg-build.sh <built-tree>" >&2; exit 2; }
tree="$1"
[ -d "$tree" ] || { echo "not a directory: $tree" >&2; exit 2; }
cd "$tree" || exit 2

fail=0
bad() { echo "FAIL $1"; fail=1; }
# file:line of every match of a basic regex, case-insensitive, in every file
hits() { grep -rnai -e "$1" . | cut -d: -f1,2 | sed 's|^\./||'; }
# header value as WordPress reads it from one file (first match), or nothing
header() { grep -aiE -m1 "^([[:space:]]*<\?(php)?)?[[:space:]/*#@]*$2:" "$1" | sed -E 's/^[^:]*:[[:space:]]*//; s/[[:space:]]*$//; s/[[:space:]]*\*\/.*$//'; }
header_lines() { grep -naiE "^([[:space:]]*<\?(php)?)?[[:space:]/*#@]*$2:" "$1" | cut -d: -f1; }
norm_uri() { echo "$1" | tr '[:upper:]' '[:lower:]' | sed -E 's#^[a-z]+://##; s#^www\.##; s#/+$##'; }

# The own update system: wordpress.org plugins update from wordpress.org (Plugin Check: plugin_updater_detected).
while IFS= read -r d; do bad "${d#./}/: the update system (src/Updates/) must not ship"; done \
	< <(find . -type d -ipath './src/updates')
while IFS= read -r h; do bad "$h: aiwm-self-update line (bin/build-wporg.sh cuts these)"; done < <(hits 'aiwm-self-update')
while IFS= read -r h; do bad "$h: names ai-with-me.com/updates (the signed-manifest updater)"; done \
	< <(hits 'ai-with-me\.com/updates')
while IFS= read -r h; do bad "$h: manifest key_id (the signed-manifest updater)"; done < <(hits 'key_id')
while IFS= read -r h; do bad "$h: release key id k1/k2 (the signed-manifest updater)"; done \
	< <(hits "['\"]k[12]['\"][[:space:]]*=>")
while IFS= read -r h; do bad "$h: release public key (the signed-manifest updater)"; done \
	< <(hits '08e9b25ee632feb5c8b32e157efaf5daaae729c0fe6fe331ceed0379ad015f46\|2c71a326dd5402832022c9956fd92cada2553cc2bacc0eefdd36c1f5351b85c3')
while IFS= read -r h; do bad "$h: AIWithMe\\Updates namespace (the signed-manifest updater)"; done \
	< <(hits 'AIWithMe\\\\*Updates')

# Test and dev material (.distignore drops most of it; this is the backstop).
while IFS= read -r d; do bad "${d#./}/: test or dev material must not ship"; done < <(
	find . -type d \( -name tests -o -name node_modules -o -name bin -o -name docs -o -name .github \) -prune -print | sort
)
while IFS= read -r f; do bad "${f#./}: test or dev material must not ship"; done < <(
	find . -type d \( -name tests -o -name node_modules -o -name bin -o -name docs -o -name .github \) -prune \
		-o \( -name '.wp-env*' -o -iname 'phpunit*' -o -name '.phpcs*' -o -name 'composer.*' -o -name 'package*.json' \) -print | sort
)
# tools/ holds the plugin's own tool definitions (src/Plugin.php reads tools/ai-with-me.tools.json); nothing else.
if [ -d tools ]; then
	while IFS= read -r f; do bad "${f#./}: only *.tools.json may ship in tools/"; done \
		< <(find ./tools -type f ! -name '*.tools.json' | sort)
fi

# Main plugin file headers.
main=""
for f in *.php; do
	[ -f "$f" ] || continue
	[ -n "$(header "$f" 'Plugin Name')" ] && { main="$f"; break; }
done
version=""
if [ -z "$main" ]; then
	bad "no main plugin file (Plugin Name header) at the top level"
else
	while IFS= read -r ln; do bad "$main:$ln: Update URI header (wordpress.org plugins update from wordpress.org)"; done \
		< <(header_lines "$main" 'Update URI')
	puri="$(header "$main" 'Plugin URI')"
	auri="$(header "$main" 'Author URI')"
	if [ -n "$puri" ] && [ "$(norm_uri "$puri")" = "$(norm_uri "$auri")" ]; then
		bad "$main: Plugin URI and Author URI are the same ($puri)"
	fi
	version="$(header "$main" 'Version')"
fi

# readme.txt: a release Stable tag equal to Version, the External services section, no update-check paragraph.
if [ ! -f readme.txt ]; then
	bad "readme.txt missing"
else
	ln="$(header_lines readme.txt 'Stable tag' | head -1)"
	tag="$(header readme.txt 'Stable tag')"
	if ! echo "$tag" | grep -Eq '^[0-9]+(\.[0-9]+)*$'; then
		bad "readme.txt:${ln:-?}: Stable tag '$tag' is not a release version"
	elif [ -n "$main" ] && [ "$tag" != "$version" ]; then
		bad "readme.txt:${ln:-?}: Stable tag '$tag' is not $main's Version '$version'"
	fi
	grep -aqiE '^==[[:space:]]*External services[[:space:]]*==[[:space:]]*$' readme.txt \
		|| bad "readme.txt: no == External services == section"
	while IFS= read -r l; do bad "readme.txt:$l: **Update checks.** paragraph (bin/build-wporg.sh cuts it)"; done \
		< <(grep -naiF '**Update checks.**' readme.txt | cut -d: -f1)
fi

[ "$fail" -eq 0 ] && echo "wordpress.org build check: OK"
exit "$fail"
