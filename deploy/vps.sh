#!/usr/bin/env bash
# Source deployment for the existing VasmaX installer.
set +x
set -Eeuo pipefail
umask 077
export LC_ALL=C PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
unset CDPATH

script_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
deploy_state=/var/lib/vasmax2
deploy_config=/etc/vasmax2
releases="$deploy_state/releases"
backup_root="$deploy_state/backups"
pending="$deploy_state/transaction"
remote=git@github.com:koajsj/vasmax2.git
operation="${1:-help}"
mode= ref=stable ref_explicit=0 selected_tag= candidate= revision= stage= previous= old_revision=
node_config= panel_domain= init_panel=0 allow_migrations=0 dependencies=0 transaction=0
allow_changed_migrations=0 compatible_recovery=0 resume_initialization=0 admin_account= admin_password_file= address_family=-4
node_switched=0 panel_switched=0 node_quiesced=0 panel_quiesced=0 log_file=
backup_dir= target=
step=preflight
has_node=0 has_panel=0

usage() {
    cat <<'HELP'
install.sh vps preflight --mode {node|panel|all}
install.sh vps {install|update} [--mode {node|panel|all}]
    [--tag vX.Y.Z | --commit SHA | --main] [--github-https] [--install-deps]
    [--node-config /absolute/config.yaml] [--panel-domain panel.example.com]
    [--admin-account USERNAME_OR_EMAIL --admin-password-file /absolute/private-file]
    [--allow-panel-migrations] [--allow-changed-migrations]
install.sh vps {status|start|stop|restart|logs|backup|uninstall}
install.sh vps verify-https [--ipv6]
install.sh vps admin-url
install.sh vps rollback <commit SHA> --confirm-recovery-compatibility
install.sh vps restore <backup ID>
install.sh vps recover [--confirm-recovery-compatibility]
install.sh vps recover --resume-initialization [--admin-account USERNAME_OR_EMAIL --admin-password-file /absolute/private-file]
HELP
}

message() {
    local line
    printf -v line '[%s] %s' "$(date -u +%FT%TZ)" "$*"
    printf '%s\n' "$line" || :
    if [[ -n "$log_file" ]]; then printf '%s\n' "$line" >> "$log_file" || :; fi
}

set_step() {
    step="$1"
    message "$2"
}

die() {
    message "$*" >&2
    return 1
}

owned_file() {
    [[ -f "$1" && ! -L "$1" && "$(stat -c %u -- "$1")" == 0 ]] || return 1
    local mode
    mode="$(stat -c %a -- "$1")" || return 1
    (( (8#$mode & 022) == 0 ))
}

secret_file() {
    owned_file "$1" || return 1
    local mode
    mode="$(stat -c %a -- "$1")" || return 1
    (( (8#$mode & 077) == 0 ))
}

atomic_file() {
    local source="$1" destination="$2" perm="$3" tmp
    tmp="$(mktemp "$(dirname -- "$destination")/.vasmax2.XXXXXXXX")" || return 1
    if ! install -m "$perm" -- "$source" "$tmp" ||
       ! sync "$tmp" || ! mv -fT -- "$tmp" "$destination"; then
        rm -f -- "$tmp"
        return 1
    fi
    sync "$(dirname -- "$destination")"
}

parse_options() {
    while (($#)); do
        case "$1" in
            --mode|--tag|--commit|--node-config|--panel-domain|--admin-account|--admin-password-file)
                (($# >= 2)) || die "参数缺少值：$1"
                case "$1" in
                    --mode) mode="$2" ;;
                    --tag|--commit)
                        ((ref_explicit == 0)) || die '只能选择一个目标版本。'
                        ref_explicit=1
                        if [[ "$1" == --tag ]]; then
                            [[ "$2" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] || die '标签格式不正确。'
                        else
                            [[ "$2" =~ ^[0-9a-f]{40}$ ]] || die '需要完整的小写 commit SHA。'
                        fi
                        ref="$2"
                        ;;
                    --node-config) node_config="$2" ;;
                    --admin-account) admin_account="$2" ;;
                    --admin-password-file) admin_password_file="$2" ;;
                    --panel-domain)
                        [[ "${#2}" -le 253 && "$2" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$ ]] ||
                            die '请使用有效的面板 HTTPS 主机名。'
                        panel_domain="$2"
                        ;;
                esac
                shift 2
                ;;
            --main)
                ((ref_explicit == 0)) || die '只能选择一个目标版本。'
                ref_explicit=1
                ref=main
                shift
                ;;
            --github-https) remote=https://github.com/koajsj/vasmax2.git; shift ;;
            --allow-panel-migrations) allow_migrations=1; shift ;;
            --allow-changed-migrations) allow_changed_migrations=1; shift ;;
            --confirm-recovery-compatibility)
                [[ "$operation" == recover || "$operation" == rollback ]] || die '只能确认当前恢复或回滚操作的兼容性。'
                compatible_recovery=1; shift ;;
            --resume-initialization)
                [[ "$operation" == recover ]] || die '只能在 recover 时继续未完成的初始化。'
                resume_initialization=1; shift ;;
            --ipv6) address_family=-6; shift ;;
            --install-deps) dependencies=1; shift ;;
            *)
                [[ -z "$target" && ( "$operation" == rollback || "$operation" == restore ) ]] ||
                    die "未知参数：$1"
                target="$1"
                shift
                ;;
        esac
    done
}

