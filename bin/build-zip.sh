#!/usr/bin/env bash
# Builds dist/bluejuice-secure-smtp-<version>.zip exactly as it will be published.
# Usage: bin/build-zip.sh
set -euo pipefail

cd "$(dirname "$0")/.."
SLUG="bluejuice-secure-smtp"
VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "${SLUG}.php" | head -1)"
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' readme.txt | head -1)"

if [ "${VERSION}" != "${STABLE}" ]; then
	echo "Version (${VERSION}) and Stable tag (${STABLE}) differ." >&2
	exit 1
fi

# Minify assets (uses a local esbuild if installed, otherwise npx).
if command -v esbuild >/dev/null 2>&1; then
	ESBUILD=(esbuild)
elif command -v npx >/dev/null 2>&1; then
	ESBUILD=(npx --yes esbuild)
else
	ESBUILD=()
fi
if [ ${#ESBUILD[@]} -gt 0 ]; then
	"${ESBUILD[@]}" assets/js/admin.js --minify --target=es2020 --outfile=assets/js/admin.min.js --log-level=warning
	"${ESBUILD[@]}" assets/css/admin.css --minify --outfile=assets/css/admin.min.css --log-level=warning
else
	echo "esbuild not found – using the committed .min files." >&2
fi

BUILD="$(mktemp -d)"
trap 'rm -rf "${BUILD}"' EXIT
mkdir -p "${BUILD}/${SLUG}" dist
EXCLUDES=()
while IFS= read -r pattern || [ -n "${pattern}" ]; do
	case "${pattern}" in '' | '#'*) continue ;; esac
	if [ "${pattern#/}" != "${pattern}" ]; then
		EXCLUDES+=("--exclude=./${pattern#/}")
	else
		EXCLUDES+=("--exclude=${pattern}")
	fi
done < .distignore
tar -cf - "${EXCLUDES[@]}" . | tar -xf - -C "${BUILD}/${SLUG}"
(cd "${BUILD}" && zip -qr9 "${OLDPWD}/dist/${SLUG}-${VERSION}.zip" "${SLUG}")
echo "dist/${SLUG}-${VERSION}.zip"
