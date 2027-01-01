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
prepared="$deploy_state/prepared"
backup_root="$deploy_state/backups"
pending="$deploy_state/transaction"
github_https=https://github.com/koajsj/vasmax2.git
github_token="$deploy_config/github-read-token"
remote=git@github.com:koajsj/vasmax2.git
operation="${1:-help}"
wizard=0 quick_install=0
apt_install_options=()
if (($# == 0)) && [[ -t 0 && -t 1 ]]; then
    operation=install
    wizard=1
    set -- install
elif [[ "$operation" == prepare && $# == 1 && -t 0 && -t 1 ]]; then
    wizard=1
fi
mode= ref=stable ref_explicit=0 selected_tag= candidate= revision= stage= previous= old_revision=
node_bootstrap_protocol= node_bootstrap_port= node_bootstrap_name= skip_node_bootstrap=0
resource_profile= panel_image_id= node_config= panel_domain= init_panel=0 allow_migrations=0 dependencies=0 install_docker=0 transaction=0
panel_admin_domain= panel_user_domain= panel_ipv4= panel_ipv6= panel_acme_email= panel_cert_file= panel_key_file=
panel_web_mode= panel_port= panel_web_options=0 panel_web_hosts=() manage_ufw=0
confirm_asset_prune=0
allow_changed_migrations=0 compatible_recovery=0 resume_initialization=0 admin_account= admin_password_file= address_family=-4
node_switched=0 panel_switched=0 node_quiesced=0 panel_quiesced=0 log_file=
backup_dir= target= manifest_sha256= verified_backup_members=
stage_unverified=0 backup_source=UNVERIFIED
node_config_intent=none node_config_digest=
step=preflight
has_node=0 has_panel=0

usage() {
    cat <<'HELP'
install.sh vps quick DOMAIN --confirm-install  # 确认安装依赖、初始化面板并启用 HTTPS 和同机节点
install.sh vps  # 首次交互式安装，默认通过 HTTPS 获取已检出的版本
install.sh vps prepare  # 先准备首装工件。稍后用 install.sh vps 配置并启用。
install.sh vps preflight --mode {node|panel|all}
install.sh vps {install|update} [--mode {node|panel|all}]
    [--tag vX.Y.Z | --commit SHA | --main] [--github-https] [--install-deps] [--install-docker]
    [--panel-image-id sha256:IMAGE_ID] [--resource-profile {low|standard|custom}] [--node-config /absolute/config.yaml] [--panel-domain panel.example.com]
    [--panel-web-mode {nginx|external}] [--panel-admin-domain HOST] [--panel-user-domain HOST]
    [--panel-ipv4 ADDRESS] [--panel-ipv6 ADDRESS] [--panel-port PORT]
    [--panel-acme-email EMAIL | --panel-cert-file /absolute/fullchain.pem --panel-key-file /absolute/privkey.pem]
    [--admin-account USERNAME_OR_EMAIL --admin-password-file /absolute/private-file]
    [--vpn-protocol {hysteria2|anytls} --vpn-port PORT --node-name NAME | --no-init-node]
    [--allow-panel-migrations] [--allow-changed-migrations] [--manage-ufw]
install.sh vps {status|start|stop|restart|logs|backup|uninstall}
install.sh vps backup-list
install.sh vps assets-status
install.sh vps assets-prune --confirm-asset-prune
install.sh vps backup-check <backup ID> [--manifest-sha256 SHA256]
install.sh vps verify-https [--ipv6]
install.sh vps admin-url
install.sh vps setup-code  # 在私有服务器终端重新签发首次设置代码
install.sh vps {github-auth|github-auth-remove}
install.sh vps versions [--github-https]
install.sh vps {firewall-status|firewall-remove}
install.sh vps rollback <commit SHA> --confirm-recovery-compatibility
install.sh vps restore <backup ID> [--manifest-sha256 SHA256] [--stage-unverified]
install.sh vps recover [--confirm-recovery-compatibility] [--manifest-sha256 SHA256]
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
            --mode|--tag|--commit|--node-config|--panel-domain|--panel-admin-domain|--panel-user-domain|--panel-ipv4|--panel-ipv6|--panel-port|--panel-web-mode|--panel-acme-email|--panel-cert-file|--panel-key-file|--admin-account|--admin-password-file|--resource-profile|--panel-image-id|--vpn-protocol|--vpn-port|--node-name)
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
                    --vpn-protocol|--vpn-port|--node-name)
                        [[ "$operation" == install && -n "$2" && "$2" != --* ]] || die '这些参数只用于首次本机 VPN 初始化。'
                        case "$1" in
                            --vpn-protocol) node_bootstrap_protocol="$2" ;;
                            --vpn-port) node_bootstrap_port="$2" ;;
                            --node-name) node_bootstrap_name="$2" ;;
                        esac
                        ;;
                    --panel-image-id)
                        [[ "$operation" == install || "$operation" == update ]] || die '只有安装或升级可选择已导入的面板镜像。'
                        [[ "$2" =~ ^sha256:[0-9a-f]{64}$ ]] || die '请提供完整的面板镜像 SHA-256 ID。'
                        panel_image_id="$2"
                        ;;
                    --resource-profile)
                        [[ "$operation" == install && "$2" =~ ^(low|standard|custom)$ ]] ||
                            die '资源档位只能用于首次安装，取值 low、standard 或 custom。'
                        resource_profile="$2"
                        ;;
                    --admin-account) admin_account="$2" ;;
                    --admin-password-file) admin_password_file="$2" ;;
                    --panel-domain|--panel-admin-domain|--panel-user-domain|--panel-ipv4|--panel-ipv6|--panel-port|--panel-web-mode|--panel-acme-email|--panel-cert-file|--panel-key-file)
                        [[ "$operation" == install ]] || die '网站参数只用于首次安装面板。'
                        [[ -n "$2" && "$2" != --* ]] || die "参数缺少值：$1"
                        panel_web_options=1
                        case "$1" in
                            --panel-domain) panel_domain="$2" ;;
                            --panel-admin-domain) panel_admin_domain="$2" ;;
                            --panel-user-domain) panel_user_domain="$2" ;;
                            --panel-ipv4) panel_ipv4="$2" ;;
                            --panel-ipv6) panel_ipv6="$2" ;;
                            --panel-port) panel_port="$2" ;;
                            --panel-web-mode) panel_web_mode="$2" ;;
                            --panel-acme-email) panel_acme_email="$2" ;;
                            --panel-cert-file) panel_cert_file="$2" ;;
                            --panel-key-file) panel_key_file="$2" ;;
                        esac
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
            --github-https) remote="$github_https"; shift ;;
            --confirm-asset-prune)
                [[ "$operation" == assets-prune ]] || die '只能确认当前静态资源清理。'
                confirm_asset_prune=1; shift ;;
            --allow-panel-migrations) allow_migrations=1; shift ;;
            --allow-changed-migrations) allow_changed_migrations=1; shift ;;
            --stage-unverified)
                [[ "$operation" == restore ]] || die '只允许在 restore 时确认隔离暂存。'
                stage_unverified=1; shift ;;
            --manifest-sha256)
                [[ "$operation" == backup-check || "$operation" == restore || "$operation" == recover ]] &&
                    [[ -z "$manifest_sha256" && "${2:-}" =~ ^[0-9a-f]{64}$ ]] ||
                    die 'REJECTED 请提供独立可信渠道保存的清单 SHA-256（64 位小写十六进制）。'
                manifest_sha256="$2"; shift 2 ;;
            --confirm-recovery-compatibility)
                [[ "$operation" == recover || "$operation" == rollback ]] || die '只能确认当前恢复或回滚操作的兼容性。'
                compatible_recovery=1; shift ;;
            --resume-initialization)
                [[ "$operation" == recover ]] || die '只能在 recover 时继续未完成的初始化。'
                resume_initialization=1; shift ;;
            --ipv6) address_family=-6; shift ;;
            --install-deps) dependencies=1; shift ;;
            --install-docker)
                [[ "$operation" == install ]] || die '自动安装 Docker 仅用于首次面板安装。'
                install_docker=1; shift ;;

            --manage-ufw)
                [[ "$operation" == install ]] || die '只在首次安装时确认托管 UFW 规则。'
                manage_ufw=1; shift ;;
            --no-init-node)
                [[ "$operation" == install ]] || die '只在首次安装时选择跳过本机 VPN 初始化。'
                skip_node_bootstrap=1; shift ;;
            *)
            [[ -z "$target" && ( "$operation" == rollback || "$operation" == restore || "$operation" == backup-check ) ]] ||
                    die "未知参数：$1"
                target="$1"
                shift
                ;;
        esac
    done
    if ((resume_initialization && compatible_recovery)); then
        die '请选择继续首次初始化或确认旧版本恢复，两者不能同时使用。'
    fi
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

host_uses_low_resources() {
    ((host_memory_mib < 3072 || host_cpus < 2))
}