set_mode() {
    case "$1" in
        node) has_node=1; has_panel=0 ;;
        panel) has_node=0; has_panel=1 ;;
        all) has_node=1; has_panel=1 ;;
        *) die '部署模式必须是 node、panel 或 all。' ;;
    esac
    mode="$1"
}

inventory() {
    [[ "$(uname -s)" == Linux && -r /etc/os-release ]] || die '源码部署要求使用带 systemd 的 Linux。'
    detect_os
    case "$OS_TYPE" in
        debian|ubuntu|centos|rhel|fedora|rocky|almalinux) ;;
        *) die "当前源码安装不支持 $OS_TYPE。原节点安装器可单独使用。" ;;
    esac
    [[ -d /run/systemd/system ]] || die '未发现正在管理此主机的 systemd。'
    message "内核 $(uname -r)，CPU $(nproc) 核，内存 $(awk '/^MemTotal/{print $2,$3}' /proc/meminfo)"
    df -PT /var/lib
    local dependency
    for dependency in git go docker php composer node npm mysql mysqldump redis-cli nginx openssl ss; do
        if command -v "$dependency" >/dev/null; then
            printf '  %-12s 已安装\n' "$dependency"
        else
            printf '  %-12s 未安装\n' "$dependency"
        fi
    done
    if command -v docker >/dev/null; then
        docker compose version --short || true
    fi
    local unit path
    for unit in VasmaX.service xray.service sing-box.service nginx.service mysql.service mariadb.service redis.service; do
        path="$(systemctl show --property=FragmentPath --value "$unit" 2>/dev/null)" || path=
        [[ -z "$path" ]] || printf '  %-18s %s\n' "$unit" "$path"
    done
    if command -v ss >/dev/null; then
        ss -H -lntu '( sport = :80 or sport = :443 or sport = :3306 or sport = :6379 or sport = :7001 )'
    fi
    for path in "$deploy_state/current" "$deploy_config" /etc/vasmax /var/log/vasmax; do
        [[ ! -e "$path" && ! -L "$path" ]] || printf '  现有路径 %s\n' "$path"
    done
}

install_prerequisites() {
    local needed=() tool
    for tool in git curl openssl; do
        command -v "$tool" >/dev/null || needed+=("$tool")
    done
    (("${#needed[@]}")) || return 0
    ((dependencies == 1)) || die "缺少依赖 ${needed[*]}，可使用 --install-deps 安装系统包。"
    message '通过系统包管理器安装缺失的基础工具。'
    case "$OS_TYPE" in
        debian|ubuntu) apt-get update && apt-get install -y --no-install-recommends "${needed[@]}" ca-certificates ;;
        *) local manager=yum; if command -v dnf >/dev/null; then manager=dnf; fi
           "$manager" install -y "${needed[@]}" ca-certificates ;;
    esac
}

