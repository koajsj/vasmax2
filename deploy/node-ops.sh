#!/usr/bin/env bash
# Sourced by deploy/vps.sh. Keep the original VasmaX paths and service entry points.
node_units=(VasmaX.service xray.service sing-box.service)
node_binaries=("$INSTALL_PATH" /usr/local/xray-core/xray /usr/local/sing-box/sing-box)
node_stamps=("$CONFIG_DIR/flow-xray/binary.sha256" "$CONFIG_DIR/flow-singbox/binary.sha256")
node_runtime_paths=(
    "$INSTALL_PATH" "$INSTALLER_PATH" "$MENU_PATH" "$CRON_FILE" "$SERVICE_FILE"
    "${node_binaries[1]}" "${node_binaries[2]}" "${node_stamps[@]}"
    /etc/systemd/system/xray.service /etc/systemd/system/sing-box.service
)
node_include=(etc/vasmax var/log/vasmax usr/local/xray-core/geodata)
node_config_input=
node_resume_artifacts=
node_bootstrap_tool=

node_unit_owned() {
    local index="$1" path executable command
    path="$(systemctl show "${node_units[index]}" --property=FragmentPath --value)" || return 2
    if [[ -z "$path" && ! -e "/etc/systemd/system/${node_units[index]}" && ! -L "/etc/systemd/system/${node_units[index]}" ]]; then
        return 1
    fi
    executable="${node_binaries[index]}"
    [[ "$path" == "/etc/systemd/system/${node_units[index]}" ]] && owned_file "$path" &&
        { grep -Fq -- "ExecStart=$executable " "$path" || grep -Fq -- "ExecStart=\"$executable\" " "$path"; } || return 2
    command="$(systemctl show "${node_units[index]}" --property=ExecStart --value)" || return 2
    [[ "$command" == *"path=$executable ;"* ]] || return 2
    if ((index == 0)) &&
        [[ "$command" != *"argv[]=$executable -c $CONFIG_FILE ;"* && "$command" != *"argv[]=$executable ;"* ]]; then
        return 2
    fi
}

# Only binaries absent in the sealed pre-install state can be attributed to
# a partial first installation by comparing them to its verified artifacts.
node_resume_artifact() {
    local index="$1" slot binary
    [[ -n "$node_resume_artifacts" ]] || return 1
    case "$index" in
        0) slot=0; binary="VasmaX_linux_$ARCH" ;;
        1) slot=5; binary="VasmaX2_flow_xray_linux_$ARCH" ;;
        2) slot=6; binary="VasmaX2_flow_sbox_linux_$ARCH" ;;
    esac
    grep -Fxq 'absent disabled' "$backup_dir/node-runtime/service-$index" &&
        [[ ! -e "$backup_dir/node-runtime/file-$slot" && ! -L "$backup_dir/node-runtime/file-$slot" ]] || return 1
    printf '%s\n' "$node_resume_artifacts/$binary"
}