inventory() {
    [[ "$(uname -s)" == Linux && -r /etc/os-release ]] || die '源码部署要求使用带 systemd 的 Linux。'
    detect_os
    case "$OS_TYPE" in
        debian|ubuntu|centos|rhel|fedora|rocky|almalinux) ;;
        *) die "当前源码安装不支持 $OS_TYPE。原节点安装器可单独使用。" ;;
    esac
    [[ -d /run/systemd/system ]] || die '未发现正在管理此主机的 systemd。'
    if host_cpus="$(nproc)" && host_memory_mib="$(awk '/^MemTotal:/ {print int($2/1024); exit}' /proc/meminfo)" &&
        [[ "$host_cpus" =~ ^[1-9][0-9]*$ && "$host_memory_mib" =~ ^[1-9][0-9]*$ ]]; then
        message "内核 $(uname -r)，CPU $host_cpus 核，内存 $host_memory_mib MiB"
    elif [[ "$operation" == rollback ]]; then
        message '无法读取主机资源。回滚只复用已安装工件及已有配置，不重新选档。'
    else
        die '无法读取主机资源，请检查 nproc 和 /proc/meminfo。'
        return 1
    fi
    df -PT /var/lib
    inventory_firewall
    local dependency
    local -a host_tools=(git curl openssl)
    if ((has_node)); then host_tools+=(go); fi
    if ((has_panel)); then
        host_tools+=(docker)
        message 'PHP、Node.js、MySQL 和 Redis 由面板构建及运行容器提供。'
    fi
    for dependency in "${host_tools[@]}"; do
        if command -v "$dependency" >/dev/null; then
            printf '  %-12s 已安装\n' "$dependency"
        else
            printf '  %-12s 未安装\n' "$dependency"
        fi
    done
    if ((has_panel)) && command -v docker >/dev/null; then
        docker compose version --short || message '未检测到可用的 Docker Compose 插件。'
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

inventory_firewall() {
    local -a managers=()
    if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q '^Status: active$'; then managers+=(UFW); fi
    if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then managers+=(firewalld); fi
    if systemctl is-active --quiet nftables.service; then managers+=(nftables); fi
    if systemctl is-active --quiet iptables.service; then managers+=(iptables); fi
    message "防火墙服务：${managers[*]:-未确认}。控制台安全组需单独核对。"
}

