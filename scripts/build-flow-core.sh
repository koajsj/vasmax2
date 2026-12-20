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
if [[ -f "$root/deploy-revision" && -f "$root/source.sha256" ]]; then
    (cd -- "$root" && sha256sum -c --quiet source.sha256)
    project_revision="$(cat -- "$root/deploy-revision")"
else
    project_revision="$(git -C "$root" rev-parse HEAD)"
    core_changes="$(git --no-optional-locks -C "$root" status --porcelain --untracked-files=all -- \
        cores flowcore scripts/build-flow-core.sh scripts/flow-core-provenance.sh)"
    [[ -z "$core_changes" ]] || { echo 'Core source has local changes; a clean pinned source is required' >&2; exit 1; }
fi
[[ "$project_revision" =~ ^[0-9a-f]{40}$ ]] || { echo 'Project commit is required' >&2; exit 1; }
record="$(awk -F '\t' -v core="$kind" '$1 == core {print; n++} END {if (n != 1) exit 1}' "$root/cores/versions.tsv")"
IFS=$'\t' read -r _ tag revision upstream toolchain license <<< "$record"
[[ "$revision" =~ ^[0-9a-f]{40}$ && "$upstream" == https://github.com/* && "$tag" == v* ]] || { echo 'Invalid upstream lock' >&2; exit 1; }
export GOWORK=off
actual_toolchain="$(GOTOOLCHAIN=local go env GOVERSION)"
if [[ ! "$toolchain" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ || "$actual_toolchain" != "go$toolchain" ]]; then
    printf 'Required Go toolchain is go%s, found %s\n' "$toolchain" "$actual_toolchain" >&2
    exit 1
fi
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
bash "$root/scripts/flow-core-provenance.sh" emit "$kind" "$arch" "$out_dir" "$project_revision"
