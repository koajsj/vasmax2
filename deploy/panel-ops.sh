#!/usr/bin/env bash
# Sourced by deploy/vps.sh. All panel resources belong to one named Compose project.

panel_fail() { printf '面板部署错误：%s\n' "$*" >&2; return 1; }
panel_log() { printf '面板：%s\n' "$*"; }

panel_docker() {
    env -i PATH="$PATH" docker --host unix:///var/run/docker.sock "$@"
}

panel_compose() {
    panel_docker compose --project-name vasmax2-panel \
        --env-file "$deploy_config/panel/panel.env" \
        --env-file "$deploy_config/panel/mysql-root.env" \
        -f "$candidate/deploy/panel.compose.yaml" "$@"
}

panel_check_engine() {
    local server major minor patch
    server="$(panel_docker version --format '{{.Server.Version}}')" ||
        { panel_fail '无法读取本机 Docker Engine 的服务端版本。'; return 1; }
    if [[ ! "$server" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})([-+].*)?$ ||
          "$server" == *-rc* || "$server" == *-beta* || "$server" == *-alpha* ]]; then
        panel_fail '无法确认 Docker Engine 版本。'
        return 1
    fi
    major="${BASH_REMATCH[1]}" minor="${BASH_REMATCH[2]}" patch="${BASH_REMATCH[3]}"
    # Older versions can expose a localhost-only publish to adjacent hosts.
    if ((10#$major < 28 || (10#$major == 28 && (10#$minor < 3 || (10#$minor == 3 && 10#$patch < 3))))); then
        panel_fail '需要 Docker Engine 28.3.3 或更新版本，当前版本无法保证回环端口隔离。'
    fi
}

panel_check_owned() {
    local existing
    existing=$(panel_docker ps -aq --filter label=com.docker.compose.project=vasmax2-panel) || return 1
    if [ -n "$existing" ] && [ ! -f "$deploy_state/panel/.owner" ]; then
        panel_fail '发现同名 Compose 项目，且本机没有 VasmaX2 所有权标记。'
        return 1
    fi
    if [ ! -f "$deploy_state/panel/.owner" ]; then
        local resource
        for resource in vasmax2-panel_database vasmax2-panel_redis; do
            if panel_docker volume inspect "$resource" >/dev/null 2>&1; then
                panel_fail "发现已有卷 $resource，拒绝接管。"; return 1
            fi
        done
        for resource in vasmax2-panel_private vasmax2-panel_egress; do
            if panel_docker network inspect "$resource" >/dev/null 2>&1; then
                panel_fail "发现已有网络 $resource，拒绝接管。"; return 1
            fi
        done
    fi
    if [[ -e "$deploy_state/panel/.owner" || -L "$deploy_state/panel/.owner" ]] &&
        { ! secret_file "$deploy_state/panel/.owner" || [[ "$(cat "$deploy_state/panel/.owner")" != vasmax2-panel-v1 ]]; }; then
        panel_fail '面板所有权标记不匹配。'
        return 1
    fi
}

panel_check_build_environment() {
    local utility
    for utility in docker curl tar sha256sum awk; do
        command -v "$utility" >/dev/null 2>&1 || { panel_fail "缺少所需程序：$utility"; return 1; }
    done
    panel_docker compose version >/dev/null 2>&1 || { panel_fail '需要 Docker Compose 插件。'; return 1; }
    local compose_help
    compose_help="$(panel_docker compose up --help)" && [[ "$compose_help" == *--wait-timeout* ]] ||
        { panel_fail 'Docker Compose 插件需要支持 up --wait-timeout。'; return 1; }
    panel_check_engine || return 1
    local docker_root
    docker_root="$(panel_docker info --format '{{.DockerRootDir}}')" && [[ "$docker_root" == /* ]] ||
        { panel_fail '无法读取本机 Docker 数据目录。'; return 1; }
    check_free_space "$docker_root" 6291456 || return 1
}

panel_select_resources() {
    local available min_total=1792 min_available=1408
    available="$(awk '/^MemAvailable:/ {print int($2/1024); exit}' /proc/meminfo)" &&
        [[ "$available" =~ ^[0-9]+$ ]] ||
        { panel_fail '无法读取可用内存，请检查 /proc/meminfo。'; return 1; }
    if [[ -z "$resource_profile" ]]; then
        if host_uses_low_resources; then resource_profile=low; else resource_profile=standard; fi
    fi
    if [[ "$resource_profile" == standard ]]; then
        min_total=2816
        min_available=2304
        ((host_cpus >= 2)) || { panel_fail 'Standard 需要至少 2 核，请选择 low 或升级 VPS。'; return 1; }
    fi
    panel_log "面板档位 $resource_profile，主机 $host_cpus 核，内存 $host_memory_mib MiB，可用 $available MiB。"
    ((host_memory_mib >= min_total && available >= min_available)) ||
        { panel_fail "面板首装要求总内存至少 $min_total MiB、可用至少 $min_available MiB。请释放内存、扩容或仅部署节点。"; return 1; }
}

panel_preflight() {
    if [[ -f "$candidate/panel/app/Http/Controllers/Portal/RegistrationController.php" ||
          -f "$candidate/panel/app/Http/Controllers/V2/Admin/AccountInvitationController.php" ]]; then
        panel_fail '目标版本仍含邀请码注册功能。请使用关闭注册的修订版，当前服务未切换。'
        return 1
    fi
    panel_check_build_environment || return 1
    [ -f "$candidate/panel/Dockerfile" ] && [ -f "$candidate/deploy/panel.compose.yaml" ] || { panel_fail '候选源码缺少面板文件。'; return 1; }
    [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { panel_fail '候选版本必须是完整提交哈希。'; return 1; }
    panel_check_owned || return 1
    if [ "$init_panel" = 1 ] && [ -e "$deploy_state/panel/.owner" ]; then
        panel_fail '面板已初始化，不能重新初始化。'; return 1
    fi
    if [ "$init_panel" != 1 ] && [ ! -f "$deploy_state/panel/.owner" ]; then
        panel_fail '未找到托管面板，请选择初始化或提供受支持的迁移路径。'; return 1
    fi
    if [[ "$operation" != rollback && "$revision" != "$old_revision" && "$allow_migrations" != 1 ]]; then
        panel_fail '面板升级需要显式允许执行迁移，原面板仍在运行。'; return 1
    fi
    if [ "$init_panel" = 1 ]; then
        local file
        for file in panel-web.sh nginx/panel.conf.example nginx/renew-certificate.sh nginx/vasmax2-panel-renew.service nginx/vasmax2-panel-renew.timer; do
            [[ -f "$candidate/deploy/$file" && ! -L "$candidate/deploy/$file" ]] ||
                { panel_fail '目标源码不包含网站部署组件，请选择支持网站配置的已审阅版本。'; return 1; }
        done
        command -v openssl >/dev/null 2>&1 || { panel_fail '需要 OpenSSL 生成随机凭证。'; return 1; }
        if [[ -z "$panel_domain" && -t 0 ]]; then
            printf '面板主域名（例如 vpn.example.com，只填域名）：' >&2
            IFS= read -r panel_domain || return 1
        fi
        panel_web_mode="${panel_web_mode:-nginx}"
        panel_port="${panel_port:-7001}"
        local dns_package=bind-utils socket_package=iproute
        if [[ "$OS_TYPE" == debian || "$OS_TYPE" == ubuntu ]]; then dns_package=dnsutils; socket_package=iproute2; fi
        local -a website_tools=(ss "$socket_package")
        if [[ "$panel_web_mode" == nginx ]]; then
            website_tools+=(nginx nginx ip "$socket_package")
            if [[ -z "$panel_cert_file$panel_key_file" ]]; then website_tools+=(certbot certbot); fi
        fi
        if [[ "$panel_web_mode" == nginx || -n "$panel_ipv4$panel_ipv6" ]]; then website_tools+=(dig "$dns_package" python3 python3); fi
        install_prerequisites "${website_tools[@]}" || return 1
        if [[ "$panel_web_mode" == nginx && -z "$panel_ipv4$panel_ipv6" ]]; then
            panel_valid_domain "$panel_domain" || { panel_fail '请先输入有效的面板域名。'; return 1; }
            if ! panel_web_detect_ips; then
                ((!quick_install)) || { panel_fail '请核对 DNS。使用 NAT 的 VPS 可改用 sudo bash ./install.sh vps 并填写云控制台显示的公网 IP。'; return 1; }
                [[ -t 0 ]] || return 1
                printf '请输入云控制台显示的公网 IPv4（仅 IPv6 时留空）：' >&2; IFS= read -r panel_ipv4 || return 1
                printf '公网 IPv6（没有时留空）：' >&2; IFS= read -r panel_ipv6 || return 1
            fi
        fi
        panel_web_preflight || return 1
        if [[ "$panel_web_mode" == nginx ]]; then
            panel_log '网站在宿主机使用 80/tcp 与 443/tcp。请核对宿主机和云安全组的入站规则。'
        fi
        local listeners
        listeners="$(ss -H -ltn "sport = :$panel_port")" || return 1
        [[ -z "$listeners" ]] || { panel_fail "回环端口 $panel_port 已被占用。"; return 1; }
        panel_check_admin_input || return 1
    fi
    if [[ "$init_panel" != 1 ]]; then
        private_directory "$deploy_config/panel" && private_directory "$deploy_state/panel" &&
            owned_file "$deploy_config/panel/panel.env" && secret_file "$deploy_config/panel/mysql-root.env" &&
            owned_file "$deploy_config/panel/redis.conf" || return 1
        [[ -z "$panel_domain" ]] || { panel_fail '已有面板域名请单独调整，不在升级时覆盖。'; return 1; }
        panel_check_backup_scope || return 1
        if [[ "$operation" == rollback ]] || ! release_has_bound_lease "$candidate"; then
            local database
            database="$(candidate="$previous"; panel_compose ps -q database)" || return 1
            # A stopped database is checked during activation, before selecting the image.
            if [[ -n "$database" ]]; then panel_check_traffic_compatibility "$database" || return 1; fi
        fi
        if [[ "$operation" != rollback ]]; then panel_review_migrations || return 1; fi
    fi
    if [ -n "${panel_domain:-}" ] && ! [[ "$panel_domain" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]]; then
        panel_fail '面板域名格式无效。'; return 1
    fi
}

panel_check_admin_input() {
    if [[ -n "$admin_password_file" || -n "$admin_account" ]]; then
        panel_valid_admin_account "${admin_account,,}" &&
            [[ "$admin_password_file" == /* ]] && secret_file "$admin_password_file" &&
            [[ "$(stat -c %s "$admin_password_file")" -le 512 ]] ||
            { panel_fail '非交互式初始化需要有效管理员用户名或邮箱及 root 私有的密码文件。'; return 1; }
    else
        ((quick_install)) || [[ -t 0 ]] || { panel_fail '无终端时请提供 --admin-account 和 --admin-password-file。'; return 1; }
    fi
}

panel_valid_admin_account() {
    [[ "${#1}" -le 64 ]] &&
        [[ "$1" =~ ^[a-z0-9][a-z0-9_.-]{2,63}$ || "$1" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]]
}

panel_initial_config() (
    local secret_db secret_root secret_redis app_key app_url hsts=false config_dir state_dir temp workspace buffer_pool mysql_connections mysql_temp_memory redis_memory
    config_dir="$deploy_config/panel"; state_dir="$deploy_state/panel"
    [ ! -e "$config_dir/panel.env" ] && [ ! -e "$state_dir/.owner" ] || { panel_fail '检测到已有面板配置，拒绝覆盖。'; return 1; }
    private_directory "$config_dir" && private_directory "$state_dir" || return 1
    install -d -m 0750 -o 1000 -g 1000 "$state_dir/storage" "$state_dir/storage/app/public" "$state_dir/storage/framework/cache/data" "$state_dir/storage/framework/sessions" "$state_dir/storage/framework/views" "$state_dir/storage/logs/supervisor" "$state_dir/storage/theme" || return 1
    workspace="$(mktemp -d "$deploy_config/.initial-panel.XXXXXXXX")" || return 1
    trap 'if [[ -d "$workspace" ]]; then rm -rf -- "$workspace"; fi' EXIT
    secret_db=$(openssl rand -hex 32) && secret_root=$(openssl rand -hex 32) && secret_redis=$(openssl rand -hex 32) && app_key=$(openssl rand -base64 32) || return 1
    app_url="https://$panel_domain"
    [[ "$panel_web_mode" != nginx ]] || hsts=true
    local panel_cpu=0.90 mysql_cpu=0.60 redis_cpu=0.25 panel_mem=896m mysql_mem=768m redis_mem=512m
    case "$resource_profile" in
        low)
            buffer_pool=96M; mysql_connections=32; mysql_temp_memory=32M; redis_memory=96mb
            panel_cpu=0.50; mysql_cpu=0.30; redis_cpu=0.10
            panel_mem=512m; mysql_mem=512m; redis_mem=256m ;;
        *) buffer_pool=128M; mysql_connections=64; mysql_temp_memory=128M; redis_memory=192mb ;;
    esac
    umask 077
    temp="$workspace/panel.env"
    cat > "$temp" <<CONFIG || return 1
APP_NAME=VasmaX2
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$app_key
APP_URL=$app_url
APP_DOMAIN=$panel_domain
APP_ADMIN_DOMAIN=$panel_admin_domain
APP_USER_DOMAIN=$panel_user_domain
APP_HSTS=$hsts
TRUSTED_PROXY_CIDRS=
SESSION_DRIVER=redis
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
CORS_ALLOWED_ORIGINS=
VASMAX_WEB_MODE=$panel_web_mode
VASMAX_WEB_IPV4=$panel_ipv4
VASMAX_WEB_IPV6=$panel_ipv6
VASMAX_WEB_ACME_EMAIL=$panel_acme_email
VASMAX_WEB_CERT_FILE=$panel_cert_file
VASMAX_WEB_KEY_FILE=$panel_key_file
LOG_CHANNEL=stack
DB_CONNECTION=mysql
DB_HOST=database
DB_PORT=3306
DB_DATABASE=xboard
DB_USERNAME=xboard
DB_PASSWORD=$secret_db
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_PASSWORD=$secret_redis
CACHE_DRIVER=redis
QUEUE_CONNECTION=redis
ENABLE_AUTO_BACKUP_AND_UPDATE=false
INSTALLED=false
VASMAX_REQUIRE_FLOW_CORE=true
VASMAX_PANEL_CONFIG=$config_dir
VASMAX_PANEL_STATE=$state_dir
VASMAX_RESOURCE_PROFILE=${resource_profile:-standard}
VASMAX_MYSQL_BUFFER_POOL=$buffer_pool
VASMAX_MYSQL_MAX_CONNECTIONS=$mysql_connections
VASMAX_MYSQL_TEMPTABLE_RAM=$mysql_temp_memory
PANEL_PORT=$panel_port
PANEL_IMAGE=vasmax2-panel:$revision
CONFIG
    if [[ "$resource_profile" != custom ]]; then
        cat >> "$temp" <<LIMITS || return 1
VASMAX_PANEL_CPUS=$panel_cpu
VASMAX_PANEL_MEM_LIMIT=$panel_mem
VASMAX_MYSQL_CPUS=$mysql_cpu
VASMAX_MYSQL_MEM_LIMIT=$mysql_mem
VASMAX_REDIS_CPUS=$redis_cpu
VASMAX_REDIS_MEM_LIMIT=$redis_mem
LIMITS
    fi
    chown root:1000 "$temp" && chmod 0640 "$temp" || return 1
    temp="$workspace/mysql-root.env"
    printf 'MYSQL_ROOT_PASSWORD=%s\n' "$secret_root" > "$temp" || return 1
    chmod 0600 "$temp" || return 1
    temp="$workspace/redis.conf"
    printf 'bind 0.0.0.0\nprotected-mode yes\nrequirepass %s\nappendonly yes\nmaxmemory %s\nmaxmemory-policy noeviction\ndir /data\n' "$secret_redis" "$redis_memory" > "$temp" || return 1
    chmod 0644 "$temp" && sync -f "$workspace" && mv -T -- "$workspace" "$config_dir" &&
        sync "$deploy_config" && panel_write_owner
)

panel_write_owner() {
    local owner
    owner="$(mktemp "$deploy_state/.panel-owner.XXXXXXXX")" || return 1
    printf '%s\n' 'vasmax2-panel-v1' > "$owner" &&
        atomic_file "$owner" "$deploy_state/panel/.owner" 0600 && rm -f -- "$owner"
}

panel_set_image() {
    local env_file temp
    env_file="$deploy_config/panel/panel.env"
    temp=$(mktemp "$deploy_config/panel/.panel.env.XXXXXX") || return 1
    awk -v image="vasmax2-panel:$revision" 'BEGIN{done=0} /^PANEL_IMAGE=/{print "PANEL_IMAGE=" image; done=1; next} {print} END{if (!done) print "PANEL_IMAGE=" image}' "$env_file" > "$temp" || return 1
    panel_commit_env "$temp" "$env_file"
}

panel_commit_env() {
    chown root:1000 "$1" && chmod 0640 "$1" && sync "$1" &&
        mv -fT -- "$1" "$2" && sync "${2%/*}"
}

panel_review_migrations() {
    local path file old changed=0
    while IFS= read -r -d '' path; do
        file="${path#"$candidate"/panel/}"
        old="$previous/panel/$file"
        if [[ -f "$old" ]] && cmp -s "$path" "$old"; then continue; fi
        printf '  变更的迁移 %s\n' "$file"
        changed=1
    done < <(find "$candidate/panel/database/migrations" -maxdepth 1 -type f -name '*.php' -print0 | sort -z)
    while IFS= read -r -d '' path; do
        file="${path#"$previous"/panel/}"
        [[ ! -f "$candidate/panel/$file" ]] || continue
        printf '  已移除的迁移 %s\n' "$file"
        changed=1
    done < <(find "$previous/panel/database/migrations" -maxdepth 1 -type f -name '*.php' -print0 | sort -z)
    ((changed == 0 || allow_changed_migrations == 1)) ||
        panel_fail '迁移文件发生变更。审阅升级方向、破坏性操作和回退方案后，显式使用 --allow-changed-migrations。'
}

panel_image_matches() {
    local image="${1:-vasmax2-panel:$revision}" details
    details="$(panel_docker image inspect --format '{{.Os}}/{{.Architecture}}/{{index .Config.Labels "org.vasmax2.revision"}}' "$image" 2>/dev/null)" || return 1
    [[ "$details" == "linux/$ARCH/$revision" ]]
}

panel_prepare() {
    local tag="vasmax2-panel:$revision"
    if [[ -n "$panel_image_id" ]]; then
        local image_id
        image_id="$(panel_docker image inspect --format '{{.Id}}' "$panel_image_id" 2>/dev/null)" &&
            [[ "$image_id" == "$panel_image_id" ]] && panel_image_matches "$panel_image_id" ||
            { panel_fail '本机镜像不存在，或镜像架构、SHA-256 和候选提交不匹配。'; return 1; }
        panel_docker image tag "$panel_image_id" "$tag" && panel_image_matches "$tag"
        return
    fi
    if panel_image_matches "$tag"; then return 0; fi
    [[ "$operation" != rollback ]] || { panel_fail '历史面板镜像不可用或提交标记不匹配。'; return 1; }
    local version
    version="$(cat "$candidate/VERSION")" || return 1
    panel_log "准备面板 $version。"
    panel_docker build --target panel \
        --build-arg "VASMAX_PANEL_REVISION=$revision" \
        --build-arg "VASMAX_PRODUCT_VERSION=$version" \
        --label "org.vasmax2.revision=$revision" \
        -t "$tag" "$candidate/panel" > "$stage/panel-build.log" 2>&1 &&
        panel_image_matches "$tag" || panel_fail '候选面板镜像准备或版本校验失败。'
}

# Kept private: manifests are for retention decisions, not HTTP serving.
panel_asset_name() {
    [[ "$1" =~ ^[A-Za-z0-9_.-]+-[A-Za-z0-9_-]{8}\.[A-Za-z0-9]+$ && "$1" != .* ]]
}

panel_asset_manifest_read() {
    local path="$1" name
    secret_file "$path" && [[ -s "$path" && "$(stat -c %s -- "$path")" -le 1048576 ]] || return 1
    while IFS= read -r name || [[ -n "$name" ]]; do
        panel_asset_name "$name" || return 1
        printf '%s\n' "$name" || return 1
    done < "$path"
}

panel_asset_manifest_save() {
    local manifest_root="$deploy_state/asset-manifests" receipt names="$1"
    [[ "$revision" =~ ^[0-9a-f]{40}$ ]] && private_directory "$manifest_root" || return 1
    receipt="$manifest_root/$revision"
    if [[ -e "$receipt" || -L "$receipt" ]]; then
        # A same-source rebuild can produce different hashes. Never forget
        # files previously published for a retained rollback revision.
        panel_asset_manifest_read "$receipt" >> "$names" || return 1
    fi
    sort -u -o "$names" "$names" &&
        [[ -s "$names" && "$(stat -c %s -- "$names")" -le 1048576 ]] &&
        atomic_file "$names" "$receipt" 0600
}

panel_asset_reactivate() {
    local id="$1" retired_root="$deploy_state/asset-retired"
    local receipt="$retired_root/$id"
    [[ "$id" =~ ^[0-9a-f]{40}$ ]] || return 1
    [[ -e "$receipt" || -L "$receipt" ]] || return 0
    [[ -d "$retired_root" && ! -L "$retired_root" && "$(stat -c '%u:%a' -- "$retired_root")" == 0:700 ]] &&
        secret_file "$receipt" && rm -- "$receipt" && sync "$retired_root"
}

panel_asset_retention() (
    local apply="$1" manifest_root="$deploy_state/asset-manifests" retired_root="$deploy_state/asset-retired" dir part id mark name path
    local root=/var/lib/vasmax2-web asset_dir total=0 eligible=0 eligible_bytes=0 removed=0 blocked=0 manifests_ok=1
    local now cutoff last_use ref_age size receipt stamp
    local -A protected=() retired=() active_revisions=() observed=()
    local -a candidates=()
    shopt -s nullglob dotglob
    asset_dir="$root/static/build/assets"
    if [[ ! -e "$asset_dir" && ! -L "$asset_dir" ]]; then
        panel_log '没有托管静态资源目录。'
        return 0
    fi
    for dir in "$root" "$root/static" "$root/static/build" "$asset_dir"; do
        [[ -d "$dir" && ! -L "$dir" && "$(stat -c '%u:%a' -- "$dir")" == 0:755 ]] || return 1
    done
    now="$(date +%s)" || return 1
    cutoff=$((now - 30 * 86400))
    if [[ ! -d "$manifest_root" || -L "$manifest_root" || "$(stat -c '%u:%a' -- "$manifest_root")" != 0:700 ]]; then
        blocked=1
        manifests_ok=0
    fi
    for dir in "$releases"/*; do
        id="${dir##*/}"
        [[ "$id" =~ ^[0-9a-f]{40}$ ]] || continue
        [[ -d "$dir" && ! -L "$dir" ]] && secret_file "$dir/deploy-mode" && secret_file "$dir/deploy-revision" &&
            [[ "$(<"$dir/deploy-revision")" == "$id" ]] || return 1
        part="$(<"$dir/deploy-mode")"
        case "$part" in
            node) continue ;;
            panel|all) ;;
            *) return 1 ;;
        esac
        active_revisions[$id]=1
        ((manifests_ok)) || continue
        if ! mark="$(panel_asset_manifest_read "$manifest_root/$id")"; then
            panel_log "缺少可校验的保留版本资源清单：$id"
            blocked=1
            continue
        fi
        while IFS= read -r name; do protected[$name]=1; done <<< "$mark"
    done
    if [[ -z "$old_revision" ]] || [[ -z "${active_revisions[$old_revision]+found}" ]]; then blocked=1; fi
    if ((!blocked)); then
        for path in "$manifest_root"/*; do
            id="${path##*/}"
            [[ "$id" =~ ^[0-9a-f]{40}$ ]] || continue
            [[ -z "${active_revisions[$id]+found}" ]] || continue
            mark="$(panel_asset_manifest_read "$path")" || return 1
            receipt="$retired_root/$id"
            if [[ -e "$receipt" || -L "$receipt" ]]; then
                [[ -d "$retired_root" && ! -L "$retired_root" && "$(stat -c '%u:%a' -- "$retired_root")" == 0:700 ]] &&
                    secret_file "$receipt" && [[ "$(stat -c %s -- "$receipt")" -le 24 ]] || return 1
                last_use="$(<"$receipt")"
                [[ "$last_use" =~ ^[1-9][0-9]{0,10}$ ]] && ((last_use <= now)) || return 1
            else
                # Start the grace period at observed retirement, not when
                # the release was built or the asset first written.
                last_use="$now"
                observed[$id]=1
            fi
            while IFS= read -r name; do
                ref_age="${retired[$name]:-0}"
                if ((last_use > ref_age)); then retired[$name]="$last_use"; fi
            done <<< "$mark"
        done
    fi
    for path in "$asset_dir"/*; do
        name="${path##*/}"
        panel_asset_name "$name" && owned_file "$path" || continue
        size="$(stat -c %s -- "$path")" || return 1
        [[ "$size" =~ ^[0-9]+$ ]] || return 1
        total=$((total + size))
        ((!blocked)) && [[ -z "${protected[$name]+found}" && -n "${retired[$name]+found}" ]] || continue
        ref_age="$(stat -c %Y -- "$path")" || return 1
        [[ "$ref_age" =~ ^[0-9]+$ ]] || return 1
        if ((ref_age <= cutoff && retired[$name] <= cutoff)); then
            if ((!apply)); then printf '  %s  %s 字节\n' "$name" "$size"; fi
            candidates+=("$path")
            eligible=$((eligible + 1))
            eligible_bytes=$((eligible_bytes + size))
        fi
    done
    panel_log "静态资源：$total 字节。可回收：$eligible 个文件 / $eligible_bytes 字节（保留 30 天）。"
    if ((blocked)); then
        panel_log '保留版本清单不完整，只报告占用；不会删除任何文件。'
        if ((apply)); then return 1; fi
        return 0
    fi
    ((apply)) || return 0
    if ((${#observed[@]} > 0)); then
        private_directory "$retired_root" || return 1
        stamp="$(mktemp "$retired_root/.observed.XXXXXXXX")" || return 1
        trap 'rm -f -- "$stamp"' EXIT
        printf '%s\n' "$now" > "$stamp" || return 1
        for id in "${!observed[@]}"; do
            atomic_file "$stamp" "$retired_root/$id" 0600 || return 1
        done
        panel_log "已开始 ${#observed[@]} 个退役版本的 30 天等待期。"
    fi
    for path in "${candidates[@]}"; do
        owned_file "$path" && rm -- "$path" || return 1
        removed=$((removed + 1))
    done
    if ((removed)); then sync "$asset_dir" || return 1; fi
    panel_log "已回收 $removed 个已退役资源文件。"
)

# Publish immutable hashed files before the corresponding image can serve HTML.
# Old files remain available to open pages and to a recovered or rolled-back image.
panel_publish_assets() (
    local root=/var/lib/vasmax2-web dir file name destination container= workspace temp=
    local -a files=()
    shopt -s nullglob dotglob
    panel_image_matches || { panel_fail '面板镜像版本校验失败。'; return 1; }
    workspace="$(mktemp -d "$deploy_state/.panel-assets.XXXXXXXX")" || return 1
    trap '[[ -z "$container" ]] || panel_docker rm -f "$container" >/dev/null 2>&1; [[ -z "$temp" ]] || rm -f -- "$temp"; rm -rf -- "$workspace"' EXIT
    container="$(panel_docker create --network none "vasmax2-panel:$revision")" || return 1
    [[ "$container" =~ ^[0-9a-f]{64}$ ]] || return 1
    panel_docker cp "$container:/www/public/build/assets" "$workspace/assets" || return 1
    [[ -d "$workspace/assets" && ! -L "$workspace/assets" ]] || return 1
    files=("$workspace/assets"/*)
    ((${#files[@]})) || { panel_fail '面板镜像没有构建资源。'; return 1; }
    for file in "${files[@]}"; do
        [[ -f "$file" && ! -L "$file" ]] ||
            { panel_fail '构建资源包含不支持的目录或文件类型。'; return 1; }
        name="${file##*/}"
        panel_asset_name "$name" ||
            { panel_fail "构建资源名称无效：$name"; return 1; }
    done
    for dir in "$root" "$root/static" "$root/static/build" "$root/static/build/assets"; do
        if [[ ! -e "$dir" && ! -L "$dir" ]]; then mkdir -m 0755 -- "$dir" || return 1; fi
        [[ -d "$dir" && ! -L "$dir" && "$(stat -c %u "$dir")" == 0 &&
           "$(stat -c %a "$dir")" == 755 ]] ||
            { panel_fail "静态资源目录不安全：$dir"; return 1; }
    done
    : > "$workspace/published-names"
    for file in "${files[@]}"; do
        name="${file##*/}"; destination="$root/static/build/assets/$name"
        if [[ -e "$destination" || -L "$destination" ]]; then
            owned_file "$destination" ||
                { panel_fail "现存静态资源归属或权限不正确：$name"; return 1; }
            cmp -s -- "$file" "$destination" || { panel_fail "静态资源文件名冲突：$name"; return 1; }
        else
            temp="$(mktemp "$root/static/build/assets/.asset.XXXXXXXX")" || return 1
            install -m 0644 -- "$file" "$temp" && ln -- "$temp" "$destination" || return 1
            rm -f -- "$temp" || return 1
            temp=
        fi
        printf '%s\n' "$name" >> "$workspace/published-names" || return 1
    done
    sync "$root/static/build/assets" && panel_asset_manifest_save "$workspace/published-names"
)

panel_capture_runtime() {
    local candidate="$previous" service id state
    for service in panel database redis; do
        id="$(panel_compose ps -a -q "$service")" || return 1
        if [[ -n "$id" ]]; then
            [[ "$id" =~ ^[0-9a-f]{12,64}$ ]] || return 1
            state="$(panel_docker inspect --format '{{.State.Status}}' "$id")" || return 1
            [[ "$state" == running || "$state" == exited || "$state" == created ]] || return 1
        else
            state=absent
        fi
        printf '%s\n' "$state" > "$backup_dir/panel-service-$service" || return 1
    done
    sync -f "$backup_dir"
}

panel_wait_storage() {
    local -a services=("$@") ids=()
    local service id attempt states
    for service in "${services[@]}"; do
        id="$(panel_compose ps -q "$service")" || return 1
        [[ "$id" =~ ^[0-9a-f]{12,64}$ ]] || return 1
        ids+=("$id")
    done
    for ((attempt=0; attempt < 67; attempt++)); do
        states="$(panel_docker inspect --format '{{.State.Health.Status}}' "${ids[@]}")" || return 1
        if [[ -n "$states" ]] && ! grep -Fxvq healthy <<< "$states"; then return 0; fi
        sleep 3
    done
    panel_fail '已安装的数据库或 Redis 未通过健康检查。'
}

panel_start_storage() {
    # Existing stateful containers retain their original engine image and mounts.
    # A routine Laravel update must not upgrade an engine before taking a backup.
    panel_compose start database redis && panel_wait_storage database redis
}

panel_mysql_read() {
    panel_docker exec "$1" sh -c \
        'exec env MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot --batch --raw xboard -e "$1"' sh "$2"
}

# Refuse to start an older image against accounting state it cannot read or update.
panel_check_traffic_compatibility() {
    local database="${1:-}" exists table column check migration description
    while read -r table column check migration description; do
        if [[ "$check" == bound_lease ]]; then
            if release_has_bound_lease "$candidate"; then continue; fi
        elif [[ -f "$candidate/panel/database/migrations/$migration.php" ]]; then
            continue
        fi
        if [[ -z "${database:-}" ]]; then
            database="$(panel_compose ps -q database)" || return 1
        fi
        [[ "$database" =~ ^[0-9a-f]{12,64}$ ]] || return 1
        if [[ "$column" != - ]]; then
            exists="$(panel_mysql_read "$database" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$table' AND column_name = '$column'" | sed -n '2p')" || return 1
            if [[ "$exists" == 1 && "$check" == non_null ]]; then
                exists="$(panel_mysql_read "$database" "SELECT EXISTS(SELECT 1 FROM $table WHERE $column IS NOT NULL)" | sed -n '2p')" || return 1
            elif [[ "$exists" == 1 && "$check" == bound_lease ]]; then
                exists="$(panel_mysql_read "$database" "SELECT EXISTS(SELECT 1 FROM $table WHERE JSON_CONTAINS($column, JSON_QUOTE('flow.bound_lease_v1')))" | sed -n '2p')" || return 1
            fi
        else
            exists="$(panel_mysql_read "$database" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$table'" | sed -n '2p')" || return 1
            if [[ "$exists" == 1 ]]; then
                exists="$(panel_mysql_read "$database" "SELECT EXISTS(SELECT 1 FROM $table)" | sed -n '2p')" || return 1
            fi
        fi
        case "$exists" in
            0) continue ;;
            1) panel_fail "目标面板无法兼容${description}。使用兼容版本，或还原配对的数据库和节点 WAL 并完成对账。"; return 1 ;;
            *) return 1 ;;
        esac
    done <<'HISTORY'