install_prerequisites() {
    local needed=() tool package
    while (($#)); do
        tool="$1"; package="$2"; shift 2
        command -v "$tool" >/dev/null || needed+=("$package")
    done
    ((${#needed[@]})) || return 0
    if ((wizard && !dependencies)); then
        local choice
        printf '需要通过系统软件源安装 %s。继续？[y/N]：' "${needed[*]}" >&2
        IFS= read -r choice && [[ "$choice" == [yY] ]] || return 1
    elif ((!dependencies)); then
        die "缺少依赖 ${needed[*]}，可使用 --install-deps 安装系统包。"
        return 1
    fi
    case "$OS_TYPE" in
        debian|ubuntu) apt-get update &&
            apt-get "${apt_install_options[@]}" install -y --no-install-recommends "${needed[@]}" ca-certificates ;;
        *) local manager=yum; if command -v dnf >/dev/null; then manager=dnf; fi
           "$manager" install -y "${needed[@]}" ca-certificates ;;
    esac
}

check_free_space() {
    local destination="$1" minimum_kib="$2" available
    available="$(df -Pk -- "$destination" | awk 'NR == 2 {print $4}')" && [[ "$available" =~ ^[0-9]+$ ]] ||
        { die "无法读取可用磁盘空间：$destination。"; return 1; }
    ((available >= minimum_kib)) ||
        die "$destination 可用 $((available / 1024)) MiB，本次至少需要 $(((minimum_kib + 1023) / 1024)) MiB。"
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

repo_git() {
    if ((wizard)) || [[ "$remote" == "$github_https" && ! -e "$github_token" && ! -L "$github_token" ]]; then
        GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_COUNT=0 GIT_ASKPASS= \
            git -c http.sslVerify=true -c http.followRedirects=false -c credential.helper= "$@"
    elif [[ "$remote" == "$github_https" && -e "$github_token" ]]; then
        secret_file "$github_token" || { die 'GitHub 凭据文件权限不安全。'; return 1; }
        GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_COUNT=0 \
            GIT_ASKPASS= VASMAX_GITHUB_TOKEN_FILE="$github_token" \
            VASMAX_GITHUB_HELPER="$script_root/deploy/github-credential.sh" \
            git -c http.sslVerify=true -c http.followRedirects=false -c credential.useHttpPath=true \
                -c credential.helper= -c 'credential.helper=!bash "$VASMAX_GITHUB_HELPER"' "$@"
    else
        git -c http.followRedirects=false "$@"
    fi
}

github_auth() (
    local destination="$github_token" token
    [[ -t 0 ]] || { die '请在终端中输入 GitHub 只读凭据。'; return 1; }
    if [[ -e "$destination" || -L "$destination" ]]; then
        secret_file "$destination" || { die '现有 GitHub 凭据文件权限不安全。'; return 1; }
    fi
    printf '粘贴 GitHub 单仓库只读访问令牌（输入隐藏）：' >&2
    IFS= read -rs token || return 1
    printf '\n' >&2
    [[ "$token" =~ ^github_pat_[A-Za-z0-9_]{20,250}$ ]] ||
        { die '请用仅授权此仓库 Contents 读取的细粒度令牌。'; return 1; }
    github_token="$(mktemp "$deploy_config/.github-read.XXXXXXXX")" || return 1
    trap 'rm -f -- "$github_token"' EXIT
    printf '%s\n' "$token" >"$github_token" || return 1
    unset token
    remote="$github_https"
    sanitize_git
    repo_git -C "$deploy_state" ls-remote --exit-code "$remote" refs/heads/main >/dev/null 2>&1 ||
        { die 'GitHub 未确认此凭据能读取 main。现有凭据保留，请核对仓库、权限与有效期。'; return 1; }
    atomic_file "$github_token" "$destination" 0600 || return 1
    message '已保存凭据。公开仓库可匿名读取，能读取 main 不代表令牌有效或仅有只读权限。'
)

sanitize_git() {
    unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES
    unset GIT_TRACE GIT_TRACE_CURL GIT_CURL_VERBOSE GIT_TRACE_PACKET GIT_TRACE2 GIT_TRACE2_EVENT GIT_TRACE2_PERF
    unset GIT_CONFIG_PARAMETERS GIT_CONFIG_COUNT GIT_SSL_NO_VERIFY
    export GIT_TERMINAL_PROMPT=0 GIT_ALLOW_PROTOCOL=ssh:https
    export GIT_SSH_COMMAND='ssh -o BatchMode=yes -o StrictHostKeyChecking=yes'
}

select_wizard_commit() {
    local checkout
    checkout="$(git -c safe.directory="$script_root" -C "$script_root" rev-parse --show-toplevel 2>/dev/null)" || checkout=
    if [[ "$checkout" == "$script_root" ]]; then
        ref="$(git -c safe.directory="$script_root" -C "$script_root" rev-parse --verify 'HEAD^{commit}')" || return 1
    else
        ((!quick_install)) || { die '一键安装需要从 GitHub 拉取的完整仓库目录。'; return 1; }
        printf '请输入下载源码时所选提交的完整 40 位 SHA：' >&2
        IFS= read -r ref || return 1
    fi
    [[ "$ref" =~ ^[0-9a-f]{40}$ ]] || { die '需要完整的小写 commit SHA。'; return 1; }
    message "本次选择固定提交 $ref。"
}

select_remote() {
    local wanted="$ref" remote_ref advertised fetched
    if [[ "$wanted" == stable ]]; then
        wanted="$(repo_git -C "$stage" ls-remote --tags --refs "$remote" 2>"$stage/git.log" |
            awk '{sub(/^refs\/tags\//,"",$2); if ($2 ~ /^v[0-9]+\.[0-9]+\.[0-9]+$/) print $2}' |
            sort -V | tail -n 1)" || die '读取稳定标签失败，请检查只读 Deploy Key、SSH Agent 或 HTTPS 凭据助手。'
        if [[ -z "$wanted" ]]; then
            die '没有稳定标签，请用 --commit 指定已审阅的提交或显式选择 --main。'
        fi
    fi
    case "$wanted" in
        main) remote_ref=refs/heads/main; message '已显式选择 main 开发分支。' ;;
        v*) remote_ref="refs/tags/$wanted"; selected_tag="$wanted" ;;
        *) remote_ref="$wanted" ;;
    esac
    if [[ "$remote_ref" == refs/* ]]; then
        advertised="$(repo_git -C "$stage" ls-remote --exit-code --refs "$remote" "$remote_ref" 2>"$stage/git.log" |
            awk -v ref="$remote_ref" '$2==ref {print $1}')" ||
            die '读取目标引用失败，请检查只读 Deploy Key、SSH Agent 或 HTTPS 凭据助手。'
        advertised="${advertised:-}"
        [[ "$advertised" =~ ^[0-9a-f]{40}$ ]] || die '目标引用不可读，请重新核对访问权限和版本。'
    else
        advertised="$remote_ref"
    fi
    git init -q "$stage/git"
    repo_git -C "$stage/git" -c fetch.fsckObjects=true \
        fetch --no-tags --depth=1 "$remote" "$remote_ref" 2>"$stage/git.log" ||
        die 'Git 拉取失败，请检查 GitHub 连通性、目标版本和仓库访问权限。'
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
    deploy/vps.sh deploy/node-ops.sh deploy/panel-ops.sh deploy/docker-ops.sh deploy/panel-web.sh
    deploy/vpn-firewall.sh deploy/panel.compose.yaml deploy/github-credential.sh
    deploy/go-bootstrap.sha256 deploy/lease-protocol
    deploy/nginx/panel.conf.example deploy/nginx/renew-certificate.sh
    deploy/nginx/vasmax2-panel-renew.service deploy/nginx/vasmax2-panel-renew.timer
    panel/Dockerfile panel/composer.json panel/composer.lock panel/package.json panel/package-lock.json
)

select_local_source() {
    candidate=
    local parent="$releases"
    if [[ ! -e "$releases/$revision" && ! -L "$releases/$revision" ]]; then
        [[ -e "$prepared/$revision" || -L "$prepared/$revision" ]] || return 0
        parent="$prepared"
    fi
    candidate="$parent/$revision"
    private_directory "$parent" && private_directory "$candidate" && verify_release "$candidate" "$revision" ||
        { die '无法校验本机保存的版本，请保留现场并检查源码清单与目录权限。'; return 1; }
    [[ "$(<"$candidate/deploy-mode")" == "$mode" ]] ||
        { die '请使用该提交准备时选择的部署模式。'; return 1; }
}

check_source_inputs() {
    local version file
    version="$(<"$candidate/VERSION")" || return 1
    [[ "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] ||
        { die '源码版本清单无效。'; return 1; }
    if [[ -n "$selected_tag" && "$version" != "$selected_tag" ]]; then
        die 'Git 标签与源码 VERSION 不一致。'
        return 1
    fi
    for file in "${manifest_inputs[@]}"; do
        [[ -s "$candidate/$file" && ! -L "$candidate/$file" ]] ||
            { die "版本缺少必须文件：$file"; return 1; }
    done
}

prepare_source() {
    stage="$(mktemp -d "$deploy_state/.staging.XXXXXXXX")"
    sanitize_git
    if ((wizard)); then
        select_wizard_commit
        revision="$ref"
        select_local_source
        if [[ -n "$candidate" ]]; then
            check_source_inputs
            message "复用本机已校验的源码 $revision。"
            return 0
        fi
        remote="$github_https"
    elif [[ -e "$github_token" || -L "$github_token" ]]; then
        secret_file "$github_token" || die 'GitHub 凭据文件权限不安全。'
        remote="$github_https"
    fi
    [[ "$(repo_git -C "$stage" ls-remote --get-url "$remote")" == "$remote" ]] ||
        die 'Git 配置重写了目标地址。请检查系统和 root 的 Git URL 配置。'
    select_remote
    local fetched_source="$stage/release"
    candidate="$fetched_source"
    mkdir -- "$candidate"
    git -C "$stage/git" archive "$revision" | tar -x -C "$candidate"
    check_source_inputs
    select_local_source
    if [[ -n "$candidate" ]]; then
        check_source_inputs
        return 0
    fi
    candidate="$fetched_source"
    printf '%s\n' "$mode" > "$candidate/deploy-mode"
    printf '%s\n' "$revision" > "$candidate/deploy-revision"
    (
        cd -- "$candidate"
        find . -type f ! -path './source.sha256' -print0 |
            sort -z | xargs -0r sha256sum -- > source.sha256
    )
}

verify_release() {
    local dir="$1" expected="$2"
    [[ -d "$dir" && ! -L "$dir" ]] && secret_file "$dir/source.sha256" &&
        secret_file "$dir/deploy-revision" && secret_file "$dir/deploy-mode" ||
        { die '候选版本目录或清单无效。'; return 1; }
    (cd -- "$dir" && sha256sum -c --quiet source.sha256) ||
        { die '候选版本清单校验失败。'; return 1; }
    [[ "$(cat -- "$dir/deploy-revision")" == "$expected" ]] || die '代码版本与版本指针不一致。'
}

# Called only for a verified local release or a freshly archived commit.
# The first bound-lease release predates the explicit compatibility declaration.
release_has_bound_lease() {
    local dir="$1"
    [[ -n "$dir" ]] || return 1
    [[ "$(<"$dir/deploy-revision")" == 34721336a003d93759dbdd38e41df6736a205249 ]] && return 0
    [[ -f "$dir/deploy/lease-protocol" && ! -L "$dir/deploy/lease-protocol" ]] &&
        grep -Eq '^[0-9a-f]{64}  \./deploy/lease-protocol$' "$dir/source.sha256" &&
        [[ "$(<"$dir/deploy/lease-protocol")" == flow.bound_lease_v1 ]]
}

publish_candidate() {
    local destination="${1:-$releases}" source_parent="${candidate%/*}"
    verify_release "$candidate" "$revision"
    if [[ "$candidate" != "$destination/$revision" ]]; then
        sync -f "$candidate" && mv -T -- "$candidate" "$destination/$revision" || return 1
        candidate="$destination/$revision"
        sync "$destination" "$source_parent"
    fi
}

cache_prepared_candidate() {
    if [[ "$candidate" != "$releases/$revision" ]]; then
        private_directory "$prepared" && publish_candidate "$prepared"
    fi
}

set_current() {
    local dir="$1" tmp
    panel_asset_reactivate "${dir##*/}" || return 1
    tmp="$(mktemp -d "$deploy_state/.switch.XXXXXXXX")" || return 1
    if ! ln -s -- "$dir" "$tmp/current" || ! mv -fT -- "$tmp/current" "$deploy_state/current"; then
        rm -rf -- "$tmp"
        return 1
    fi
    rmdir -- "$tmp"
    sync "$deploy_state"
}

backup_size_kib() {
    if (($# == 0)); then
        printf '0\n'
        return
    fi
    local size
    size="$(du -skx --apparent-size --total -- "$@" | awk 'END {print $1}')" &&
        [[ "$size" =~ ^(0|[1-9][0-9]{0,15})$ ]] || return 1
    printf '%s\n' "$size"
}

check_backup_space() {
    # Allow for archive metadata, temporary files, and growth during the capture.
    local margin_kib=262144 component_kib
    local estimate_kib=$margin_kib
    if ((has_node)); then
        component_kib="$(node_backup_size_kib)" || { die '无法估算节点备份空间，服务尚未停写。'; return 1; }
        estimate_kib=$((estimate_kib + component_kib))
    fi
    if ((has_panel && !init_panel)); then
        component_kib="$(panel_backup_size_kib "$margin_kib")" || { die '面板备份空间预检失败，服务尚未停写。'; return 1; }
        estimate_kib=$((estimate_kib + component_kib))
    fi
    check_free_space "$backup_root" "$estimate_kib" || return 1
    message "备份空间预检通过，备份目录所在文件系统预计至少需要 $(((estimate_kib + 1023) / 1024)) MiB。"
}

create_backup() {
    check_backup_space || return 1
    backup_dir="$(mktemp -d "$backup_root/$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")"
    printf '%s\n' "$mode" > "$backup_dir/mode"
    printf '%s\n' "$old_revision" > "$backup_dir/revision"
    printf '%s\n' 'format=3' "backup_id=${backup_dir##*/}" "started_utc=$(date -u +%FT%TZ)" "mode=$mode" \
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

seal_backup() (
    local manifest manifest_name digest
    [[ ! -e "$backup_dir/SHA256SUMS" && ! -L "$backup_dir/SHA256SUMS" ]] || return 1
    printf '%s\n' "sealed_utc=$(date -u +%FT%TZ)" "node_capture=$has_node" \
        "panel_capture=$((has_panel && !init_panel))" >> "$backup_dir/backup-info" || return 1
    manifest="$(mktemp "$backup_dir/.SHA256SUMS.XXXXXXXX")" || return 1
    trap 'rm -f -- "$manifest"' EXIT
    manifest_name="${manifest##*/}"
    (
        cd -- "$backup_dir" || exit 1
        find . -type f ! -path "./$manifest_name" -print0 | sort -z | xargs -0r sha256sum -- > "$manifest"
    ) || return 1
    verify_backup_contents "$backup_dir" "$manifest" >/dev/null || return 1
    digest="$(sha256sum < "$manifest")" || return 1
    sync -f "$backup_dir" && mv -T -- "$manifest" "$backup_dir/SHA256SUMS" && sync "$backup_dir" || return 1
    digest="${digest%% *}"
    # Pin the active transaction outside the backup before allowing a switch.
    printf '%s\n' "$digest" > "$pending/manifest.sha256" && sync "$pending/manifest.sha256" "$pending" || return 1
    message "备份已封存：$backup_dir。请通过独立可信渠道保存备份 ID 和清单 SHA-256 $digest"
)

write_transaction_record() (
    local dir="$1" record
    private_directory "$dir" || return 1
    record="$(mktemp "$dir/.record.XXXXXXXX")" || return 1
    trap 'rm -f -- "$record"' EXIT
    printf '%s\n' "$mode" "$old_revision" "$revision" "${backup_dir##*/}" \
        "$node_quiesced" "$panel_quiesced" "$node_switched" "$panel_switched" \
        "$node_config_intent" "$node_config_digest" > "$record" &&
        atomic_file "$record" "$dir/record" 0600
)

publish_transaction() (
    local dir
    dir="$(mktemp -d "$deploy_state/.pending.XXXXXXXX")" || return 1
    trap 'if [[ -d "$dir" ]]; then rm -rf -- "$dir"; fi' EXIT
    # Quick install requires a browser password change even if interrupted before admin creation.
    if ((quick_install)); then
        atomic_file "$backup_dir/mode" "$dir/admin-browser-setup" 0600 || return 1
    fi
    if [[ "$node_config_intent" == explicit ]]; then
        node_import_digest "$node_config" >/dev/null ||
            { die '显式节点配置权限不安全、为空或超过 1 MiB。'; return 1; }
        atomic_file "$node_config" "$dir/import-node.yaml" 0600 || return 1
    elif [[ "$node_config_intent" == empty ]]; then
        write_default_config "$dir/import-node.yaml" || return 1
        sync "$dir/import-node.yaml" || return 1
    fi
    if [[ "$node_config_intent" == explicit || "$node_config_intent" == empty ]]; then
        node_config_digest="$(node_import_digest "$dir/import-node.yaml")" || return 1
    fi
    write_transaction_record "$dir" || return 1
    mv -T -- "$dir" "$pending" && sync "$deploy_state" || return 1
    printf '%s\n' "$node_config_digest"
)

save_transaction() {
    if [[ -e "$pending" || -L "$pending" ]]; then
        write_transaction_record "$pending"
    else
        node_config_digest="$(publish_transaction)"
    fi
}

# Before sealing there is no manifest to authenticate service state after
# interruption. Pin only the fixed runtime records used by the resume path.
runtime_checkpoint() (
    local component="$1" action="$2" file pin="$pending/$1-services.sha256"
    local -a files
    case "$component" in
        node) files=(node-runtime/service-{0,1,2}) ;;
        panel) files=(panel-service-{panel,database,redis}) ;;
        *) return 1 ;;
    esac
    cd -- "$backup_dir" || return 1
    if [[ "$component" == node ]]; then
        [[ -d node-runtime && ! -L node-runtime ]] && private_directory node-runtime || return 1
    fi
    for file in "${files[@]}"; do secret_file "$file" || return 1; done
    if [[ "$action" == save ]]; then
        sha256sum -- "${files[@]}" > "$pin" && sync "$pin" "$pending"
    else
        secret_file "$pin" && sha256sum -- "${files[@]}" | cmp -s -- "$pin" -
    fi
)

# Save each checkpoint before stopping writers so recovery can resume after interruption.
capture_deployment_backup() {
    if ((has_node)); then
        node_capture_runtime && runtime_checkpoint node save || return 1
        node_quiesced=1
        save_transaction || return 1
        node_stop || return 1
        node_backup || return 1
    fi
    if ((has_panel && !init_panel)); then
        panel_capture_runtime && runtime_checkpoint panel save || return 1
        panel_quiesced=1
        save_transaction || return 1
        panel_backup || return 1
    fi
    seal_backup
}

stop_transaction() {
    local done
    done="$(mktemp -d "$deploy_state/.completed.XXXXXXXX")" || return 1
    mv -T -- "$pending" "$done" || { rmdir -- "$done"; return 1; }
    if ! sync "$deploy_state"; then
        if mv -T -- "$done" "$pending"; then
            sync "$deploy_state" || message '事务路径未能同步，请检查文件系统。'
        else
            message "事务记录保留在 $done，请先核对文件系统。"
        fi
        return 1
    fi
    rm -rf -- "$done" || message "已完成事务，历史临时文件仍保留在 $done。"
}

backup_members() (
    local root="$1" manifest="$2" line file path
    local -A seen=()
    shopt -s dotglob nullglob
    if [[ -e "$root/node-runtime" || -L "$root/node-runtime" ]]; then
        private_directory "$root/node-runtime" || return 1
    fi
    local record_format='^[0-9a-f]{64}  \./([A-Za-z0-9._/-]+)$'
    while IFS= read -r line || [[ -n "$line" ]]; do
        [[ "$line" =~ $record_format ]] || return 1
        file="${BASH_REMATCH[1]}"
        case "$file" in
            mode|revision|backup-info|node-data.tar.gz|wal-xray.json|wal-sbox.json|\
            core-xray.provenance.txt|core-sbox.provenance.txt|\
            panel.env|mysql-root.env|redis.conf|panel-mysql.sql|panel-redis.rdb|\
            panel-storage.tar.gz|panel-sha256.txt|panel-migrations.tsv|panel-web.tar.gz|panel-web-certificate.tar.gz|\
            panel-flow-watermarks.tsv|panel-legacy-traffic-watermarks.tsv|\
            panel-service-panel|panel-service-database|panel-service-redis) ;;
            node-runtime/service-[012]) ;;
            node-runtime/file-*)
                [[ "$file" =~ ^node-runtime/file-(0|[1-9][0-9]?)$ &&
                    -n "${node_runtime_paths[${BASH_REMATCH[1]}]:-}" ]] || return 1
                ;;
            *) return 1 ;;
        esac
        [[ -z "${seen[$file]+duplicate}" ]] && owned_file "$root/$file" || return 1
        seen[$file]=1
        printf '%s\n' "$file" || return 1
    done < "$manifest"
    for path in "$root"/* "$root"/node-runtime/*; do
        file="${path#"$root"/}"
        [[ "$path" != "$manifest" && "$file" != node-runtime ]] || continue
        if [[ "$root" == "$backup_dir" && "${manifest##*/}" == SHA256SUMS ]]; then
            case "$file" in
                # Older activations wrote these private diagnostics after sealing.
                .panel-migration-status.log|.core-stamp)
                    secret_file "$path" || return 1
                    continue
                    ;;
            esac
        fi
        [[ "$file" =~ ^[A-Za-z0-9._/-]+$ && -n "${seen[$file]+listed}" ]] || return 1
    done
)

