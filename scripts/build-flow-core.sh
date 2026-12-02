#!/usr/bin/env bash
set -euo pipefail
umask 022

# Future manual build entry point. The output directory is supplied explicitly.
if [[ $# -ne 3 || ! "$2" =~ ^(amd64|arm64)$ || ! "$1" =~ ^(xray|sbox)$ ]]; then
    printf 'Usage: %s {xray|sbox} {amd64|arm64} OUTPUT_DIR\n' "$0" >&2
    exit 2
fi
kind="$1"
arch="$2"
out_dir="$3"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
record="$(awk -F '\t' -v core="$kind" '$1 == core {print; n++} END {if (n != 1) exit 1}' "$root/cores/versions.tsv")"
IFS=$'\t' read -r _ tag revision upstream toolchain license <<< "$record"
[[ "$revision" =~ ^[0-9a-f]{40}$ && "$upstream" == https://github.com/* && "$tag" == v* ]] || { echo 'Invalid upstream lock' >&2; exit 1; }
case "$kind" in
    xray)
        patch="$root/cores/xray.patch"
        security_patch="$root/cores/xray.dependencies.patch"
        binary="VasmaX2_flow_xray_linux_${arch}"
        ;;
    sbox)
        patch="$root/cores/sing-box.patch"
        security_patch="$root/cores/sing-box.dependencies.patch"
        binary="VasmaX2_flow_sbox_linux_${arch}"
        ;;
esac
[[ -s "$patch" && -s "$security_patch" && -f "$root/flowcore/go.mod" ]] || { echo 'Patch or flowcore module missing' >&2; exit 1; }
mkdir -p -- "$out_dir"
out_dir="$(cd "$out_dir" && pwd -P)"
work="$(mktemp -d "${TMPDIR:-/tmp}/vasmax2-core.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT

git init -q "$work/source"
git -C "$work/source" remote add origin "$upstream"
git -C "$work/source" fetch --depth=1 origin "$revision"
git -C "$work/source" checkout --detach FETCH_HEAD
[[ "$(git -C "$work/source" rev-parse HEAD)" == "$revision" ]] || { echo 'Incorrect upstream revision' >&2; exit 1; }
# Verify applicability before changing the isolated checkout.
git -C "$work/source" apply --check --whitespace=error-all "$patch" "$security_patch"
git -C "$work/source" apply "$patch" "$security_patch"
cp -R "$root/flowcore" "$work/flowcore"
(
    cd "$work/source"
    export GOTOOLCHAIN=local CGO_ENABLED=0 GOOS=linux GOARCH="$arch"
    go mod edit -require=vasmax/flowcore@v0.0.0 -replace=vasmax/flowcore=../flowcore
    if [[ "$kind" == xray ]]; then
        go build -mod=readonly -trimpath -buildvcs=false -o "$out_dir/$binary" ./main
    else
        tags="$(cat release/DEFAULT_BUILD_TAGS_OTHERS)"
        ldflags="$(cat release/LDFLAGS)"
        go build -mod=readonly -trimpath -buildvcs=false -tags "$tags" -ldflags "$ldflags" -o "$out_dir/$binary" ./cmd/sing-box
    fi
    # Preserve complete source, including upstream notices and modified go.mod.
    tar --exclude=.git -czf "$out_dir/${binary}.source.tar.gz" -C "$work" source flowcore
)
(cd "$out_dir" && sha256sum "$binary" "${binary}.source.tar.gz" > "${binary}.sha256")
printf 'upstream=%s\ntag=%s\nrevision=%s\ntoolchain=%s\nlicense=%s\npatch_sha256=%s\ndependencies_patch_sha256=%s\n' \
    "$upstream" "$tag" "$revision" "$toolchain" "$license" \
    "$(sha256sum "$patch" | awk '{print $1}')" "$(sha256sum "$security_patch" | awk '{print $1}')" \
    > "$out_dir/${binary}.provenance.txt"
