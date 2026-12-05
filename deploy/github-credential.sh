#!/usr/bin/env bash
# A read-only Git credential helper for the project's exact HTTPS repository.
set +x
set -euo pipefail
[[ "${1:-}" == get ]] || exit 0
protocol= host= path=
while IFS= read -r line && [[ -n "$line" ]]; do
    case "$line" in
        protocol=*) protocol="${line#*=}" ;;
        host=*) host="${line#*=}" ;;
        path=*) path="${line#*=}" ;;
    esac
done
[[ "$protocol" == https && "$host" == github.com && "$path" == koajsj/vasmax2.git ]] || exit 0
IFS= read -r token <"$VASMAX_GITHUB_TOKEN_FILE"
[[ "$token" =~ ^github_pat_[A-Za-z0-9_]{20,250}$ ]] || exit 1
printf 'username=x-access-token\npassword=%s\n' "$token"
