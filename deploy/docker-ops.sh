#!/usr/bin/env bash
# Sourced by vps.sh. This path is for a new panel host with no container engine.
panel_install_docker_if_requested() (
    if command -v docker >/dev/null; then
        # panel_preflight verifies the daemon, minimum version and Compose.
        return 0
    fi
    ((install_docker)) || return 0

    local codename='' answer package state version key_id installed_unit path
    local base="https://download.docker.com/linux/$OS_TYPE"
    local key=/etc/apt/keyrings/vasmax2-docker.asc source=/etc/apt/sources.list.d/vasmax2-docker.sources
    codename="$(awk -F= '$1 == "VERSION_CODENAME" {gsub(/"/, "", $2); print $2; exit}' /etc/os-release)" || return 1
    case "$OS_TYPE:$OS_VERSION:$codename" in
        debian:12:bookworm|debian:13:trixie|ubuntu:22.04:jammy|ubuntu:24.04:noble|ubuntu:26.04:resolute) ;;
        *) die 'Docker 自动安装仅支持列明的 Debian 和 Ubuntu LTS；请按发行版手动安装。'; return 1 ;;
    esac
    [[ "$(dpkg --print-architecture)" == "$ARCH" && "$ARCH" =~ ^(amd64|arm64)$ ]] || return 1
    for package in docker.io docker-ce docker-ce-cli docker-compose docker-compose-plugin docker-buildx-plugin \
        containerd containerd.io runc podman-docker docker-buildx moby-engine; do
        state="$(dpkg-query -W -f='${db:Status-Status}' "$package" 2>/dev/null || :)"
        [[ -z "$state" || "$state" == not-installed ]] ||
            { die "检测到现有容器环境软件包 $package；请由运维者处理。"; return 1; }
    done
    for installed_unit in docker.service docker.socket containerd.service; do
        path="$(systemctl show --property=FragmentPath --value "$installed_unit")" || return 1
        [[ -z "$path" ]] || { die "检测到现有服务 $installed_unit；请手动处理。"; return 1; }
    done
    for path in /etc/docker /var/lib/docker /var/lib/containerd /run/docker.sock /run/containerd/containerd.sock; do
        [[ ! -e "$path" && ! -L "$path" ]] || { die "检测到现有数据或服务 $path；已保留。"; return 1; }
    done
    local -a apt_sources=()
    shopt -s nullglob
    apt_sources=(/etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources)
    [[ ! -f /etc/apt/sources.list ]] || apt_sources+=(/etc/apt/sources.list)
    for path in "${apt_sources[@]}"; do
        [[ "$path" == "$source" ]] && continue
        if grep -Fq 'download.docker.com' "$path"; then die '检测到已有 Docker 软件源；请手动处理。'; return 1; fi
    done
    if ((!quick_install)); then
        [[ -t 0 ]] || { die 'Docker 软件源和服务变更需要交互确认。'; return 1; }
        printf '将添加 Docker 官方签名软件源并安装 Docker CE、containerd 和 Compose。软件包可能启用并启动服务，Docker 会管理容器网络规则。输入 INSTALL DOCKER 确认：' >&2
        IFS= read -r answer && [[ "$answer" == 'INSTALL DOCKER' ]] || return 1
    fi

    export NEEDRESTART_MODE=l NEEDRESTART_SUSPEND=1
    local work
    work="$(mktemp -d "$deploy_state/.docker-apt.XXXXXXXX")" || return 1
    trap 'rm -rf -- "$work"' EXIT
    local -a apt_policy=(-o Acquire::AllowInsecureRepositories=false -o Acquire::AllowDowngradeToInsecureRepositories=false \
        -o Acquire::Check-Valid-Until=true -o APT::Get::AllowUnauthenticated=false)
    if ! command -v gpg >/dev/null; then
        apt-get "${apt_policy[@]}" -o APT::Update::Error-Mode=any update &&
            apt-get "${apt_policy[@]}" "${apt_install_options[@]}" install -y --no-install-recommends --no-remove gnupg ca-certificates || return 1
    fi
    curl --disable -fsS --proto '=https' --connect-timeout 10 --max-time 60 --max-filesize 65536 \
        -o "$work/key.asc" "$base/gpg" || return 1
    key_id="$(gpg --batch --no-options --homedir "$work" --show-keys --with-colons "$work/key.asc" |
        awk -F: '$1 == "pub" {count++; primary=1} primary && $1 == "fpr" {print $10; primary=0} END {if (count != 1) exit 1}')" || return 1
    [[ "$key_id" == 9DC858229FC7DD38854AE2D88D81803C0EBFCD88 ]] ||
        { die 'Docker 签名密钥指纹不匹配。'; return 1; }

    printf 'Types: deb\nURIs: %s\nSuites: %s\nComponents: stable\nArchitectures: %s\nSigned-By: %s\n' \
        "$base" "$codename" "$ARCH" "$key" >"$work/source"
    if [[ ! -e /etc/apt/keyrings && ! -L /etc/apt/keyrings ]]; then
        install -d -m 0755 /etc/apt/keyrings || return 1
    fi
    for path in /etc/apt/keyrings /etc/apt/sources.list.d; do
        [[ -d "$path" && ! -L "$path" && "$(stat -c '%u:%a' "$path")" == 0:755 ]] || return 1
    done
    if [[ -e "$key" || -L "$key" ]]; then
        owned_file "$key" && cmp -s "$work/key.asc" "$key" || return 1
    else
        atomic_file "$work/key.asc" "$key" 0644 || return 1
    fi
    if [[ -e "$source" || -L "$source" ]]; then
        owned_file "$source" && cmp -s "$work/source" "$source" || return 1
    else
        atomic_file "$work/source" "$source" 0644 || return 1
    fi
    apt-get "${apt_policy[@]}" -o APT::Update::Error-Mode=any update || return 1
    local -a versions=()
    local engine=''
    for package in docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin; do
        version="$(apt-cache policy "$package" | awk '$1 == "Candidate:" {print $2}')" || return 1
        [[ "$version" =~ ^[0-9][0-9A-Za-z.+:~_-]*$ ]] || return 1
        apt-cache madison "$package" | awk -F'|' -v version="$version" -v source="$base $codename/stable $ARCH Packages" '
            {gsub(/^[ \t]+|[ \t]+$/, "", $2); gsub(/^[ \t]+|[ \t]+$/, "", $3)}
            $2 == version {if ($3 != source) exit 1; found=1}
            END {if (!found) exit 1}
        ' || { die "$package 的候选版本无法绑定到官方签名软件源。"; return 1; }
        if [[ "$package" == docker-ce ]]; then
            dpkg --compare-versions "$version" ge '5:28.3.3' || return 1
            engine="$version"
        elif [[ "$package" == docker-ce-cli ]]; then
            [[ "$version" == "$engine" ]] || return 1
        fi
        versions+=("$package=$version")
    done
    apt-get "${apt_policy[@]}" "${apt_install_options[@]}" install -y --no-install-recommends --no-remove "${versions[@]}" || return 1
    panel_check_engine || return 1
    message 'Docker 版本已核对。后续由面板预检核对 Compose、服务和磁盘。'
)
