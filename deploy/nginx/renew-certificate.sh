#!/usr/bin/env bash
set -euo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
web=/var/lib/vasmax2-web
certificate="$web/letsencrypt/live/vasmax2-panel/fullchain.pem"

renew_status=0
certbot renew --config-dir "$web/letsencrypt" --work-dir "$web/certbot-work" \
    --logs-dir "$web/certbot-logs" --cert-name vasmax2-panel --no-directory-hooks --quiet || renew_status=$?

if ! openssl x509 -in "$certificate" -noout -checkend 1209600 >/dev/null; then
    printf '%s\n' 'VasmaX2 网站证书剩余不足 14 天或无法读取，请检查续期日志。' >&2
    renew_status=1
fi

digest="$(sha256sum <"$certificate")"
if [[ ! -f "$web/loaded-certificate" || "$digest" != "$(cat "$web/loaded-certificate")" ]]; then
    nginx -t -q
    systemctl reload nginx.service
    temp="$(mktemp "$web/.loaded.XXXXXXXX")"
    trap 'rm -f -- "$temp"' EXIT
    printf '%s\n' "$digest" >"$temp"
    mv -fT -- "$temp" "$web/loaded-certificate"
fi
exit "$renew_status"
