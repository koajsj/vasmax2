#!/usr/bin/env bash
set -euo pipefail
umask 027

# VasmaX 部署脚本
# 功能：系统检测、依赖安装、Go 二进制下载与校验、systemd 服务配置、卸载清理
readonly SCRIPT_VERSION="1.0.0"
readonly VASMAX_INSTALL_CHANNEL=vasmax2
readonly BINARY_NAME="VasmaX"
readonly INSTALL_PATH="/usr/local/bin/${BINARY_NAME}"
readonly INSTALLER_PATH="/usr/local/bin/install_vasmax.sh"
readonly CONFIG_DIR="/etc/vasmax"
readonly CONFIG_FILE="${CONFIG_DIR}/config.yaml"
readonly LOG_DIR="/var/log/vasmax"
readonly SERVICE_FILE="/etc/systemd/system/VasmaX.service"
readonly TLS_DIR="${CONFIG_DIR}/tls"
readonly LOCK_DIR="/run/vasmax-installer"
readonly CRON_FILE="/etc/cron.d/VasmaX-geodata"
readonly MENU_PATH="/usr/local/bin/vasmax"
readonly BACKUP_DIR="/var/backups/vasmax"
readonly GITHUB_REPO="${VASMAX_RELEASE_REPOSITORY:-koajsj/vasmax2}"
if [[ ! "$GITHUB_REPO" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]]; then
    printf '%s\n' 'Invalid VASMAX_RELEASE_REPOSITORY.' >&2
    exit 2
fi

# --- 颜色输出 ---
red() { echo -e "\033[31m$1\033[0m"; }
green() { echo -e "\033[32m$1\033[0m"; }
yellow() { echo -e "\033[33m$1\033[0m"; }

# --- 系统检测 ---
detect_os() {
    if [[ -f /etc/os-release ]]; then
        OS_TYPE="$(awk -F= '$1 == "ID" {gsub(/"/, "", $2); print $2; exit}' /etc/os-release)"
        OS_VERSION="$(awk -F= '$1 == "VERSION_ID" {gsub(/"/, "", $2); print $2; exit}' /etc/os-release)"
    elif command -v lsb_release &>/dev/null; then
        OS_TYPE="$(lsb_release -si | tr '[:upper:]' '[:lower:]')"
    else
        OS_TYPE="unknown"
    fi

    ARCH="$(uname -m)"
    case "${ARCH}" in
        x86_64|amd64) ARCH="amd64" ;;
        aarch64|arm64) ARCH="arm64" ;;
        *) red "不支持的 CPU 架构: ${ARCH}"; exit 1 ;;
    esac

    echo "系统: ${OS_TYPE} ${OS_VERSION:-} (${ARCH})"
}

# --- 依赖安装 ---
install_deps() {
    echo "安装系统依赖..."
    case "${OS_TYPE}" in
        debian|ubuntu)
            apt-get update -y
            apt-get install -y curl wget jq socat unzip cron
            ;;
        centos|rhel|fedora|rocky|almalinux)
            yum install -y curl wget jq socat unzip cronie
            ;;
        alpine)
            apk add --no-cache curl wget jq socat unzip
            ;;
        *)
            yellow "未知系统类型，请手动安装依赖: curl wget jq socat unzip"
            ;;
    esac
}

# --- 下载并校验，服务继续使用原有版本 ---
download_node_release_file() {
    local url="$1" destination="$2" timeout="$3" limit="$4" status
    if status="$(curl -q -fsSL --proto '=https' --proto-redir '=https' --connect-timeout 10 \
        --max-time "$timeout" --max-filesize "$limit" -o "$destination" -w '%{http_code}' "$url")"; then
        return 0
    fi
    if [[ "$status" == 404 ]]; then
        red "GitHub Release 中找不到 ${url##*/}（HTTP 404）。" >&2
        if [[ "$GITHUB_REPO" == koajsj/vasmax2 ]]; then
            yellow '从 GitHub 拉取 VasmaX2 仓库，按 README 使用 vps quick 入口。同机安装适用于受支持的 systemd Linux VPS。仅节点使用 vps 向导并选择 node。' >&2
        fi
        yellow '如需继续使用 Release 安装，请选择包含同架构程序和 .sha256 文件的版本。' >&2
    else
        red "下载 ${url##*/} 失败（HTTP ${status:-未知}）。请核对网络和 Release 访问权限。" >&2
    fi
    return 1
}

