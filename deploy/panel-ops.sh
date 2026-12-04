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
    server="$(panel_docker version --format '{{.Server.Version}}')" || return 1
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

panel_preflight() {
    local utility
    for utility in docker curl tar sha256sum awk; do
        command -v "$utility" >/dev/null 2>&1 || { panel_fail "缺少所需程序：$utility"; return 1; }
    done
    panel_docker compose version >/dev/null 2>&1 || { panel_fail '需要 Docker Compose 插件。'; return 1; }
    local compose_help
    compose_help="$(panel_docker compose up --help)" && [[ "$compose_help" == *--wait-timeout* ]] ||
        { panel_fail 'Docker Compose 插件需要支持 up --wait-timeout。'; return 1; }
    panel_docker info >/dev/null 2>&1 || { panel_fail 'Docker 守护进程不可访问。'; return 1; }
    panel_check_engine || return 1
    local docker_root
    docker_root="$(panel_docker info --format '{{.DockerRootDir}}')" &&
        [[ "$docker_root" == /* ]] && check_free_space "$docker_root" 6291456 || return 1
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
        command -v openssl >/dev/null 2>&1 || { panel_fail '需要 OpenSSL 生成随机凭证。'; return 1; }
        command -v ss >/dev/null 2>&1 || { panel_fail '需要 ss 检查本机端口。'; return 1; }
        if ss -H -ltn 'sport = :7001' | grep -q .; then panel_fail '端口 7001 已被占用。'; return 1; fi
        [[ -n "$panel_domain" ]] || { panel_fail '请提供 --panel-domain 以设置对外 HTTPS 域名。'; return 1; }
        panel_check_admin_input || return 1
    fi
    if [[ "$init_panel" != 1 ]]; then
        private_directory "$deploy_config/panel" && private_directory "$deploy_state/panel" &&
            owned_file "$deploy_config/panel/panel.env" && secret_file "$deploy_config/panel/mysql-root.env" &&
            owned_file "$deploy_config/panel/redis.conf" || return 1
        [[ -z "$panel_domain" ]] || { panel_fail '已有面板域名请单独调整，不在升级时覆盖。'; return 1; }
        panel_check_backup_scope || return 1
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
        [[ -t 0 ]] || { panel_fail '无终端时请提供 --admin-account 和 --admin-password-file。'; return 1; }
    fi
}

panel_valid_admin_account() {
    [[ "${#1}" -le 64 ]] &&
        [[ "$1" =~ ^[a-z0-9][a-z0-9_.-]{2,63}$ || "$1" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]]
}

panel_initial_config() {
    local secret_db secret_root secret_redis app_key app_url config_dir state_dir temp workspace
    config_dir="$deploy_config/panel"; state_dir="$deploy_state/panel"
    [ ! -e "$config_dir/panel.env" ] && [ ! -e "$state_dir/.owner" ] || { panel_fail '检测到已有面板配置，拒绝覆盖。'; return 1; }
    private_directory "$config_dir" && private_directory "$state_dir" || return 1
    install -d -m 0750 -o 1000 -g 1000 "$state_dir/storage" "$state_dir/storage/app/public" "$state_dir/storage/framework/cache/data" "$state_dir/storage/framework/sessions" "$state_dir/storage/framework/views" "$state_dir/storage/logs/supervisor" "$state_dir/storage/theme" || return 1
    workspace="$(mktemp -d "$deploy_config/.initial-panel.XXXXXXXX")" || return 1
    secret_db=$(openssl rand -hex 32) && secret_root=$(openssl rand -hex 32) && secret_redis=$(openssl rand -hex 32) && app_key=$(openssl rand -base64 32) || return 1
    app_url="https://$panel_domain"
    umask 077
    temp="$workspace/panel.env"
    cat > "$temp" <<CONFIG
APP_NAME=VasmaX2
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$app_key
APP_URL=$app_url
TRUSTED_PROXY_CIDRS=
SESSION_SECURE_COOKIE=true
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
PANEL_PORT=7001
PANEL_IMAGE=vasmax2-panel:$revision
CONFIG
    chown root:1000 "$temp" && chmod 0640 "$temp" || return 1
    temp="$workspace/mysql-root.env"
    printf 'MYSQL_ROOT_PASSWORD=%s\n' "$secret_root" > "$temp"
    chmod 0600 "$temp" || return 1
    temp="$workspace/redis.conf"
    printf 'bind 0.0.0.0\nprotected-mode yes\nrequirepass %s\nappendonly yes\ndir /data\n' "$secret_redis" > "$temp"
    chmod 0644 "$temp" && sync -f "$workspace" && mv -T -- "$workspace" "$config_dir" &&
        sync "$deploy_config" && panel_write_owner
}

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
    [[ "$(panel_docker image inspect --format '{{ index .Config.Labels "org.vasmax2.revision" }}' "vasmax2-panel:$revision" 2>/dev/null)" == "$revision" ]]
}

panel_prepare() {
    if panel_image_matches; then return 0; fi
    [[ "$operation" != rollback ]] || { panel_fail '历史面板镜像不可用或提交标记不匹配。'; return 1; }
    local version
    version="$(cat "$candidate/VERSION")" || return 1
    panel_log "准备面板 $version。"
    panel_docker build --target panel \
        --build-arg "VASMAX_PANEL_REVISION=$revision" \
        --build-arg "VASMAX_PRODUCT_VERSION=$version" \
        --label "org.vasmax2.revision=$revision" \
        -t "vasmax2-panel:$revision" "$candidate/panel" > "$stage/panel-build.log" 2>&1 &&
        panel_image_matches || panel_fail '候选面板镜像准备或版本校验失败。'
}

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
        printf '%s\n' "$state" > "$backup_dir/panel-service-$service"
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

panel_snapshot_metadata() {
    local database="$1" version ledger legacy
    version="$(panel_mysql_read "$database" 'SELECT VERSION() AS mysql_version' | sed -n '2p')" || return 1
    [[ "$version" =~ ^[0-9][0-9A-Za-z.+_-]*$ ]] || return 1
    printf '%s\n' "mysql_version=$version" >> "$backup_dir/backup-info" || return 1
    panel_mysql_read "$database" 'SELECT batch, migration FROM migrations ORDER BY batch, migration' \
        > "$backup_dir/panel-migrations.tsv" || return 1
    ledger="$(panel_mysql_read "$database" "SELECT COUNT(*) AS flow_table FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'v2_vasmax_flow_journals'" | sed -n '2p')" || return 1
    case "$ledger" in
        0) printf '%s\n' 'mysql_flow_ledger=absent' >> "$backup_dir/backup-info" || return 1 ;;
        1) panel_mysql_read "$database" 'SELECT server_id, core, journal_id, last_sequence FROM v2_vasmax_flow_journals ORDER BY server_id, core, journal_id' \
               > "$backup_dir/panel-flow-watermarks.tsv" || return 1 ;;
        *) return 1 ;;
    esac
    legacy="$(panel_mysql_read "$database" "SELECT COUNT(*) AS legacy_table FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'v2_vasmax_legacy_traffic_receipts'" | sed -n '2p')" || return 1
    case "$legacy" in
        0) printf '%s\n' 'mysql_legacy_ledger=absent' >> "$backup_dir/backup-info" || return 1 ;;
        1) panel_mysql_read "$database" 'SELECT server_id, MAX(batch_sequence) AS last_sequence FROM v2_vasmax_legacy_traffic_receipts GROUP BY server_id ORDER BY server_id' \
               > "$backup_dir/panel-legacy-traffic-watermarks.tsv" || return 1 ;;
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

panel_backup() {
    local candidate="$previous" db_container redis_container nontransactional temp
    panel_check_backup_scope || return 1
    panel_compose stop panel || { panel_fail '无法停止 Web、队列与调度写入。'; return 1; }
    panel_start_storage || return 1
    check_archive_mounts "$deploy_state/panel/storage" || return 1
    db_container="$(panel_compose ps -q database)" && redis_container="$(panel_compose ps -q redis)" || return 1
    [[ "$db_container" =~ ^[0-9a-f]{12,64}$ && "$redis_container" =~ ^[0-9a-f]{12,64}$ ]] || return 1
    nontransactional="$(panel_mysql_read "$db_container" "SELECT COUNT(*) AS external_tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND engine <> 'InnoDB'" | sed -n '2p')" || return 1
    [[ "$nontransactional" == 0 ]] || { panel_fail '存在非 InnoDB 数据表，需在独立停写窗口备份。'; return 1; }
    cp -p -- "$deploy_config/panel/"{panel.env,redis.conf,mysql-root.env} "$backup_dir/" || return 1
    panel_docker exec "$db_container" sh -c 'exec env MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --single-transaction --quick --set-gtid-purged=OFF --routines --triggers --events --hex-blob xboard' > "$backup_dir/panel-mysql.sql" 2> "$backup_dir/.panel-error" || return 1
    [[ -s "$backup_dir/panel-mysql.sql" ]] || { panel_fail '数据库备份为空。'; return 1; }
    panel_snapshot_metadata "$db_container" 2>> "$backup_dir/.panel-error" ||
        { panel_fail '无法记录数据库版本、迁移或流量账本水位。'; return 1; }
    panel_docker exec "$redis_container" sh -ec 'env REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli SAVE | grep -qx OK' >/dev/null || return 1
    panel_docker cp "$redis_container:/data/dump.rdb" "$backup_dir/panel-redis.rdb" || return 1
    [[ -s "$backup_dir/panel-redis.rdb" ]] || return 1
    tar --one-file-system -C "$deploy_state/panel" -czf "$backup_dir/panel-storage.tar.gz" storage || return 1
    tar -tzf "$backup_dir/panel-storage.tar.gz" >/dev/null || return 1
    temp="$backup_dir/panel-sha256.txt"
    (cd "$backup_dir" && sha256sum panel.env mysql-root.env redis.conf panel-mysql.sql panel-redis.rdb panel-storage.tar.gz > "$temp") || return 1
    chmod 0600 "$backup_dir"/panel* "$backup_dir/redis.conf" "$backup_dir/mysql-root.env" || return 1
    rm -f -- "$backup_dir/.panel-error"
}

panel_install_admin() {
    local login admin_password confirm_password result=0
    local LC_ALL=C
    login="$admin_account"
    if [[ -n "$admin_password_file" ]]; then
        admin_password="$(cat -- "$admin_password_file")" || return 1
        confirm_password="$admin_password"
    else
        printf '管理员用户名或邮箱：' >&2; IFS= read -r login || return 1
        printf '设置管理员密码：' >&2; IFS= read -rs admin_password || return 1; printf '\n' >&2
        printf '再次输入管理员密码：' >&2; IFS= read -rs confirm_password || return 1; printf '\n' >&2
    fi
    login="${login,,}"
    panel_valid_admin_account "$login" || { panel_fail '管理员用户名或邮箱无效。'; return 1; }
    if [[ "$admin_password" != "$confirm_password" || "$admin_password" == *$'\n'* || "$admin_password" == *$'\r'* ||
        "${#admin_password}" -lt 12 || "${#admin_password}" -gt 128 ]] || ! [[ "$admin_password" =~ [a-z] && "$admin_password" =~ [A-Z] && "$admin_password" =~ [0-9] && "$admin_password" =~ [^a-zA-Z0-9[:space:]] ]]; then
        unset admin_password confirm_password; panel_fail '密码需一致且包含大小写字母、数字及标点，长度 12–128。'; return 1
    fi
    unset confirm_password
    printf '%s' "$admin_password" | panel_compose run --rm -T --no-deps -e "ADMIN_ACCOUNT=$login" \
        -e "RESUME_INITIALIZATION=$resume_initialization" --entrypoint php panel -d zend.exception_ignore_args=On -r '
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
                || !App\Services\Auth\WebCredentials::verifies($password, $existing)) {
                fwrite(STDERR, "已存在管理员，停止初始化。\n"); exit(1);
            }
        } elseif (!App\Console\Commands\XboardInstall::registerAdmin($email, $password, $email === null ? $account : null)) { exit(1); }
        unset($password);
        $command = Illuminate\Support\Facades\Artisan::all()["xboard:install"];
        App\Console\Commands\XboardInstall::restoreProtectedPlugins($command);
        App\Services\Plugin\PluginManager::installDefaultPlugins();
    ' >/dev/null 2>&1 || result=$?
    unset admin_password
    return "$result"
}

panel_wait_ready() {
    local attempt host status
    host="$(sed -nE 's#^APP_URL=https://([a-z0-9.-]+)$#\1#p' "$deploy_config/panel/panel.env")" || return 1
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] || { panel_fail 'APP_URL 必须是面板 HTTPS 域名。'; return 1; }
    for ((attempt=0; attempt < 40; attempt++)); do
        if status="$(curl --fail --silent --max-time 3 --noproxy '*' -H "Host: $host" \
                --output /dev/null --write-out '%{http_code}' http://127.0.0.1:7001/account)" &&
            [[ "$status" == 200 ]] &&
            panel_compose exec -T panel /usr/bin/supervisorctl -c /etc/supervisor/conf.d/supervisord.conf \
                status 'octane:*' 'horizon:*' scheduler >/dev/null 2>&1; then
            panel_log '面板本机 HTTP 与工作进程检查通过。'
            return 0
        fi
        sleep 3
    done
    panel_fail '面板本机 HTTP 或工作进程未通过检查。'
}

panel_verify_https() {
    local host status
    host="$(sed -nE 's#^APP_URL=https://([a-z0-9.-]+)$#\1#p' "$deploy_config/panel/panel.env")" || return 1
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] || return 1
    status="$(curl "$address_family" --proto '=https' --noproxy '*' --fail --silent --show-error \
        --connect-timeout 8 --max-time 15 --output /dev/null --write-out '%{http_code}' "https://$host/account")" &&
        [[ "$status" == 200 ]] || return 1
    panel_log "已通过 HTTPS 证书和账户入口检查（$address_family）。"
}

panel_admin_url() {
    local host admin_path
    host="$(sed -nE 's#^APP_URL=https://([a-z0-9.-]+)$#\1#p' "$deploy_config/panel/panel.env")" || return 1
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] || return 1
    admin_path="$(panel_compose exec -T panel php -r '
        require "/www/vendor/autoload.php";
        $app = require "/www/bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo App\Http\Controllers\VasmaXWebController::adminPath();
    ' 2>/dev/null)" || return 1
    [[ "$admin_path" =~ ^[A-Za-z0-9._-]+$ && "$admin_path" != . && "$admin_path" != .. ]] || return 1
    printf 'https://%s/%s/vasmax\n' "$host" "$admin_path"
}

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
        if [[ "$resume_initialization" != 1 || ! -f "$deploy_config/panel/nginx.conf.example" ]]; then
            if [[ -z "$panel_domain" ]]; then
                panel_domain="$(sed -nE 's#^APP_URL=https://([a-z0-9.-]+)$#\1#p' "$deploy_config/panel/panel.env")" || return 1
                [[ "$panel_domain" =~ ^[a-z0-9.-]+$ ]] || return 1
            fi
            panel_generate_nginx || return 1
        fi
    else
        panel_state="$(cat "$backup_dir/panel-service-panel")" || return 1
    fi
    panel_set_image || return 1
    if [[ "$init_panel" == 1 ]]; then
        panel_compose up -d --no-recreate --wait --wait-timeout 200 database redis || return 1
        panel_compose run --rm -T --no-deps --entrypoint php panel -r 'exit(defined("PASSWORD_ARGON2ID") ? 0 : 1);' \
            >/dev/null 2>&1 || { panel_fail '面板运行环境缺少 Argon2id。'; return 1; }
    else
        panel_start_storage || return 1
    fi
    if [[ "$init_panel" == 1 ]] && grep -Fxq 'TRUSTED_PROXY_CIDRS=' "$deploy_config/panel/panel.env"; then
        panel_set_host_proxy || { panel_fail '无法确定本机 HTTPS 反代使用的 Compose 网桥网关。'; return 1; }
    fi
    if [[ "$operation" != rollback && "$revision" != "$old_revision" ]]; then
        atomic_file "$backup_dir/mode" "$pending/panel-schema-touched" 0600 || return 1
        if [[ "$init_panel" == 1 ]]; then
            panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan migrate --force \
                >/dev/null 2>&1 || { panel_fail '首次迁移未完成。'; return 1; }
            panel_install_admin || { panel_fail '初始化管理员或插件失败。'; return 1; }
            temp="$(mktemp "$deploy_config/panel/.panel.env.XXXXXX")" || return 1
            sed 's/^INSTALLED=false$/INSTALLED=true/' "$deploy_config/panel/panel.env" >"$temp" &&
                panel_commit_env "$temp" "$deploy_config/panel/panel.env" || return 1
        else
            panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan xboard:update \
                >/dev/null 2>&1 || { panel_fail '迁移或迁移后动作未完成。'; return 1; }
        fi
        panel_compose run --rm -T --no-deps --entrypoint php panel /www/artisan migrate:status --no-ansi 2>/dev/null |
            awk '$1 ~ /^[0-9][0-9][0-9][0-9]_[A-Za-z0-9_]+$/ && ($NF=="Ran" || $NF=="Pending") {print $1, $NF}' \
                > "$backup_dir/.panel-migration-status.log" || return 1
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
    panel_set_image || return 1
    local service status
    for service in database redis panel; do
        status="$(cat "$backup_dir/panel-service-$service")" || return 1
        if [[ "$status" == running ]]; then
            if [[ "$service" == panel ]]; then
                panel_compose up -d --no-deps panel || return 1
            else
                panel_compose start "$service" && panel_wait_storage "$service" || return 1
            fi
        else
            panel_compose stop "$service" || return 1
        fi
    done
    if [[ "$status" == running ]]; then panel_wait_ready || return 1; fi
}

panel_generate_nginx() {
    local template="$candidate/deploy/nginx/panel.conf.example" output
    output="$(mktemp "$deploy_config/panel/.nginx.XXXXXXXX")" || return 1
    sed "s/panel.example.invalid/$panel_domain/g" "$template" > "$output" &&
        atomic_file "$output" "$deploy_config/panel/nginx.conf.example" 0600 || return 1
    rm -f -- "$output"
    panel_log '已生成反代配置样例。配置证书后按部署文档启用。'
}

panel_service() {
    panel_check_owned || return 1
    case "${1:-}" in
        status) panel_compose ps ;;
        start) panel_check_engine && panel_start_storage && panel_compose up -d --no-deps panel && panel_wait_ready ;;
        stop) panel_compose stop ;;
        stop-writers) panel_compose stop panel ;;
        restart) panel_check_engine && panel_compose stop panel && panel_start_storage && panel_compose up -d --no-deps panel && panel_wait_ready ;;
        logs) panel_compose logs --tail=200 panel ;;
        uninstall) panel_compose stop && panel_compose rm -f panel ;;
        *) panel_fail '不支持的面板服务操作。'; return 1 ;;
    esac
}

panel_stage_restore() {
    local source_dir=${1:?backup path required}
    [ -f "$source_dir/panel-sha256.txt" ] || { panel_fail '备份校验清单不存在。'; return 1; }
    (cd "$source_dir" && sha256sum -c panel-sha256.txt) || { panel_fail '备份校验失败。'; return 1; }
    tar -tzf "$source_dir/panel-storage.tar.gz" >/dev/null || return 1
    panel_log '备份已校验，尚未覆盖数据库或文件。'
}
