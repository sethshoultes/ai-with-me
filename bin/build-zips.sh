#!/usr/bin/env bash
# Makes the release zips from an export: bin/build-zips.sh <export> <out> [<slug>]
#
# <export> is a `git archive` of a release commit (the export step leaves out docs/ except docs/build-a-feature.md, and CI and the lockfile; the zips drop docs/ through .distignore). <out> must not
# exist yet. It writes:
#   ai-with-me-<version>.zip        the self-update build: the export minus .distignore, as an ai-with-me/ folder
#   ai-with-me-<version>-wporg.zip  the wordpress.org build: the same, through bin/build-wporg.sh (no updater)
# With <slug>, for one of our add-ons, only <slug>-<version>.zip, as a <slug>/ folder: the wordpress.org build is core's.
# The version is the export's own <slug>.php Version header. Zips are made without extra file attributes (-X), so the
# same export gives the same bytes.
set -euo pipefail

fail() { echo "build-zips: $*" >&2; exit 1; }

[ "$#" -eq 2 ] || [ "$#" -eq 3 ] || fail "usage: bin/build-zips.sh <export> <out> [<slug>]"
EXPORT=${1%/}
OUT=${2%/}
SLUG=${3:-ai-with-me}
[[ "$SLUG" =~ ^[a-z0-9-]+$ ]] || fail "the slug must be lowercase letters, digits and hyphens"
[ -f "$EXPORT/$SLUG.php" ] || fail "$EXPORT/$SLUG.php not found"
[ -f "$EXPORT/.distignore" ] || fail "$EXPORT/.distignore not found"
[ ! -e "$OUT" ] || fail "$OUT already exists"

VERSION=$(sed -n 's/^[[:space:]*]*Version:[[:space:]]*\([0-9][0-9.]*\)[[:space:]]*$/\1/p' "$EXPORT/$SLUG.php" | head -n 1)
[ -n "$VERSION" ] || fail "no Version header in $SLUG.php"

if [ "$SLUG" != ai-with-me ]; then
	mkdir -p "$OUT/self"
	rsync -a --exclude-from="$EXPORT/.distignore" "$EXPORT/" "$OUT/self/$SLUG/"
	(cd "$OUT/self" && zip -q -X -r "../$SLUG-$VERSION.zip" "$SLUG")
	echo "build-zips: $OUT/$SLUG-$VERSION.zip"
	exit 0
fi

mkdir -p "$OUT/self" "$OUT/wporg"
rsync -a --exclude-from="$EXPORT/.distignore" "$EXPORT/" "$OUT/self/ai-with-me/"
bash "$(dirname "$0")/build-wporg.sh" "$OUT/self/ai-with-me" "$OUT/wporg/ai-with-me" >/dev/null

(cd "$OUT/self" && zip -q -X -r "../ai-with-me-$VERSION.zip" ai-with-me)
(cd "$OUT/wporg" && zip -q -X -r "../ai-with-me-$VERSION-wporg.zip" ai-with-me)
echo "build-zips: $OUT/ai-with-me-$VERSION.zip $OUT/ai-with-me-$VERSION-wporg.zip"