stage_binary() {
    local version="${VASMAX_NODE_RELEASE_TAG:-latest}"
    local pinned_hash="${VASMAX_NODE_SHA256:-}"
    if [[ "$version" != latest && ! "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]]; then
        red "节点发布标签格式无效"
        return 1
    fi
    if [[ -n "$pinned_hash" && ! "$pinned_hash" =~ ^[A-Fa-f0-9]{64}$ ]]; then
        red "独立节点 SHA256 格式无效"
        return 1
    fi
    local asset="${BINARY_NAME}_linux_${ARCH}"
    local artifact_dir="${VASMAX_NODE_ARTIFACT_DIR:-}"
    local download_url sha256_url

    if [[ "${version}" == "latest" ]]; then
        download_url="https://github.com/${GITHUB_REPO}/releases/latest/download/${BINARY_NAME}_linux_${ARCH}"
        sha256_url="${download_url}.sha256"
    else
        download_url="https://github.com/${GITHUB_REPO}/releases/download/${version}/${BINARY_NAME}_linux_${ARCH}"
        sha256_url="${download_url}.sha256"
    fi

    local checksum_file expected_hash actual_hash
    staged_binary="$(mktemp "$(dirname "${INSTALL_PATH}")/.vasmax-install.XXXXXXXX")" || return 1
    if ! checksum_file="$(mktemp)"; then
        rm -f -- "${staged_binary}"
        return 1
    fi
    if [[ -n "${artifact_dir}" ]]; then
        echo "读取本地节点工件 ${asset}..."
        if ! [[ -f "${artifact_dir}/${asset}" && -f "${artifact_dir}/${asset}.sha256" ]] ||
            ! cp -- "${artifact_dir}/${asset}" "${staged_binary}" ||
            ! head -c 8192 -- "${artifact_dir}/${asset}.sha256" > "${checksum_file}"; then
            rm -f -- "${staged_binary}" "${checksum_file}"
            red "本地节点工件及摘要不可读"
            return 1
        fi
    else
        echo "从 GitHub Release 获取 ${asset} 和 SHA256..."
        if ! download_node_release_file "$sha256_url" "$checksum_file" 30 8192 ||
            ! download_node_release_file "$download_url" "$staged_binary" 180 268435456; then
            rm -f -- "$staged_binary" "$checksum_file"
            return 1
        fi
    fi
    echo "校验 SHA256..."
    expected_hash="$(awk 'NR == 1 {print tolower($1)}' "${checksum_file}")"
    rm -f "${checksum_file}"
    if ! [[ "${expected_hash}" =~ ^[0-9a-f]{64}$ ]] ||
        ! actual_hash="$(sha256sum "${staged_binary}" | awk '{print $1}')" ||
        [[ "${expected_hash}" != "${actual_hash}" ]] ||
        [[ -n "$pinned_hash" && "$actual_hash" != "${pinned_hash,,}" ]]; then
        rm -f "${staged_binary}"
        red "SHA256 校验失败，取消安装"
        return 1
    fi
    green "SHA256 校验通过"

    chmod 755 "${staged_binary}" || return 1
    "${staged_binary}" --version >/dev/null
}

install_self_script() {
    local src="${BASH_SOURCE[0]}" tmp_file
    if [[ "${src}" -ef "${INSTALLER_PATH}" ]]; then
        return
    fi
    if [[ -f "${src}" ]]; then
        tmp_file="$(mktemp "$(dirname "${INSTALLER_PATH}")/.vasmax-script.XXXXXXXX")" || return 1
        if ! install -m 700 "${src}" "$tmp_file" || ! mv -fT -- "$tmp_file" "$INSTALLER_PATH"; then
            rm -f -- "$tmp_file"
            return 1
        fi
        green "安装脚本已保存到 ${INSTALLER_PATH}"
    else
        yellow "请保留当前 install.sh 以便后续更新和卸载"
    fi
}

write_config_reference() {
    if [[ -x "${INSTALL_PATH}" ]]; then
        "${INSTALL_PATH}" -c "${CONFIG_FILE}" --write-config-reference >/dev/null 2>&1 \
            && green "配置参考文件已生成: ${CONFIG_DIR}/config.reference.yaml" \
            || yellow "配置参考文件生成失败，可稍后运行: ${INSTALL_PATH} --write-config-reference"
    fi
}

private_directory() {
    local path="$1" mode
    if [[ ! -e "$path" && ! -L "$path" ]]; then
        install -d -m 0700 -- "$path" || return 1
    fi
    [[ -d "$path" && ! -L "$path" && "$(stat -c %u -- "$path")" == 0 ]] || return 1
    mode="$(stat -c %a -- "$path")" || return 1
    (( (8#$mode & 077) == 0 ))
}

lock_installation() {
    if ! command -v flock >/dev/null || ! private_directory "$LOCK_DIR"; then
        red "需要 flock 和安全的 ${LOCK_DIR} 以锁定安装"
        return 1
    fi
    exec 9>"$LOCK_DIR/lock"
    if ! flock -n 9; then
        red "已存在 VasmaX 安装、升级或卸载操作"
        return 1
    fi
}

find_node_service() {
    node_service=0
    [[ "$OS_TYPE" != alpine ]] || return 0

    local unit_path command
    unit_path="$(systemctl show VasmaX.service --property=FragmentPath --value)" || return 1
    if [[ -z "$unit_path" && ! -e "$SERVICE_FILE" && ! -L "$SERVICE_FILE" ]]; then
        return 0
    fi
    if [[ "$unit_path" != "$SERVICE_FILE" || ! -f "$unit_path" || -L "$unit_path" ]] ||
        [[ "$(stat -c %u -- "$unit_path")" != 0 ]] ||
        ! grep -Eq '^ExecStart=/usr/local/bin/VasmaX([[:space:]]|$)' "$unit_path"; then
        red "无法确认 VasmaX.service 属于此安装，保留原服务"
        return 1
    fi
    command="$(systemctl show VasmaX.service --property=ExecStart --value)" || return 1
    if [[ "$command" != *'path=/usr/local/bin/VasmaX ;'* ]]; then
        red "VasmaX.service 实际启动命令与安装路径不符"
        return 1
    fi
    node_service=1
}

check_install_paths() {
    local expected_binary="${1:-}" file cron_mode
    for file in "$INSTALL_PATH" "$INSTALLER_PATH" "$MENU_PATH" "$CRON_FILE"; do
        if [[ -L "$file" || ( -e "$file" && ( ! -f "$file" || "$(stat -c %u -- "$file")" != 0 ) ) ]]; then
            red "保留未确认归属的路径：$file"
            return 1
        fi
    done
    if [[ -e "$INSTALLER_PATH" ]] && ! grep -Fq '# VasmaX 部署脚本' "$INSTALLER_PATH"; then
        red "保留非 VasmaX 安装脚本：$INSTALLER_PATH"
        return 1
    fi
    if [[ -e "$MENU_PATH" ]] && ! grep -Fxq '/usr/local/bin/VasmaX --menu "$@"' "$MENU_PATH"; then
        red "保留非 VasmaX 菜单：$MENU_PATH"
        return 1
    fi
    if [[ -e "$CRON_FILE" ]]; then
        if ! cron_mode="$(stat -c %a -- "$CRON_FILE")" || (( (8#$cron_mode & 022) != 0 )) ||
            ! cmp -s -- "$CRON_FILE" <(geodata_cron_content); then
            red "保留未确认归属或权限不安全的计划任务：$CRON_FILE"
            return 1
        fi
    fi
    find_node_service || return 1
    if [[ -f "$INSTALL_PATH" && "$node_service" -eq 0 && ! -f "$INSTALLER_PATH" && ! -f "$MENU_PATH" ]]; then
        if [[ -z "$expected_binary" ]] || ! cmp -s -- "$expected_binary" "$INSTALL_PATH"; then
            red "无法确认现有二进制属于 VasmaX：$INSTALL_PATH"
            return 1
        fi
    fi
}

node_service_content() {
    cat << 'EOF'
# Managed by VasmaX.
[Unit]
Description=VasmaX - Proxy Node Manager
After=network.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
ExecStart=/usr/local/bin/VasmaX -c /etc/vasmax/config.yaml
Restart=on-failure
RestartSec=10
UMask=0027
NoNewPrivileges=yes
PrivateTmp=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
LimitNOFILE=65535

[Install]
WantedBy=multi-user.target
EOF
}

setup_service() {
    if [[ "$OS_TYPE" == alpine ]]; then
        yellow "Alpine 的 OpenRC 服务由部署者管理"
        return 0
    fi
    if [[ "$node_service" -eq 1 ]]; then
        yellow "保留现有 ${SERVICE_FILE}"
        return 0
    fi

    local unit_tmp
    unit_tmp="$(mktemp "$(dirname "$SERVICE_FILE")/.vasmax-unit.XXXXXXXX")" || return 1
    node_service_content > "$unit_tmp" || { rm -f -- "$unit_tmp"; return 1; }
    if ! chmod 0644 "$unit_tmp" || ! sync -- "$unit_tmp" || ! mv -fT -- "$unit_tmp" "$SERVICE_FILE"; then
        rm -f -- "$unit_tmp"
        return 1
    fi
    created_service=1
    sync -- "${SERVICE_FILE%/*}" || return 1
    systemctl daemon-reload || return 1
    if [[ "${VASMAX_DEFER_NODE_START:-0}" != 1 ]]; then systemctl enable VasmaX.service || return 1; fi
}

install_menu_alias() {
    [[ ! -f "$MENU_PATH" ]] || return 0
    local menu_tmp
    menu_tmp="$(mktemp "${MENU_PATH%/*}/.vasmax-menu.XXXXXXXX")" || return 1
    if ! cat > "$menu_tmp" << 'ALIAS'
#!/usr/bin/env bash
/usr/local/bin/VasmaX --menu "$@"
ALIAS
    then
        rm -f -- "$menu_tmp"
        return 1
    fi
    if ! chmod 0755 "$menu_tmp" || ! sync -- "$menu_tmp" || ! mv -fT -- "$menu_tmp" "$MENU_PATH"; then
        rm -f -- "$menu_tmp"
        return 1
    fi
    sync -- "${MENU_PATH%/*}"
}

geodata_cron_content() {
    cat << 'EOF'
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
0 4 * * * root /usr/local/bin/VasmaX -c /etc/vasmax/config.yaml --update-geodata >> /var/log/vasmax/geodata-update.log 2>&1
EOF
}

install_geodata_cron() {
    if [[ "${OS_TYPE}" == "alpine" ]]; then
        yellow "Alpine 环境跳过 GeoData 自动更新 cron"
        return 0
    fi
    if [[ ! -x "${INSTALL_PATH}" ]]; then
        yellow "未找到 ${INSTALL_PATH}，跳过 GeoData 自动更新 cron"
        return 0
    fi
    if [[ ! -e /etc/cron.d && ! -L /etc/cron.d ]]; then
        yellow "此主机没有 /etc/cron.d，未安装 GeoData 自动更新。可在 vasmax 的核心管理中手动更新。"
        return 0
    fi
    local log_path="$LOG_DIR/geodata-update.log" log_mode dir mode
    for dir in /etc /etc/cron.d /var /var/log "$LOG_DIR"; do
        if [[ ! -d "$dir" || -L "$dir" || "$(stat -c %u -- "$dir")" != 0 ]] ||
            ! mode="$(stat -c %a -- "$dir")" || (( (8#$mode & 022) != 0 )); then
            red "GeoData 定时任务所用目录必须仅由 root 写入：$dir"
            return 1
        fi
    done
    if [[ -e "$log_path" || -L "$log_path" ]]; then
        if [[ ! -f "$log_path" || -L "$log_path" || "$(stat -c '%u:%h' -- "$log_path")" != 0:1 ]] ||
            ! log_mode="$(stat -c %a -- "$log_path")" || (( (8#$log_mode & 022) != 0 )); then
            red "GeoData 日志必须是 root 独占的普通文件：$log_path"
            return 1
        fi
    fi
    if [[ -e "$CRON_FILE" || -L "$CRON_FILE" ]]; then
        [[ -f "$CRON_FILE" && ! -L "$CRON_FILE" ]] && cmp -s -- "$CRON_FILE" <(geodata_cron_content)
        return
    fi
    local cron_tmp
    cron_tmp="$(mktemp /etc/cron.d/.vasmax-cron.XXXXXXXX)" || return 1
    if ! geodata_cron_content > "$cron_tmp" || ! chmod 644 "$cron_tmp" ||
        ! sync -- "$cron_tmp" || ! mv -fT -- "$cron_tmp" "$CRON_FILE"; then
        rm -f -- "$cron_tmp"
        return 1
    fi
    sync -- /etc/cron.d || return 1
    green "已安装 GeoData 自动更新任务（每天 04:00）"
}

# --- 写入默认配置 ---
write_default_config() {
    local destination="${1:-$CONFIG_FILE}"
    cat > "$destination" << YAML || return 1
# VasmaX 主配置文件，可由 vasmax 菜单自动更新。
# 完整字段说明见同目录 config.reference.yaml；请勿在此文件保存重要手写注释。
standalone: true
log:
  level: info
  file_path: /var/log/vasmax/VasmaX.log
audit:
  enabled: true
  file_path: /var/log/vasmax/audit.log
  max_size: 50
  max_files: 3
lang: zh
protocols: []
core_type: dual
monitoring_enabled: true
subscription:
  dns_mode: auto
  test_url: https://www.gstatic.com/generate_204
nginx:
  long_connection_timeout: 86400s
sync:
  empty_users_apply_threshold: 3
  min_pull_interval_seconds: 30
  min_push_interval_seconds: 30
connection:
  keepalive_mode: auto
  keepalive_idle_seconds: 8
  keepalive_interval_seconds: 8
  keepalive_probes: 3
  websocket_heartbeat_seconds: 8
YAML
    chmod 600 "$destination"
}

# --- 初始化目录 ---
init_dirs() {
    if ! private_directory "$CONFIG_DIR" || ! private_directory "$LOG_DIR"; then
        red "配置和日志目录必须归 root 所有且不可由其他账号读取"
        return 1
    fi
    mkdir -p "${CONFIG_DIR}/xray/conf" "${CONFIG_DIR}/sing-box/conf/config" || return 1
    mkdir -p "${CONFIG_DIR}/subscribe" "${CONFIG_DIR}/subscribe_local" "${CONFIG_DIR}/subscribe_remote" || return 1
    if ! private_directory "$TLS_DIR" || ! private_directory "${CONFIG_DIR}/cache"; then
        red "TLS 与计量缓存目录必须归 root 所有且不可由其他账号读取"
        return 1
    fi

    if [[ -L "$CONFIG_FILE" || ( -e "$CONFIG_FILE" && ! -f "$CONFIG_FILE" ) ]]; then
        red "保留非普通配置文件：$CONFIG_FILE"
        return 1
    fi
    if [[ -f "$CONFIG_FILE" ]]; then
        yellow "保留当前配置 ${CONFIG_FILE}"
    else
        write_default_config
    fi
}

cleanup_vasmax_nginx_configs() {
    local conf_dir="/etc/nginx/conf.d"
    [[ -d "${conf_dir}" ]] || return 0

    local removed=0
    shopt -s nullglob
    for conf in "${conf_dir}"/*.conf; do
        if [[ -f "$conf" && ! -L "$conf" ]] && grep -Fxq -- "# Managed by VasmaX. Safe to remove when uninstalling VasmaX." "${conf}" 2>/dev/null; then
            rm -f -- "${conf}"
            removed=$((removed + 1))
        fi
    done
    shopt -u nullglob

    if [[ "${removed}" -gt 0 ]]; then
        yellow "已清理 ${removed} 个 VasmaX Nginx 配置文件"
        if command -v nginx &>/dev/null; then
            nginx -t &>/dev/null && systemctl reload nginx 2>/dev/null || true
        fi
    fi
}

cleanup_vasmax_iptables_rules() {
    command -v iptables &>/dev/null || return 0
    local table chain line
    local -a args
    for table in filter nat; do
        case "$table" in
            filter) chain=INPUT ;;
            nat) chain=PREROUTING ;;
        esac
        while IFS= read -r line; do
            [[ "$line" == "-A $chain "* && " $line " == *" --comment vasmax-managed "* ]] || continue
            read -r -a args <<< "$line"
            iptables -w 3 -t "$table" -D "$chain" "${args[@]:2}" || true
        done < <(iptables -w 3 -t "$table" -S "$chain" 2>/dev/null | sed 's/--comment "vasmax-managed"/--comment vasmax-managed/g')
    done
}

remove_managed_core() {
    local unit="$1" executable="$2" unit_path command
    unit_path="$(systemctl show "$unit" --property=FragmentPath --value)" || return 1
    [[ -n "$unit_path" ]] || return 0
    command="$(systemctl show "$unit" --property=ExecStart --value)" || return 1
    if [[ "$unit_path" != "/etc/systemd/system/$unit" || ! -f "$unit_path" || -L "$unit_path" ]] ||
        [[ "$(stat -c %u -- "$unit_path")" != 0 ]] ||
        [[ "$command" != *"path=$executable ;"* ]] ||
        ! { grep -Fq -- "ExecStart=$executable run " "$unit_path" || grep -Fq -- "ExecStart=\"$executable\" run " "$unit_path"; }; then
        yellow "保留未确认属于 VasmaX 的核心服务：$unit"
        return 0
    fi
    systemctl stop "$unit"
    systemctl disable "$unit"
    rm -f -- "$unit_path" "$executable"
}

archive_default_data() {
    local backup name
    local -a paths=()
    for name in "${CONFIG_DIR#/}" "${LOG_DIR#/}"; do
        if [[ -d "/$name" && ! -L "/$name" ]]; then
            paths+=("$name")
        elif [[ -e "/$name" || -L "/$name" ]]; then
            red "保留非普通项目目录：/$name"
            return 1
        fi
    done
    [[ "${#paths[@]}" -gt 0 ]] || return 0

    if ! private_directory "$BACKUP_DIR"; then
        red "恢复目录无效：$BACKUP_DIR"
        return 1
    fi
    backup="$(mktemp "$BACKUP_DIR/node-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")"
    chmod 0600 "$backup"
    if ! tar -C / -czf "$backup" "${paths[@]}" || ! tar -tzf "$backup" >/dev/null; then
        rm -f -- "$backup"
        red "恢复归档失败，保留节点数据"
        return 1
    fi
    (cd -- "$BACKUP_DIR" && sha256sum -- "${backup##*/}" > "${backup##*/}.sha256")
    chmod 0600 "${backup}.sha256"
    sync "$backup" "${backup}.sha256" "$BACKUP_DIR"
    green "已保留权限受限的节点恢复归档：$backup"
}

# --- 卸载 ---
uninstall() {
    detect_os
    check_install_paths
    if [[ -e "$INSTALL_PATH" && "$node_service" -ne 1 ]]; then
        red "没有可核对的 VasmaX systemd 服务，已保留程序及数据：$INSTALL_PATH"
        return 1
    fi
    if [[ "${1:-}" == --purge && "$OS_TYPE" == alpine ]]; then
        red "请先由部署者停止 OpenRC 中的相关进程，再单独备份和清理节点数据"
        return 1
    fi

    if [[ "${1:-}" == --purge ]]; then
        if ! command -v findmnt >/dev/null || ! findmnt -rn -o TARGET |
            awk -v conf="$CONFIG_DIR" -v logs="$LOG_DIR" '
                $0 == conf || $0 == logs || index($0, conf "/") == 1 || index($0, logs "/") == 1 { found = 1 }
                END { exit found }
            '; then
            red "配置或日志目录含挂载点，须单独备份和清理"
            return 1
        fi
    fi

    if [[ "$node_service" -eq 1 ]]; then
        systemctl stop VasmaX.service
        systemctl disable VasmaX.service
    fi
    if [[ "$OS_TYPE" != alpine ]]; then
        remove_managed_core xray.service /usr/local/xray-core/xray
        remove_managed_core sing-box.service /usr/local/sing-box/sing-box
    fi

    if [[ "${1:-}" == --purge ]]; then
        local unit state
        for unit in xray.service sing-box.service; do
            state="$(systemctl show "$unit" --property=ActiveState --value)"
            if [[ "$state" != inactive && "$state" != failed ]]; then
                red "无法确认 $unit 已停止，保留节点配置和 WAL"
                return 1
            fi
        done
        archive_default_data
        rm -rf --one-file-system -- "$CONFIG_DIR" "$LOG_DIR"
    else
        yellow "保留配置、日志、WAL 和历史回滚文件"
    fi

    rm -f -- "$INSTALL_PATH" "$INSTALLER_PATH" "$MENU_PATH" "$CRON_FILE"
    if [[ "$node_service" -eq 1 ]]; then
        rm -f -- "$SERVICE_FILE"
        systemctl daemon-reload
    fi
    cleanup_vasmax_iptables_rules
    cleanup_vasmax_nginx_configs
    green "已卸载 VasmaX 并保留共享服务、未标记规则和 sysctl 设置"
}

# --- 主菜单 ---
show_menu() {
    echo ""
    green "VasmaX 部署脚本 v${SCRIPT_VERSION}"
    echo "─────────────────────────────"
    echo " 1. 安装/修复 VasmaX"
    echo " 2. 更新 VasmaX"
    echo " 3. 卸载 VasmaX"
    echo " 0. 退出"
    echo ""
    yellow "安装完成后的协议、证书、启动/停止、日志等操作请运行: vasmax"
    echo ""
    read -rp "请选择 [0-3]: " choice

    case "${choice}" in
        1) do_install ;;
        2) do_update ;;
        3)
            echo "1) 保留配置卸载  2) 完全清除（含配置和数据）"
            read -rp "选择 [1-2]: " uninstall_choice
            case "${uninstall_choice}" in
                2) uninstall "--purge" ;;
                *) uninstall ;;
            esac
            ;;
        0) exit 0 ;;
        *) red "无效选择" ;;
    esac
}

do_install() {
    detect_os
    check_install_paths
    if [[ -e "$INSTALL_PATH" ]]; then
        if [[ "$OS_TYPE" != alpine && "$node_service" -ne 1 ]]; then
            red "无法确认 VasmaX 的 systemd 服务，请先按部署文档核对"
            return 1
        fi
        install_node_binary update
    else
        install_deps
        install_node_binary install
    fi
}

do_update() {
    detect_os
    check_install_paths
    if [[ ! -x "$INSTALL_PATH" ]]; then
        red "找不到现有节点二进制，请选择安装"
        return 1
    fi
    if [[ "$OS_TYPE" != alpine && "$node_service" -ne 1 ]]; then
        red "无法确认 VasmaX 的 systemd 服务，请先按部署文档核对"
        return 1
    fi
    install_node_binary update
}

install_node_binary() (
    local action="$1" staged_binary="" backup_file="" was_active=0 stopped=0 replaced=0 created_service=0 candidate_started=0 state
    finish_installation() {
        local rc=$? restore error=0
        trap - EXIT
        if [[ "$rc" -ne 0 && "$candidate_started" -eq 1 ]]; then
            systemctl stop VasmaX.service || red "无法确认新节点已停止，请先核对服务状态。"
            red "新节点可能已写入状态。请核对配置和 WAL 兼容性后恢复。原二进制备份：${backup_file:-无}"
            exit "$rc"
        fi
        if [[ "$rc" -ne 0 && ( "$stopped" -eq 1 || "$replaced" -eq 1 || "$created_service" -eq 1 ) ]]; then
            red "安装未完成，正在恢复原状态"
            if [[ "$OS_TYPE" != alpine && ( "$was_active" -eq 1 || "$created_service" -eq 1 ) ]]; then
                systemctl stop VasmaX.service || error=1
            fi
            if [[ "$replaced" -eq 1 && "$error" -eq 0 ]]; then
                if [[ -n "$backup_file" ]]; then
                    if ! restore="$(mktemp "$(dirname "$INSTALL_PATH")/.vasmax-restore.XXXXXXXX")" ||
                        ! { cp -p -- "$backup_file" "$restore" && mv -fT -- "$restore" "$INSTALL_PATH"; }; then
                        [[ -z "${restore:-}" ]] || rm -f -- "$restore"
                        error=1
                    fi
                else
                    rm -f -- "$INSTALL_PATH" || error=1
                fi
            fi
            if [[ "$created_service" -eq 1 && "$error" -eq 0 ]]; then
                systemctl disable VasmaX.service &&
                    rm -f -- "$SERVICE_FILE" &&
                    systemctl daemon-reload || error=1
            elif [[ "$was_active" -eq 1 && "$error" -eq 0 ]]; then
                systemctl start VasmaX.service || error=1
            fi
            if [[ "$error" -ne 0 ]]; then
                red "自动恢复未完成。请保留面板和节点账本并检查服务。原二进制备份：${backup_file:-无}"
            else
                yellow "已恢复旧二进制和原服务状态"
            fi
        fi
        [[ -z "$staged_binary" ]] || rm -f -- "$staged_binary"
        exit "$rc"
    }
    trap finish_installation EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    stage_binary || return 1
    init_dirs || return 1
    if [[ "$node_service" -eq 1 ]]; then
        state="$(systemctl show VasmaX.service --property=ActiveState --value)" || return 1
        case "$state" in
            active) was_active=1 ;;
            inactive|failed) ;;
            *) red "VasmaX 服务状态为 ${state:-未知}，请等待服务状态稳定后再执行安装"; return 1 ;;
        esac
    fi
    if [[ -f "$INSTALL_PATH" ]]; then
        backup_file="$(mktemp "${INSTALL_PATH}.bak.$(date -u +%Y%m%dT%H%M%SZ).XXXXXXXX")" || return 1
        cp -p -- "$INSTALL_PATH" "$backup_file" || return 1
        green "已备份旧二进制：$backup_file"
    fi
    if [[ "$was_active" -eq 1 ]]; then
        stopped=1
        systemctl stop VasmaX.service || return 1
    fi
    replaced=1
    mv -fT -- "$staged_binary" "$INSTALL_PATH" || return 1
    if [[ "$action" == install ]]; then
        setup_service || return 1
    fi
    install_self_script || return 1
    install_menu_alias || return 1
    write_config_reference
    install_geodata_cron || return 1
    if [[ "$OS_TYPE" != alpine && "${VASMAX_DEFER_NODE_START:-0}" != 1 && ( "$was_active" -eq 1 || "$created_service" -eq 1 ) ]]; then
        candidate_started=1
        systemctl start VasmaX.service || return 1
        systemctl is-active --quiet VasmaX.service || return 1
    fi
    green "节点二进制已安装或更新，原停止状态保持不变"
)

