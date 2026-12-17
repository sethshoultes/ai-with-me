#!/usr/bin/env bash
# Harness for bin/check-wporg-build.sh: the real wordpress.org build of this tree passes, and a copy of it broken in each
# never-ship way fails, naming the file:line (or path). Everything is built and broken under a throwaway directory.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SCRIPT="$ROOT/bin/check-wporg-build.sh"
T=$(cd "$(mktemp -d)" && pwd -P)
trap 'rm -rf "${T:?}"' EXIT
pass=0 fail=0

# The real build: HEAD exported the way a release is (git archive, which honours .gitattributes' export-ignore), then
# bin/build-zips.sh. So it reads the committed tree: commit a change before this harness sees it.
while read -r v; do unset "$v"; done < <(compgen -e | grep '^GIT_' || true)
mkdir "$T/export"
git -C "$ROOT" archive HEAD | tar -x -C "$T/export"
bash "$ROOT/bin/build-zips.sh" "$T/export" "$T/out" >/dev/null
mkdir "$T/built"
(cd "$T/built" && unzip -q "$T"/out/ai-with-me-*-wporg.zip)
BUILT="$T/built/ai-with-me"

check() { # name, expected exit code, expected text in the output, tree
	local name="$1" want="$2" text="$3" tree="$4"
	local out rc=0
	out=$(bash "$SCRIPT" "$tree" 2>&1) || rc=$?
	if [ "$rc" = "$want" ] && [[ "$out" == *"$text"* ]]; then pass=$((pass + 1)); echo "ok   - $name"
	else fail=$((fail + 1)); echo "FAIL - $name (rc $rc, want $want, want text '$text'): $out"; fi
}
fresh() { rm -rf "${T:?}/case"; cp -R "$BUILT" "$T/case"; }
put() { mkdir -p "$(dirname "$T/case/$1")"; printf '%b' "$2" > "$T/case/$1"; } # <path> <content>
ins() { # <path> <line> <text>: the text becomes that line
	awk -v n="$2" -v t="$3" 'NR == n { print t } { print }' "$T/case/$1" > "$T/case/$1.tmp"
	mv "$T/case/$1.tmp" "$T/case/$1"
}
cut_line() { # <path> <fixed string>: drop every line containing it
	grep -vF -- "$2" "$T/case/$1" > "$T/case/$1.tmp" || true
	mv "$T/case/$1.tmp" "$T/case/$1"
}
broken() { # name, expected text, then the breaking commands as one string
	fresh
	eval "$3"
	check "$1" 1 "$2" "$T/case"
	# a failing run never also says OK
	local again; again=$(bash "$SCRIPT" "$T/case" 2>&1 || true)
	if [[ "$again" == *"wordpress.org build check: OK"* ]]; then
		fail=$((fail + 1)); echo "FAIL - $1: printed OK on a failing run"
	fi
}

check "the real wordpress.org build passes" 0 "wordpress.org build check: OK" "$BUILT"
rc=0; out=$(bash "$SCRIPT" 2>&1) || rc=$?
if [ "$rc" = 2 ] && [[ "$out" == *usage* ]]; then pass=$((pass + 1)); echo "ok   - no argument is a usage error"
else fail=$((fail + 1)); echo "FAIL - no argument is a usage error (rc $rc): $out"; fi
check "a missing tree is a usage error" 2 "not a directory" "$T/nowhere"

# The own update system.
broken "Update URI header" "ai-with-me.php:4" "ins ai-with-me.php 4 ' * Update URI:        https://ai-with-me.com/'"
broken "update uri, any case, after //" "ai-with-me.php:4" "ins ai-with-me.php 4 '// update uri: https://ai-with-me.com/'"
broken "Plugin URI same as Author URI" "Plugin URI and Author URI are the same" \
	"ins ai-with-me.php 4 ' * Author URI:        HTTPS://www.AI-with-me.com/'"
broken "src/Updates/ directory" "src/Updates/: the update system" "put src/Updates/load.php '<?php\n'"
broken "aiwm-self-update marker" "uninstall.php:3" "ins uninstall.php 3 \"delete_option( 'x' ); // aiwm-self-update\""
broken "ai-with-me.com/updates" "src/Plugin.php:2" "ins src/Plugin.php 2 \"// see https://AI-With-Me.com/updates/ai-with-me.json\""
broken "manifest key_id" "src/Store/K.php:3" "put src/Store/K.php '<?php\n\n\$id = \$doc[\"key_id\"];\n'"
broken "release key ids" "src/K.php:2" "put src/K.php \"<?php\n\\\$keys = array( 'k1' => 'x' );\n\""
broken "release public key" "src/K.php:2" \
	"put src/K.php \"<?php\n\\\$k = '2c71a326dd5402832022c9956fd92cada2553cc2bacc0eefdd36c1f5351b85c3';\n\""
broken "AIWithMe\\Updates namespace" "src/K.php:2" "put src/K.php '<?php\nuse AIWithMe\\\\\\\\Updates\\\\\\\\Checker;\n'"
broken "a NUL byte still read" "src/K.php:2" \
	"mkdir -p '$T/case/src'; printf '<?php\\n\\000 // aiwm-self-update\\n' > '$T/case/src/K.php'; [ \"\$(tr -d '\\000' < '$T/case/src/K.php' | wc -c)\" -lt \"\$(wc -c < '$T/case/src/K.php')\" ] || echo 'no NUL written' >&2"

# Test and dev material.
for p in tests/x.php node_modules/x.js bin/x.sh docs/x.md .github/x.yml; do
	broken "${p%%/*}/ directory" "${p%%/*}/: test or dev material" "put '$p' 'x'"
done
for p in .wp-env.json .wp-env.override.json phpunit.xml.dist .phpcs.xml.dist composer.json composer.lock package.json \
	package-lock.json; do
	broken "$p" "$p: test or dev material" "put '$p' '{}'"
done
broken "tools/ holds only *.tools.json" "tools/dev.sh: only *.tools.json" "put tools/dev.sh 'x'"
broken "a plain .json in tools/ is not a tool file" "tools/notes.json: only *.tools.json" "put tools/notes.json '{}'"

# readme.txt.
broken "readme.txt missing" "readme.txt missing" "rm '$T/case/readme.txt'"
broken "pre-release Stable tag" "readme.txt:7: Stable tag '0.4.18-beta' is not a release version" \
	"cut_line readme.txt 'Stable tag:'; ins readme.txt 7 'Stable tag: 0.4.18-beta'"
broken "Stable tag not the Version" "readme.txt:7: Stable tag '0.0.1' is not ai-with-me.php's Version" \
	"cut_line readme.txt 'Stable tag:'; ins readme.txt 7 'stable TAG: 0.0.1'"
broken "External services section gone" "no == External services == section" "cut_line readme.txt '== External services =='"
broken "Update checks paragraph" "readme.txt:12: **Update checks.**" "ins readme.txt 12 '**Update checks.** About twice a day.'"
broken "no main plugin file" "no main plugin file" "cut_line ai-with-me.php 'Plugin Name:'"

echo "pass=$pass fail=$fail"
[ "$fail" = 0 ]