check_free_space() {
    local destination="$1" minimum_kib="$2" available
    available="$(df -Pk -- "$destination" | awk 'NR == 2 {print $4}')" || return 1
    [[ "$available" =~ ^[0-9]+$ ]] && ((available >= minimum_kib)) ||
        die "可用磁盘空间低于本地准备所需底线：$destination（$((minimum_kib / 1024 / 1024)) GiB）。"
}

setup_state() {
    local dir
    for dir in "$deploy_state" "$deploy_config" "$releases" "$backup_root"; do
        private_directory "$dir" || die "目录必须归 root 所有且不可被其他账号读取：$dir"
    done
    private_directory "$deploy_state/logs"
    log_file="$(mktemp "$deploy_state/logs/$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX.log")"
}

read_current() {
    previous=
    old_revision=
    if [[ -L "$deploy_state/current" ]]; then
        previous="$(readlink -- "$deploy_state/current")"
        old_revision="${previous##*/}"
        [[ "$old_revision" =~ ^[0-9a-f]{40}$ && "$previous" == "$releases/$old_revision" &&
            -d "$previous" && ! -L "$previous" ]] || die '当前版本指针无效。'
        verify_release "$previous" "$old_revision"
    elif [[ -e "$deploy_state/current" ]]; then
        die '当前版本不是受管理的软链接。'
    fi
}

