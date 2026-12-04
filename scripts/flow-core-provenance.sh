#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 5 || ! "$1" =~ ^(emit|verify)$ || ! "$2" =~ ^(xray|sbox)$ ||
      ! "$3" =~ ^(amd64|arm64)$ || ! "$5" =~ ^[0-9a-f]{40}$ ]]; then
    printf 'Usage: %s {emit|verify} {xray|sbox} ARCH ARTIFACT_DIR PROJECT_COMMIT\n' "$0" >&2
    exit 2
fi
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
record="$(awk -F '\t' -v core="$2" '$1==core {print; n++} END {if (n != 1) exit 1}' "$root/cores/versions.tsv")"
IFS=$'\t' read -r _ tag upstream_revision upstream toolchain license <<< "$record"
case "$2" in
    xray) patch=xray ;;
    sbox) patch=sing-box ;;
esac
artifact="VasmaX2_flow_${2}_linux_${3}"

digest() {
    sha256sum < "$1" | awk '{print $1}'
}

protocol="$(awk '$1=="const" && $2=="ProtocolVersion" && $3=="=" {print $4}' "$root/flowcore/control.go")"
[[ "$protocol" =~ ^[1-9][0-9]*$ ]] || exit 1
functional_hash="$(digest "$root/cores/$patch.patch")"
dependency_hash="$(digest "$root/cores/$patch.dependencies.patch")"
flowcore_hash="$(cd -- "$root/flowcore" && export LC_ALL=C && sha256sum -- go.mod ./*.go | sha256sum | awk '{print $1}')"
cd -- "$4"
for path in "$artifact" "$artifact.source.tar.gz"; do
    [[ -s "$path" && ! -L "$path" ]] || exit 1
done
binary_hash="$(digest "$artifact")"
source_hash="$(digest "$artifact.source.tar.gz")"

provenance() {
    printf '%s\n' "project_revision=$5" "upstream=$upstream" "tag=$tag" "revision=$upstream_revision" \
        "toolchain=$toolchain" "license=$license" "core=$2" "arch=$3" "flowcore_protocol=$protocol" \
        "patch_sha256=$functional_hash" "dependencies_patch_sha256=$dependency_hash" \
        "flowcore_source_sha256=$flowcore_hash" "binary_sha256=$binary_hash" "source_archive_sha256=$source_hash"
}

checksums() {
    printf '%s  %s\n' "$binary_hash" "$artifact" "$source_hash" "$artifact.source.tar.gz"
    sha256sum -- "$artifact.provenance.txt"
}

case "$1" in
    emit)
        provenance "$@" > "$artifact.provenance.txt"
        checksums > "$artifact.sha256"
        ;;
    verify)
        [[ -f "$artifact.provenance.txt" && ! -L "$artifact.provenance.txt" &&
           -f "$artifact.sha256" && ! -L "$artifact.sha256" ]]
        provenance "$@" | cmp -- "$artifact.provenance.txt" -
        checksums | cmp -- "$artifact.sha256" -
        ;;
esac
