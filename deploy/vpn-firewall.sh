#!/usr/bin/env bash
# Source from the VPS installer. One distinct UFW application owns the selected site ports.
ufw_profile_record="$deploy_config/ufw-vpn.profile"

vpn_ufw_active() {
    local status
    command -v ufw >/dev/null &&
        status="$(ufw status 2>/dev/null)" && [[ "$status" == 'Status: active'* ]] &&
        ! systemctl is-active --quiet firewalld.service &&
        ! systemctl is-active --quiet nftables.service
}

vpn_ufw_confirm() {
    local reply
    if [[ -z "$(vpn_ufw_ports)" ]]; then
        ((!manage_ufw)) || { die '托管 UFW 规则只适用于首次托管网站或本机 VPN。'; return 1; }
        return 0
    fi
    if ! vpn_ufw_active; then
        ((!manage_ufw)) || { die '没有可独立识别的活动 UFW，保留宿主防火墙。'; return 1; }
        return 0
    fi
    ((wizard || manage_ufw)) || return 0
    [[ -t 0 ]] || { die '创建防火墙规则需要在终端内确认。'; return 1; }
    printf '在 UFW 添加 VasmaX2 网站和 VPN 所需的端口 [%s]？[y/N]：' "$(vpn_ufw_ports)" >&2
    IFS= read -r reply || return 1
    if [[ "$reply" == [yY] ]]; then
        manage_ufw=1
    else
        manage_ufw=0
    fi
}

vpn_ufw_ports() {
    local tcp= udp=
    if ((init_panel)) && [[ "$panel_web_mode" == nginx ]]; then tcp=80,443; fi
    case "$node_bootstrap_protocol" in
        anytls) tcp="${tcp:+$tcp,}$node_bootstrap_port" ;;
        hysteria2) udp="$node_bootstrap_port/udp" ;;
    esac
    printf '%s%s%s' "${tcp:+$tcp/tcp}" "${tcp:+${udp:+|}}" "$udp"
}

vpn_ufw_save_plan() {
    ((manage_ufw)) || return 0
    local name draft="$pending/ufw-vpn.new"
    name="$(openssl rand -hex 6)" || return 1
    printf '[VasmaX2-VPN-%s]\ntitle=VasmaX2\ndescription=Managed VasmaX2 ingress ports\nports=%s\n' \
        "$name" "$(vpn_ufw_ports)" >"$draft" &&
        atomic_file "$draft" "$pending/ufw-vpn.profile" 0600 &&
        rm -f -- "$draft"
}

vpn_ufw_profile_name() {
    local line
    secret_file "$1" && IFS= read -r line <"$1" &&
        [[ "$line" =~ ^\[(VasmaX2-VPN-[0-9a-f]{12})\]$ ]] || return 1
    printf '%s\n' "${BASH_REMATCH[1]}"
}

vpn_ufw_apply() {
    local plan="$pending/ufw-vpn.profile" name dir=/etc/ufw/applications.d path mode
    [[ -e "$plan" ]] || return 0
    vpn_ufw_active || { die 'UFW 管理状态已变化，请核对已批准的 VPN 规则。'; return 1; }
    name="$(vpn_ufw_profile_name "$plan")" || return 1
    [[ -d "$dir" && ! -L "$dir" && "$(stat -c %u -- "$dir")" == 0 ]] || return 1
    mode="$(stat -c %a -- "$dir")" || return 1
    (( (8#$mode & 022) == 0 )) || return 1
    path="$dir/$name"
    if [[ -e "$ufw_profile_record" || -L "$ufw_profile_record" ]]; then
        secret_file "$ufw_profile_record" && cmp -s -- "$plan" "$ufw_profile_record" ||
            { die '已存在不同的 VasmaX2 防火墙档案。'; return 1; }
    else
        # Persist ownership before adding the application, including interrupted installs.
        [[ ! -e "$path" && ! -L "$path" ]] || return 1
        atomic_file "$plan" "$ufw_profile_record" 0600 || return 1
    fi
    if [[ -e "$path" || -L "$path" ]]; then
        owned_file "$path" && cmp -s -- "$plan" "$path" || return 1
    else
        atomic_file "$plan" "$path" 0644 || return 1
    fi
    ufw allow "$name" || return 1
    message "UFW 已处理应用 $name。请另外核对云安全组。"
}

vpn_ufw_action() {
    if [[ ! -e "$ufw_profile_record" && ! -L "$ufw_profile_record" ]]; then
        message '没有托管的 VPN 防火墙档案。'
        return 0
    fi
    local name path status reply
    name="$(vpn_ufw_profile_name "$ufw_profile_record")" || return 1
    path="/etc/ufw/applications.d/$name"
    if [[ ! -e "$path" && ! -L "$path" ]]; then
        die "找不到 UFW 应用 $name，保留档案以供核对。"
        return 1
    fi
    owned_file "$path" && cmp -s -- "$ufw_profile_record" "$path" ||
        { die "UFW 应用 $name 已被修改，保留当前规则。"; return 1; }

    cat -- "$ufw_profile_record"
    vpn_ufw_active || { die 'UFW 当前未处于可独立管理的活动状态。'; return 1; }
    status="$(ufw status)" || return 1
    if [[ "$1" == firewall-status ]]; then
        if ! grep -F -- "$name" <<<"$status"; then message '未观测到该应用的活动规则。'; fi
        return 0
    fi

    [[ -t 0 ]] || { die '移除项目规则需要在终端内确认。'; return 1; }
    printf '仅移除 UFW 应用 %s 的入站规则？[y/N]：' "$name" >&2
    IFS= read -r reply && [[ "$reply" == [yY] ]] || return 1
    if grep -Fq -- "$name" <<<"$status"; then
        ufw --force delete allow "$name" || return 1
    fi
    status="$(ufw status)" && ! grep -Fq -- "$name" <<<"$status" ||
        { die '仍有该应用的规则，保留档案以供核对。'; return 1; }
    rm -f -- "$path" "$ufw_profile_record"
}