select_remote() {
    local wanted="$ref" remote_ref advertised fetched
    if [[ "$wanted" == stable ]]; then
        wanted="$(git -c http.followRedirects=false ls-remote --tags --refs "$remote" 2>"$stage/git.log" |
            awk '{sub(/^refs\/tags\//,"",$2); if ($2 ~ /^v[0-9]+\.[0-9]+\.[0-9]+$/) print $2}' |
            sort -V | tail -n 1)" || die '读取稳定标签失败，请检查只读 Deploy Key、SSH Agent 或 HTTPS 凭据助手。'
        [[ -n "$wanted" ]] || die '没有稳定标签，请用 --commit 指定已审阅的提交或显式选择 --main。'
    fi
    case "$wanted" in
        main) remote_ref=refs/heads/main; message '已显式选择 main 开发分支。' ;;
        v*) remote_ref="refs/tags/$wanted"; selected_tag="$wanted" ;;
        *) remote_ref="$wanted" ;;
    esac
    if [[ "$remote_ref" == refs/* ]]; then
        advertised="$(git -c http.followRedirects=false ls-remote --exit-code --refs "$remote" "$remote_ref" 2>"$stage/git.log" |
            awk -v ref="$remote_ref" '$2==ref {print $1}')" ||
            die '读取目标引用失败，请检查只读 Deploy Key、SSH Agent 或 HTTPS 凭据助手。'
        advertised="${advertised:-}"
        [[ "$advertised" =~ ^[0-9a-f]{40}$ ]] || die '目标引用不可读，请重新核对访问权限和版本。'
    else
        advertised="$remote_ref"
    fi
    git init -q "$stage/git"
    git -C "$stage/git" -c fetch.fsckObjects=true -c http.followRedirects=false \
        fetch --no-tags --depth=1 "$remote" "$remote_ref" 2>"$stage/git.log" ||
        die 'Git 拉取失败，请检查只读仓库凭证和目标版本。'
    fetched="$(git -C "$stage/git" rev-parse FETCH_HEAD)"
    [[ "$advertised" == "$fetched" ]] || die '远端引用在准备期间变更，请重新审阅后再执行。'
    revision="$(git -C "$stage/git" rev-parse 'FETCH_HEAD^{commit}')"
    [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || die '远端提交标识无效。'
    if git -C "$stage/git" ls-tree -r "$revision" | awk '$1 == "160000" { found=1 } END { exit !found }'; then
        die '所选提交包含子模块，需要先固定并审阅子模块源码。'
    fi
    message "目标提交 $revision"
}

manifest_inputs=(
    VERSION install.sh install-flow-core.sh go.mod go.sum flowcore/go.mod
    cores/versions.tsv cores/xray.patch cores/xray.dependencies.patch
    cores/sing-box.patch cores/sing-box.dependencies.patch scripts/build-flow-core.sh scripts/flow-core-provenance.sh
    deploy/vps.sh deploy/node-ops.sh deploy/panel-ops.sh deploy/panel.compose.yaml
    panel/Dockerfile panel/composer.json panel/composer.lock panel/package.json panel/package-lock.json
)
prepare_source() {
    stage="$(mktemp -d "$deploy_state/.staging.XXXXXXXX")"
    unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES
    unset GIT_TRACE GIT_TRACE_CURL GIT_CURL_VERBOSE GIT_TRACE_PACKET GIT_TRACE2 GIT_TRACE2_EVENT GIT_TRACE2_PERF
    export GIT_TERMINAL_PROMPT=0 GIT_ALLOW_PROTOCOL=ssh:https
    # Git discovers SSH keys/agents and credential helpers in its normal host configuration.
    # An explicit SSH config may choose another identity, but unknown host keys fail by default.
    export GIT_SSH_COMMAND='ssh -o BatchMode=yes -o StrictHostKeyChecking=yes'
    [[ "$(git ls-remote --get-url "$remote")" == "$remote" ]] || die 'Git 配置重写了目标地址。请检查系统和 root 的 Git URL 配置。'
    select_remote
    candidate="$stage/release"
    mkdir -- "$candidate"
    git -C "$stage/git" archive "$revision" | tar -x -C "$candidate"
    local version file
    version="$(cat -- "$candidate/VERSION")"
    [[ "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] || die '源码版本清单无效。'
    if [[ -n "$selected_tag" && "$version" != "$selected_tag" ]]; then
        die 'Git 标签与源码 VERSION 不一致。'
    fi
    for file in "${manifest_inputs[@]}"; do
        [[ -s "$candidate/$file" && ! -L "$candidate/$file" ]] || die "版本缺少必须文件：$file"
    done
    printf '%s\n' "$mode" > "$candidate/deploy-mode"
    printf '%s\n' "$revision" > "$candidate/deploy-revision"
    (
        cd -- "$candidate"
        find . -type f ! -path './source.sha256' -print0 |
            sort -z | xargs -0r sha256sum -- > source.sha256
    )
    if [[ -e "$releases/$revision" || -L "$releases/$revision" ]]; then
        candidate="$releases/$revision"
        verify_release "$candidate" "$revision"
        [[ "$(cat "$candidate/deploy-mode")" == "$mode" ]] || die '本机已有该提交的其他部署模式。'
    fi
}

verify_release() {
    local dir="$1" expected="$2"
    [[ -d "$dir" && ! -L "$dir" ]] && secret_file "$dir/source.sha256" &&
        secret_file "$dir/deploy-revision" && secret_file "$dir/deploy-mode" ||
        die '候选版本目录或清单无效。'
    (cd -- "$dir" && sha256sum -c --quiet source.sha256) || die '候选版本清单校验失败。'
    [[ "$(cat -- "$dir/deploy-revision")" == "$expected" ]] || die '代码版本与版本指针不一致。'
}

publish_candidate() {
    verify_release "$candidate" "$revision"
    if [[ "$candidate" != "$releases/$revision" ]]; then
        mv -T -- "$candidate" "$releases/$revision"
        candidate="$releases/$revision"
        sync "$releases"
    fi
}

set_current() {
    local dir="$1" tmp
    tmp="$(mktemp -d "$deploy_state/.switch.XXXXXXXX")" || return 1
    if ! ln -s -- "$dir" "$tmp/current" || ! mv -fT -- "$tmp/current" "$deploy_state/current"; then
        rm -rf -- "$tmp"
        return 1
    fi
    rmdir -- "$tmp"
    sync "$deploy_state"
}

create_backup() {
    backup_dir="$(mktemp -d "$backup_root/$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")"
    printf '%s\n' "$mode" > "$backup_dir/mode"
    printf '%s\n' "$old_revision" > "$backup_dir/revision"
    printf '%s\n' 'format=2' "started_utc=$(date -u +%FT%TZ)" "mode=$mode" \
        "source_commit=${old_revision:-unknown}" "candidate_commit=$revision" > "$backup_dir/backup-info"
}

check_archive_mounts() {
    local destination="$1" mounts mount
    mounts="$(findmnt --list --noheadings --raw --output TARGET)" || return 1
    while IFS= read -r mount; do
        if [[ "$mount" == "$destination/"* ]]; then
            die "数据目录含独立子挂载 $mount。请先安排完整备份，更新已停止。"
            return 1
        fi
    done <<< "$mounts"
}

seal_backup() {
    printf '%s\n' "sealed_utc=$(date -u +%FT%TZ)" >> "$backup_dir/backup-info"
    (
        cd -- "$backup_dir"
        find . -type f ! -path './SHA256SUMS' -print0 | sort -z | xargs -0r sha256sum -- > SHA256SUMS
        sha256sum -c --quiet SHA256SUMS
        sync -f .
    )
    message "备份及摘要：$backup_dir"
}

save_transaction() {
    local record dir="$pending"
    if [[ ! -e "$pending" && ! -L "$pending" ]]; then
        dir="$(mktemp -d "$deploy_state/.pending.XXXXXXXX")" || return 1
    fi
    private_directory "$dir" || return 1
    record="$(mktemp "$deploy_state/.transaction.XXXXXXXX")" || return 1
    printf '%s\n' "$mode" "$old_revision" "$revision" "${backup_dir##*/}" \
        "$node_quiesced" "$panel_quiesced" "$node_switched" "$panel_switched" > "$record" &&
        atomic_file "$record" "$dir/record" 0600 || return 1
    rm -f -- "$record" || return 1
    if [[ "$dir" != "$pending" ]]; then
        mv -T -- "$dir" "$pending" && sync "$deploy_state" || return 1
    fi
}

