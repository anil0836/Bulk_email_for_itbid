#!/bin/bash
# -------------------------------------------------------------
# OviPanel Cron Execution Wrapper for Laravel Scheduler
# -------------------------------------------------------------
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR" || exit 1

PHP_BIN="/usr/bin/php82"
if [ ! -x "$PHP_BIN" ]; then
    PHP_BIN="$(command -v php82 || command -v php || echo /usr/bin/php)"
fi

"$PHP_BIN" artisan schedule:run >> storage/logs/cron.log 2>&1