# --- 入口 ---
main() {
    if [[ $EUID -ne 0 ]]; then
        red "请使用 root 用户运行此脚本"
        exit 1
    fi

    if [[ "${1:-}" == vps ]]; then
        shift
        local deploy_entry
        deploy_entry="$(dirname -- "${BASH_SOURCE[0]}")/deploy/vps.sh"
        if [[ ! -f "$deploy_entry" ]]; then
            deploy_entry=/var/lib/vasmax2/current/deploy/vps.sh
        fi
        [[ -f "$deploy_entry" ]] || { red '请从已审阅的 VasmaX2 源码目录调用 install.sh vps。'; return 1; }
        exec bash "$deploy_entry" "$@"
    fi

    lock_installation

    local source_state=/var/lib/vasmax2 source_mode=
    if [[ -e "$source_state/transaction" || -L "$source_state/transaction" ]]; then
        red '源码部署事务未完成，请先使用 install.sh vps recover。'
        return 1
    fi
    if [[ ! -e "$source_state/uninstalled" && -f "$source_state/current/deploy-mode" ]]; then
        IFS= read -r source_mode < "$source_state/current/deploy-mode" || return 1
        case "$source_mode" in
            node|all) red '当前节点使用源码部署。请使用 install.sh vps 管理安装、更新和卸载。'; return 1 ;;
        esac
    fi

    case "${1:-}" in
        install) do_install ;;
        update) do_update ;;
        uninstall) uninstall "${2:-}" ;;
        *) show_menu ;;
    esac
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    VASMAX_DEFER_NODE_START=0
    main "$@"
fi