stop_transaction() {
    local done
    done="$(mktemp -d "$deploy_state/.completed.XXXXXXXX")" || return 1
    mv -T -- "$pending" "$done" || { rmdir -- "$done"; return 1; }
    sync "$deploy_state" || message "事务已移出待处理路径，请保留 $done 并核对文件系统。"
    rm -rf -- "$done" || message "已完成事务，历史临时文件仍保留在 $done。"
}

verify_backup() {
    [[ "$1" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}$ ]] || die '备份 ID 格式无效。'
    backup_dir="$backup_root/$1"
    [[ -d "$backup_dir" && ! -L "$backup_dir" ]] && secret_file "$backup_dir/SHA256SUMS" &&
        (cd -- "$backup_dir" && sha256sum -c --quiet SHA256SUMS) || die '备份摘要校验失败。'
}

restore_backup_bundle() {
    local restore_root="$deploy_state/restore-points" output file
    private_directory "$restore_root"
    if [[ -f "$backup_dir/panel-sha256.txt" ]]; then panel_stage_restore "$backup_dir"; fi
    if [[ -f "$backup_dir/node-data.tar.gz" ]]; then tar -tzf "$backup_dir/node-data.tar.gz" >/dev/null; fi
    check_free_space "$restore_root" "$(du -sk -- "$backup_dir" | awk '{print $1}')"
    [[ ! -e "$restore_root/$target" && ! -L "$restore_root/$target" ]] ||
        die '该备份已有恢复点。请使用现有恢复点或单独移走它。'
    stage="$(mktemp -d "$restore_root/.restore.XXXXXXXX")"
    output="$stage/bundle"
    mkdir -m 0700 -- "$output"
    # Copy only entries covered by the sealed hash manifest. Never unpack application data here.
    for file in mode revision backup-info node-data.tar.gz node-runtime \
        wal-{xray,sbox}.json core-{xray,sbox}.provenance.txt \
        panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz \
        panel-sha256.txt panel-migrations.tsv panel-flow-watermarks.tsv panel-legacy-traffic-watermarks.tsv +        panel-service-{panel,database,redis}; do
        if [[ -e "$backup_dir/$file" ]]; then cp -a -- "$backup_dir/$file" "$output/"; fi
    done
    cp -- "$backup_dir/SHA256SUMS" "$output/"
    (cd -- "$output" && sha256sum -c --quiet SHA256SUMS)
    sync -f "$output"
    mv -T -- "$output" "$restore_root/$target"
    sync "$restore_root"
    message "已暂存恢复点 $restore_root/$target。按部署文档将对应的数据恢复到隔离环境。"
}