verify_backup_archive() {
    local path="$1" xray_wal="$2" sbox_wal="$3" members
    case "${path##*/}" in
        node-data.tar.gz) members='^(etc/vasmax|var/log/vasmax|usr/local/xray-core/geodata)(/|$)' ;;
        panel-storage.tar.gz) members='^storage(/|$)' ;;
        *) return 1 ;;
    esac
    tar --absolute-names --quoting-style=escape -tzf "$path" |
        awk -v members="$members" -v archive="${path##*/}" -v xray_wal="$xray_wal" -v sbox_wal="$sbox_wal" '
            $0 !~ members || $0 ~ /(^|\/)\.\.(\/|$)/ { exit 1 }
            { path = $0; sub(/\/$/, "", path); if (seen[path]++) exit 1 }
            $0 ~ /(^|\/)\.(\/|$)|\/\// { exit 1 }
            path == "etc/vasmax/flow-xray/journal.wal" { ++xray }
            path == "etc/vasmax/flow-singbox/journal.wal" { ++sbox }
            END {
                if (NR == 0) exit 1
                if (archive == "node-data.tar.gz" && (xray + 0 != (xray_wal == "present") ||
                    sbox + 0 != (sbox_wal == "present"))) exit 1
            }
        ' || { die "备份归档损坏，含意外或重复路径，或 WAL 与捕获清单不符：${path##*/}"; return 1; }
}

verify_wal_watermark() {
    local path="$1" size
    size="$(stat -c %s -- "$path")" && ((size <= 1024)) || return 1
    parse_wal_watermark "$(<"$path")"
}

