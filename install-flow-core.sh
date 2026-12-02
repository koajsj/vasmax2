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
if ! command -v systemctl >/dev/null || ! systemctl show "$unit" --property=LoadState --value | grep -Fxq loaded; then
    echo 'Cannot verify the managed service state' >&2
    exit 1
fi
unit_path="$(systemctl show "$unit" --property=FragmentPath --value)"
[[ "$unit_path" == "/etc/systemd/system/$unit" && -f "$unit_path" && ! -L "$unit_path" ]] || { echo 'Service is not managed by VasmaX' >&2; exit 1; }
if ! grep -Eq "^ExecStart=(\"${target}\"|${target}) run " "$unit_path"; then
    echo 'Service uses an unexpected binary' >&2
    exit 1
fi
state="$(systemctl show "$unit" --property=ActiveState --value)"
if [[ "$state" != inactive && "$state" != failed ]]; then
    echo "Stop $unit before installing a core binary" >&2
    exit 1
fi
[[ -f "$target" && ! -L "$target" ]] || { echo 'Expected existing regular binary' >&2; exit 1; }
dir="$(dirname "$target")"
[[ -d /etc/vasmax && ! -L /etc/vasmax ]] || { echo 'Expected VasmaX configuration directory' >&2; exit 1; }
if [[ ! -e "$flow_dir" ]]; then
    install -d -m 700 -- "$flow_dir"
fi
[[ -d "$flow_dir" && ! -L "$flow_dir" ]] || { echo 'Invalid flow control directory' >&2; exit 1; }
if [[ "$(stat -c %u "$flow_dir")" != 0 ]] || [[ -n "$(find "$flow_dir" -maxdepth 0 -perm /077 -print)" ]]; then
    echo 'Flow control directory must be root-owned and private' >&2
    exit 1
fi
tmp="$(mktemp "$dir/.vasmax2-core.XXXXXXXX")"
stamp_tmp="$(mktemp "$flow_dir/.binary-sha256.XXXXXXXX")"
trap 'rm -f -- "$tmp" "$stamp_tmp"' EXIT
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
backup="${target}.before-vasmax2-$(date -u +%Y%m%dT%H%M%SZ)"
[[ ! -e "$backup" ]] || { echo 'Backup path already exists' >&2; exit 1; }
cp -p -- "$target" "$backup"
printf '%s\n' "$expected" > "$stamp_tmp"
chmod 600 "$stamp_tmp"
chmod 755 "$tmp"
mv -f -- "$tmp" "$target"
if ! mv -fT -- "$stamp_tmp" "$flow_dir/binary.sha256"; then
    if cp -p -- "$backup" "$tmp" && mv -f -- "$tmp" "$target"; then
        echo 'Could not install the hash file; restored the previous binary' >&2
    else
        printf 'Could not install the hash file or restore the binary. Backup: %s\n' "$backup" >&2
    fi
    exit 1
fi
printf 'Installed %s. Previous binary: %s\n' "$target" "$backup"
printf 'Review the service configuration and start %s when ready.\n' "$unit"
