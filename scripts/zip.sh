#!/usr/bin/env bash
#
# Build dist/flareo.zip: the plugin as it is installed, in a folder named flareo.
# The zip holds what is committed at HEAD, minus what .gitattributes marks export-ignore, plus the
# built apps in build/ (not committed): build/admin, build/widget and build/block. npm run package builds them
# first. vendor/ holds the runtime Composer dependencies (the Freemius SDK): a fresh `composer install
# --no-dev` into the stage, so dev tools never ship.
#
# Usage: npm run package
#
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
if [[ -n "$(git status --porcelain)" ]]; then
	echo "Error: commit or stash your changes first; the zip is built from HEAD." >&2
	exit 1
fi
if [[ ! -f build/admin/admin.js ]]; then
	echo "Error: build/admin/admin.js is missing. Run npm run build." >&2
	exit 1
fi
VERSION="$(sed -n 's/^ \* Version: *//p' flareo.php | tr -d '[:space:]')"
if [[ "$(cut -d' ' -f1 build/version.txt 2>/dev/null)" != "$VERSION" ]]; then
	echo "Error: build/version.txt does not match version $VERSION. Run npm run build." >&2
	exit 1
fi
mkdir -p dist
rm -f dist/flareo.zip
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
git archive --format=tar --prefix=flareo/ HEAD | tar -x -C "$STAGE"
# Only these top-level entries ship (§9a); anything else committed by mistake stops the build.
ALLOWED=" assets build CHANGELOG.md composer.json flareo.php includes languages LICENSE readme.txt skills THIRD-PARTY-NOTICES.txt uninstall.php vendor "
for entry in "$STAGE"/flareo/* "$STAGE"/flareo/.[!.]*; do
	[[ -e "$entry" ]] || continue
	name="$(basename "$entry")"
	if [[ "$ALLOWED" != *" $name "* ]]; then
		echo "Error: '$name' is not on the zip's allowlist (scripts/zip.sh). Remove it from git or add export-ignore in .gitattributes." >&2
		exit 1
	fi
done
cp composer.json composer.lock "$STAGE/flareo/"
composer install --no-dev --no-interaction --no-progress --optimize-autoloader --quiet --working-dir="$STAGE/flareo"
rm -f "$STAGE/flareo/composer.lock" # composer.json stays: wp.org asks for it next to vendor/.
mkdir -p "$STAGE/flareo/build"
cp -R build/admin "$STAGE/flareo/build/admin"
# 1.1 PR 4c: the waiting-requests notice and the profile's connected apps.
if [[ -f build/admin-core/core-ui.js ]]; then cp -R build/admin-core "$STAGE/flareo/build/admin-core"; fi
# D36: the Skills and Rules tabs are a lazy chunk admin.js loads from build/admin-skills; without it both tabs fail.
if [[ -d apps/admin/src/skills ]]; then
	if [[ ! -f build/admin-skills/skills.js || ! -f build/admin-skills/skills.css ]]; then
		echo "Error: build/admin-skills is missing (the Skills and Rules tabs). Run npm run build." >&2
		exit 1
	fi
	cp -R build/admin-skills "$STAGE/flareo/build/admin-skills"
fi
cp build/version.txt "$STAGE/flareo/build/version.txt"
if [[ -f build/widget/widget.js ]]; then
	cp -R build/widget "$STAGE/flareo/build/widget"
	rm -f "$STAGE/flareo/build/widget/sizes.json"
	WIDGET="included"
else
	WIDGET="MISSING (apps/widget not built): the zip has no bubble"
fi
# The chat block (A6): Widget::register_block() reads build/block/block.json.
if [[ -f build/block/block.json ]]; then
	cp -R build/block "$STAGE/flareo/build/block"
	BLOCK="included"
else
	BLOCK="MISSING (apps/block not built): no chat block in the editor"
fi
(cd "$STAGE" && zip -qrX "$OLDPWD/dist/flareo.zip" flareo)
echo "dist/flareo.zip"
echo "version: $(sed -n 's/^ \* Version: *//p' flareo.php | tr -d '[:space:]')"
echo "widget:  $WIDGET"
echo "block:   $BLOCK"
echo "sha256:  $(shasum -a 256 dist/flareo.zip | cut -d' ' -f1)"