parse_wal_watermark() {
    local watermark="$1" journal last ack partial version
    local number='(0|[1-9][0-9]{0,18})' uuid='[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}'
    # No usable checkpoint means there is no durable identity to pair.
    local format='^\{"flowcore_protocol":[1-9][0-9]*,"journal_id":"('"$uuid"')","last_sequence":'"$number"',"acknowledged":'"$number"
    format+=',"policy_version":'"$number"',"pending_bytes":'"$number"',"open_flows":'"$number"',"partial_tail":(true|false)\}$'
    [[ "$watermark" =~ $format ]] || return 1
    journal="${BASH_REMATCH[1]}"; last="${BASH_REMATCH[3]}"; ack="${BASH_REMATCH[4]}"; partial="${BASH_REMATCH[8]}"
    version="${BASH_REMATCH[5]}"
    { ((${#version} < 19)) || [[ "$version" < 9223372036854775808 ]]; } &&
        { ((${#last} < 19)) || [[ "$last" < 9223372036854775808 ]]; } &&
        { ((${#ack} < ${#last})) || { ((${#ack} == ${#last})) && [[ "$ack" == "$last" || "$ack" < "$last" ]]; }; } ||
        return 1
    printf '%s|%s|%s|%s|%s\n' "$journal" "$last" "$ack" "$partial" "$version"
}

verify_panel_wal_pair() {
    local file="$1" core="$2" journal="$3" ack="$4" last="$5" count
    # Compare as decimal strings. A panel snapshot can include external nodes,
    # so a missing or ambiguous journal match is not evidence of sequence 0.
    count="$(awk -F '\t' -v core="$core" -v journal="$journal" -v ack="$ack" -v last="$last" '
        function less(a, b) {
            return length(a) < length(b) || (length(a) == length(b) && "x" a < "x" b)
        }
        NR > 1 && $3 == journal && ($2 == core || (core == "sing-box" && $2 == "singbox")) {
            ++matches
            if (less($4, ack) || less(last, $4)) mismatch = 1
        }
        END {
            if (matches == 1 && mismatch) exit 1
            print matches + 0
        }
    ' "$file")" || { die '配套面板水位不在节点 ACK 与 WAL 末序号之间。'; return 1; }
    if [[ "$count" != 1 ]]; then
        message '面板水位中无法唯一匹配此 WAL。须在离线恢复时确认节点身份及实际末序号。' >&2
    fi
}

verify_node_backup_wals() {
    local root="$1" kind flag member expected digest line listed legacy=0
    local watermark journal last ack partial core
    local -a paths=()
    local -A hashes=()
    for kind in xray sbox; do
        flag="${meta[${kind}_wal]}"
        expected="${meta[${kind}_wal_sha256]:-}"
        if [[ "$flag" == absent ]]; then
            [[ -z "${meta[${kind}_wal_sha256]+listed}" ]] || return 1
            continue
        fi
        watermark="$(verify_wal_watermark "$root/wal-$kind.json")" ||
            { die "节点 WAL 水位无效：$kind"; return 1; }
        IFS='|' read -r journal last ack partial _ <<< "$watermark"
        if [[ "$partial" == true ]]; then
            message "$kind WAL 有未完整写入的尾段。启动节点前须在离线副本复核。" >&2
        fi
        if [[ -n "${meta[${kind}_wal_sha256]+listed}" ]]; then
            [[ "$expected" =~ ^[0-9a-f]{64}$ ]] || return 1
        else
            legacy=1
        fi
        if [[ "${meta[mysql_flow_ledger]:-}" == present ]]; then
            core="$kind"
            if [[ "$kind" == sbox ]]; then core=sing-box; fi
            verify_panel_wal_pair "$root/panel-flow-watermarks.tsv" "$core" "$journal" "$ack" "$last" || return 1
        else
            message "$kind WAL 缺少配套面板水位。须离线配对。" >&2
        fi
        member=etc/vasmax/flow-xray/journal.wal
        if [[ "$kind" == sbox ]]; then member=etc/vasmax/flow-singbox/journal.wal; fi
        paths+=("$member")
        hashes[$member]="$expected"
    done
    ((${#paths[@]})) || return 0

    # GNU tar streams only regular file contents to this command. Nothing is
    # unpacked to disk, and the archive member name is passed as data.
    listed="$(tar -xzf "$root/node-data.tar.gz" --to-command='
        case "$TAR_SIZE" in ""|*[!0-9]*) exit 1 ;; esac
        [ "$TAR_SIZE" -gt 0 ] && [ "$TAR_SIZE" -le 134217728 ] || exit 1
        hash=$(sha256sum) || exit 1
        printf "%s %s\n" "${hash%% *}" "$TAR_FILENAME"
    ' -- "${paths[@]}")" || { die '无法读取归档内的 WAL。'; return 1; }
    for member in "${paths[@]}"; do
        line="$(awk -v member="$member" '$2 == member && NF == 2 { print $1 }' <<< "$listed")"
        digest="${hashes[$member]}"
        [[ "$line" =~ ^[0-9a-f]{64}$ && ( -z "$digest" || "$line" == "$digest" ) ]] ||
            { die "归档内的 WAL 不是预期的常规文件，或内容与水位不匹配：$member"; return 1; }
    done
    if ((legacy)); then
        message '历史备份未记录水位对应的 WAL 摘要。使用前需离线重放归档中的 WAL 并核对水位。' >&2
    fi
}

verify_backup_contents() (
    local root="$1" manifest="$2" members file line key value index captured old_rev
    local -A present=() meta=()
    members="$(backup_members "$root" "$manifest")" ||
        { die '备份缺项、有未列入清单的文件，或清单条目重复或路径无效。'; return 1; }
    while IFS= read -r file; do
        [[ -n "$file" ]] || return 1
        present[$file]=1
    done <<< "$members"
    require_members() {
        local member
        for member in "$@"; do
            [[ -n "${present[$member]+yes}" ]] || { die "备份缺项：$member"; return 1; }
        done
    }
    check_optional() {
        local flag="$1" member="$2"
        case "$flag" in
            present) require_members "$member" && [[ -s "$root/$member" ]] ;;
            absent) [[ -z "${present[$member]+yes}" ]] ;;
            *) return 1 ;;
        esac
    }
    for file in mode revision backup-info; do require_members "$file" || return 1; done
    if [[ -n "$manifest_sha256" ]]; then
        line="$(sha256sum < "$manifest")" && [[ "${line%% *}" == "$manifest_sha256" ]] ||
            { die '封存清单与指定或暂存前记录的摘要不符。'; return 1; }
    fi
    (cd -- "$root" && sha256sum -c --strict --quiet -- "$manifest") ||
        { die '备份摘要不符。'; return 1; }
    while IFS='=' read -r key value; do
        [[ "$key" =~ ^[a-z0-9_]+$ && -z "${meta[$key]+duplicate}" ]] || return 1
        meta[$key]="$value"
    done < "$root/backup-info"
    [[ "${meta[format]:-}" == 3 ]] ||
        { die 'UNVERIFIED 历史备份只有摘要，缺少组件捕获清单，无法确认可暂存。请保留原件并离线复核。'; return 1; }
    if [[ -n "${meta[backup_id]+yes}" && "${meta[backup_id]}" != "${backup_dir##*/}" ]]; then
        die '清单中的备份 ID 与请求不一致。'
        return 1
    fi
    old_rev="$(<"$root/revision")"
    [[ -z "$old_rev" || "$old_rev" =~ ^[0-9a-f]{40}$ ]] || return 1
    [[ "${meta[source_commit]:-}" == "${old_rev:-unknown}" &&
        "${meta[candidate_commit]:-}" =~ ^[0-9a-f]{40}$ && -n "${meta[sealed_utc]:-}" ]] || return 1
    local node=0 panel=0
    case "$(<"$root/mode"):${meta[mode]:-}" in
        node:node) node=1 ;;
        panel:panel) [[ -z "$old_rev" ]] || panel=1 ;;
        all:all) node=1; [[ -z "$old_rev" ]] || panel=1 ;;
        *) die '备份部署范围不一致。'; return 1 ;;
    esac
    [[ "${meta[node_capture]:-}" == "$node" && "${meta[panel_capture]:-}" == "$panel" ]] ||
        { die '备份未完成必需组件的数据捕获。'; return 1; }
    while IFS= read -r file; do
        case "$file" in
            node-*|wal-*|core-*) ((node)) || return 1 ;;
            panel-*|panel.env|mysql-root.env|redis.conf) ((panel)) || return 1 ;;
        esac
    done <<< "$members"
    if ((node)); then
        require_members node-runtime/service-0 node-runtime/service-1 node-runtime/service-2 || return 1
        for index in 0 1 2; do
            line="$(<"$root/node-runtime/service-$index")"
            [[ "$line" =~ ^((active|inactive|failed)\ (enabled|disabled)|absent\ disabled)$ ]] || return 1
        done
        [[ -n "${meta[node_runtime_files]+yes}" ]] || return 1
        captured="${meta[node_runtime_files]}"
        [[ "$captured" =~ ^((0|[1-9][0-9]?)\ )*$ ]] || return 1
        for index in "${!node_runtime_paths[@]}"; do
            case " $captured" in
                *" $index "*) require_members "node-runtime/file-$index" || return 1 ;;
                *) [[ -z "${present[node-runtime/file-$index]+yes}" ]] || return 1 ;;
            esac
        done
        for index in $captured; do [[ -n "${node_runtime_paths[$index]:-}" ]] || return 1; done
        check_optional "${meta[node_data]:-}" node-data.tar.gz &&
            check_optional "${meta[xray_wal]:-}" wal-xray.json &&
            check_optional "${meta[sbox_wal]:-}" wal-sbox.json ||
            { die '节点数据或 WAL 与捕获记录不匹配。'; return 1; }
        if [[ "${meta[xray_wal]}" == present || "${meta[sbox_wal]}" == present ]]; then
            require_members node-data.tar.gz || return 1
        fi
    fi
    if ((panel)); then
        require_members panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz \
            panel-sha256.txt panel-migrations.tsv panel-service-panel panel-service-database panel-service-redis || return 1
        for file in panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz; do
            [[ -s "$root/$file" ]] || { die "面板备份文件为空：$file"; return 1; }
        done
        for file in panel-service-panel panel-service-database panel-service-redis; do
            case "$(<"$root/$file")" in
                running|exited|created|absent) ;;
                *) die "面板服务状态记录无效：$file"; return 1 ;;
            esac
        done
        [[ "${meta[mysql_version]:-}" =~ ^[0-9][0-9A-Za-z.+_-]*$ ]] &&
            check_optional "${meta[mysql_flow_ledger]:-}" panel-flow-watermarks.tsv &&
            check_optional "${meta[mysql_legacy_ledger]:-}" panel-legacy-traffic-watermarks.tsv ||
            { die '面板账本缺少匹配的水位。'; return 1; }
        IFS= read -r line < "$root/panel-migrations.tsv" && [[ "$line" == $'batch\tmigration' ]] || return 1
        case "${meta[mysql_watermarks_bracketed]-legacy}" in
            1) ;;
            legacy) message '历史面板备份没有导出前后水位核对记录。以隔离导入的 SQL 为准。' >&2 ;;
            *) return 1 ;;
        esac
        if [[ "${meta[mysql_flow_ledger]}" == present ]]; then
            awk -F '\t' '
                function sequence(s) {
                    return s ~ /^(0|[1-9][0-9]*)$/ &&
                        (length(s) < 16 || (length(s) == 16 && "x" s <= "x9007199254740991"))
                }
                NR == 1 {
                    header = "server_id\tcore\tjournal_id\tlast_sequence"
                    if ($0 == header) fields = 4
                    else if ($0 == header "\tpacked_sequence") fields = 5
                    else exit 1
                    next
                }
                NF != fields || $1 !~ /^[1-9][0-9]*$/ || $2 !~ /^(xray|singbox|sing-box)$/ ||
                    length($3) != 36 || $3 ~ /[^0-9a-f-]/ || !sequence($4) { exit 1 }
                fields == 5 && (!sequence($5) || $5 + 0 > $4 + 0 || ($5 + 0) % 1024 != 0) { exit 1 }
                seen[$1, ($2 == "singbox" ? "sing-box" : $2), $3]++ { exit 1 }
                END { if (!NR) exit 1 }
            ' "$root/panel-flow-watermarks.tsv" || return 1
        fi
        if [[ "${meta[mysql_legacy_ledger]}" == present ]]; then
            awk -F '\t' '
                NR == 1 { if ($0 != "server_id\tlast_sequence") exit 1; next }
                NF != 2 || $1 !~ /^[1-9][0-9]*$/ || $2 !~ /^[1-9][0-9]*$/ || seen[$1]++ { exit 1 }
                END { if (!NR) exit 1 }
            ' "$root/panel-legacy-traffic-watermarks.tsv" || return 1
        fi
        case "${meta[panel_web]:-}" in
            managed_nginx)
                check_optional present panel-web.tar.gz &&
                    check_optional "${meta[panel_custom_certificate]:-}" panel-web-certificate.tar.gz &&
                    panel_web_verify_archive "$root/panel-web.tar.gz" "${meta[panel_custom_certificate]}" || return 1
                if [[ "${meta[panel_custom_certificate]}" == present ]]; then
                    panel_web_verify_archive "$root/panel-web-certificate.tar.gz" certificate || return 1
                fi
                case "${meta[panel_web_config_paired]-legacy}:${meta[panel_web_origin_paired]-legacy}" in
                    1:1) panel_web_verify_backup_site "$root" "${meta[panel_custom_certificate]}" 1 || return 1 ;;
                    1:legacy)
                        panel_web_verify_backup_site "$root" "${meta[panel_custom_certificate]}" 0 || return 1
                        message '历史备份只记录了证书路径配对。暂存后须离线核对站点域名和回环端口。' >&2 ;;
                    legacy:legacy) message '历史备份未记录站点与面板环境的配对。暂存后须离线核对。' >&2 ;;
                    *) return 1 ;;
                esac ;;
            external_or_legacy)
                check_optional absent panel-web.tar.gz && check_optional absent panel-web-certificate.tar.gz || return 1 ;;
            *) return 1 ;;
        esac
        panel_verify_backup_manifest "$root" "$manifest" || return 1
    fi
    for file in node-data.tar.gz panel-storage.tar.gz; do
        if [[ -n "${present[$file]+yes}" ]]; then
            verify_backup_archive "$root/$file" "${meta[xray_wal]:-}" "${meta[sbox_wal]:-}" || return 1
        fi
    done
    if ((node)); then verify_node_backup_wals "$root" || return 1; fi
    if ((!node)) && [[ -d "$root/node-runtime" ]]; then return 1; fi
    printf '%s\n' "$members"
)