uninstall_deployment() {
    atomic_file "$candidate/deploy-revision" "$deploy_state/uninstalling" 0600
    if ((has_node)); then node_service_action uninstall; fi
    if ((has_panel)); then panel_service uninstall; fi
    mv -fT -- "$deploy_state/uninstalling" "$deploy_state/uninstalled"
    sync "$deploy_state"
    message '已移除部署组件，保留版本记录、备份和持久化数据。'
}

recover_transaction() {
    local rc=0
    local blocked=0
    if [[ "$operation" != recover || "$compatible_recovery" == 0 ]] &&
        [[ -e "$pending/panel-schema-touched" || -e "$pending/node-may-have-written-wal" ]]; then
        blocked=1
    fi
    if ((node_switched)); then
        node_stop || rc=1
    fi
    if ((blocked)); then
        if ((panel_quiesced || panel_switched)); then
            if [[ -f "$deploy_state/panel/.owner" ]]; then panel_service stop-writers || rc=1; fi
        fi
        message '已进入数据库迁移或节点 WAL 写入阶段。核对恢复版本的兼容性后再恢复服务。'
        return 1
    fi
    ((rc == 0)) || return 1
    if ((panel_quiesced || panel_switched)); then
        if [[ -n "$previous" ]]; then
            (candidate="$previous"; revision="$old_revision"; panel_resume) || rc=1
        elif [[ -f "$deploy_state/panel/.owner" ]]; then
            panel_service stop || rc=1
            if ((panel_switched)); then
                # A first install can contain an already-created schema or administrator.
                # Keep its recovery record and data available.
                rc=1
            fi
        elif ((panel_switched)) && [[ -f "$deploy_config/panel/panel.env" ]]; then
            rc=1
        fi
    fi
    if ((node_quiesced && rc == 0)); then
        node_restore_runtime "$node_switched" || rc=1
    fi
    if ((rc == 0)); then
        if [[ -n "$previous" ]]; then
            set_current "$previous" || rc=1
        elif [[ -L "$deploy_state/current" ]]; then
            rm -f -- "$deploy_state/current" || rc=1
        fi
    fi
    if ((rc == 0)); then
        stop_transaction || rc=1
    fi
    return "$rc"
}

preserve_build_diagnostics() {
    local file output
    [[ -n "$stage" && -n "$log_file" ]] || return 0
    for file in node-build xray-build sbox-build panel-build; do
        [[ -s "$stage/$file.log" && ! -L "$stage/$file.log" ]] || continue
        output="${log_file%.log}-$file.log"
        # Build output can contain private paths. Keep a bounded copy for root only.
        if (set -o noclobber; tail -c 131072 -- "$stage/$file.log" > "$output"); then
            message "构建诊断（仅 root 可读）：$output"
        fi
    done
}

finish() {
    local rc=$?
    trap - EXIT INT TERM
    if ((rc != 0)); then
        message "操作 $operation 在 $step 失败，退出码 $rc。"
        preserve_build_diagnostics
        if ((transaction)); then
            if recover_transaction; then
                message '已恢复切换前的运行状态。数据库与流量 WAL 未从备份覆盖。'
            else
                message '恢复未完成。事务记录和备份已保留，请使用 recover 核对。'
            fi
        fi
    fi
    if ((rc == 0)); then message "操作 $operation 已完成。"; fi
    [[ -z "$stage" ]] || rm -rf -- "$stage"
    return "$rc"
}

# shellcheck source=install.sh
source "$script_root/install.sh"
# shellcheck source=deploy/node-ops.sh
source "$script_root/deploy/node-ops.sh"
# shellcheck source=deploy/panel-ops.sh
source "$script_root/deploy/panel-ops.sh"
umask 077

