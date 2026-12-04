#!/usr/bin/env bash
set -euo pipefail
umask 077

# Install an explicitly approved release artifact. Hash comes from an independent trusted channel.
if [[ $# -ne 3 || ! "$1" =~ ^(xray|sbox)$ || ! "$2" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ || ! "$3" =~ ^[0-9a-fA-F]{64}$ ]]; then
    printf 'Usage: %s {xray|sbox} RELEASE_TAG EXPECTED_SHA256\n' "$0" >&2
    exit 2
fi
[[ "$(id -u)" -eq 0 ]] || { echo 'Root is required' >&2; exit 1; }
repo="${VASMAX_RELEASE_REPOSITORY:-koajsj/vasmax2}"
[[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo 'Invalid release repository' >&2; exit 1; }
case "$(uname -m)" in
    x86_64|amd64) arch=amd64 ;;
    aarch64|arm64) arch=arm64 ;;
    *) echo 'Unsupported architecture' >&2; exit 1 ;;
esac
case "$1" in
    xray) target=/usr/local/xray-core/xray; unit=xray.service; flow_dir=/etc/vasmax/flow-xray ;;
    sbox) target=/usr/local/sing-box/sing-box; unit=sing-box.service; flow_dir=/etc/vasmax/flow-singbox ;;
esac
private_directory() {
    local path="$1" mode
    if [[ ! -e "$path" && ! -L "$path" ]]; then
        install -d -m 0700 -- "$path" || return 1
    fi
    [[ -d "$path" && ! -L "$path" && "$(stat -c %u -- "$path")" == 0 ]] || return 1
    mode="$(stat -c %a -- "$path")" || return 1
    (( (8#$mode & 077) == 0 ))
}

lock_dir=/run/vasmax-installer
if ! command -v flock >/dev/null || ! private_directory "$lock_dir"; then
    echo 'Could not acquire a private installation lock' >&2
    exit 1
fi
exec 9>"$lock_dir/lock"
if ! flock -n 9; then
    echo 'Another VasmaX installation, upgrade, or uninstall is in progress' >&2
    exit 1
fi

source_state=/var/lib/vasmax2
if [[ -e "$source_state/transaction" || -L "$source_state/transaction" ]]; then
    echo 'Finish the VPS deployment recovery before changing core binaries' >&2
    exit 1
fi
if [[ ! -e "$source_state/uninstalled" && -f "$source_state/current/deploy-mode" ]]; then
    IFS= read -r source_mode < "$source_state/current/deploy-mode"
    case "$source_mode" in
        node|all) echo 'This node uses source deployment; install cores via install.sh vps update' >&2; exit 1 ;;
    esac
fi

if ! command -v systemctl >/dev/null || ! systemctl show "$unit" --property=LoadState --value | grep -Fxq loaded; then
    echo 'Cannot verify the managed core service' >&2
    exit 1
fi
unit_path="$(systemctl show "$unit" --property=FragmentPath --value)"
[[ "$unit_path" == "/etc/systemd/system/$unit" && -f "$unit_path" && ! -L "$unit_path" &&
    "$(stat -c %u -- "$unit_path")" == 0 ]] || { echo 'Service is not managed by VasmaX' >&2; exit 1; }
command="$(systemctl show "$unit" --property=ExecStart --value)"
if [[ "$command" != *"path=$target ;"* ]] ||
    ! { grep -Fq "ExecStart=$target run " "$unit_path" || grep -Fq "ExecStart=\"$target\" run " "$unit_path"; }; then
    echo 'Service uses an unexpected binary' >&2
    exit 1
fi

assert_stopped() {
    local service state
    for service in VasmaX.service "$unit"; do
        state="$(systemctl show "$service" --property=ActiveState --value)" || return 1
        if [[ "$state" != inactive && "$state" != failed ]]; then
            echo "Stop $service before installing a core binary" >&2
            return 1
        fi
    done
}

assert_stopped
[[ -f "$target" && ! -L "$target" && "$(stat -c %u -- "$target")" == 0 ]] || { echo 'Expected root-owned regular binary' >&2; exit 1; }
dir="$(dirname "$target")"
[[ -d "$dir" && ! -L "$dir" && "$(stat -c %u -- "$dir")" == 0 ]] || { echo 'Expected root-owned core directory' >&2; exit 1; }
dir_mode="$(stat -c %a -- "$dir")"
(( (8#$dir_mode & 022) == 0 )) || { echo 'Core directory is writable by other users' >&2; exit 1; }
if ! private_directory /etc/vasmax || ! private_directory "$flow_dir"; then
    echo 'VasmaX and flow control directories must be root-owned and private' >&2
    exit 1
fi
stamp="$flow_dir/binary.sha256"
if [[ -L "$stamp" || ( -e "$stamp" && ! -f "$stamp" ) ]]; then
    echo 'Invalid installed core hash path' >&2
    exit 1
fi
tmp="$(mktemp "$dir/.vasmax2-core.XXXXXXXX")"
stamp_tmp=""
trap 'rm -f -- "$tmp" "${stamp_tmp:-}"' EXIT
stamp_tmp="$(mktemp "$flow_dir/.binary-sha256.XXXXXXXX")"
asset="VasmaX2_flow_${1}_linux_${arch}"
url="https://github.com/${repo}/releases/download/${2}/${asset}"
if [[ -n "${VASMAX_CORE_ARTIFACT_DIR:-}" ]]; then
    source_artifact="${VASMAX_CORE_ARTIFACT_DIR}/${asset}"
    [[ -f "$source_artifact" ]] || { echo 'Local core artifact is unavailable' >&2; exit 1; }
    cp -- "$source_artifact" "$tmp"
else
    curl -fsSL --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 180 --max-filesize 268435456 -o "$tmp" "$url"
fi
actual="$(sha256sum "$tmp" | awk '{print tolower($1)}')"
expected="$(printf '%s' "$3" | tr '[:upper:]' '[:lower:]')"
[[ "$actual" == "$expected" ]] || { echo 'SHA256 mismatch, installation cancelled' >&2; exit 1; }
assert_stopped
backup="$(mktemp "${target}.before-vasmax2-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")"
cp -p -- "$target" "$backup"
if [[ -f "$stamp" ]]; then
    install -m 600 -- "$stamp" "${backup}.sha256"
fi
printf 'Previous binary saved at %s\n' "$backup"
printf '%s\n' "$expected" > "$stamp_tmp"
chmod 600 "$stamp_tmp"
chmod 755 "$tmp"
mv -f -- "$tmp" "$target"
if ! mv -fT -- "$stamp_tmp" "$stamp"; then
    if cp -p -- "$backup" "$tmp" && mv -f -- "$tmp" "$target"; then
        echo 'Could not install the hash file; restored the previous binary' >&2
    else
        printf 'Could not install the hash file or restore the binary. Backup: %s\n' "$backup" >&2
    fi
    exit 1
fi
printf 'Installed %s. Previous binary: %s\n' "$target" "$backup"
printf 'Review the service configuration and start %s when ready.\n' "$unit"