node_preflight() {
    local index status path parent permissions expected manager
    manager="$(node_resume_artifact 0 || :)"
    check_install_paths "$manager" || return 1
    for index in 0 1 2; do
        status=0
        node_unit_owned "$index" || status=$?
        ((status < 2)) || { die "无法确认 ${node_units[index]} 的归属。"; return 1; }
        path="${node_binaries[index]}"
        parent="$(dirname -- "$path")"
        if [[ -e "$parent" || -L "$parent" ]]; then
            [[ -d "$parent" && ! -L "$parent" && "$(stat -c %u "$parent")" == 0 ]] ||
                { die "节点程序目录不安全：$parent"; return 1; }
            permissions="$(stat -c %a "$parent")" || return 1
            (( (8#$permissions & 022) == 0 )) || { die "节点程序目录权限过宽：$parent"; return 1; }
        fi
        if [[ -e "$path" || -L "$path" ]]; then
            owned_file "$path" || { die "程序文件不安全：$path"; return 1; }
            expected="$(node_resume_artifact "$index" || :)"
            if [[ -n "$expected" ]]; then
                cmp -s -- "$expected" "$path" ||
                    { die "续装发现程序与事务工件不同，保留现有文件：$path"; return 1; }
            elif ((status == 1)) && [[ -z "$old_revision" ]]; then
                die "现有程序缺少可验证的服务归属：$path"
                return 1
            fi
        fi
    done
    if [[ -f "$INSTALL_PATH" && ! -e "$SERVICE_FILE" && -z "$manager" ]]; then
        die '现有节点没有可验证的 systemd 服务。'
        return 1
    fi
    for path in "$CONFIG_DIR" "$LOG_DIR" "${node_stamps[0]%/*}" "${node_stamps[1]%/*}"; do
        if [[ -e "$path" || -L "$path" ]]; then
            private_directory "$path" || { die "节点状态目录权限过宽：$path"; return 1; }
        fi
    done
    if [[ -e "$CONFIG_FILE" || -L "$CONFIG_FILE" ]]; then
        secret_file "$CONFIG_FILE" || { die '现有节点配置需要 root 所有且限制读取。'; return 1; }
        if [[ -n "$node_config" ]]; then
            [[ "$node_config" == /* ]] && secret_file "$node_config" ||
                { die '节点配置必须是 root 私有的绝对路径。'; return 1; }
            cmp -s -- "$node_config" "$CONFIG_FILE" ||
                { die '已有节点配置，请通过原 vasmax 菜单单独修改。'; return 1; }
        fi
    elif [[ -n "$node_config" ]]; then
        [[ "$node_config" == /* ]] && secret_file "$node_config" ||
            { die '节点配置必须是 root 私有的绝对路径。'; return 1; }
        node_config_input="$node_config"
    fi
}

node_reload_initial_manager_unit() {
    if node_resume_artifact 0 >/dev/null && [[ -e "$SERVICE_FILE" || -L "$SERVICE_FILE" ]]; then
        # The unit can have been published just before daemon-reload.
        owned_file "$SERVICE_FILE" && cmp -s -- "$SERVICE_FILE" <(node_service_content) ||
            { die '发现与首次安装不符的 VasmaX 服务文件，保留现有配置。'; return 1; }
        systemctl daemon-reload
    fi
}

node_prepare_initial_resume() {
    local artifact_dir="$candidate/node-artifacts"
    node_artifacts_verify "$artifact_dir" || return 1
    if ((node_switched)); then
        node_resume_artifacts="$artifact_dir"
        node_reload_initial_manager_unit || return 1
    fi
    node_preflight && node_check_lease_target "$candidate"
}

node_import_digest() {
    local path="$1"
    secret_file "$path" && [[ -s "$path" && "$(stat -c %s -- "$path")" -le 1048576 ]] || return 1
    sha256sum < "$path" | awk '{print $1}'
}

node_verify_config_intent() {
    local saved="$pending/import-node.yaml"
    if ((!has_node)); then return 0; fi
    case "$node_config_intent" in
        explicit|empty)
            [[ "$node_config_digest" =~ ^[0-9a-f]{64}$ && "$(node_import_digest "$saved")" == "$node_config_digest" ]] ||
                { die '待恢复节点配置缺失或与事务摘要不同。'; return 1; }
            if [[ -n "$node_config" ]]; then
                [[ "$node_config_intent" == explicit && "$node_config" == /* &&
                    "$(node_import_digest "$node_config")" == "$node_config_digest" ]] ||
                    { die '指定的配置与首次安装事务不一致。'; return 1; }
            fi
            local started="$pending/node-may-have-written-wal"
            node_config_input="$saved"
            if [[ "$node_config_intent" == explicit && ( -e "$started" || -L "$started" ) ]] &&
                ((resume_initialization && node_switched)); then
                # A started manager may save panel-provided listener settings.
                # Keep that config and the original import snapshot separately.
                secret_file "$started" && cmp -s -- "$started" "$backup_dir/mode" &&
                    node_import_digest "$CONFIG_FILE" >/dev/null ||
                    { die '节点可能已启动，但其检查点或当前配置无法核对，保留现场。'; return 1; }
                node_config_input="$CONFIG_FILE"
            elif [[ -e "$CONFIG_FILE" || -L "$CONFIG_FILE" ]]; then
                secret_file "$CONFIG_FILE" && cmp -s -- "$saved" "$CONFIG_FILE" ||
                    { die '已安装节点配置与事务不同，保留现场。'; return 1; }
            fi
            node_config=
            ;;
        existing)
            [[ -z "$node_config" ]] && secret_file "$CONFIG_FILE" ||
                { die '原有节点配置缺失或不应在恢复时重新指定。'; return 1; }
            ;;
        bootstrap)
            ((has_panel && init_panel)) && [[ -z "$node_config" ]] ||
                { die '本机节点登记只适用于首次面板安装，且不能替换事务中的登记意图。'; return 1; }
            ;;
        *)
            die '事务缺少可信节点配置意图，请保留待恢复记录并人工核对。'
            return 1
            ;;
    esac
}

node_bootstrap_preflight() {
    local explicit="${node_bootstrap_protocol}${node_bootstrap_port}${node_bootstrap_name}" transport listeners
    if ((!has_node || !init_panel)) || [[ "$panel_web_mode" != nginx || -n "$node_config" || -e "$CONFIG_FILE" || -e "$SERVICE_FILE" ]]; then
        [[ -z "$explicit" ]] || die '自动登记仅适用于托管 HTTPS 的全新同机安装。'
        return
    fi
    if ((skip_node_bootstrap)); then
        [[ -z "$explicit" ]] || die '选择跳过初始化时不能指定 VPN 协议、端口或名称。'
        message '本机按独立空配置启动，可在面板登记节点后接入。'
        return
    fi
    if [[ -t 0 && -z "$node_bootstrap_protocol" ]]; then
        printf 'VPN 协议 [hysteria2/anytls，默认 hysteria2，输入 skip 跳过]：' >&2
        IFS= read -r node_bootstrap_protocol || return 1
        if [[ "$node_bootstrap_protocol" == skip ]]; then
            [[ -z "$explicit" ]] || die '已指定 VPN 端口或名称，请选择协议或去掉这些参数。'
            node_bootstrap_protocol=
            return
        fi
    fi
    node_bootstrap_protocol="${node_bootstrap_protocol:-hysteria2}"
    case "$node_bootstrap_protocol" in
        hysteria2) transport=udp ;;
        anytls) transport=tcp ;;
        *) die '请选择 hysteria2 或 anytls。'; return 1 ;;
    esac
    node_bootstrap_port="${node_bootstrap_port:-8443}"
    node_bootstrap_name="${node_bootstrap_name:-本机 VPN}"
    [[ "$node_bootstrap_port" =~ ^[1-9][0-9]{3,4}$ ]] &&
        ((node_bootstrap_port >= 1024 && node_bootstrap_port <= 65535)) &&
        [[ "$node_bootstrap_port" != 3306 && "$node_bootstrap_port" != 6379 && "$node_bootstrap_port" != "$panel_port" ]] ||
        { die 'VPN 端口需为 1024–65535 且不能占用数据库、Redis 和面板端口。'; return 1; }
    if [[ "$node_bootstrap_name" =~ [[:cntrl:]] ]] ||
        ! python3 -c 'import sys; sys.exit(len(sys.argv[1]) > 64)' "$node_bootstrap_name"; then
        die '节点名称过长或包含控制字符。'
        return 1
    fi
    if [[ "$transport" == udp ]]; then
        listeners="$(ss -H -lun "sport = :$node_bootstrap_port")" || return 1
    else
        listeners="$(ss -H -ltn "sport = :$node_bootstrap_port")" || return 1
    fi
    [[ -z "$listeners" ]] || { die "已有服务使用 $node_bootstrap_port/$transport。"; return 1; }
    message "网站需要 80/tcp、443/tcp，VPN 需要 $node_bootstrap_port/$transport。请在当前防火墙与云安全组按需放行。"
}

node_save_bootstrap() {
    [[ -n "$node_bootstrap_protocol" ]] || return 0
    local key_id secret
    IFS= read -r key_id </proc/sys/kernel/random/uuid || return 1
    secret="$(openssl rand -hex 32)" || return 1
    printf '%s\n' "$key_id" "$node_bootstrap_protocol" "$node_bootstrap_port" "$node_bootstrap_name" "$secret" >"$pending/node-bootstrap.new" &&
        atomic_file "$pending/node-bootstrap.new" "$pending/node-bootstrap" 0600 &&
        rm -f -- "$pending/node-bootstrap.new"
}

node_provision_local() {
    [[ -e "$pending/node-bootstrap" ]] || return 0
    local -a settings=()
    local cert key config="$pending/node-config.yaml" secret="$CONFIG_DIR/panel-node.key"
    secret_file "$pending/node-bootstrap" && mapfile -t settings <"$pending/node-bootstrap" &&
        ((${#settings[@]} == 5)) || return 1

    panel_web_load || return 1
    cert="${panel_cert_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/fullchain.pem}"
    key="${panel_key_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/privkey.pem}"
    [[ -r "$cert" && -r "$key" ]] || { die '节点等待同机网站的有效证书。'; return 1; }
    if ! printf '%s\n' "${settings[4]}" |
        panel_compose exec -T panel php -d zend.exception_ignore_args=On /www/artisan \
            vasmax:provision-local-node --no-interaction --no-ansi -- \
            "${settings[@]:0:4}" "$cert" "$key" >"$config" 2>/dev/null; then
        die '本机节点登记失败。事务保留，请检查托管面板及对应凭证状态。'
        return 1
    fi
    "$candidate/node-artifacts/VasmaX_linux_$ARCH" --validate-config -c "$config" >/dev/null 2>&1 ||
        { die '生成的本机节点配置未通过校验。'; return 1; }
    private_directory "$CONFIG_DIR" || return 1
    printf '%s\n' "${settings[4]}" >"$pending/node-secret" || return 1
    if [[ -e "$secret" || -L "$secret" ]]; then
        secret_file "$secret" && cmp -s -- "$pending/node-secret" "$secret" ||
            { die '本机签名密钥已经存在且与该事务不符。'; return 1; }
    else
        atomic_file "$pending/node-secret" "$secret" 0600 || return 1
    fi

    local configured="$pending/node-bootstrap-configured" started="$pending/node-may-have-written-wal"
    if [[ -e "$configured" || -L "$configured" ]]; then
        secret_file "$configured" && cmp -s -- "$configured" "$backup_dir/mode" &&
            secret_file "$CONFIG_FILE" ||
            { die '本机节点登记检查点缺失或与当前安装事务不符，保留现场。'; return 1; }
        if [[ -e "$started" || -L "$started" ]]; then
            ((resume_initialization && node_switched)) &&
                secret_file "$started" && cmp -s -- "$started" "$backup_dir/mode" &&
                "$candidate/node-artifacts/VasmaX_linux_$ARCH" --validate-config -c "$CONFIG_FILE" >/dev/null 2>&1 ||
                { die '无法核对已启动本机节点的检查点或配置，保留现场。'; return 1; }
        else
            cmp -s -- "$config" "$CONFIG_FILE" ||
                { die '本机节点尚未启动，现有配置与事务生成的配置不一致，保留现场。'; return 1; }
        fi
    else
        if [[ -e "$CONFIG_FILE" || -L "$CONFIG_FILE" ]]; then
            secret_file "$CONFIG_FILE" && cmp -s -- "$config" "$CONFIG_FILE" ||
                { die '部署期间出现新的节点配置，保留并停止。'; return 1; }
        else
            atomic_file "$config" "$CONFIG_FILE" 0600 || return 1
        fi
        atomic_file "$backup_dir/mode" "$configured" 0600 || return 1
    fi
    message "已登记本机 ${settings[1]} 节点，签名确认和订阅可用性以面板实际回执为准。"
}

node_install_go() {
    local package=golang
    if [[ "$OS_TYPE" == debian || "$OS_TYPE" == ubuntu ]]; then package=golang-go; fi
    install_prerequisites go "$package"
}

node_go_bootstrap() {
    local bootstrap bootstrap_version
    bootstrap="$(command -v go)" || { die '请预先安装支持 GOTOOLCHAIN 的 Go 引导工具链。'; return 1; }
    bootstrap_version="$(env -u GOROOT GOENV=off GOWORK=off GOTOOLCHAIN=local "$bootstrap" env GOVERSION)" || return 1
    if [[ ! "$bootstrap_version" =~ ^go([0-9]+)\.([0-9]+)(\.[0-9]+)?$ ]] ||
        ((10#${BASH_REMATCH[1]} < 1 || (10#${BASH_REMATCH[1]} == 1 && 10#${BASH_REMATCH[2]} < 21))); then
        die "Go 引导工具链需要 1.21 以上的正式版，当前为 $bootstrap_version。请使用官方发行版或受信任的软件源。"
        return 1
    fi
    printf '%s\n' "$bootstrap"
}

node_prepare_quick_go() {
    if node_bootstrap_tool="$(node_go_bootstrap 2>/dev/null)"; then return 0; fi

    local version archive digest destination="$stage/go-bootstrap"
    version="$(awk '$1 == "go" {print $2}' "$candidate/go.mod")" || return 1
    [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$ARCH" =~ ^(amd64|arm64)$ ]] ||
        { die '无法确定当前源码的 Go 引导版本或架构。'; return 1; }
    archive="go$version.linux-$ARCH.tar.gz"
    digest="$(awk -v archive="$archive" '$2 == archive {print $1}' "$candidate/deploy/go-bootstrap.sha256")" &&
        [[ "$digest" =~ ^[0-9a-f]{64}$ ]] ||
        { die "Go 引导归档缺少唯一有效的固定摘要：$archive。"; return 1; }

    message "准备仅供本次构建使用的 Go $version 引导工具链。"
    mkdir -- "$destination" || return 1
    curl --disable --fail --silent --show-error --proto '=https' \
        --connect-timeout 15 --max-time 300 --max-filesize 104857600 \
        --output "$destination/$archive" "https://dl.google.com/go/$archive" ||
        { die '无法下载固定版本的 Go 引导归档，请检查网络。'; return 1; }
    (cd -- "$destination" && printf '%s  %s\n' "$digest" "$archive" | sha256sum --check --status) ||
        { die 'Go 引导归档 SHA-256 校验失败。'; return 1; }
    tar --no-same-owner --no-same-permissions -xzf "$destination/$archive" -C "$destination" || return 1
    local tool="$destination/go/bin/go"
    [[ "$(env -u GOROOT GOENV=off GOWORK=off GOTOOLCHAIN=local "$tool" version)" == "go version go$version linux/$ARCH" ]] ||
        { die 'Go 引导归档的工具链版本或架构不匹配。'; return 1; }
    node_bootstrap_tool="$tool"
}

node_go() {
    local version="$1" bootstrap="$node_bootstrap_tool" goroot
    [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
    if [[ -z "$bootstrap" ]]; then bootstrap="$(node_go_bootstrap)" || return 1; fi
    goroot="$(env -u GOROOT -u GOFLAGS -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
        GOTOOLCHAIN="go$version" GOENV=off GOWORK=off GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org "$bootstrap" env GOROOT)" || return 1
    [[ "$goroot" == /* && "$(env -u GOROOT GOENV=off GOWORK=off GOTOOLCHAIN=local "$goroot/bin/go" env GOVERSION)" == "go$version" ]] || return 1
    printf '%s\n' "$goroot/bin/go"
}

node_artifacts_verify() {
    local dir="$1" kind binary="VasmaX_linux_$ARCH"
    private_directory "$dir" || return 1
    [[ -s "$dir/$binary" && ! -L "$dir/$binary" &&
       -f "$dir/$binary.sha256" && ! -L "$dir/$binary.sha256" ]] || return 1
    (cd -- "$dir" && sha256sum -- "$binary" | cmp -- "$binary.sha256" -) || return 1
    for kind in xray sbox; do
        bash "$candidate/scripts/flow-core-provenance.sh" verify "$kind" "$ARCH" "$dir" "$revision" || return 1
    done
    [[ "$(cat -- "$dir/revision")" == "$revision" ]]
}

node_has_wal() {
    local wal="${1%/*}/journal.wal"
    [[ -e "$wal" || -L "$wal" || -e "$wal.lock" || -L "$wal.lock" ]]
}

# WAL readability alone says nothing about offline credential expiry.
node_check_lease_target() {
    local dir="$1" stamp
    for stamp in "${node_stamps[@]}"; do
        if node_has_wal "$stamp"; then
            release_has_bound_lease "$dir" ||
                { die '存在托管 WAL 或锁，目标版本未确认支持绑定租约。请使用兼容的管理器与核心。'; return 1; }
            if [[ "${2:-}" == installed ]]; then
                node_artifacts_verify "$dir/node-artifacts" && node_installed_verify ||
                    { die '已安装节点与当前版本工件不一致，拒绝启动。'; return 1; }
            fi
            return 0
        fi
    done
}

# Compare both readers while the managed cores are stopped. Their verified
# artifacts embed the FlowCore module used by the matching patched cores.
node_check_recovery_wals() {
    local source="$1" target="$2" path reference restored index kind
    local live sealed journal last ack version base_id base_last base_ack base_version
    local -a wals=()
    local restoring=0
    if [[ "$operation" == recover && "$target" == "$previous" ]]; then restoring=1; fi
    for index in 0 1; do
        kind=xray
        ((index == 0)) || kind=sbox
        path="${node_stamps[index]%/*}/journal.wal"
        if [[ -e "$path" || -L "$path" ]]; then
            wals[index]="$path"
        elif ! grep -Fxq -- "${kind}_wal=absent" "$backup_dir/backup-info" ||
            [[ -e "$path.lock" || -L "$path.lock" ]]; then
            die "回滚所需的 $kind WAL 缺失，已保留当前数据。"
            return 1
        fi
    done
    ((${#wals[@]})) || return 0
    node_check_lease_target "$target" || return 1
    (candidate="$source"; revision="${source##*/}"; node_artifacts_verify "$candidate/node-artifacts") ||
        { die '当前节点工件未通过来源与摘要核对。'; return 1; }
    if [[ "$source" != "$target" ]]; then
        (candidate="$target"; revision="${target##*/}"; node_artifacts_verify "$candidate/node-artifacts") ||
            { die '目标节点工件未通过来源与摘要核对。'; return 1; }
    fi
    if ((restoring)); then
        # Recovery reinstalls the captured files, not the release directory.
        # Compare the actual manager and both cores to the verified readers.
        local -a binaries=("VasmaX_linux_$ARCH" "VasmaX2_flow_xray_linux_$ARCH" "VasmaX2_flow_sbox_linux_$ARCH")
        local -a slots=(0 5 6)
        for index in 0 1 2; do
            cmp -s -- "$backup_dir/node-runtime/file-${slots[index]}" "$target/node-artifacts/${binaries[index]}" ||
                { die '恢复件中的节点程序与已验证的历史工件不一致。请离线核对。'; return 1; }
        done
    fi
    for index in "${!wals[@]}"; do
        kind=xray
        ((index == 0)) || kind=sbox
        path="${wals[index]}"
        if ((restoring)); then
            # A matching binary can still start without FlowCore if its
            # pre-migration service is re-enabled on the next boot.
            local unit="$backup_dir/node-runtime/file-$((9 + index))"
            local stamp="$backup_dir/node-runtime/file-$((7 + index))"
            local digest
            digest="$(sha256sum < "$backup_dir/node-runtime/file-$((5 + index))")" &&
                secret_file "$stamp" && [[ "$(<"$stamp")" == "${digest%% *}" ]] ||
                { die "$kind 恢复件缺少匹配的核心摘要。"; return 1; }
            if [[ -e "$unit" ]]; then
                grep -Fxq -- "Environment=VASMAX_FLOW_SOCKET=${path%/*}/control.sock" "$unit" &&
                    grep -Fxq -- "Environment=VASMAX_FLOW_WAL=$path" "$unit" ||
                    { die "$kind 历史服务配置未启用绑定租约，拒绝恢复。"; return 1; }
            elif ! grep -Fxq 'absent disabled' "$backup_dir/node-runtime/service-$((index + 1))"; then
                die "$kind 恢复件缺少服务配置。"
                return 1
            fi
        fi
        secret_file "$path" &&
            reference="$("$source/node-artifacts/VasmaX_linux_$ARCH" --inspect-flow-journal "$path")" &&
            live="$(parse_wal_watermark "$reference")" ||
            { die "无法核对当前 $kind WAL 水位。"; return 1; }
        if [[ "$source" != "$target" ]]; then
            restored="$("$target/node-artifacts/VasmaX_linux_$ARCH" --inspect-flow-journal "$path")" &&
                [[ "$restored" == "$reference" ]] ||
                { die '目标节点无法离线读取当前 WAL 或水位不一致，已保留当前数据。'; return 1; }
        fi
        # Both readers can agree on a stale or replaced journal. Enforce
        # the same monotonic floors as FlowCore's in-process WAL recovery.
        if grep -Fxq -- "${kind}_wal=present" "$backup_dir/backup-info"; then
            sealed="$(verify_wal_watermark "$backup_dir/wal-$kind.json")" || return 1
            IFS='|' read -r base_id base_last base_ack _ base_version <<< "$sealed"
            IFS='|' read -r journal last ack _ version <<< "$live"
            [[ "$journal" == "$base_id" ]] &&
                ((last >= base_last && ack >= base_ack && version >= base_version)) ||
                { die "$kind WAL 身份变化或水位低于封存记录，保留现场供离线复核。"; return 1; }
        elif [[ "$operation" != recover ]] || ! grep -Fxq -- "${kind}_wal=absent" "$backup_dir/backup-info"; then
            die "$kind WAL 与停写时的捕获状态不符。"
            return 1
        fi
    done
}

node_installed_artifact_verify() {
    local index="$1" binary expected actual
    case "$index" in
        0) binary="VasmaX_linux_$ARCH" ;;
        1) binary="VasmaX2_flow_xray_linux_$ARCH" ;;
        2) binary="VasmaX2_flow_sbox_linux_$ARCH" ;;
    esac
    expected="$(awk 'NR == 1 {print $1}' "$candidate/node-artifacts/$binary.sha256")" || return 1
    [[ "$expected" =~ ^[0-9a-f]{64}$ ]] && owned_file "${node_binaries[index]}" || return 1
    actual="$(sha256sum -- "${node_binaries[index]}" | awk '{print $1}')" || return 1
    [[ "$actual" == "$expected" ]] || return 1
    if ((index > 0)); then
        secret_file "${node_stamps[index-1]}" && [[ "$(cat "${node_stamps[index-1]}")" == "$expected" ]] || return 1
    fi
    message "$binary SHA256 $actual"
}

node_installed_verify() {
    local index
    for index in 0 1 2; do
        node_installed_artifact_verify "$index" || { die "无法校验已安装程序：${node_binaries[index]}"; return 1; }
    done
}

node_prepare() {
    local dir="$candidate/node-artifacts" output tool toolchain type version build_jobs
    if [[ ! -e "$dir" && ! -L "$dir" ]]; then
        [[ "$operation" != rollback ]] || die '历史提交缺少已安装的节点工件。'
        if [[ -z "$node_bootstrap_tool" ]]; then node_install_go; fi
        output="$(mktemp -d "$stage/.node-artifacts.XXXXXXXX")"
        toolchain="$(awk '$1=="go" {print $2}' "$candidate/go.mod")"
        tool="$(node_go "$toolchain")" || die "无法取得 Go $toolchain。"
        version="$(cat -- "$candidate/VERSION")"
        build_jobs=2
        if [[ "$resource_profile" == low ]] || host_uses_low_resources; then
            build_jobs=1
        fi
        message "准备 Go 节点 $version。"
        (
            cd -- "$candidate"
            env -u GOROOT -u GOFLAGS -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
                GOENV=off GOWORK=off GOTOOLCHAIN=local GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org \
                GOMAXPROCS="$build_jobs" CGO_ENABLED=0 GOOS=linux GOARCH="$ARCH" "$tool" build -mod=readonly -trimpath -buildvcs=false \
                -ldflags "-X main.version=$version+${revision:0:12}" -o "$output/VasmaX_linux_$ARCH" ./cmd/vasmax
        ) > "$stage/node-build.log" 2>&1 || die 'Go 节点准备失败。'
        (cd -- "$output" && sha256sum -- "VasmaX_linux_$ARCH" > "VasmaX_linux_$ARCH.sha256")
        for type in xray sbox; do
            toolchain="$(awk -F '\t' -v core="$type" '$1==core {print $5}' "$candidate/cores/versions.tsv")"
            tool="$(node_go "$toolchain")" || die "无法取得 $type 所需的 Go $toolchain。"
            message "准备锁定版本的 $type 核心。"
            env -u GOROOT -u GOFLAGS -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
                PATH="${tool%/*}:$PATH" GOMAXPROCS="$build_jobs" GOENV=off GOWORK=off GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org \
                bash "$candidate/scripts/build-flow-core.sh" "$type" "$ARCH" "$output" \
                > "$stage/$type-build.log" 2>&1 || die "$type 核心准备失败。"
        done
        printf '%s\n' "$revision" > "$output/revision"
        node_artifacts_verify "$output" || die '节点工件清单或摘要校验失败。'
        mv -T -- "$output" "$dir"
        sync -f "$dir"
    fi
    node_artifacts_verify "$dir" || die '已准备的节点工件与当前版本不匹配。'
    local config="${node_config_input:-$CONFIG_FILE}"
    if [[ -f "$config" ]]; then
        "$dir/VasmaX_linux_$ARCH" --validate-config -c "$config" >/dev/null 2>&1 ||
            die '候选节点无法读取或通过配置校验，请在本机核对配置。'
    fi
}

node_capture_runtime() {
    local index status state enabled manager_state=absent
    mkdir -m 0700 -- "$backup_dir/node-runtime" || return 1
    for index in 0 1 2; do
        status=0
        node_unit_owned "$index" || status=$?
        ((status < 2)) || return 1
        if ((status == 1)); then
            printf 'absent disabled\n' > "$backup_dir/node-runtime/service-$index" || return 1
            continue
        fi
        state="$(systemctl show "${node_units[index]}" --property=ActiveState --value)" || return 1
        [[ "$state" == active || "$state" == inactive || "$state" == failed ]] ||
            { die "${node_units[index]} 尚未进入稳定状态。"; return 1; }
        if ((index == 0)); then
            manager_state="$state"
        elif [[ "$state" == active && "$manager_state" != active ]] &&
            { [[ "$operation" != backup || -e "${node_stamps[index-1]}" ]] || node_has_wal "${node_stamps[index-1]}"; }; then
            die "${node_units[index]} 正在运行，但节点管理器未运行，无法安全恢复此状态。"
            return 1
        fi
        enabled="$(systemctl show "${node_units[index]}" --property=UnitFileState --value)" || return 1
        [[ "$enabled" == enabled || "$enabled" == disabled ]] ||
            { die "${node_units[index]} 未使用受支持的 systemd 启用方式。"; return 1; }
        printf '%s %s\n' "$state" "$enabled" > "$backup_dir/node-runtime/service-$index" || return 1
    done
    sync -f "$backup_dir/node-runtime"
}

node_stop() {
    local index status
    for index in 0 1 2; do
        status=0
        node_unit_owned "$index" || status=$?
        ((status < 2)) || return 1
        if ((status == 0)); then
            systemctl stop "${node_units[index]}" || return 1
        fi
    done
}

node_backup_size_kib() {
    local path paths=()
    for path in "${node_include[@]}"; do
        if [[ -d "/$path" ]]; then paths+=("/$path"); fi
    done
    for path in "${node_runtime_paths[@]}"; do
        if [[ -f "$path" ]]; then paths+=("$path"); fi
    done
    backup_size_kib "${paths[@]}"
}

node_backup() {
    local path index kind artifact inspector expected hash inspector_ready=0 paths=() runtime_files=()
    for index in "${!node_runtime_paths[@]}"; do
        path="${node_runtime_paths[index]}"
        if [[ -e "$path" || -L "$path" ]]; then
            owned_file "$path" || return 1
            cp -p -- "$path" "$backup_dir/node-runtime/file-$index" || return 1
            runtime_files+=("$index")
        fi
    done
    for path in "${node_include[@]}"; do
        if [[ -d "/$path" ]]; then
            check_archive_mounts "/$path" || return 1
            paths+=("$path")
        fi
    done
    inspector="$candidate"
    if [[ "$operation" == rollback ]]; then inspector="$previous"; fi
    for index in 1 2; do
        kind=xray
        ((index == 1)) || kind=sbox
        path="${node_stamps[index-1]%/*}/journal.wal"
        if [[ -e "$path" || -L "$path" ]]; then
            if ((inspector_ready == 0)); then
                (candidate="$inspector"; revision="${inspector##*/}"; node_artifacts_verify "$candidate/node-artifacts") ||
                    { die '无法校验用于 WAL 备份的节点工件。'; return 1; }
                inspector_ready=1
            fi
            secret_file "$path" || return 1
            hash="$(sha256sum -- "$path")" || return 1
            "$inspector/node-artifacts/VasmaX_linux_$ARCH" --inspect-flow-journal "$path" > "$backup_dir/wal-$kind.json" ||
                { die "无法检查 $kind WAL，已保留当前文件。"; return 1; }
            printf '%s\n' "${kind}_wal=present" "${kind}_wal_sha256=${hash%% *}" >> "$backup_dir/backup-info" || return 1
        elif [[ -e "$path.lock" || -L "$path.lock" ]]; then
            die "$kind WAL 锁仍在，但账本文件缺失。备份未封存。"
            return 1
        else
            printf '%s\n' "${kind}_wal=absent" >> "$backup_dir/backup-info" || return 1
        fi
        path="${node_binaries[index]}"
        [[ -f "$path" ]] || continue
        hash="$(sha256sum -- "$path" | awk '{print $1}')" || return 1
        printf '%s\n' "${kind}_installed_sha256=$hash" >> "$backup_dir/backup-info" || return 1
        artifact="VasmaX2_flow_${kind}_linux_$ARCH"
        if [[ -n "$previous" && -f "$previous/node-artifacts/$artifact.provenance.txt" &&
              -f "$previous/scripts/flow-core-provenance.sh" ]]; then
            expected="$(sed -n 's/^binary_sha256=//p' "$previous/node-artifacts/$artifact.provenance.txt")" || return 1
            if [[ "$expected" == "$hash" ]] &&
                bash "$previous/scripts/flow-core-provenance.sh" verify "$kind" "$ARCH" "$previous/node-artifacts" "$old_revision"; then
                install -m 0600 -- "$previous/node-artifacts/$artifact.provenance.txt" "$backup_dir/core-$kind.provenance.txt" || return 1
            fi
        fi
    done
    if ((${#paths[@]})); then
        tar --one-file-system --exclude='*/control.sock' -C / -czf "$backup_dir/node-data.tar.gz" "${paths[@]}" || return 1
        printf '%s\n' 'node_data=present' >> "$backup_dir/backup-info" || return 1
    else
        printf '%s\n' 'node_data=absent' >> "$backup_dir/backup-info" || return 1
    fi
    {
        printf 'node_runtime_files='
        if ((${#runtime_files[@]})); then printf '%s ' "${runtime_files[@]}"; fi
        printf '\n'
    } >> "$backup_dir/backup-info"
}

node_restore_runtime() {
    local switched="$1" index path state enabled status manager_state
    read -r manager_state enabled < "$backup_dir/node-runtime/service-0" || return 1
    if ((switched)); then
        for index in 0 1 2; do
            read -r state enabled < "$backup_dir/node-runtime/service-$index" || return 1
            if [[ "$state" == absent ]]; then
                status=0
                node_unit_owned "$index" || status=$?
                ((status < 2)) || return 1
                if ((status == 0)); then
                    systemctl disable "${node_units[index]}" || return 1
                fi
            fi
        done
        for index in "${!node_runtime_paths[@]}"; do
            path="${node_runtime_paths[index]}"
            if [[ -f "$backup_dir/node-runtime/file-$index" ]]; then
                atomic_file "$backup_dir/node-runtime/file-$index" "$path" "$(stat -c %a -- "$backup_dir/node-runtime/file-$index")" || return 1
            else
                rm -f -- "$path" || return 1
            fi
        done
        systemctl daemon-reload || return 1
    fi
    # Restore enablement first. The node manager must revalidate managed credentials
    # and policies before it opens proxy listeners.
    for index in 1 2 0; do
        read -r state enabled < "$backup_dir/node-runtime/service-$index" || return 1
        [[ "$state" != absent ]] || continue
        node_unit_owned "$index" || return 1
        if ((switched)); then
            systemctl "$([[ "$enabled" == enabled ]] && printf enable || printf disable)" "${node_units[index]}" || return 1
        fi
        if [[ "$state" == active && "$index" == 0 ]]; then
            systemctl start "${node_units[index]}" || return 1
        elif [[ "$state" == active ]]; then
            local stamp="${node_stamps[index-1]}"
            if [[ ! -e "$stamp" && ! -L "$stamp" ]] && ! node_has_wal "$stamp"; then
                systemctl start "${node_units[index]}" || return 1
            elif ! secret_file "$stamp"; then
                die "${node_units[index]} 托管核心摘要缺失或权限异常，无法安全恢复。"
                return 1
            elif [[ "$manager_state" != active ]] && ! systemctl is-active --quiet "${node_units[index]}"; then
                message "${node_units[index]} 需要运行中的节点管理器重新验证策略，无法恢复备份中的原运行状态。"
                return 1
            fi
        fi
    done
}

node_activate() {
    local dir="$candidate/node-artifacts" action=install index kind binary stamp hash stamp_source state enabled manager
    manager="$(node_resume_artifact 0 || :)"
    check_install_paths "$manager" || return 1
    ((node_service == 0)) || action=update
    if [[ "$node_config_input" == "$CONFIG_FILE" ]]; then
        node_import_digest "$CONFIG_FILE" >/dev/null &&
            "$dir/VasmaX_linux_$ARCH" --validate-config -c "$CONFIG_FILE" >/dev/null 2>&1 ||
            { die '已启动过的节点配置未通过候选节点校验，保留现场。'; return 1; }
    elif [[ -n "$node_config_input" ]]; then
        [[ "$(node_import_digest "$node_config_input")" == "$node_config_digest" ]] ||
            { die '节点配置快照在安装前缺失或变化。'; return 1; }
        "$dir/VasmaX_linux_$ARCH" --validate-config -c "$node_config_input" >/dev/null 2>&1 ||
            { die '事务中的节点配置未能通过候选节点校验。'; return 1; }
        private_directory "$CONFIG_DIR" || return 1
        if [[ -e "$CONFIG_FILE" || -L "$CONFIG_FILE" ]]; then
            secret_file "$CONFIG_FILE" && cmp -s -- "$node_config_input" "$CONFIG_FILE" ||
                { die '节点配置在部署期间出现，已保留现有配置。'; return 1; }
        else
            secret_file "$node_config_input" && atomic_file "$node_config_input" "$CONFIG_FILE" 0600 || return 1
        fi
    fi
    hash="$(awk 'NR == 1 {print $1}' "$dir/VasmaX_linux_$ARCH.sha256")"
    VASMAX_DEFER_NODE_START=1 VASMAX_NODE_ARTIFACT_DIR="$dir" VASMAX_NODE_SHA256="$hash" install_node_binary "$action" || return 1
    atomic_file "$candidate/install.sh" "$INSTALLER_PATH" 0700 || return 1
    for index in 1 2; do
        kind=xray
        ((index == 1)) || kind=sbox
        binary="VasmaX2_flow_${kind}_linux_$ARCH"
        stamp="${node_stamps[index-1]}"
        install -d -m 0755 -- "${node_binaries[index]%/*}" || return 1
        private_directory "${stamp%/*}" || return 1
        atomic_file "$dir/$binary" "${node_binaries[index]}" 0755 || return 1
        hash="$(awk 'NR == 1 {print $1}' "$dir/$binary.sha256")"
        [[ "$hash" =~ ^[0-9a-f]{64}$ ]] || return 1
        stamp_source="$(mktemp "$pending/.core-stamp.XXXXXXXX")" || return 1
        printf '%s\n' "$hash" > "$stamp_source" && atomic_file "$stamp_source" "$stamp" 0600 || return 1
        rm -f -- "$stamp_source" || return 1
    done
    node_installed_verify || die '已安装节点或核心与候选版本摘要不一致。'
    "$INSTALL_PATH" --validate-config -c "$CONFIG_FILE" >/dev/null 2>&1 || die '已安装的节点配置未通过校验。'
    read -r state enabled < "$backup_dir/node-runtime/service-0" || return 1
    if [[ "$state" == active || "$state" == absent ]]; then
        atomic_file "$backup_dir/mode" "$pending/node-may-have-written-wal" 0600 || return 1
        if [[ "$state" == absent ]]; then systemctl enable VasmaX.service || return 1; fi
        systemctl start VasmaX.service || return 1
        sleep 10
        systemctl is-active --quiet VasmaX.service || die '节点服务未保持运行，请核对节点日志。'
        message 'VasmaX.service 已通过本机运行状态检查。节点配置回执需在面板核对。'
    else
        message '原节点已停止，保持其停止状态。'
    fi
}

node_service_action() {
    local index status
    case "$1" in
        stop) node_stop ;;
        start|restart)
            node_unit_owned 0 || die '未找到受管理的节点服务。'
            if [[ "$1" == restart ]]; then node_stop; fi
            systemctl start VasmaX.service && systemctl is-active --quiet VasmaX.service
            ;;
        status)
            for index in 0 1 2; do
                status=0
                node_unit_owned "$index" || status=$?
                ((status < 2)) || return 1
                if ((status == 0)); then
                    systemctl show --property=Id,ActiveState,SubState,UnitFileState "${node_units[index]}"
                fi
            done
            if [[ ! -e "$deploy_state/uninstalled" ]]; then
                node_artifacts_verify "$candidate/node-artifacts" && node_installed_verify ||
                    { die '节点工件或已安装程序与活动版本不一致。'; return 1; }
            fi
            ;;
        logs) node_unit_owned 0 && journalctl -u VasmaX.service -n 200 --no-pager ;;
        uninstall)
            node_artifacts_verify "$candidate/node-artifacts" || { die '无法验证活动版本的节点工件，保留已安装程序。'; return 1; }
            check_install_paths || return 1
            local unit_path binary
            # Check the entire set before stopping or deleting any services.
            for index in 0 1 2; do
                status=0
                node_unit_owned "$index" || status=$?
                ((status < 2)) || { die "无法确认服务归属：${node_units[index]}"; return 1; }
                binary="${node_binaries[index]}"
                if [[ -e "$binary" || -L "$binary" ]]; then
                    node_installed_artifact_verify "$index" || { die "无法确认程序归属，已保留：$binary"; return 1; }
                fi
            done
            node_stop || return 1
            for index in 0 1 2; do
                status=0
                node_unit_owned "$index" || status=$?
                ((status < 2)) || return 1
                if ((status == 0)); then
                    systemctl disable "${node_units[index]}" || return 1
                    unit_path="/etc/systemd/system/${node_units[index]}"
                    rm -f -- "$unit_path" || return 1
                fi
                if [[ -e "${node_binaries[index]}" || -L "${node_binaries[index]}" ]]; then
                    node_installed_artifact_verify "$index" && rm -f -- "${node_binaries[index]}" || return 1
                fi
            done
            systemctl daemon-reload || return 1
            rm -f -- "$INSTALLER_PATH" "$MENU_PATH" "$CRON_FILE"
            message '已卸载受管理的节点程序。配置、日志和 WAL 已保留。'
            ;;
        *) return 1 ;;
    esac
}
