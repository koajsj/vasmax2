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
node_include=(etc/vasmax var/log/vasmax)
node_config_input=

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

node_preflight() {
    check_install_paths
    local index status path parent permissions
    for index in 0 1 2; do
        status=0
        node_unit_owned "$index" || status=$?
        ((status < 2)) || die "无法确认 ${node_units[index]} 的归属。"
        path="${node_binaries[index]}"
        parent="$(dirname -- "$path")"
        if [[ -e "$parent" || -L "$parent" ]]; then
            [[ -d "$parent" && ! -L "$parent" && "$(stat -c %u "$parent")" == 0 ]] ||
                die "节点程序目录不安全：$parent"
            permissions="$(stat -c %a "$parent")"
            (( (8#$permissions & 022) == 0 )) || die "节点程序目录权限过宽：$parent"
        fi
        if [[ -e "$path" || -L "$path" ]]; then
            owned_file "$path" || die "程序文件不安全：$path"
            if ((status == 1)) && [[ -z "$old_revision" ]]; then
                die "现有程序缺少可验证的服务归属：$path"
            fi
        fi
    done
    if [[ -f "$INSTALL_PATH" && ! -e "$SERVICE_FILE" ]]; then
        die '现有节点没有可验证的 systemd 服务。'
    fi
    for path in "$CONFIG_DIR" "$LOG_DIR" "${node_stamps[0]%/*}" "${node_stamps[1]%/*}"; do
        if [[ -e "$path" || -L "$path" ]]; then
            private_directory "$path" || die "节点状态目录权限过宽：$path"
        fi
    done
    if [[ -e "$CONFIG_FILE" || -L "$CONFIG_FILE" ]]; then
        secret_file "$CONFIG_FILE" || die '现有节点配置需要 root 所有且限制读取。'
        [[ -z "$node_config" ]] || die '已有节点配置，请通过原 vasmax 菜单单独修改。'
    elif [[ -n "$node_config" ]]; then
        [[ "$node_config" == /* ]] && secret_file "$node_config" || die '节点配置必须是 root 私有的绝对路径。'
        node_config_input="$node_config"
    elif [[ "$mode" == all ]]; then
        message '同机节点将以无协议监听的独立默认配置启动。面板完成初始化后，再登记节点并导入签名配置。'
    fi
}

node_go() {
    local version="$1" bootstrap goroot
    [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
    bootstrap="$(command -v go)" || { die '请预先安装支持 GOTOOLCHAIN 的 Go 引导工具链。'; return 1; }
    goroot="$(env -u GOROOT -u GOFLAGS -u GOWORK -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
        GOTOOLCHAIN="go$version" GOENV=off GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org "$bootstrap" env GOROOT)" || return 1
    [[ "$goroot" == /* && "$(env -u GOROOT GOENV=off GOTOOLCHAIN=local "$goroot/bin/go" env GOVERSION)" == "go$version" ]] || return 1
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

node_installed_verify() {
    local dir="$candidate/node-artifacts" arch="$ARCH" index kind binary expected actual
    for index in 0 1 2; do
        case "$index" in
            0) binary="VasmaX_linux_$arch" ;;
            1|2)
                kind=xray
                ((index == 1)) || kind=sbox
                binary="VasmaX2_flow_${kind}_linux_$arch"
                ;;
        esac
        expected="$(awk 'NR == 1 {print $1}' "$dir/$binary.sha256")" || return 1
        [[ "$expected" =~ ^[0-9a-f]{64}$ ]] && owned_file "${node_binaries[index]}" || return 1
        actual="$(sha256sum -- "${node_binaries[index]}" | awk '{print $1}')" || return 1
        [[ "$actual" == "$expected" ]] || { die "已安装程序摘要不符：$binary"; return 1; }
        if ((index > 0)); then
            secret_file "${node_stamps[index-1]}" && [[ "$(cat "${node_stamps[index-1]}")" == "$expected" ]] || return 1
        fi
        message "$binary SHA256 $actual"
    done
}

node_prepare() {
    local dir="$candidate/node-artifacts" output tool toolchain type version
    if [[ ! -e "$dir" && ! -L "$dir" ]]; then
        [[ "$operation" != rollback ]] || die '历史提交缺少已安装的节点工件。'
        output="$(mktemp -d "$stage/.node-artifacts.XXXXXXXX")"
        toolchain="$(awk '$1=="go" {print $2}' "$candidate/go.mod")"
        tool="$(node_go "$toolchain")" || die "无法取得 Go $toolchain。"
        version="$(cat -- "$candidate/VERSION")"
        message "准备 Go 节点 $version。"
        (
            cd -- "$candidate"
            env -u GOROOT -u GOFLAGS -u GOWORK -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
                GOENV=off GOTOOLCHAIN=local GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org \
                CGO_ENABLED=0 GOOS=linux GOARCH="$ARCH" "$tool" build -mod=readonly -trimpath -buildvcs=false \
                -ldflags "-X main.version=$version+${revision:0:12}" -o "$output/VasmaX_linux_$ARCH" ./cmd/vasmax
        ) > "$stage/node-build.log" 2>&1 || die 'Go 节点准备失败。'
        (cd -- "$output" && sha256sum -- "VasmaX_linux_$ARCH" > "VasmaX_linux_$ARCH.sha256")
        for type in xray sbox; do
            toolchain="$(awk -F '\t' -v core="$type" '$1==core {print $5}' "$candidate/cores/versions.tsv")"
            tool="$(node_go "$toolchain")" || die "无法取得 $type 所需的 Go $toolchain。"
            message "准备锁定版本的 $type 核心。"
            env -u GOROOT -u GOFLAGS -u GOWORK -u GOPRIVATE -u GONOSUMDB -u GONOPROXY \
                PATH="${tool%/*}:$PATH" GOENV=off GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org \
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
    local index status state enabled
    mkdir -m 0700 -- "$backup_dir/node-runtime"
    for index in 0 1 2; do
        status=0
        node_unit_owned "$index" || status=$?
        ((status < 2)) || return 1
        if ((status == 1)); then
            printf 'absent disabled\n' > "$backup_dir/node-runtime/service-$index"
            continue
        fi
        state="$(systemctl show "${node_units[index]}" --property=ActiveState --value)"
        [[ "$state" == active || "$state" == inactive || "$state" == failed ]] ||
            die "${node_units[index]} 尚未进入稳定状态。"
        enabled="$(systemctl show "${node_units[index]}" --property=UnitFileState --value)"
        [[ "$enabled" == enabled || "$enabled" == disabled ]] ||
            die "${node_units[index]} 未使用受支持的 systemd 启用方式。"
        printf '%s %s\n' "$state" "$enabled" > "$backup_dir/node-runtime/service-$index"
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

node_backup() {
    local path index kind artifact inspector expected hash paths=()
    for index in "${!node_runtime_paths[@]}"; do
        path="${node_runtime_paths[index]}"
        if [[ -e "$path" || -L "$path" ]]; then
            owned_file "$path" || return 1
            cp -p -- "$path" "$backup_dir/node-runtime/file-$index" || return 1
        fi
    done
    for path in "${node_include[@]}"; do
        if [[ -d "/$path" ]]; then
            check_archive_mounts "/$path" || return 1
            paths+=("$path")
        fi
    done
    inspector="$candidate/node-artifacts/VasmaX_linux_$ARCH"
    if [[ "$operation" == rollback ]]; then inspector="$previous/node-artifacts/VasmaX_linux_$ARCH"; fi
    for index in 1 2; do
        kind=xray
        ((index == 1)) || kind=sbox
        path="${node_stamps[index-1]%/*}/journal.wal"
        if [[ -e "$path" || -L "$path" ]]; then
            "$inspector" --inspect-flow-journal "$path" > "$backup_dir/wal-$kind.json" ||
                { die "无法检查 $kind WAL，已保留当前文件。"; return 1; }
            printf '%s\n' "${kind}_wal=present" >> "$backup_dir/backup-info" || return 1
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
        tar -tzf "$backup_dir/node-data.tar.gz" >/dev/null || return 1
    fi
}

node_restore_runtime() {
    local switched="$1" index path state enabled status
    if ((switched)); then
        verify_backup "${backup_dir##*/}" || return 1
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
        elif [[ "$state" == active && ! -e "${node_stamps[index-1]}" ]]; then
            systemctl start "${node_units[index]}" || return 1
        fi
    done
}

node_activate() {
    local dir="$candidate/node-artifacts" action=install index kind binary stamp hash state enabled
    check_install_paths || return 1
    ((node_service == 0)) || action=update
    if [[ -n "$node_config_input" ]]; then
        private_directory "$CONFIG_DIR" && atomic_file "$node_config_input" "$CONFIG_FILE" 0600 || return 1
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
        printf '%s\n' "$hash" > "$backup_dir/.core-stamp"
        atomic_file "$backup_dir/.core-stamp" "$stamp" 0600 || return 1
        rm -f -- "$backup_dir/.core-stamp"
    done
    node_installed_verify || die '已安装节点或核心与候选版本摘要不一致。'
    "$INSTALL_PATH" --validate-config -c "$CONFIG_FILE" >/dev/null 2>&1 || die '已安装的节点配置未通过校验。'
    read -r state enabled < "$backup_dir/node-runtime/service-0"
    if [[ "$state" == active || "$state" == absent ]]; then
        atomic_file "$backup_dir/mode" "$pending/node-may-have-written-wal" 0600 || return 1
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
            node_stop || return 1
            check_install_paths || return 1
            local unit_path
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
                    owned_file "${node_binaries[index]}" && rm -f -- "${node_binaries[index]}" || return 1
                fi
            done
            systemctl daemon-reload || return 1
            rm -f -- "$INSTALLER_PATH" "$MENU_PATH" "$CRON_FILE"
            message '已卸载受管理的节点程序。配置、日志和 WAL 已保留。'
            ;;
        *) return 1 ;;
    esac
}
