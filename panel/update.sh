#!/usr/bin/env bash
set -euo pipefail
umask 027
cd -- "$(dirname -- "$0")"

# Operators select and back up the intended revision before invoking this script.
command -v composer >/dev/null
command -v npm >/dev/null
composer install --no-dev --no-interaction
npm ci --ignore-scripts --no-audit --no-fund
npm run build
php artisan xboard:update