verify_backup() {
    [[ "$1" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}$ ]] ||
        { die '备份 ID 格式无效。'; return 1; }
    local verified="$backup_root/$1" members
    [[ -d "$verified" && ! -L "$verified" ]] && private_directory "$verified" &&
        secret_file "$verified/SHA256SUMS" ||
        { die '备份未封存或清单权限不安全。'; return 1; }
    backup_dir="$verified"
    if [[ "$operation" == restore && -z "$manifest_sha256" ]]; then
        # Freeze this read across staging. A locally computed digest does not authenticate the source.
        local initial
        initial="$(sha256sum < "$verified/SHA256SUMS")" || return 1
        manifest_sha256="${initial%% *}"
    fi
    members="$(verify_backup_contents "$verified" "$verified/SHA256SUMS")" ||
        { die '备份完整性未通过，不能暂存。'; return 1; }
    verified_backup_members="$members"
}

check_restore_source() {
    local supplied="$manifest_sha256"
    if [[ "$operation" == restore && -z "$supplied" && "$stage_unverified" == 0 ]]; then
        die 'UNVERIFIED 未指定外部摘要。请先用 backup-check 核对，取得独立摘要，或明确选择 --stage-unverified 仅供离线复核。'
        return 1
    fi
    verify_backup "$target" || return 1
    if [[ -n "$supplied" ]] && grep -Fxq -- "backup_id=$target" "$backup_dir/backup-info"; then
        backup_source=VERIFIED
        message 'VERIFIED 清单与指定备份 ID 和外部摘要匹配。来源信任依赖摘要的独立保管。'
    else
        message 'UNVERIFIED 未提供独立可信摘要或历史清单未绑定备份 ID。内部校验只能检查完整性。' >&2
        if [[ "$operation" == restore && "$stage_unverified" == 0 ]]; then
            die '历史清单无法绑定备份 ID。请离线核验，或用 --stage-unverified 仅暂存供复核。'
            return 1
        fi
    fi
}

verify_transaction_backup() {
    local manifest_sha256="$manifest_sha256" pinned="$pending/manifest.sha256" digest
    if [[ -e "$pinned" || -L "$pinned" ]]; then
        secret_file "$pinned" || return 1
        digest="$(<"$pinned")"
        [[ "$digest" =~ ^[0-9a-f]{64}$ && ( -z "$manifest_sha256" || "$manifest_sha256" == "$digest" ) ]] ||
            { die '事务清单摘要无效或与外部摘要冲突。'; return 1; }
        manifest_sha256="$digest"
    elif [[ -z "$manifest_sha256" ]]; then
        die 'UNVERIFIED 缺少事务独立记录。请离线核验后用 recover --manifest-sha256 指定可信清单摘要。'
        return 1
    fi
    verify_backup "${backup_dir##*/}" || return 1
    local info="$backup_dir/backup-info"
    if ! grep -Fxq -- "backup_id=${backup_dir##*/}" "$info"; then
        message 'UNVERIFIED 历史事务清单缺少备份 ID 绑定。仅核对事务与指定清单，不执行数据导入。' >&2
    fi
    [[ "$(<"$backup_dir/mode")" == "$mode" && "$(<"$backup_dir/revision")" == "$old_revision" ]] &&
        grep -Fxq -- "candidate_commit=$revision" "$info" ||
        { die '封存备份与当前事务的部署范围或版本不一致。'; return 1; }
}

restore_backup_bundle() {
    local restore_root="$deploy_state/restore-points" output file
    private_directory "$restore_root"
    output="$restore_root/$target"
    if [[ -e "$output" || -L "$output" ]]; then
        # A crash may have published the directory before sync or reporting.
        # Require the same manifest and recheck every member, never overwrite.
        [[ -d "$output" && ! -L "$output" ]] && private_directory "$output" &&
            secret_file "$output/SHA256SUMS" &&
            verify_backup_contents "$output" "$output/SHA256SUMS" >/dev/null ||
            { die '已有恢复点与所选清单不符或内容不完整。保留原件，请离线核对。'; return 1; }
        sync -f "$output" && sync "$restore_root" || return 1
        message "STAGED 来源 $backup_source，已重新核对现有恢复点 $output。尚未导入数据，须离线核对 SQL、WAL 和节点身份。"
        return
    fi
    local required
    required="$(du -sk -- "$backup_dir" | awk '{print $1}')" && [[ "$required" =~ ^[0-9]+$ ]] || return 1
    check_free_space "$restore_root" "$required"
    stage="$(mktemp -d "$restore_root/.restore.XXXXXXXX")"
    output="$stage/bundle"
    mkdir -m 0700 -- "$output"
    # Copy only entries covered by the sealed hash manifest. Never unpack application data here.
    while IFS= read -r file; do
        if [[ "$file" == node-runtime/* ]]; then mkdir -p -m 0700 -- "$output/node-runtime"; fi
        cp -pP -- "$backup_dir/$file" "$output/$file"
    done <<< "$verified_backup_members"
    cp -P -- "$backup_dir/SHA256SUMS" "$output/"
    secret_file "$output/SHA256SUMS" || die '暂存清单不是安全的常规文件。'
    verify_backup_contents "$output" "$output/SHA256SUMS" >/dev/null
    sync -f "$output"
    mv -T -- "$output" "$restore_root/$target"
    sync "$restore_root"
    message "STAGED 来源 $backup_source，恢复点 $restore_root/$target。尚未导入数据。仍须离线复核 SQL、WAL 和节点身份。"
}

list_backups() {
    local entry name sealed
    for entry in "$backup_root"/*; do
        name="${entry##*/}"
        [[ "$name" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}$ && -d "$entry" && ! -L "$entry" ]] || continue
        sealed=未封存
        if secret_file "$entry/SHA256SUMS"; then sealed=已封存待核验; fi
        printf '%s  %s\n' "$name" "$sealed"
    done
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
    local blocked=0 backup_verified=0 stop_node=$((node_switched || (panel_switched && node_quiesced)))
    if [[ "$operation" != recover || "$compatible_recovery" == 0 ]] &&
        [[ -e "$pending/panel-schema-touched" || -e "$pending/node-may-have-written-wal" ]]; then
        blocked=1
    fi
    if ((stop_node)); then
        if ((!has_panel && node_switched)) && [[ -z "$previous" && -f "$SERVICE_FILE" &&
            ! -e "$pending/node-may-have-written-wal" && ! -L "$pending/node-may-have-written-wal" ]] &&
            ! node_unit_owned 0; then
            # The first manager has not started. Authenticate the sealed pre-install
            # state before reloading a unit published just before interruption.
            verify_transaction_backup || return 1
            (node_resume_artifacts="$candidate/node-artifacts"; node_reload_initial_manager_unit) || return 1
            backup_verified=1
        fi
        node_stop || rc=1
    fi
    if ((panel_switched)) && [[ -f "$deploy_state/panel/.owner" ]]; then
        panel_service stop-writers || rc=1
    fi
    if ((blocked)); then
        message '已进入数据库迁移或节点 WAL 写入阶段。核对恢复版本的兼容性后再恢复服务。'
        return 1
    fi
    ((rc == 0)) || return 1
    if ((node_switched || panel_switched)) || [[ -n "$manifest_sha256" ]]; then
        ((backup_verified)) || verify_transaction_backup || return 1
    elif ((node_quiesced || panel_quiesced)); then
        # An interrupted backup needs only the pre-stop service records.
        # Older transactions can fall back to an independently pinned manifest.
        if ! { (( !node_quiesced )) || runtime_checkpoint node verify; } ||
            ! { (( !panel_quiesced )) || runtime_checkpoint panel verify; }; then
            message '停写前的服务状态缺失或与事务记录不一致，须复核完整封存清单。' >&2
            verify_transaction_backup || return 1
        fi
    fi
    if ((node_switched)) && [[ -e "$pending/node-may-have-written-wal" ]]; then
        if [[ -n "$previous" ]]; then
            node_check_recovery_wals "$candidate" "$previous" || return 1
        elif [[ -f "$backup_dir/node-runtime/file-0" ]]; then
            # A pre-existing standalone manager has no verified release to compare.
            node_check_lease_target "" || return 1
        fi
    fi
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
    if ((rc != 0)) && [[ -d "$pending" ]]; then
        if ((stop_node)); then node_stop || message '无法确认节点已停写。'; fi
        if ((panel_switched)) && [[ -f "$deploy_state/panel/.owner" ]]; then
            panel_service stop-writers || message '无法确认面板已停写。'
        fi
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
        if [[ "$operation" == restore || "$operation" == backup-check ]]; then
            message 'REJECTED 备份检查或暂存未完成，禁止据此恢复。' >&2
        fi
        message "操作 $operation 在 $step 失败，退出码 $rc。"
        if [[ "$step" == backup && -n "$backup_dir" && -d "$backup_dir" && ! -e "$backup_dir/SHA256SUMS" ]]; then
            message "未封存的备份文件保留在 $backup_dir。"
        fi
        case "$step" in
            environment|source|staging)
                message '服务切换尚未开始。解决上方依赖、GitHub 凭据或磁盘问题后，重新运行原命令。'
                ;;
            website)
                message '请先在域名商核对 A/AAAA，再在云控制台允许网站 TCP 80 和 443。修正后可继续首次初始化。'
                ;;
        esac
        preserve_build_diagnostics
        if ((transaction)) && [[ -d "$pending" && ! -L "$pending" ]]; then
            if recover_transaction; then
                message '已恢复切换前的运行状态。数据库与流量 WAL 未从备份覆盖。'
            else
                if [[ -z "$previous" ]] &&
                    { ((panel_switched)) && [[ -f "$deploy_config/panel/panel.env" ]] ||
                      ((!has_panel && node_switched)); }; then
                    message '已保留首次安装的配置和备份。排除故障后，用原安装器执行 vps recover --resume-initialization。'
                else
                    message '已保留事务记录和备份。按 VPS 运维文档核对当前状态，再用固定版本安装器执行 vps recover。'
                fi
            fi
        fi
    fi
    if ((rc == 0)) && [[ "$operation" != restore ]]; then message "操作 $operation 已完成。"; fi
    [[ -z "$stage" ]] || rm -rf -- "$stage"
    return "$rc"
}

