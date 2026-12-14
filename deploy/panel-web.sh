#!/usr/bin/env bash
# Sourced by deploy/vps.sh. Host Nginx fronts the existing loopback panel port.
panel_web_root=/var/lib/vasmax2-web
panel_web_site=/etc/nginx/conf.d/vasmax2-panel.conf
panel_web_timer=vasmax2-panel-renew.timer

panel_env() {
    sed -n "s/^$1=//p" "${2:-$deploy_config/panel/panel.env}"
}

panel_valid_domain() {
    [[ "${#1}" -le 253 && "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$ ]]
}

panel_web_primary_host() {
    local site domain host
    site="$(panel_env APP_URL "${1:-}")" && domain="$(panel_env APP_DOMAIN "${1:-}")" || return 1
    site="${site%/}"
    host="${site#https://}"
    [[ "$site" == "https://$host" ]] && panel_valid_domain "$host" &&
        [[ -z "$domain" || "$domain" == "$host" ]] ||
        { panel_fail '请将 APP_URL 设为 HTTPS 主站地址，例如 https://panel.example.com，并与 APP_DOMAIN 一致。'; return 1; }
    printf '%s\n' "$host"
}

panel_web_load() {
    local settings="${1:-$deploy_config/panel/panel.env}"
    panel_domain="$(panel_env APP_DOMAIN "$settings")" &&
        panel_admin_domain="$(panel_env APP_ADMIN_DOMAIN "$settings")" &&
        panel_user_domain="$(panel_env APP_USER_DOMAIN "$settings")" &&
        panel_web_mode="$(panel_env VASMAX_WEB_MODE "$settings")" &&
        panel_ipv4="$(panel_env VASMAX_WEB_IPV4 "$settings")" &&
        panel_ipv6="$(panel_env VASMAX_WEB_IPV6 "$settings")" &&
        panel_acme_email="$(panel_env VASMAX_WEB_ACME_EMAIL "$settings")" &&
        panel_cert_file="$(panel_env VASMAX_WEB_CERT_FILE "$settings")" &&
        panel_key_file="$(panel_env VASMAX_WEB_KEY_FILE "$settings")" &&
        panel_port="$(panel_env PANEL_PORT "$settings")"
}

panel_web_check_paths() {
    local path resolved parent mode
    for path in "$panel_cert_file" "$panel_key_file"; do
        [[ "$path" =~ ^(/[A-Za-z0-9_.-]+)+$ && "$path/" != */../* && "$path/" != */./* ]] || return 1
        resolved="$(readlink -f -- "$path")" && owned_file "$resolved" || return 1
        # The input path and the resolved certificate must both be protected.
        for parent in "$(dirname -- "$path")" "$(dirname -- "$resolved")"; do
            while [[ "$parent" != / ]]; do
                [[ -d "$parent" && "$(stat -Lc %u -- "$parent")" == 0 ]] || return 1
                mode="$(stat -Lc %a -- "$parent")" || return 1
                (( (8#$mode & 022) == 0 )) || return 1
                parent="$(dirname -- "$parent")"
            done
        done
    done
    secret_file "$(readlink -f -- "$panel_key_file")"
}

panel_dns_records() {
    local answers
    answers="$(dig +time=3 +tries=2 +noall +answer +comments "$1." "$2")" &&
        [[ "$answers" == *'status: NOERROR,'* ]] || { panel_fail "无法查询 $1 的 $2 记录。"; return 1; }
    awk -v type="$2" '$4 == type {print $5}' <<<"$answers"
}

panel_web_detect_ips() {
    local local_addresses dns4 dns6 detected
    local_addresses="$(ip -j address show up)" || return 1
    dns4="$(panel_dns_records "$panel_domain" A)" && dns6="$(panel_dns_records "$panel_domain" AAAA)" || return 1
    detected="$(python3 - "$local_addresses" "$dns4" "$dns6" <<'PY'
import ipaddress
import json
import sys

local = set()
for link in json.loads(sys.argv[1]):
    for entry in link.get('addr_info', []):
        if entry.get('scope') != 'global' or entry.get('tentative') or entry.get('dadfailed'):
            continue
        address = ipaddress.ip_address(entry['local'])
        if address.is_global and not address.is_multicast and not address.is_reserved:
            local.add(address)
for records in sys.argv[2:]:
    addresses = {ipaddress.ip_address(value) for value in records.splitlines()}
    if addresses and (len(addresses) != 1 or not addresses <= local):
        sys.exit(1)
    print(next(iter(addresses), ''))
PY
    )" || detected=
    panel_ipv4="${detected%%$'\n'*}"
    if [[ "$detected" == *$'\n'* ]]; then panel_ipv6="${detected#*$'\n'}"; fi
    if [[ -z "$panel_ipv4$panel_ipv6" ]]; then
        panel_fail "未能把 $panel_domain 的 DNS 与本机公网地址匹配。请在域名商设置 A 记录，IPv6 可用时才添加 AAAA。地址映射的 VPS 可按云控制台指定公网地址。"
        return 1
    fi
    panel_log "已匹配本机与 DNS 的公网地址：${panel_ipv4:-无 IPv4}，${panel_ipv6:-无 IPv6}。"
}

panel_web_check_dns() {
    local host type expected records
    for host in "${panel_web_hosts[@]}"; do
        for type in A AAAA; do
            expected="$panel_ipv4"
            [[ "$type" == A ]] || expected="$panel_ipv6"
            records="$(panel_dns_records "$host" "$type")" || return 1
            if ! python3 - "$expected" "$type" "$records" <<'PY'
import ipaddress
import sys

expected, record_type, records = sys.argv[1:]
try:
    addresses = {ipaddress.ip_address(record) for record in records.splitlines()}
    if not expected:
        sys.exit(0 if not addresses else 1)
    address = ipaddress.ip_address(expected)
    sys.exit(0 if address.version == (4 if record_type == 'A' else 6)
             and address.is_global and not address.is_multicast and not address.is_reserved
             and '%' not in expected and addresses == {address} else 1)
except ValueError:
    sys.exit(1)
PY
            then
                panel_fail "$host 的 $type 记录与指定公网地址不一致。未配置该地址族时请移除对应记录。"
                return 1
            fi
        done
    done
}

panel_web_preflight() {
    local utility host
    panel_valid_domain "$panel_domain" || { panel_fail '请提供有效的 --panel-domain。'; return 1; }
    panel_web_hosts=("$panel_domain")
    if [[ -n "$panel_admin_domain" ]]; then panel_web_hosts+=("$panel_admin_domain"); fi
    if [[ -n "$panel_user_domain" ]]; then panel_web_hosts+=("$panel_user_domain"); fi
    [[ -z "$panel_admin_domain" || "$panel_admin_domain" != "$panel_user_domain" ]] ||
        { panel_fail '管理员和用户的可选域名必须不同。'; return 1; }
    for host in "${panel_web_hosts[@]:1}"; do
        panel_valid_domain "$host" && [[ "$host" != "$panel_domain" ]] ||
            { panel_fail '可选域名必须有效且不同于主域名。'; return 1; }
    done
    [[ "$panel_port" =~ ^[1-9][0-9]{3,4}$ ]] && ((panel_port >= 1024 && panel_port <= 65535)) ||
        { panel_fail '面板回环端口必须在 1024–65535 之间。'; return 1; }
    case "$panel_web_mode" in
        external)
            [[ -z "$panel_acme_email$panel_cert_file$panel_key_file" ]] ||
                { panel_fail '外部反代模式的证书由部署者管理。'; return 1; }
            ;;
        nginx)
            [[ -n "$panel_ipv4$panel_ipv6" ]] ||
                { panel_fail '请提供 --panel-ipv4 或 --panel-ipv6 以核对 DNS。'; return 1; }
            command -v nginx >/dev/null || { panel_fail '请先安装 Nginx。'; return 1; }
            [[ -d /etc/nginx/conf.d && ! -L /etc/nginx/conf.d ]] ||
                { panel_fail '需要使用 /etc/nginx/conf.d 的宿主机 Nginx。'; return 1; }
            if [[ -e "$panel_web_site" || -L "$panel_web_site" ]]; then
                panel_web_site_owned || { panel_fail "保留已有站点文件 $panel_web_site。"; return 1; }
            fi
            local listeners
            listeners="$(ss -H -ltnp '( sport = :80 or sport = :443 )')" || return 1
            if [[ -n "$listeners" ]] && grep -qv 'users:(("nginx",' <<<"$listeners"; then
                panel_fail 'TCP 80 或 443 正由其他服务监听，请先安排独立的网站和节点端口。'
                return 1
            fi
            if [[ -n "$panel_cert_file$panel_key_file" ]]; then
                [[ -z "$panel_acme_email" ]] && panel_web_check_paths ||
                    { panel_fail '请提供受 root 保护的证书和私钥路径，或选择 ACME。'; return 1; }
                panel_web_check_certificate "$panel_cert_file" || return 1
            else
                command -v certbot >/dev/null || { panel_fail '请先安装 Certbot。'; return 1; }
                [[ -z "$panel_acme_email" || "$panel_acme_email" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] ||
                    { panel_fail '证书联系邮箱格式无效，可省略。'; return 1; }
            fi
            ;;
        *) panel_fail '网站模式只支持 nginx 或 external。'; return 1 ;;
    esac
    if [[ -n "$panel_ipv4$panel_ipv6" ]]; then
        for utility in dig python3; do
            command -v "$utility" >/dev/null || { panel_fail "DNS 预检需要 $utility。"; return 1; }
        done
        panel_web_check_dns || return 1
    fi
}

panel_web_check_certificate() {
    local certificate="$1" host
    openssl x509 -in "$certificate" -noout -checkend 0 >/dev/null ||
        { panel_fail '网站证书无法读取或已过期。'; return 1; }
    for host in "${panel_web_hosts[@]}"; do
        openssl x509 -in "$certificate" -noout -checkhost "$host" |
            grep -Fxq "Hostname $host does match certificate" ||
            { panel_fail "证书未覆盖网站域名 $host。"; return 1; }
    done
}

panel_web_render() {
    local phase="$1" certificate="$2" key="$3" names pattern
    local -a edits=()
    names="${panel_web_hosts[*]}"
    pattern="${names//./[.]}"
    pattern="${pattern// /|}"
    [[ -n "$panel_ipv6" ]] || edits+=(-e '/listen \[::\]/d')
    if [[ "$phase" == bootstrap ]]; then
        edits+=(-e '/^# TLS site/,$d' -e 's|return 308 https://\$host\$uri;|return 503;|')
    fi
    sed -E "${edits[@]}" \
        -e "s/^([[:space:]]*server_name) panel\.example\.invalid;/\1 $names;/" \
        -e "s~panel\[\.\]example\[\.\]invalid~($pattern)~" \
        -e "s~/etc/ssl/vasmax/fullchain\.pem~$certificate~" \
        -e "s~/etc/ssl/vasmax/private.key~$key~" \
        -e "s~127\.0\.0\.1:7001~127.0.0.1:$panel_port~" \
        "$candidate/deploy/nginx/panel.conf.example"
}

panel_web_site_owned() {
    local digest header
    owned_file "$panel_web_site" || return 1
    IFS= read -r header <"$panel_web_site" || return 1
    digest="$(tail -n +2 -- "$panel_web_site" | sha256sum)" || return 1
    [[ "$header" == "# VasmaX2 managed: ${digest%% *}" ]]
}

panel_web_write_site() {
    local phase="$1" dir="$2" certificate="$3" key="$4" digest
    panel_web_render "$phase" "$certificate" "$key" >"$dir/nginx-body" || return 1
    digest="$(sha256sum <"$dir/nginx-body")" || return 1
    { printf '# VasmaX2 managed: %s\n' "${digest%% *}"; cat "$dir/nginx-body"; } >"$dir/nginx-site" || return 1
    atomic_file "$dir/nginx-site" "$panel_web_site" 0644
}

panel_web_reload() {
    local configuration notices host
    configuration="$(nginx -T 2>&1 </dev/null)" ||
        { panel_fail 'Nginx 配置检查失败。请在 VPS 上检查 nginx -t。'; return 1; }
    [[ "$configuration" == *"# configuration file $panel_web_site:"* ]] ||
        { panel_fail "Nginx 未加载 $panel_web_site。"; return 1; }
    # Match only diagnostics, not text from other sites' configuration dumps.
    notices="$(sed -n '/^# configuration file /q; p' <<<"$configuration")"
    for host in "${panel_web_hosts[@]}"; do
        [[ "$notices" != *"conflicting server name \"$host\""* ]] ||
            { panel_fail "Nginx 已存在同域名站点 $host。"; return 1; }
    done
    if systemctl is-active --quiet nginx.service; then
        systemctl reload nginx.service
    else
        systemctl start nginx.service
    fi
}

panel_web_acme_prepare() {
    local path
    for path in "$panel_web_root" "$panel_web_root/acme" "$panel_web_root/acme/.well-known" "$panel_web_root/acme/.well-known/acme-challenge"; do
        if [[ ! -e "$path" && ! -L "$path" ]]; then mkdir -m 0755 -- "$path" || return 1; fi
        [[ -d "$path" && ! -L "$path" && "$(stat -c %u:%a -- "$path")" == 0:755 ]] || return 1
    done
    for path in letsencrypt certbot-work certbot-logs; do
        private_directory "$panel_web_root/$path" || return 1
    done
}

panel_web_install_timer() {
    local file target source_dir="$candidate/deploy/nginx" target_dir=/etc/systemd/system
    for file in vasmax2-panel-renew.service "$panel_web_timer" renew-certificate.sh; do
        target="$target_dir/$file"
        [[ "$file" != renew-certificate.sh ]] || target="$deploy_config/panel/$file"
        if [[ -e "$target" || -L "$target" ]]; then
            owned_file "$target" && cmp -s -- "$source_dir/$file" "$target" ||
                { panel_fail "保留已有续期配置 $target。"; return 1; }
        fi
    done
    atomic_file "$source_dir/renew-certificate.sh" "$deploy_config/panel/renew-certificate.sh" 0700 &&
        atomic_file "$source_dir/vasmax2-panel-renew.service" "$target_dir/vasmax2-panel-renew.service" 0644 &&
        atomic_file "$source_dir/$panel_web_timer" "$target_dir/$panel_web_timer" 0644 &&
        systemctl daemon-reload && systemctl enable --now "$panel_web_timer"
}

panel_web_prepare_access_log() {
    local path=/var/log/nginx/vasmax-panel-access.log
    if [[ ! -d /var/log/nginx ]]; then
        install -d -m 0750 -o root -g root /var/log/nginx || return 1
    fi
    local owner mode
    read -r owner mode < <(stat -c '%u %a' /var/log/nginx) || return 1
    [[ -d /var/log/nginx && ! -L /var/log/nginx && "$owner" == 0 && "$mode" =~ ^[0-7]{3,4}$ ]] &&
        (( (8#$mode & 022) == 0 )) ||
        { panel_fail '无法核对 Nginx 日志目录归属或写入权限。'; return 1; }
    if [[ -e "$path" || -L "$path" ]]; then
        [[ -f "$path" && ! -L "$path" ]] &&
            [[ "$(stat -c '%a' -- "$path")" =~ ^6[04]0$ ]] ||
            { panel_fail '托管 Nginx 访问日志不是受限的常规文件。'; return 1; }
        return 0
    fi
    (set -o noclobber; : > "$path") && chmod 0640 -- "$path"
}

panel_web_activate() (
    panel_web_load || return 1
    [[ -n "$panel_web_mode" ]] || return 0
    panel_web_preflight || return 1
    local work certificate="$panel_cert_file" key="$panel_key_file" had_nginx=0 had_site=0 changed=0 host family address attempt
    work="$(mktemp -d "$deploy_state/.panel-web.XXXXXXXX")" || return 1
    trap '
        rc=$?
        if ((rc != 0 && changed)); then
            if ((had_site)); then
                atomic_file "$work/previous-site" "$panel_web_site" 0644 || panel_fail "无法恢复此前的站点配置。"
            else
                rm -f -- "$panel_web_site" || panel_fail "无法移除本次写入的站点配置。"
            fi
            if ((had_nginx)); then
                nginx -t -q && systemctl reload nginx.service || panel_fail "无法重载恢复后的 Nginx。"
            elif systemctl is-active --quiet nginx.service; then
                systemctl stop nginx.service || panel_fail "无法恢复 Nginx 的停止状态。"
            fi
        fi
        rm -rf -- "$work"
        exit "$rc"
    ' EXIT

    if [[ "$panel_web_mode" == external ]]; then
        if [[ ! -e "$deploy_config/panel/nginx.conf.example" && ! -L "$deploy_config/panel/nginx.conf.example" ]]; then
            panel_web_render tls /etc/ssl/vasmax/fullchain.pem /etc/ssl/vasmax/private.key >"$work/example" &&
                atomic_file "$work/example" "$deploy_config/panel/nginx.conf.example" 0600 || return 1
        fi
        panel_log '外部反代模式。使用现有 HTTPS 入口或审阅生成的 Nginx 样例。'
        return 0
    fi

    panel_web_prepare_access_log || return 1
    if systemctl is-active --quiet nginx.service; then had_nginx=1; fi
    if [[ -e "$panel_web_site" || -L "$panel_web_site" ]]; then
        panel_web_site_owned && cp -- "$panel_web_site" "$work/previous-site" || return 1
        had_site=1
    fi
    if [[ -z "$certificate" ]]; then
        panel_web_acme_prepare || return 1
        certificate="$panel_web_root/letsencrypt/live/vasmax2-panel/fullchain.pem"
        key="$panel_web_root/letsencrypt/live/vasmax2-panel/privkey.pem"
        if ! openssl x509 -in "$certificate" -noout -checkend 0 >/dev/null 2>&1; then
            changed=1
            panel_web_write_site bootstrap "$work" "$certificate" "$key" && panel_web_reload || return 1
            local -a domains=() account_options=()
            for host in "${panel_web_hosts[@]}"; do domains+=(-d "$host"); done
            if [[ -n "$panel_acme_email" ]]; then
                account_options=(--email "$panel_acme_email")
            else
                local certbot_help
                certbot_help="$(certbot --help all)" || return 1
                # Older Certbot releases require this option for email-free registration.
                if [[ "$certbot_help" == *--register-unsafely-without-email* ]]; then
                    account_options=(--register-unsafely-without-email)
                fi
            fi
            certbot certonly --webroot --webroot-path "$panel_web_root/acme" --non-interactive \
                --agree-tos "${account_options[@]}" --cert-name vasmax2-panel --keep-until-expiring \
                --config-dir "$panel_web_root/letsencrypt" --work-dir "$panel_web_root/certbot-work" \
                --logs-dir "$panel_web_root/certbot-logs" --no-directory-hooks "${domains[@]}" || return 1
        fi
    fi
    panel_web_check_certificate "$certificate" || return 1
    changed=1
    panel_web_write_site tls "$work" "$certificate" "$key" && panel_web_reload || return 1
    for family in -4 -6; do
        if [[ "$family" == -4 ]]; then
            [[ -n "$panel_ipv4" ]] || continue
            address=127.0.0.1
        else
            [[ -n "$panel_ipv6" ]] || continue
            address='[::1]'
        fi
        for ((attempt=1; attempt<=5; attempt++)); do
            if panel_verify_https "$family" "$address"; then break; fi
            ((attempt < 5)) || return 1
            sleep 1
        done
    done
    systemctl enable nginx.service || return 1
    if [[ -z "$panel_cert_file" ]]; then
        sha256sum <"$certificate" >"$work/loaded-certificate" &&
            atomic_file "$work/loaded-certificate" "$panel_web_root/loaded-certificate" 0600 &&
            panel_web_install_timer || return 1
        openssl x509 -in "$certificate" -noout -enddate || return 1
    fi
    panel_log "已启用网站入口：$panel_web_site"
)

panel_web_summary() {
    local host user_host admin_url
    host="$(panel_web_primary_host)" && user_host="$(panel_env APP_USER_DOMAIN)" && admin_url="$(panel_admin_url)" || return 1
    panel_log "用户中心：https://${user_host:-$host}/"
    panel_log "管理员后台：$admin_url"
}

panel_web_check_backup_site() {
    local certificate="$1" key="$2" check_origin="$3"
    # Validate the literal directives in the managed site template. External
    # reverse proxies need their own backup and validation.
    awk -v certificate="$certificate" -v key="$key" -v check_origin="$check_origin" \
        -v hosts="$panel_domain $panel_admin_domain $panel_user_domain" \
        -v upstream="http://127.0.0.1:$panel_port" '
        BEGIN {
            n = split(hosts, names, / +/)
            for (i = 1; i <= n; i++) if (names[i] != "") expected[names[i]] = 1
        }
        function argument(line) {
            sub(/^[[:space:]]*[^[:space:]]+[[:space:]]+/, "", line)
            if (!sub(/[[:space:]]*;[[:space:]]*(#.*)?$/, "", line)) return ""
            if (line ~ /^"[^"]*"$/ || line ~ /^\047[^\047]*\047$/) return substr(line, 2, length(line) - 2)
            return line
        }
        /^[[:space:]]*#/ { next }
        /(^|[[:space:]{};])include([[:space:];]|$)/ { unsupported=1 }
        check_origin == 1 && /(^|[[:space:]{};])(ssl_(client_certificate|trusted_certificate|crl|dhparam|session_ticket_key)|proxy_ssl_(certificate(_key)?|trusted_certificate|crl)|auth_basic_user_file)([[:space:];]|$)/ { unsupported=1 }
        check_origin == 1 && /(^|[[:space:]{};])(server_name|proxy_pass)([[:space:];]|$)/ {
            value = argument($0)
            if ($1 == "server_name") {
                for (host in seen) delete seen[host]
                n = split(value, names, /[[:space:]]+/)
                for (i = 1; i <= n; i++) {
                    host = names[i]
                    if (!(host in expected) || host in seen) unsupported=1
                    seen[host] = 1
                }
                for (host in expected) if (!(host in seen)) unsupported=1
                ++servers
            } else if ($1 == "proxy_pass" && value == upstream) ++proxies
            else unsupported=1
        }
        /(^|[[:space:]{};])ssl_certificate(_key)?([[:space:];]|$)/ {
            value = argument($0)
            if ($1 == "ssl_certificate" && value == certificate) ++certs
            else if ($1 == "ssl_certificate_key" && value == key) ++keys
            else unsupported=1
        }
        END { exit(unsupported || certs != 1 || keys != 1 || (check_origin == 1 && (!servers || !proxies))) }
    ' ||
        { panel_fail '网站归档与面板设置不配对，或站点依赖未纳入托管备份。请核对站点域名、回环端口和 TLS 配置。'; return 1; }
}

panel_web_verify_backup_site() (
    local root="$1" kind="$2" check_origin="$3" certificate key host
    panel_web_load "$root/panel.env" || return 1
    [[ "$panel_web_mode" == nginx ]] ||
        { panel_fail '备份的站点模式与环境文件不一致。'; return 1; }
    case "$kind" in
        present) [[ -n "$panel_cert_file" && -n "$panel_key_file" ]] ;;
        absent) [[ -z "$panel_cert_file$panel_key_file" ]] ;;
        *) return 1 ;;
    esac || { panel_fail '备份的证书类型与环境文件不一致。'; return 1; }
    if ((check_origin)); then
        host="$(panel_web_primary_host "$root/panel.env")" && [[ "$panel_domain" == "$host" ]] &&
            [[ "$panel_port" =~ ^[1-9][0-9]{3,4}$ ]] && ((panel_port >= 1024 && panel_port <= 65535)) ||
            { panel_fail '备份的面板域名或回环端口无效。'; return 1; }
        for host in "$panel_admin_domain" "$panel_user_domain"; do
            [[ -z "$host" ]] || panel_valid_domain "$host" || return 1
        done
    fi
    certificate="${panel_cert_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/fullchain.pem}"
    key="${panel_key_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/privkey.pem}"
    # Stream only the fixed site member to the validator, without writing its contents.
    tar -xOzf "$root/panel-web.tar.gz" -- "${panel_web_site#/}" |
        panel_web_check_backup_site "$certificate" "$key" "$check_origin"
)

panel_web_check_backup_keypair() {
    local certificate="$1" key="$2" cert_public key_public
    cert_public="$(openssl x509 -in "$certificate" -noout -pubkey)" &&
        key_public="$(openssl pkey -in "$key" -passin pass: -pubout)" &&
        [[ -n "$cert_public" && "$cert_public" == "$key_public" ]] ||
        { panel_fail '网站备份中的证书与私钥无法配对。'; return 1; }
}

panel_web_verify_archive() {
    local archive="$1" kind="$2"
    # Inspect members without extracting configuration, links or private keys.
    tar --absolute-names --numeric-owner --full-time --quoting-style=escape -tvzf "$archive" |
        awk -v kind="$kind" -v site="${panel_web_site#/}" -v tls="${panel_web_root#/}/letsencrypt/" \
            -v timer="etc/systemd/system/$panel_web_timer" '
            {
                type = substr($1, 1, 1)
                name = $6
                if (type == "d") sub(/\/$/, "", name)
                if (name !~ /^[A-Za-z0-9_.+-][A-Za-z0-9_.+\/-]*$/ ||
                    name ~ /(^|\/)\.\.?($|\/)|\/\/|\/$/ || (name in types)) exit 1
                types[name] = type
                if (type == "l") {
                    if (NF != 8 || $7 != "->") exit 1
                    links[name] = $8
                } else if (NF != 6 || (type != "-" && type != "d")) exit 1
                if (type == "-" && $3 + 0 > 0) regular[name] = 1

                if (kind == "certificate") {
                    if (name != "fullchain.pem" && name != "privkey.pem") exit 1
                } else if (name != site && (kind == "present" ||
                    (name != timer && name != "etc/systemd/system/vasmax2-panel-renew.service" &&
                     name != "etc/vasmax2/panel/renew-certificate.sh" &&
                     name != substr(tls, 1, length(tls) - 1) && index(name, tls) != 1))) exit 1
            }
            function acme_file(stem,    name, dest, prefix, member, version) {
                name = tls "live/vasmax2-panel/" stem ".pem"
                live[name] = 1
                prefix = "../../archive/vasmax2-panel/"
                dest = links[name]
                version = substr(dest, length(prefix) + 1)
                if (index(dest, prefix) != 1 || version !~ ("^" stem "[0-9]+[.]pem$")) return 0
                sub("^" stem, "", version)
                if (generation != "" && version != generation) return 0
                generation = version
                member = tls substr(dest, 7)
                return regular[member] || (stem == "privkey" && (member in links))
            }
            END {
                if (kind == "certificate") {
                    if (!regular["fullchain.pem"] || !regular["privkey.pem"]) exit 1
                } else if (!regular[site] || (kind == "absent" &&
                    (!regular[timer] || !regular["etc/systemd/system/vasmax2-panel-renew.service"] ||
                     !regular["etc/vasmax2/panel/renew-certificate.sh"] ||
                     !regular[tls "renewal/vasmax2-panel.conf"] ||
                     !acme_file("cert") || !acme_file("chain") ||
                     !acme_file("fullchain") || !acme_file("privkey")))) exit 1
                for (name in types) {
                    parent = name
                    while (sub(/\/[^\/]+$/, "", parent)) {
                        if ((parent in types) && types[parent] != "d") exit 1
                    }
                }
                key_dir = tls "archive/vasmax2-panel/"
                for (name in links) {
                    if (name in live) continue
                    # Certbot can link a renewed private key to an earlier version.
                    if (index(name, key_dir) != 1 || substr(name, length(key_dir) + 1) !~ /^privkey[0-9]+[.]pem$/ ||
                        links[name] !~ /^privkey[0-9]+[.]pem$/ || !regular[key_dir links[name]]) exit 1
                }
            }
        ' || { panel_fail "网站备份归档缺项、成员类型不符或证书链接不完整：${archive##*/}。"; return 1; }
}

panel_web_backup() (
    local path before after certificate key header files=()
    panel_web_load "$backup_dir/panel.env" || return 1
    case "$panel_web_mode" in
        nginx) ;;
        external|'') printf '%s\n' 'panel_web=external_or_legacy' >>"$backup_dir/backup-info"; return ;;
        *) panel_fail '备份无法识别面板网站模式，请检查 VASMAX_WEB_MODE。'; return 1 ;;
    esac
    # Administrators may edit a generated site. Only archive the fixed site,
    # and leave the exact content check in place for writes by the installer.
    if ! panel_web_site_owned; then
        owned_file "$panel_web_site" && IFS= read -r header <"$panel_web_site" &&
            [[ "$header" =~ ^'# VasmaX2 managed: '[0-9a-f]{64}$ ]] ||
            { panel_fail '无法备份网站：托管 Nginx 配置归属无法确认。'; return 1; }
        panel_log '备份中保留了管理员修改后的托管 Nginx 配置。'
    fi
    certificate="${panel_cert_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/fullchain.pem}"
    key="${panel_key_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/privkey.pem}"
    files+=("${panel_web_site#/}")
    if [[ -n "$panel_cert_file$panel_key_file" ]]; then
        panel_web_check_paths || { panel_fail '无法备份自备证书，请先核对路径和权限。'; return 1; }
        local snapshots="$backup_dir/panel-web-certificate.tar.gz"
        # Copy resolved files into the private backup, without following archive links.
        local work
        work="$(mktemp -d "$backup_dir/.web-tls.XXXXXXXX")" || return 1
        trap 'rm -f -- "$work/fullchain.pem" "$work/privkey.pem"; rmdir -- "$work"' EXIT
        install -m 0600 -- "$(readlink -f -- "$panel_cert_file")" "$work/fullchain.pem" &&
            install -m 0600 -- "$(readlink -f -- "$panel_key_file")" "$work/privkey.pem" &&
            panel_web_check_backup_keypair "$work/fullchain.pem" "$work/privkey.pem" &&
            tar -C "$work" -czf "$snapshots" fullchain.pem privkey.pem &&
            rm -f -- "$work/fullchain.pem" "$work/privkey.pem" && rmdir -- "$work" || return 1
        trap - EXIT
    else
        path="$panel_web_root/letsencrypt"
        [[ -d "$path" ]] && private_directory "$path" && check_archive_mounts "$path" || return 1
        for path in "$deploy_config/panel/renew-certificate.sh" "/etc/systemd/system/$panel_web_timer" \
            /etc/systemd/system/vasmax2-panel-renew.service; do
            owned_file "$path" || { panel_fail "无法核对网站续期文件：$path"; return 1; }
            files+=("${path#/}")
        done
        before="$(sha256sum -- "$certificate" "$key")" &&
            panel_web_check_backup_keypair "$certificate" "$key" || return 1
        files+=("${panel_web_root#/}/letsencrypt")
    fi
    tar --one-file-system -C / -czf "$backup_dir/panel-web.tar.gz" "${files[@]}" || return 1
    if [[ -n "${before:-}" ]]; then
        after="$(sha256sum -- "$certificate" "$key")" || return 1
        [[ "$before" == "$after" ]] ||
            { panel_fail '备份时网站证书发生更新。请稍后重试。'; return 1; }
    fi
    local custom=absent
    if [[ -n "$panel_cert_file" ]]; then custom=present; fi
    panel_web_verify_backup_site "$backup_dir" "$custom" 1 || return 1
    printf '%s\n' 'panel_web=managed_nginx' "panel_custom_certificate=$custom" \
        'panel_web_config_paired=1' 'panel_web_origin_paired=1' >>"$backup_dir/backup-info"
)