v2_vasmax_node_credentials capabilities bound_lease - 已协商的节点绑定租约
v2_vasmax_flow_journals - rows 2026_12_02_000011_create_vasmax_flow_journal 当前 FlowCore 账本
v2_vasmax_node_credentials flow_journal_from non_null 2026_12_02_000011_create_vasmax_flow_journal 已确认的 FlowCore 切换边界
v2_vasmax_legacy_traffic_receipts - rows 2026_12_02_000034_create_vasmax_legacy_traffic_receipts 兼容流量去重收据
v2_vasmax_traffic_periods unattributed_events column 2026_12_11_000001_track_unattributed_period_traffic 当前日/月配额账本
v2_vasmax_flow_closed_ids - rows 2026_12_09_000001_compact_vasmax_flow_history 已归档的连接ID
v2_vasmax_flow_receipt_blocks - rows 2026_12_11_000002_pack_vasmax_flow_receipts 已归档的流量收据
HISTORY
}

panel_snapshot_metadata() {
    local database="$1" directory="$2" version ledger legacy packed
    version="$(panel_mysql_read "$database" 'SELECT VERSION() AS mysql_version' | sed -n '2p')" || return 1
    [[ "$version" =~ ^[0-9][0-9A-Za-z.+_-]*$ ]] || return 1
    printf '%s\n' "mysql_version=$version" >> "$directory/backup-info" || return 1
    panel_mysql_read "$database" 'SELECT batch, migration FROM migrations ORDER BY batch, migration' \
        > "$directory/panel-migrations.tsv" || return 1
    ledger="$(panel_mysql_read "$database" "SELECT COUNT(*) AS flow_table FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'v2_vasmax_flow_journals'" | sed -n '2p')" || return 1
    case "$ledger" in
        0) printf '%s\n' 'mysql_flow_ledger=absent' >> "$directory/backup-info" || return 1 ;;
        1)
            packed="$(panel_mysql_read "$database" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'v2_vasmax_flow_journals' AND column_name = 'packed_sequence'" | sed -n '2p')" || return 1
            case "$packed" in
                0) packed="" ;;
                1) packed=", packed_sequence" ;;
                *) return 1 ;;
            esac
            panel_mysql_read "$database" "SELECT server_id, core, journal_id, last_sequence$packed FROM v2_vasmax_flow_journals ORDER BY server_id, core, journal_id" \
                > "$directory/panel-flow-watermarks.tsv" &&
                printf '%s\n' 'mysql_flow_ledger=present' >> "$directory/backup-info" || return 1 ;;
        *) return 1 ;;
    esac
    legacy="$(panel_mysql_read "$database" "SELECT COUNT(*) AS legacy_table FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'v2_vasmax_legacy_traffic_receipts'" | sed -n '2p')" || return 1
    case "$legacy" in
        0) printf '%s\n' 'mysql_legacy_ledger=absent' >> "$directory/backup-info" || return 1 ;;
        1) panel_mysql_read "$database" 'SELECT server_id, MAX(batch_sequence) AS last_sequence FROM v2_vasmax_legacy_traffic_receipts GROUP BY server_id ORDER BY server_id' \
               > "$directory/panel-legacy-traffic-watermarks.tsv" &&
                printf '%s\n' 'mysql_legacy_ledger=present' >> "$directory/backup-info" || return 1 ;;
        *) return 1 ;;
    esac
}

