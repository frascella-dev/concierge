#!/usr/bin/env bash
# Builds dist/concierge-<version>.zip, the package WordPress installs: a `concierge/`
# folder with the compiled admin app and Action Scheduler, without sources or tooling.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -n 's/^ \* Version: *//p' concierge.php | tr -d '[:space:]')
[ -n "$version" ] || { echo "No Version in concierge.php" >&2; exit 1; }
main=$(cat concierge.php)
[[ "$main" == *"define('CONCIERGE_VERSION', '$version')"* ]] || { echo "CONCIERGE_VERSION does not match Version $version" >&2; exit 1; }

# The admin app is built only when package.json has a build script.
has_app=$(node -e "process.stdout.write(require('./package.json').scripts?.build ? '1' : '0')" 2>/dev/null || echo 0)

if [ "${SKIP_BUILD:-0}" != "1" ]; then
    composer install --no-dev --no-interaction --no-progress --optimize-autoloader
    if [ "$has_app" = "1" ]; then
        npm ci --no-audit --no-fund
        npm run build
    fi
fi
[ -f lib/action-scheduler/action-scheduler.php ] || { echo "lib/action-scheduler missing: run composer install" >&2; exit 1; }
if [ "$has_app" = "1" ]; then
    [ -f build/admin.js ] || { echo "build/admin.js missing: run npm run build" >&2; exit 1; }
fi

rm -rf dist && mkdir -p dist/concierge
rsync -a --exclude-from=.distignore ./ dist/concierge/
(cd dist && zip -qr "concierge-$version.zip" concierge)
rm -rf dist/concierge
echo "dist/concierge-$version.zip"