main_vps() {
    shift
    parse_options "$@"
    [[ "$EUID" == 0 ]] || die 'VPS 运维命令需要 root。'
    [[ "$(uname -s)" == Linux && -d /run/systemd/system ]] || die '需要带 systemd 的 Linux。'
    if [[ "$operation" == preflight ]]; then
        set_mode "${mode:-all}"
        inventory
        return
    fi
    lock_installation
    setup_state
    message "开始 $operation。"
    trap finish EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    case "$operation" in
        recover|restore) ;;
        *)
            [[ ! -e "$pending" ]] || die '上一次更新未完成。先执行 recover 处理事务记录。'
            read_current
            ;;
    esac
    if [[ -e "$deploy_state/uninstalling" ]]; then
        case "$operation" in
            uninstall|status|logs|restore) ;;
            *) die '上次卸载未完成。先核对状态并重新执行 uninstall。' ;;
        esac
    fi
    if [[ -e "$deploy_state/uninstalled" ]]; then
        case "$operation" in
            install|uninstall|status|restore|recover) ;;
            *) die '部署已卸载。需要重新启用时请使用 install。' ;;
        esac
    fi
    if [[ -n "$previous" ]]; then
        local previous_mode
        previous_mode="$(cat "$previous/deploy-mode")"
        [[ -z "$mode" || "$mode" == "$previous_mode" ]] || die '已有部署的组件范围必须保持一致。'
        mode="$previous_mode"
    fi

    case "$operation" in
        install|update|rollback)
            if [[ "$operation" == update && -z "$previous" && -z "$mode" ]]; then
                die '首次接管已有节点请显式指定 --mode node。已有独立面板继续使用原环境与升级入口。'
            fi
            set_mode "${mode:-all}"
            set_step environment '检查 VPS 环境。'
            inventory
            install_prerequisites
            local min_disk=6291456
            if ((has_node)); then min_disk=8388608; fi
            if ((has_node && has_panel)); then min_disk=12582912; fi
            check_free_space "$deploy_state" "$min_disk"
            if ((has_node)); then node_preflight; fi
            if [[ "$operation" == rollback ]]; then
                ((compatible_recovery)) || die '先核对目标版本与当前数据库、面板协议及 WAL 的兼容性，再确认回滚。'
                [[ -n "$previous" && "$target" =~ ^[0-9a-f]{40}$ && "$target" != "$old_revision" ]] ||
                    die '请选择不同的已安装历史提交。'
                revision="$target"; candidate="$releases/$revision"
                verify_release "$candidate" "$revision"
                [[ "$(cat "$candidate/deploy-mode")" == "$mode" ]] || die '历史版本的部署模式不同。'
            else
                set_step source '获取并核对目标源码。'
                prepare_source
                if [[ "$revision" == "$old_revision" && ! -e "$deploy_state/uninstalled" ]]; then
                    message '当前已选用该提交。可通过 status 查看运行状态。'
                    return
                fi
            fi
            if ((has_panel)); then
                [[ -n "$previous" ]] || init_panel=1
                panel_preflight
            fi
            set_step staging '准备候选版本与组件工件。'
            if ((has_node)); then node_prepare; fi
            if ((has_panel)); then panel_prepare; fi
            publish_candidate
            set_step backup '记录运行状态并封存更新前的数据。'
            create_backup
            transaction=1
            save_transaction
            if ((has_node)); then
                node_capture_runtime
                node_quiesced=1
                save_transaction
                node_stop
                node_backup
            fi
            if ((has_panel && !init_panel)); then
                panel_capture_runtime
                panel_quiesced=1
                save_transaction
                panel_backup
            fi
            seal_backup
            set_step activation '切换组件并检查本机状态。'
            if ((has_panel)); then
                panel_switched=1
                save_transaction
                panel_activate
            fi
            if ((has_node)); then
                node_switched=1
                save_transaction
                node_activate
            fi
            set_step version-pointer '提交本机活动版本指针。'
            set_current "$candidate"
            stop_transaction
            transaction=0
            rm -f -- "$deploy_state/uninstalled"
            message "已切换到 $revision。"
            ;;
        recover)
            step=recovery
            secret_file "$pending/record" || die '没有可处理的完整事务记录。'
            local -a record=()
            mapfile -t record < "$pending/record"
            (("${#record[@]}" == 8)) || die '事务记录字段不完整。'
            set_mode "${record[0]}"
            old_revision="${record[1]}"
            revision="${record[2]}"
            [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || die '事务记录中的候选提交无效。'
            candidate="$releases/$revision"
            verify_release "$candidate" "$revision"
            previous=
            if [[ -n "$old_revision" ]]; then
                [[ "$old_revision" =~ ^[0-9a-f]{40}$ ]] || die '事务记录中的旧提交无效。'
                previous="$releases/$old_revision"
                verify_release "$previous" "$old_revision"
            fi
            [[ "${record[3]}" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}$ ]] || die '事务记录中的备份 ID 无效。'
            backup_dir="$backup_root/${record[3]}"
            [[ -d "$backup_dir" && ! -L "$backup_dir" ]] || die '事务备份目录无效。'
            node_quiesced="${record[4]}" panel_quiesced="${record[5]}"
            node_switched="${record[6]}" panel_switched="${record[7]}"
            [[ "$node_quiesced$panel_quiesced$node_switched$panel_switched" =~ ^[01]{4}$ ]] || die '事务状态无效。'
            detect_os
            if ((resume_initialization)); then
                [[ -z "$previous" && "$panel_switched" == 1 ]] || die '仅可继续首次面板初始化。'
                init_panel=1
                panel_check_owned
                if [[ ! -e "$deploy_state/panel/.owner" && -f "$deploy_config/panel/panel.env" ]]; then
                    private_directory "$deploy_config/panel" && private_directory "$deploy_state/panel" &&
                        owned_file "$deploy_config/panel/panel.env" && secret_file "$deploy_config/panel/mysql-root.env" &&
                        owned_file "$deploy_config/panel/redis.conf" || die '首次初始化配置不完整，请保留待恢复目录。'
                    panel_write_owner
                fi
                secret_file "$deploy_state/panel/.owner" || die '找不到托管面板配置。'
                panel_check_admin_input
                if ((has_node)); then
                    verify_backup "${backup_dir##*/}"
                    node_preflight
                    node_artifacts_verify "$candidate/node-artifacts"
                    if ((node_switched)); then node_stop; fi
                fi
                panel_service stop-writers
                panel_activate
                if ((has_node)); then
                    node_switched=1
                    save_transaction
                    node_activate
                fi
                set_current "$candidate"
                stop_transaction
            else
                recover_transaction || die '恢复有未完成步骤，保留事务记录。'
            fi
            message '已完成事务恢复。'
            ;;
        restore)
            step=verify-backup
            verify_backup "$target"
            restore_backup_bundle
            ;;
        status|start|stop|restart|logs|backup|uninstall|verify-https|admin-url)
            [[ -n "$previous" ]] || die '暂无源码部署记录。原节点请继续使用 vasmax 菜单。'
            set_mode "$mode"
            detect_os
            candidate="$previous"; revision="$old_revision"
            verify_release "$candidate" "$revision"
            step="$operation"
            if [[ "$operation" == backup ]]; then
                if ((has_panel)); then panel_check_engine; panel_check_backup_scope; fi
                create_backup
                transaction=1
                save_transaction
                if ((has_node)); then
                    node_capture_runtime
                    node_quiesced=1
                    save_transaction
                    node_stop
                    node_backup
                fi
                if ((has_panel)); then
                    panel_capture_runtime
                    panel_quiesced=1
                    save_transaction
                    panel_backup
                fi
                seal_backup
                recover_transaction
                transaction=0
            else
                case "$operation" in
                    stop)
                        if ((has_node)); then node_service_action stop; fi
                        if ((has_panel)); then panel_service stop; fi
                        ;;
                    restart)
                        if ((has_panel)); then panel_check_engine; fi
                        if ((has_node)); then node_service_action stop; fi
                        if ((has_panel)); then panel_service restart; fi
                        if ((has_node)); then node_service_action start; fi
                        ;;
                    uninstall) uninstall_deployment ;;
                    verify-https)
                        ((has_panel)) || die '当前部署没有面板。'
                        panel_verify_https
                        ;;
                    admin-url)
                        ((has_panel)) || die '当前部署没有面板。'
                        panel_admin_url
                        ;;
                    *)
                        if ((has_panel)); then panel_service "$operation"; fi
                        if ((has_node)); then node_service_action "$operation"; fi
                        ;;
                esac
            fi
            ;;
        *) usage; return 2 ;;
    esac
}

if [[ "$operation" == help || "$operation" == --help ]]; then
    usage
else
    main_vps "$@"
fi