panel_check_backup_scope() {
    local settings="$deploy_config/panel/panel.env" entry key
    for entry in 'DB_CONNECTION=mysql' 'DB_HOST=database' 'DB_PORT=3306' 'DB_DATABASE=xboard' \
                 'REDIS_HOST=redis' 'REDIS_PORT=6379' "VASMAX_PANEL_CONFIG=$deploy_config/panel" \
                 "VASMAX_PANEL_STATE=$deploy_state/panel"; do
        key="${entry%%=*}"
        if [[ "$(grep -E "^[[:space:]]*(export[[:space:]]+)?${key}[[:space:]]*=" "$settings")" != "$entry" ]]; then
            panel_fail "备份只覆盖托管存储，实际配置 $key 需要单独审查。"
            return 1
        fi
    done
    if grep -Eq '^[[:space:]]*(export[[:space:]]+)?(DATABASE_URL|DB_SOCKET|REDIS_URL)[[:space:]]*=' "$settings"; then
        panel_fail '检测到自定义存储地址或套接字，请先按实际环境安排备份。'
        return 1
    fi
}

panel_backup_volume_path() {
    local service="$1" destination="$2" id path
    id="$(panel_compose ps -a -q "$service")" && [[ "$id" =~ ^[0-9a-f]{12,64}$ ]] ||
        { panel_fail "无法识别备份所需的 $service 容器。"; return 1; }
    path="$(panel_docker inspect --format "{{range .Mounts}}{{if and (eq .Type \"volume\") (eq .Driver \"local\") (eq .Destination \"$destination\")}}{{println .Source}}{{end}}{{end}}" "$id")" &&
        [[ "$path" == /* && "$path" != / && "$path" != *$'\n'* && -d "$path" ]] ||
        { panel_fail "无法识别备份所需的 $service 本地数据卷。"; return 1; }
    printf '%s\n' "$path"
}

panel_backup_size_kib() {
    local candidate="$previous" mysql_path redis_path mysql_kib redis_kib redis_running redis_bytes app_kib
    local margin_kib="$1" redis_fs backup_fs redis_archive_kib
    local paths=("$deploy_state/panel/storage" "$deploy_config/panel")
    panel_check_backup_scope || return 1
    mysql_path="$(panel_backup_volume_path database /var/lib/mysql)" &&
        redis_path="$(panel_backup_volume_path redis /data)" || return 1
    mysql_kib="$(backup_size_kib "$mysql_path")" && redis_kib="$(backup_size_kib "$redis_path")" || return 1
    redis_running="$(panel_compose ps -q redis)" || return 1
    if [[ -n "$redis_running" ]]; then
        redis_bytes="$(panel_compose exec -T redis sh -ec '
            export REDISCLI_AUTH="$REDIS_PASSWORD"
            exec timeout 6 redis-cli --raw INFO memory
        ' | awk -F: '$1 == "used_memory" {sub(/\r$/, "", $2); print $2}')" &&
            [[ "$redis_bytes" =~ ^(0|[1-9][0-9]{0,15})$ ]] ||
            { panel_fail '无法读取运行中 Redis 的内存用量。'; return 1; }
        if (((redis_bytes + 1023) / 1024 > redis_kib)); then redis_kib=$(((redis_bytes + 1023) / 1024)); fi
    fi
    if [[ -d "$panel_web_root/letsencrypt" ]]; then paths+=("$panel_web_root/letsencrypt"); fi
    app_kib="$(backup_size_kib "${paths[@]}")" || return 1
    redis_fs="$(stat -Lc %d -- "$redis_path")" && backup_fs="$(stat -Lc %d -- "$backup_root")" ||
        { panel_fail '无法识别 Redis 数据卷或备份目录所在的文件系统。'; return 1; }
    # SAVE writes its temporary RDB in /data before the RDB is copied to the archive.
    redis_archive_kib=$redis_kib
    if [[ "$redis_fs" == "$backup_fs" ]]; then
        redis_archive_kib=$((redis_archive_kib + redis_kib))
    else
        check_free_space "$redis_path" "$((redis_kib + margin_kib))" || return 1
    fi
    # SQL literals and hex-encoded BLOBs can exceed their stored size.
    printf '%s\n' "$((3 * mysql_kib + redis_archive_kib + app_kib))"
}

panel_backup() (
    local candidate="$previous" db_container redis_container nontransactional temp watermarks
    local env_file="$deploy_config/panel/panel.env"
    panel_check_backup_scope || return 1
    owned_file "$env_file" && cp -pP -- "$env_file" "$backup_dir/panel.env" &&
        owned_file "$backup_dir/panel.env" || return 1
    panel_web_backup || return 1
    cmp -s -- "$env_file" "$backup_dir/panel.env" ||
        { panel_fail '网站备份期间面板环境文件发生变化，请保留配置后重试。'; return 1; }
    panel_compose stop panel || { panel_fail '无法停止 Web、队列与调度写入。'; return 1; }
    panel_start_storage || return 1
    check_archive_mounts "$deploy_state/panel/storage" || return 1
    db_container="$(panel_compose ps -q database)" && redis_container="$(panel_compose ps -q redis)" || return 1
    [[ "$db_container" =~ ^[0-9a-f]{12,64}$ && "$redis_container" =~ ^[0-9a-f]{12,64}$ ]] || return 1
    nontransactional="$(panel_mysql_read "$db_container" "SELECT COUNT(*) AS external_tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND engine <> 'InnoDB'" | sed -n '2p')" || return 1
    [[ "$nontransactional" == 0 ]] || { panel_fail '存在非 InnoDB 数据表，需在独立停写窗口备份。'; return 1; }
    cp -p -- "$deploy_config/panel/"{redis.conf,mysql-root.env} "$backup_dir/" || return 1
    watermarks="$(mktemp -d "$backup_dir/.mysql-watermarks.XXXXXXXX")" || return 1
    trap 'rm -rf -- "$watermarks"' EXIT
    mkdir -- "$watermarks/before" "$watermarks/after" || return 1
    panel_snapshot_metadata "$db_container" "$watermarks/before" 2> "$backup_dir/.panel-error" ||
        { panel_fail '无法记录导出前的数据库版本、迁移或流量账本水位。'; return 1; }
    panel_docker exec "$db_container" sh -c 'exec env MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --single-transaction --quick --set-gtid-purged=OFF --routines --triggers --events --hex-blob xboard' > "$backup_dir/panel-mysql.sql" 2>> "$backup_dir/.panel-error" || return 1
    [[ -s "$backup_dir/panel-mysql.sql" ]] || { panel_fail '数据库备份为空。'; return 1; }
    panel_snapshot_metadata "$db_container" "$watermarks/after" 2>> "$backup_dir/.panel-error" ||
        { panel_fail '无法复核导出后的数据库水位。'; return 1; }
    for temp in "$watermarks"/before/*; do
        cmp -s -- "$temp" "$watermarks/after/${temp##*/}" ||
            { panel_fail '导出前后的迁移记录或流量水位不一致，备份未封存。请在全部相关写入方停写后重试。'; return 1; }
    done
    cat "$watermarks/before/backup-info" >> "$backup_dir/backup-info" &&
        printf '%s\n' 'mysql_watermarks_bracketed=1' >> "$backup_dir/backup-info" || return 1
    for temp in "$watermarks"/before/*.tsv; do
        cp -- "$temp" "$backup_dir/" || return 1
    done
    panel_docker exec "$redis_container" sh -ec 'env REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli SAVE | grep -qx OK' >/dev/null || return 1
    panel_docker cp "$redis_container:/data/dump.rdb" "$backup_dir/panel-redis.rdb" || return 1
    [[ -s "$backup_dir/panel-redis.rdb" ]] || return 1
    tar --one-file-system -C "$deploy_state/panel" -czf "$backup_dir/panel-storage.tar.gz" storage || return 1
    cmp -s -- "$env_file" "$backup_dir/panel.env" ||
        { panel_fail '备份期间面板环境文件发生变化，备份未封存。'; return 1; }
    temp="$backup_dir/panel-sha256.txt"
    (cd "$backup_dir" && sha256sum panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz > "$temp") || return 1
    chmod 0600 "$backup_dir"/panel* "$backup_dir/redis.conf" "$backup_dir/mysql-root.env" || return 1
    rm -f -- "$backup_dir/.panel-error"
)

panel_install_admin() {
    local login admin_password confirm_password browser_setup=0 result=0 choice
    local setup_intent="$pending/admin-browser-setup"
    local LC_ALL=C
    login="$admin_account"
    if ((quick_install)) || { ((resume_initialization)) && [[ -e "$setup_intent" || -L "$setup_intent" ]]; }; then
        secret_file "$setup_intent" && cmp -s -- "$backup_dir/mode" "$setup_intent" ||
            { panel_fail '首装网页改密记录无法核对。请保留待恢复目录。'; return 1; }
        browser_setup=1
    elif ((wizard)) && [[ -t 1 ]]; then
        printf '在网站里设置正式管理员密码？临时登录凭据只显示在此终端。[y/N]：' >&2
        IFS= read -r choice || return 1
        if [[ "$choice" == [yY] ]]; then
            atomic_file "$backup_dir/mode" "$setup_intent" 0600 || return 1
            browser_setup=1
        fi
    fi
    if [[ -n "$admin_password_file" ]]; then
        admin_password="$(cat -- "$admin_password_file")" || return 1
        confirm_password="$admin_password"
    elif ((browser_setup && !resume_initialization)); then
        login=setup-admin
        admin_password="$(openssl rand -hex 24)" || return 1
        admin_password="Aa1!$admin_password"
        confirm_password="$admin_password"
        printf '请私下保存首装登录凭据。若安装中断，续装需要这组凭据。\n用户名：%s\n临时密码：%s\n网站启用后，打开 https://%s/account?login=admin 登录并设置正式密码，再访问管理后台。\n' \
            "$login" "$admin_password" "${panel_admin_domain:-$panel_domain}" > /dev/tty || return 1
    else
        printf '管理员用户名或邮箱：' >&2; IFS= read -r login || return 1
        if ((resume_initialization)); then
            printf '管理员当前密码（尚未创建账号时输入要设置的新密码）：' >&2
        else
            printf '设置管理员密码：' >&2
        fi
        IFS= read -rs admin_password || return 1; printf '\n' >&2
        printf '再次输入管理员密码：' >&2; IFS= read -rs confirm_password || return 1; printf '\n' >&2
    fi
    login="${login,,}"
    panel_valid_admin_account "$login" || { panel_fail '管理员用户名或邮箱无效。'; return 1; }
    if [[ -z "$admin_password" || "$admin_password" != "$confirm_password" ||
        "$admin_password" == *$'\n'* || "$admin_password" == *$'\r'* || "${#admin_password}" -gt 512 ]]; then
        unset admin_password confirm_password
        panel_fail '请提供一致的非空单行密码，最多 512 字节。'
        return 1
    fi
    unset confirm_password
    printf '%s' "$admin_password" | panel_compose run --rm -T --no-deps -e "ADMIN_ACCOUNT=$login" \
        -e "RESUME_INITIALIZATION=$resume_initialization" -e "ADMIN_BROWSER_SETUP=$browser_setup" \
        --entrypoint php panel -d zend.exception_ignore_args=On -r '
        require "/www/vendor/autoload.php";
        $app = require "/www/bootstrap/app.php";
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        $password = stream_get_contents(STDIN);
        $account = getenv("ADMIN_ACCOUNT");
        $email = str_contains($account, "@") ? filter_var($account, FILTER_VALIDATE_EMAIL) : null;
        if ($email === false) { exit(1); }
        $admins = App\Models\User::where("is_admin", 1);
        if ((clone $admins)->exists()) {
            $existing = $admins->where($email === null ? "username" : "email", $account)->first();
            if (getenv("RESUME_INITIALIZATION") !== "1" || $existing === null
                || !App\Services\Auth\AdminAccess::isFull($existing) || !$existing->allowsWebLogin()
                || !App\Services\Auth\WebCredentials::verifies($password, $existing)) {
                fwrite(STDERR, "已存在管理员，停止初始化。\n"); exit(1);
            }
        } else {
            $validator = Illuminate\Support\Facades\Validator::make(
                ["password" => $password, "password_confirmation" => $password],
                ["password" => App\Services\Auth\WebCredentials::passwordRules()]
            );
            if ($validator->fails()) { exit(78); }
            if (!Illuminate\Support\Facades\DB::transaction(static function () use ($email, $password, $account): bool {
                if (!App\Console\Commands\XboardInstall::registerAdmin($email, $password, $email === null ? $account : null)) {
                    return false;
                }
                if (getenv("ADMIN_BROWSER_SETUP") === "1") {
                    $admin = App\Models\User::where("is_admin", 1)
                        ->where($email === null ? "username" : "email", $account)->firstOrFail();
                    $admin->must_change_password = true;
                    $admin->saveOrFail();
                }
                return true;
            })) { exit(1); }
        }
        unset($password);
        $command = Illuminate\Support\Facades\Artisan::all()["xboard:install"];
        App\Console\Commands\XboardInstall::restoreProtectedPlugins($command);
        App\Services\Plugin\PluginManager::installDefaultPlugins();
    ' >/dev/null 2>&1 || result=$?
    unset admin_password
    if ((result == 78)); then panel_fail '新密码须为 12–128 字符，包含大小写字母、数字和符号。'; fi
    return "$result"
}

panel_wait_ready() {
    local attempt host port status
    host="$(panel_web_primary_host)" && port="$(panel_env PANEL_PORT)" || return 1
    for ((attempt=0; attempt < 40; attempt++)); do
        if panel_compose exec -T panel /usr/bin/supervisorctl -c /etc/supervisor/conf.d/supervisord.conf \
                status 'octane:*' 'horizon:*' scheduler >/dev/null 2>&1 &&
            status="$(curl --fail --silent --max-time 3 --noproxy '*' -H "Host: $host" \
                -H 'X-Forwarded-Proto: https' -H 'X-Forwarded-Port: 443' \
                --output /dev/null --write-out '%{http_code}' "http://127.0.0.1:${port:-7001}/account")" &&
            [[ "$status" == 200 ]]; then
            panel_log '面板本机 HTTP 与工作进程检查通过。'
            return 0
        fi
        sleep 3
    done
    panel_fail '面板本机 HTTP 或工作进程未通过检查。'
}

panel_verify_https() {
    local family="${1:-$address_family}" address="${2:-}" site host admin_host user_host path status
    host="$(panel_web_primary_host)" &&
        admin_host="$(panel_env APP_ADMIN_DOMAIN)" && user_host="$(panel_env APP_USER_DOMAIN)" || return 1
    local -a entries=("$host/" "$host/admin/") resolve=()
    [[ -z "$admin_host" ]] || entries+=("$admin_host/admin/")
    [[ -z "$user_host" ]] || entries+=("$user_host/")
    for site in "${entries[@]}"; do
        host="${site%%/*}"
        path="/${site#*/}"
        panel_valid_domain "$host" || return 1
        if [[ -n "$address" ]]; then resolve=(--resolve "$host:443:$address"); fi
        status="$(curl "$family" --proto '=https' --noproxy '*' --fail --silent --show-error "${resolve[@]}" \
            --connect-timeout 8 --max-time 15 --output /dev/null --write-out '%{http_code}' "https://$host$path")" &&
            [[ "$status" == 200 ]] || { panel_fail "无法通过 HTTPS 检查 $host$path。"; return 1; }
    done
    if [[ -n "$address" ]]; then
        panel_log '本机回环 HTTPS 已检查证书及用户、管理入口。公网入口待从外部网络核对。'
    else
        panel_log '已从当前主机经 DNS 检查 HTTPS 证书及两个入口。外部访问需另行核对。'
    fi
    panel_log '本次探测未验证客户端订阅导入或实际流量转发。'
}

panel_admin_url() {
    local host
    host="$(panel_env APP_ADMIN_DOMAIN)" || return 1
    if [[ -z "$host" ]]; then host="$(panel_web_primary_host)" || return 1; fi
    panel_valid_domain "$host" || return 1
    printf 'https://%s/admin/\n' "$host"
}

panel_setup_code() {
    panel_check_owned &&
        panel_compose exec -T panel php -d zend.exception_ignore_args=On /www/artisan vasmax:setup-code --no-interaction --no-ansi
}

panel_show_first_steps() {
    panel_web_summary || panel_log '在 VPS 执行 sudo bash /var/lib/vasmax2/current/install.sh vps admin-url 查看管理入口。'
    if [[ "$1" == 1 && -f "$candidate/panel/app/Console/Commands/IssueInitialSetupCode.php" ]]; then
        panel_log '用安装时创建的管理员登录。在首次设置中确认节点并创建使用者账号。'
        if [[ ! -t 1 ]] || ! panel_setup_code; then
            panel_log '在 VPS 执行 sudo bash /var/lib/vasmax2/current/install.sh vps setup-code 获取一次性代码。'
        fi
    fi
}

panel_ops_directory() {
    local path="$deploy_state/panel/ops"
    if [[ ! -e "$path" && ! -L "$path" ]]; then install -d -m 0755 -- "$path" || return 1; fi
    [[ -d "$path" && ! -L "$path" && "$(stat -c '%u:%a' -- "$path")" == 0:755 ]]
}

panel_ops_report() (
    local expires=null certificate end_date sealed_backup=null backup_id
    panel_ops_directory && panel_web_load || return 1
    if [[ "$panel_web_mode" == nginx ]]; then
        certificate="${panel_cert_file:-$panel_web_root/letsencrypt/live/vasmax2-panel/fullchain.pem}"
        if end_date="$(openssl x509 -in "$certificate" -noout -enddate 2>/dev/null)" &&
            expires="$(date -u -d "${end_date#notAfter=}" +%s 2>/dev/null)" &&
            [[ "$expires" =~ ^[0-9]+$ ]]; then
            :
        else
            expires=null
        fi
    fi
    backup_id="${backup_dir##*/}"
    if [[ "$backup_id" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}$ ]] &&
        secret_file "$backup_dir/SHA256SUMS" && secret_file "$backup_dir/panel-sha256.txt"; then
        printf -v sealed_backup '"%s"' "$backup_id"
    fi
    local resource=null configured redis_info redis_memory=null redis_limit=null redis_oom=null redis_aof_cow=null key value
    configured="$(panel_env VASMAX_RESOURCE_PROFILE)" || configured=
    case "$configured" in low|standard|custom) printf -v resource '"%s"' "$configured" ;; esac
    if redis_info="$(panel_compose exec -T redis sh -ec '
        export REDISCLI_AUTH="$REDIS_PASSWORD"
        exec timeout 6 redis-cli --raw INFO memory persistence errorstats
    ' 2>/dev/null)"; then
        while IFS=: read -r key value; do
            value="${value%$'\r'}"
            case "$key" in
                errorstat_OOM) value="${value#count=}" ;;
                used_memory|maxmemory|aof_last_cow_size) ;;
                *) continue ;;
            esac
            [[ "$value" =~ ^(0|[1-9][0-9]{0,15})$ ]] || continue
            case "$key" in
                errorstat_OOM) redis_oom="$value" ;;
                used_memory) redis_memory="$value" ;;
                maxmemory) redis_limit="$value" ;;
                aof_last_cow_size) redis_aof_cow="$value" ;;
            esac
        done <<< "$redis_info"
    fi
    if [[ "$redis_oom" != null && "$redis_oom" != 0 ]]; then
        panel_log 'Redis 自进程启动或计数重置以来曾因内存上限拒绝写入。请检查队列、会话和持久化空间。'
    fi
    local report="$deploy_state/panel/ops/summary.json" temp
    if [[ -e "$report" || -L "$report" ]]; then owned_file "$report" || return 1; fi
    temp="$(mktemp "$deploy_state/.ops-report.XXXXXXXX")" || return 1
    trap 'rm -f -- "$temp"' EXIT
    if [[ "$sealed_backup" == null && -f "$report" ]]; then
        backup_id="$(sed -nE 's/^  "sealed_backup": "([0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8})"$/\1/p' "$report")" || return 1
        if [[ -n "$backup_id" ]] && secret_file "$backup_root/$backup_id/SHA256SUMS" &&
            secret_file "$backup_root/$backup_id/panel-sha256.txt"; then
            printf -v sealed_backup '"%s"' "$backup_id"
        fi
    fi
    printf '{\n  "checked_at": %s,\n  "revision": "%s",\n  "certificate_expires_at": %s,\n  "resource_profile": %s,\n  "redis_used_bytes": %s,\n  "redis_limit_bytes": %s,\n  "redis_oom_replies": %s,\n  "redis_last_aof_cow_bytes": %s,\n  "sealed_backup": %s\n}\n' \
        "$(date -u +%s)" "$revision" "$expires" "$resource" "$redis_memory" "$redis_limit" "$redis_oom" "$redis_aof_cow" "$sealed_backup" >"$temp" &&
        atomic_file "$temp" "$report" 0644
)

