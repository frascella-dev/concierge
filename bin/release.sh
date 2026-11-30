#!/usr/bin/env bash
# Releases the version written in concierge.php: checks, builds the zip, tags, pushes and
# publishes the GitHub release with the CHANGELOG section as notes. Versions below 1.0 are
# marked pre-release. Needs a clean tree on main and the gh CLI.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -n 's/^ \* Version: *//p' concierge.php | tr -d '[:space:]')
[ -z "$(git status --porcelain)" ] || { echo "Commit first: the tree is not clean." >&2; exit 1; }
git rev-parse "v$version" >/dev/null 2>&1 && { echo "v$version already exists." >&2; exit 1; }
notes=$(awk -v v="## $version" 'index($0, v)==1{f=1;next} /^## /{f=0} f' CHANGELOG.md)
[ -n "$notes" ] || { echo "No CHANGELOG section for $version." >&2; exit 1; }

vendor/bin/phpcs -q
vendor/bin/phpstan analyse --memory-limit=1G --no-progress -q
bin/test >/dev/null

zip=$(bin/build-zip.sh | tail -1)
flag=""
case "$version" in 0.*) flag="--prerelease" ;; esac

git tag -a "v$version" -m "Concierge $version"
git push -q origin main "v$version"
gh release create "v$version" "$zip" $flag --title "Concierge $version" --notes "$notes"
