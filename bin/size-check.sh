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
# 7987 (+37) core and 2492 (+58) defaults, the lead's ruling on #344 (essential 2's audit trail): the record of every
# draft, edit, image and term change an AI app makes, its aiwm_writes table and its list on More (src/Admin/Menu.php),
# recorded by src/Abilities/Writes.php; each raised by the measured overrun only, inside the lead's +60 cap.
# 2500 (+8) defaults, the lead's ruling for #344 step 2 (counted in its +100): a terms row keeps {before, after}, so
# its undo can refuse as "Changed since" when the terms no longer match what the AI set.
# 7990 (+3) core, the lead's ruling for #344 step 2 (counted in its +100): an image row names the post it went to,
# with its file (or Media Library) under it (the designer on #347).
# 8006 (+16) core and 2557 (+57) defaults, the lead's ruling for #344 step 2 (+84 of its +100 with the +11 above): the
# undo of each AI change (Writes::undo, its state and in-use check, More's Undo column and its handler, and the revision
# kept before an edit, as WordPress keeps none of a first state).
# 8014 (+8) core and 2558 (+1) defaults, the lead's ruling for #344 step 2 (+93 of its +100): the designer on #351, an
# Undo that deletes or trashes asks first, a deleted image keeps its name, "Undone by", and back to the list at its row.
# 2562 (+4) defaults, the lead's ruling for #344 step 2 (+97 of its +100): Fable on #351, an edit's undo never an
# autosave, Undo only while its revision is there, and "In use" over every size, meta, option and gallery, true when unsure.
# 8037 (+23) core, the lead's ruling on #356 (essential 3): Edit and Forget on a person's own notes under Your notes,
# through the note's own store. Measured +39, trimmed first by 16 in Menu.php (one store walk shared by the notes count and
# list), so raised by the remainder only.
# 8043 (+6) core, #344's follow-up (Fable on #351) and the designer on #360: In use worked out at Undo, a featured image's In
# use read in one lookup for the list, and an in-use refusal back on the list naming the image. Measured +7, trimmed by 1.
# 8044 (+1) core and 2567 (+5) defaults, the ruling on #361 (its review's edge): a write row stores the post's
# newest saved revision id at the AI's change (the writes table's newest_rev column; a count misses a save
# under a revision cap) and Undo needs that same newest, so a person's save in the row's own second is seen even after an
# AI edit that changed no text. Measured; one shared helper.
# 8046 (+2) core, #362 (Seth's ask, the lead): Your AI apps leads with one copy-this prompt naming the site's MCP address,
# and the pills, steps, address and QR fold under "Step by step for each app". Measured +9, trimmed by 7 in Steps.php
# (address() on one line), so raised by the remainder only.
# 8049 (+3) core and 2762 (+195) defaults, the lead's ruling on #364: a new draft's featured image and alt text from the site's
# own AI key through core's AI client, gated on the Images feature and capped per person an hour (RateLimit's ai_image), with
# a keys-safe Connectors reading (SiteAi), Undo deleting the image, More's Undo asking so, a provider's 429 or
# 404 named in the note, and each connected provider tried in turn (the live run and Fable's read on #366). Measured.
# 8062 (+13) core, the lead's ruling for #397 item 2: the Allow screen says what the app does on its own, that publishing
# stays off until Let it publish, and how to take it back; after Fable's and the designer's reads of #399, the
# destructive tools and the warning sit above the buttons. Measured +13; its 3 comment lines were cut (the confirms are in
# the PR body), so raised by the remainder only (+10), and +3 for Fable's add-on line (add-on features can publish as soon
# as a role that publishes is picked). Measured.
# 8188 (+126) core, #228's expiry warnings, the lead's ruling 2026-12-17: src/OAuth/Expiry.php (each connection's end kept
# past the token purge, the line under Last used, the 7-day, 1-day and stopped emails, once each) and its hooks in Menu,
# Connections (the Settings switch), Tokens::revoke_dead and the daily job. Measured after trimming Expiry.php by 24.
# 8189 (+1) core, #228's ChatGPT note under its steps (what to try on "Unknown tool", seen live in ChatGPT), the lead's
# ruling 2026-12-17: one line for a fix users need; next time, look for a line to trim first.
CORE_MAX=8189
DEFAULTS_MAX=2762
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
