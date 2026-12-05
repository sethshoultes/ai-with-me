#!/usr/bin/env bash
# Makes the two release zips from an export: bin/build-zips.sh <export> <out>
#
# <export> is a `git archive` of a release commit (the export step leaves out docs/ except docs/build-a-feature.md, and CI and the lockfile; the zips drop docs/ through .distignore). <out> must not
# exist yet. It writes:
#   ai-with-me-<version>.zip        the self-update build: the export minus .distignore, as an ai-with-me/ folder
#   ai-with-me-<version>-wporg.zip  the wordpress.org build: the same, through bin/build-wporg.sh (no updater)
# The version is the export's own ai-with-me.php Version header. Zips are made without extra file attributes (-X), so the
# same export gives the same bytes.
set -euo pipefail

fail() { echo "build-zips: $*" >&2; exit 1; }

[ "$#" -eq 2 ] || fail "usage: bin/build-zips.sh <export> <out>"
EXPORT=${1%/}
OUT=${2%/}
[ -f "$EXPORT/ai-with-me.php" ] || fail "$EXPORT/ai-with-me.php not found"
[ -f "$EXPORT/.distignore" ] || fail "$EXPORT/.distignore not found"
[ ! -e "$OUT" ] || fail "$OUT already exists"

VERSION=$(sed -n 's/^[[:space:]*]*Version:[[:space:]]*\([0-9][0-9.]*\)[[:space:]]*$/\1/p' "$EXPORT/ai-with-me.php" | head -n 1)
[ -n "$VERSION" ] || fail "no Version header in ai-with-me.php"

mkdir -p "$OUT/self" "$OUT/wporg"
rsync -a --exclude-from="$EXPORT/.distignore" "$EXPORT/" "$OUT/self/ai-with-me/"
bash "$(dirname "$0")/build-wporg.sh" "$OUT/self/ai-with-me" "$OUT/wporg/ai-with-me" >/dev/null

(cd "$OUT/self" && zip -q -X -r "../ai-with-me-$VERSION.zip" ai-with-me)
(cd "$OUT/wporg" && zip -q -X -r "../ai-with-me-$VERSION-wporg.zip" ai-with-me)
echo "build-zips: $OUT/ai-with-me-$VERSION.zip $OUT/ai-with-me-$VERSION-wporg.zip"