# shellcheck source=install.sh
source "$script_root/install.sh"
# shellcheck source=deploy/node-ops.sh
source "$script_root/deploy/node-ops.sh"
# shellcheck source=deploy/panel-ops.sh
source "$script_root/deploy/panel-ops.sh"
source "$script_root/deploy/docker-ops.sh"
# shellcheck source=deploy/panel-web.sh
source "$script_root/deploy/panel-web.sh"
# shellcheck source=deploy/vpn-firewall.sh
source "$script_root/deploy/vpn-firewall.sh"
umask 077

main_vps() {
    shift
    if [[ "$operation" == prepare ]] && ((!wizard)); then
        die '请在 VPS 终端运行 sudo bash ./install.sh vps prepare，无需额外参数。'
    fi
    if [[ "$operation" == quick ]]; then
        [[ $# == 2 && "${2:-}" == --confirm-install ]] ||
            die '用法：sudo bash ./install.sh vps quick vpn.example.com --confirm-install'
        panel_valid_domain "$1" || die '只需输入域名，例如 vpn.example.com。'
        [[ -t 0 && -t 1 ]] && (: >/dev/tty) || die '请在 VPS 的 SSH 终端运行，安装后会在终端显示私有登录凭据。'
        panel_domain="$1"
        operation=install
        wizard=1 quick_install=1 mode=all dependencies=1 allow_migrations=1
        node_bootstrap_protocol=hysteria2
    else
        parse_options "$@"
    fi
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
        github-auth)
            detect_os
            install_prerequisites git git
            github_auth
            return
            ;;
        github-auth-remove)
            if [[ -e "$github_token" || -L "$github_token" ]]; then
                secret_file "$github_token" || die '现有 GitHub 凭据文件权限不安全。'
                rm -- "$github_token"
                sync "$deploy_config"
            fi
            message '本站已移除保存的 GitHub 凭据。请在 GitHub 作废不再使用的令牌。'
            return
            ;;
        versions)
            command -v git >/dev/null || die '请先安装 Git。'
            if [[ -e "$github_token" || -L "$github_token" ]]; then
                secret_file "$github_token" || die 'GitHub 凭据文件权限不安全。'
                remote="$github_https"
            fi
            sanitize_git
            [[ "$(repo_git -C "$deploy_state" ls-remote --get-url "$remote")" == "$remote" ]] ||
                die 'Git 配置重写了目标地址。'
            local listing
            listing="$(repo_git -C "$deploy_state" ls-remote --tags --refs "$remote" 2>/dev/null |
                awk '$2 ~ /^refs\/tags\/v[0-9]+\.[0-9]+\.[0-9]+$/ {sub(/^refs\/tags\//, "", $2); print $2}' |
                sort -Vr | sed -n '1,10p')" ||
                die '无法读取 GitHub 版本，请检查服务器的只读凭据和网络。'
            if [[ -n "$listing" ]]; then printf '%s\n' "$listing"
            else message '尚无稳定标签。更新前请选定已审阅的完整提交。'; fi
            return
            ;;
        firewall-status|firewall-remove) vpn_ufw_action "$operation"; return ;;
        backup-list) list_backups; return ;;
        backup-check)
            check_restore_source
            message '内部完整性检查通过。导入前须离线核对实际 SQL 与 WAL。'
            return ;;
        recover|restore) ;;
        *)
            [[ ! -e "$pending" && ! -L "$pending" ]] ||
                die '有未完成的部署事务。请保留原安装目录，按运维文档用 vps recover 处理首次安装或升级中断。'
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
        assets-status|assets-prune)
            [[ -n "$previous" ]] || die '暂无可核对的活动部署。'
            set_mode "$mode"
            ((has_panel)) || die '当前部署没有托管面板。'
            if [[ "$operation" == assets-prune ]]; then
                ((confirm_asset_prune)) || die '请先运行 assets-status 核对，再明确确认清理。'
            fi
            panel_asset_retention "$confirm_asset_prune"
            ;;
        install|update|rollback|prepare)
            if [[ "$operation" == prepare && -n "$previous" ]]; then
                die '本机已有部署。请用 vps update 管理升级。'
            fi
            if ((wizard)) && [[ -n "$previous" ]]; then
                message '已有部署，配置继续保留。请使用 vps status 查看状态；升级请使用 vps update。'
                return
            fi
            if [[ "$operation" == update && -z "$previous" && -z "$mode" ]]; then
                die '首次接管已有节点请显式指定 --mode node。已有独立面板继续使用原环境与升级入口。'
            fi
            if ((wizard && !quick_install)) && [[ -z "$previous" ]]; then
                printf '部署模式 [all 同机个人使用 / node 仅节点 / panel 仅网站，默认 all]：' >&2
                IFS= read -r mode || return 1
            fi
            set_mode "${mode:-all}"
            if ((panel_web_options)) && { ((!has_panel)) || [[ -n "$previous" ]]; }; then
                die '网站参数只用于首次安装面板。已有域名、证书和反代配置会保留。'
            fi
            if [[ -n "$panel_image_id" ]] && ((!has_panel)); then
                die '仅节点部署不使用面板镜像。'
            fi
            if [[ "$operation" == rollback ]]; then
                ((compatible_recovery)) || die '先核对目标版本与当前数据库、面板协议及 WAL 的兼容性，再确认回滚。'
                [[ -n "$previous" && "$target" =~ ^[0-9a-f]{40}$ && "$target" != "$old_revision" ]] ||
                    die '请选择不同的已安装历史提交。'
                revision="$target"; candidate="$releases/$revision"
                verify_release "$candidate" "$revision"
                [[ "$(cat "$candidate/deploy-mode")" == "$mode" ]] || die '历史版本的部署模式不同。'
            fi
            set_step environment '检查 VPS 环境。'
            inventory
            if ((has_panel)) && [[ -z "$previous" && "$operation" != prepare ]]; then
                panel_select_resources
            fi
            if ((quick_install)); then
                local path
                for path in "$CONFIG_DIR" "$deploy_config/panel/panel.env" "$deploy_state/panel/.owner" "${node_runtime_paths[@]}"; do
                    [[ ! -e "$path" && ! -L "$path" ]] ||
                        die "检测到已有的面板或节点文件 $path。请改用原运维入口。"
                done
                message "将为 $panel_domain 安装面板和 Hysteria2（UDP 8443），签发 HTTPS 证书并初始化数据库。"
                message '将安装缺少的依赖。受支持的全新 Debian 或 Ubuntu 主机缺少 Docker 时，将添加官方签名源，软件包可能启动 Docker 和 containerd。'
                message '请先放行 TCP 80/443 和 UDP 8443。安装器不会添加 UFW 入站规则。'
                export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l NEEDRESTART_SUSPEND=1 UCF_FORCE_CONFFOLD=1
                apt_install_options=(-o Dpkg::Options::=--force-confold)
                exec </dev/null
            fi
            install_prerequisites git git curl curl openssl openssl
            local min_disk=6291456
            if ((has_node)); then min_disk=8388608; fi
            if ((has_node && has_panel)); then min_disk=12582912; fi
            check_free_space "$deploy_state" "$min_disk"
            if ((has_node)); then node_preflight; fi
            if [[ "$operation" != rollback ]]; then
                set_step source '获取并核对目标源码。'
                prepare_source
                if [[ "$revision" == "$old_revision" && ! -e "$deploy_state/uninstalled" ]]; then
                    message '当前已选用该提交。可通过 status 查看运行状态。'
                    return
                fi
            fi
            if ((has_node)); then node_check_lease_target "$candidate"; fi
            if ((quick_install)) && [[ ! -e "$candidate/node-artifacts" && ! -L "$candidate/node-artifacts" ]]; then
                node_prepare_quick_go
            fi
            if [[ -n "$resource_profile" && -n "$previous" ]]; then
                die '资源档位参数只用于首次配置。'
            fi
            if ((wizard && has_panel)); then install_docker=1; fi
            if ((install_docker)) && { ((!has_panel)) || [[ -n "$previous" ]]; }; then
                die '自动安装 Docker 仅用于首次面板或同机安装。'
            fi
            if [[ "$operation" == prepare ]]; then
                set_step staging '准备程序和镜像。域名、管理员与网站稍后配置。'
                if ((has_panel)); then
                    panel_install_docker_if_requested
                    panel_check_build_environment
                    panel_check_owned
                fi
                if ((has_node)); then node_prepare; fi
                # Keep verified node artifacts even if preparing the panel is interrupted.
                cache_prepared_candidate
                if ((has_panel)); then panel_prepare; fi
                message "已为 $mode 模式准备提交 $revision。请保留当前源码目录和提交。"
                if ((has_panel)); then message '准备配置时，先把域名解析指向这台 VPS。'; fi
                message '在同一源码目录运行 sudo bash ./install.sh vps，选择同一部署模式并完成设置。'
                return
            fi
            if ((has_panel)); then
                panel_install_docker_if_requested
                [[ -n "$previous" ]] || init_panel=1
                if ((wizard && init_panel && !allow_migrations)); then
                    local choice
                    printf '在托管数据库中创建面板表和首个管理员？[y/N]：' >&2
                    IFS= read -r choice && [[ "$choice" == [yY] ]] || return 1
                    allow_migrations=1
                fi
                panel_preflight
            fi
            node_bootstrap_preflight
            if ((!quick_install)); then vpn_ufw_confirm; fi
            if [[ -n "$node_bootstrap_protocol" && ! -f "$candidate/panel/app/Console/Commands/ProvisionLocalNode.php" ]]; then
                die '所选版本没有本机自动登记功能。请用支持此功能的版本，或选择 --no-init-node。'
            fi
            set_step staging '准备候选版本与组件工件。'
            if ((has_node)); then node_prepare; fi
            if ((quick_install)); then cache_prepared_candidate; fi
            if ((has_panel)); then panel_prepare; panel_publish_assets; fi
            publish_candidate
            set_step backup '记录运行状态并封存更新前的数据。'
            create_backup
            if ((has_node)); then
                if [[ -n "$node_config" ]]; then node_config_intent=explicit
                elif [[ -n "$node_bootstrap_protocol" ]]; then node_config_intent=bootstrap
                elif [[ -e "$CONFIG_FILE" ]]; then node_config_intent=existing
                else node_config_intent=empty
                fi
            fi
            transaction=1
            save_transaction
            node_verify_config_intent
            node_save_bootstrap
            vpn_ufw_save_plan
            capture_deployment_backup
            if ((has_node)); then
                # An explicit update --commit can select a historical release too.
                if [[ "$operation" == rollback ]] || release_has_bound_lease "$previous"; then
                    node_check_recovery_wals "$previous" "$candidate"
                else
                    node_check_lease_target "$candidate"
                fi
            fi
            set_step activation '切换组件并检查本机状态。'
            if ((has_panel)); then
                panel_switched=1
                save_transaction
                if ((wizard && init_panel)); then message '初始化面板并设置首个管理员。'; fi
                panel_activate
            fi
            if ((has_panel && init_panel)); then
                set_step website '启用面板网站入口。'
                vpn_ufw_apply
                panel_web_activate
                node_provision_local
            fi
            if ((has_node)); then
                set_step node '应用节点配置与服务。'
                node_switched=1
                save_transaction
                node_activate
            fi
            set_step version-pointer '提交本机活动版本指针。'
            set_current "$candidate"
            local show_setup=0
            if [[ -e "$pending/node-bootstrap" ]]; then show_setup=1; fi
            stop_transaction
            transaction=0
            rm -f -- "$deploy_state/uninstalled"
            message "已切换到 $revision。"
            if ((has_panel)); then panel_ops_report || message '面板运维摘要暂未写入。'; fi
            if ((has_panel && init_panel)); then panel_show_first_steps "$show_setup"; fi
            ;;
        recover)
            step=recovery
            [[ -d "$pending" && ! -L "$pending" ]] && private_directory "$pending" &&
                secret_file "$pending/record" || die '没有可处理的完整事务记录。'
            local checkpoint
            local -a record=()
            mapfile -t record < "$pending/record"
            ((${#record[@]} == 8 || ${#record[@]} == 10)) || die '事务记录字段数不符。'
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
            [[ -d "$backup_dir" && ! -L "$backup_dir" ]] && private_directory "$backup_dir" || die '事务备份目录无效。'
            node_quiesced="${record[4]}" panel_quiesced="${record[5]}"
            node_switched="${record[6]}" panel_switched="${record[7]}"
            for checkpoint in "$node_quiesced" "$panel_quiesced" "$node_switched" "$panel_switched"; do
                [[ "$checkpoint" == 0 || "$checkpoint" == 1 ]] || die '事务状态无效。'
            done
            [[ "$(<"$candidate/deploy-mode")" == "$mode" ]] &&
                { [[ -z "$previous" ]] || [[ "$(<"$previous/deploy-mode")" == "$mode" ]]; } &&
                ((node_switched <= node_quiesced && node_quiesced <= has_node &&
                  panel_quiesced <= has_panel && panel_switched <= has_panel &&
                  (!node_switched || !has_panel || panel_switched) &&
                  (!(panel_quiesced || panel_switched) || !has_node || node_quiesced))) &&
                { [[ -z "$previous" ]] || ((panel_switched <= panel_quiesced)); } ||
                die '事务检查点与部署范围或停写顺序不一致，保留现场。'
            if [[ -L "$deploy_state/current" ]]; then
                local active
                active="$(readlink -- "$deploy_state/current")"
                [[ "$active" == "$previous" || "$active" == "$candidate" ]] ||
                    die '活动指针与待恢复事务无关，拒绝覆盖。'
            elif [[ -e "$deploy_state/current" || -n "$previous" ]]; then
                die '活动版本指针缺失或无效，请离线核对事务。'
            fi
            if ((${#record[@]} == 10)); then
                node_config_intent="${record[8]}"
                node_config_digest="${record[9]}"
            else
                node_config_intent=historical
            fi
            detect_os
            if ((resume_initialization)); then
                [[ -z "$previous" ]] && ((panel_switched || (!has_panel && node_switched))) ||
                    die '仅可继续已进入切换阶段的首次安装。切换前中断请先用普通 vps recover，再按原参数安装。'
                init_panel="$has_panel"
                if ((has_panel)) &&
                    [[ ! -e "$deploy_config/panel/panel.env" && ! -L "$deploy_config/panel/panel.env" &&
                      ! -e "$deploy_state/panel/.owner" && ! -L "$deploy_state/panel/.owner" &&
                      ! -e "$pending/panel-schema-touched" && ! -e "$pending/node-may-have-written-wal" &&
                      "$node_switched" == 0 ]]; then
                    die '面板配置尚未发布。请用普通 vps recover 结束事务，再用原安装参数重试。'
                fi
                verify_transaction_backup
                node_verify_config_intent
                if [[ "$node_config_intent" == bootstrap ]]; then
                    secret_file "$pending/node-bootstrap" || die '事务缺少本机节点登记材料。'
                fi
                if ((has_panel)); then
                    panel_check_owned
                    if [[ ! -e "$deploy_state/panel/.owner" && -f "$deploy_config/panel/panel.env" ]]; then
                        private_directory "$deploy_config/panel" && private_directory "$deploy_state/panel" &&
                            owned_file "$deploy_config/panel/panel.env" && secret_file "$deploy_config/panel/mysql-root.env" &&
                            owned_file "$deploy_config/panel/redis.conf" || die '首次初始化配置不完整，请保留待恢复目录。'
                        panel_write_owner
                    fi
                    secret_file "$deploy_state/panel/.owner" || die '找不到托管面板配置。'
                    panel_check_admin_input
                fi
                if ((has_node)); then
                    node_prepare_initial_resume
                fi
                # A failed resume must stop writers using the same checkpoints as
                # an interrupted first install.
                transaction=1
                if ((node_switched)); then
                    node_stop
                    node_check_recovery_wals "$candidate" "$candidate"
                fi
                if ((has_panel)); then
                    panel_service stop-writers
                    panel_activate
                    vpn_ufw_apply
                    panel_web_activate
                    node_provision_local
                fi
                if ((has_node)); then
                    node_switched=1
                    save_transaction
                    node_activate
                fi
                set_current "$candidate"
                local show_setup=0
                if [[ -e "$pending/node-bootstrap" ]]; then show_setup=1; fi
                stop_transaction
                transaction=0
                if ((has_panel)); then
                    panel_ops_report || message '面板运维摘要暂未写入。'
                    panel_show_first_steps "$show_setup"
                fi
            else
                recover_transaction || die '恢复有未完成步骤，保留事务记录。'
            fi
            message '已完成事务恢复。'
            ;;
        restore)
            step=verify-backup
            check_restore_source
            restore_backup_bundle
            ;;
        status|start|stop|restart|logs|backup|uninstall|verify-https|admin-url|setup-code)
            [[ -n "$previous" ]] || die '暂无源码部署记录。原节点请继续使用 vasmax 菜单。'
            set_mode "$mode"
            detect_os
            candidate="$previous"; revision="$old_revision"
            verify_release "$candidate" "$revision"
            step="$operation"
            if ((has_node)) && [[ "$operation" == start || "$operation" == restart ]]; then
                # Check before stopping a working node or changing panel state.
                node_check_lease_target "$candidate" installed
            fi
            if [[ "$operation" == backup ]]; then
                if ((has_panel)); then panel_check_engine; fi
                create_backup
                transaction=1
                save_transaction
                capture_deployment_backup
                recover_transaction
                transaction=0
                if ((has_panel)); then panel_ops_report || message '面板运维摘要暂未写入。'; fi
            else
                case "$operation" in
                    status)
                        if ((has_panel)); then
                            panel_service status
                            panel_ops_report || message '面板运维摘要暂未写入。'
                        fi
                        if ((has_node)); then node_service_action status; fi
                        ;;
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
                        panel_ops_report || message '面板运维摘要暂未写入。'
                        ;;
                    admin-url)
                        ((has_panel)) || die '当前部署没有面板。'
                        panel_admin_url
                        ;;
                    setup-code)
                        ((has_panel)) || die '当前部署没有面板。'
                        [[ -t 1 ]] || die '请在私有服务器终端读取一次性代码。'
                        panel_setup_code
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
