#!/bin/sh
set -eu

bounded() {
    value=$1
    min=$2
    max=$3
    case "$value" in
        [0-9]|[1-9][0-9]|[1-9][0-9][0-9]) ;;
        *) printf '%s\n' "Invalid Octane resource setting" >&2; return 1 ;;
    esac
    if [ "$value" -lt "$min" ] || [ "$value" -gt "$max" ]; then
        printf '%s\n' "Octane resource setting outside $min-$max" >&2
        return 1
    fi
    printf '%s\n' "$value"
}

case "${VASMAX_RESOURCE_PROFILE:-legacy}" in
    legacy) workers=auto; tasks=auto; requests=500 ;;
    low) workers=1; tasks=1; requests=250 ;;
    standard) workers=2; tasks=1; requests=500 ;;
    custom)
        workers=$(bounded "${VASMAX_WEB_WORKERS:-2}" 1 8)
        tasks=$(bounded "${VASMAX_TASK_WORKERS:-1}" 1 4)
        requests=$(bounded "${VASMAX_WORKER_REQUESTS:-500}" 100 999)
        ;;
    *) printf '%s\n' "Invalid VASMAX_RESOURCE_PROFILE" >&2; exit 1 ;;
esac
exec php /www/artisan octane:start --host=0.0.0.0 --port=7001 \
    --workers="$workers" --task-workers="$tasks" --max-requests="$requests"