panel_set_host_proxy() {
    local network gateway origins= temp env_file="$deploy_config/panel/panel.env"
    # Both bridges belong to this project. Only their exact host IPv4 gateways
    # may supply forwarded headers, not arbitrary containers on those subnets.
    panel_compose create --no-recreate panel || return 1
    for network in private egress; do
        gateway="$(panel_docker network inspect --format '{{range .IPAM.Config}}{{println .Gateway}}{{end}}' \
            "vasmax2-panel_$network" | awk '/^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$/ {print}')"
        [[ "$gateway" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
        origins="${origins:+$origins,}$gateway/32"
    done
    temp="$(mktemp "$deploy_config/panel/.panel.env.XXXXXX")" || return 1
    awk -v origins="$origins" '$0 == "TRUSTED_PROXY_CIDRS=" { $0 = $0 origins } 1' "$env_file" > "$temp" &&
        panel_commit_env "$temp" "$env_file"
}

panel_activate() {
    local panel_state=running temp
    panel_check_engine || return 1
    if [[ "$init_panel" == 1 ]]; then
        if [[ "$resume_initialization" != 1 ]]; then
            panel_initial_config || return 1
        fi
    else
        panel_state="$(cat "$backup_dir/panel-service-panel")" || return 1
        panel_start_storage && panel_check_traffic_compatibility || return 1
    fi
    panel_ops_directory || { panel_fail '运维摘要目录权限不安全。'; return 1; }
    panel_set_image || return 1
    if [[ "$init_panel" == 1 ]]; then
        panel_compose up -d --no-recreate --wait --wait-timeout 200 database redis || return 1
        panel_compose run --rm -T --no-deps --entrypoint php panel -r '
            exit(defined("PASSWORD_ARGON2ID") && function_exists("imagepng") && extension_loaded("openssl")
                && in_array("mysql", PDO::getAvailableDrivers(), true) ? 0 : 1);' \
            >/dev/null 2>&1 || { panel_fail '面板镜像预检失败，请核对 Argon2id、GD PNG、OpenSSL 与 PDO MySQL 支持后续装。'; return 1; }
    fi
    if [[ "$init_panel" == 1 ]] && grep -Fxq 'TRUSTED_PROXY_CIDRS=' "$deploy_config/panel/panel.env"; then
        panel_set_host_proxy || { panel_fail '无法确定本机 HTTPS 反代使用的 Compose 网桥网关。'; return 1; }
    fi
    if [[ "$operation" != rollback && "$revision" != "$old_revision" ]]; then
        atomic_file "$backup_dir/mode" "$pending/panel-schema-touched" 0600 || return 1
        if [[ "$init_panel" == 1 ]]; then
            panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan migrate --force \
                >/dev/null 2>&1 || { panel_fail '首次迁移未完成。'; return 1; }
            panel_install_admin || { panel_fail '管理员或插件初始化未完成。续装时请使用可登录的完整权限管理员及其当前密码，保留原配置。'; return 1; }
            temp="$(mktemp "$deploy_config/panel/.panel.env.XXXXXX")" || return 1
            sed 's/^INSTALLED=false$/INSTALLED=true/' "$deploy_config/panel/panel.env" >"$temp" &&
                panel_commit_env "$temp" "$deploy_config/panel/panel.env" || return 1
        else
            panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan xboard:update \
                >/dev/null 2>&1 || { panel_fail '迁移或迁移后动作未完成。'; return 1; }
        fi
        panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan migrate:status --no-ansi 2>/dev/null |
            awk '$1 ~ /^[0-9][0-9][0-9][0-9]_[A-Za-z0-9_]+$/ && ($NF=="Ran" || $NF=="Pending") {print $1, $NF}' \
                >> "$log_file" || return 1
    fi
    if [[ "$panel_state" == running || -f "$deploy_state/uninstalled" ]]; then
        panel_compose up -d --no-deps panel && panel_wait_ready || return 1
    else
        panel_restore_stopped_dependencies || return 1
        panel_log '面板原先处于停止状态。已保留其停止状态。'
    fi
}

panel_restore_stopped_dependencies() {
    local service state
    for service in redis database; do
        state="$(cat "$backup_dir/panel-service-$service")" || return 1
        if [[ "$state" != running ]]; then panel_compose stop "$service" || return 1; fi
    done
}

panel_resume() {
    panel_check_engine || return 1
    panel_image_matches || { panel_fail '旧面板镜像缺失或版本标记不匹配。'; return 1; }
    local service status
    # Recovery can follow a partially completed migration even when the old
    # panel was stopped. Validate against the live schema before retagging it.
    if ((panel_switched)); then
        local failed=0
        panel_start_storage && panel_check_traffic_compatibility || failed=1
        panel_restore_stopped_dependencies || return 1
        ((failed == 0)) || return 1
    else
        for service in database redis; do
            status="$(cat "$backup_dir/panel-service-$service")" || return 1
            if [[ "$status" == running ]]; then
                panel_compose start "$service" && panel_wait_storage "$service" || return 1
            else
                panel_compose stop "$service" || return 1
            fi
        done
    fi
    status="$(cat "$backup_dir/panel-service-panel")" || return 1
    if [[ "$status" == running ]]; then
        if ((!panel_switched)); then panel_check_traffic_compatibility || return 1; fi
        panel_set_image && panel_compose up -d --no-deps panel && panel_wait_ready
    else
        panel_set_image && panel_compose stop panel
    fi
}

panel_service() {
    panel_check_owned || return 1
    case "${1:-}" in
        status) panel_compose ps ;;
        start|restart)
            panel_check_engine || return 1
            if [[ "$1" == restart ]]; then panel_compose stop panel || return 1; fi
            panel_start_storage && panel_check_traffic_compatibility &&
                panel_compose up -d --no-deps panel && panel_wait_ready ;;
        stop) panel_compose stop ;;
        stop-writers) panel_compose stop panel ;;
        logs) panel_compose logs --tail=200 panel ;;
        uninstall) panel_compose stop && panel_compose rm -f panel ;;
        *) panel_fail '不支持的面板服务操作。'; return 1 ;;
    esac
}

panel_verify_backup_manifest() {
    local source_dir="$1" verified_manifest="$2"
    # Keep the panel-only manifest for existing operators. Its entries must
    # match the verified bundle, which already hashed all six files.
    awk '
        BEGIN {
            count = split("panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz", expected)
        }
        NR == FNR { sums[substr($2, 3)] = $1; next }
        NF != 2 || FNR > count || $2 != expected[FNR] || ("x" $1) != ("x" sums[$2]) { exit 1 }
        { entries++ }
        END { if (entries != count) exit 1 }
    ' "$verified_manifest" "$source_dir/panel-sha256.txt" ||
        { panel_fail '面板备份清单与封存摘要不一致。'; return 1; }
}
