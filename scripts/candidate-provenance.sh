#!/usr/bin/env bash
# Produce a commit-bound manifest for artifacts in a private build.
set -euo pipefail
export LC_ALL=C
root="$(git rev-parse --show-toplevel)"
cd "$root"
revision="$(git rev-parse HEAD)"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]]
checkout_status="$(git status --porcelain=v1 --untracked-files=all --ignored=matching)"
if [[ -n "$checkout_status" || ( -n "${GITHUB_SHA:-}" && "$revision" != "$GITHUB_SHA" ) ]]; then
    printf '%s\n' 'Candidate input must be a clean checkout of the selected commit.' >&2
    exit 1
fi
if [[ "${1:-}" == check-source && $# == 1 ]]; then exit 0; fi

kind="${1:?node, xray, sbox or panel required}"
arch="${2:?architecture required}"
output="${3:?artifact directory required}"
[[ "$kind" =~ ^(node|xray|sbox|panel)$ && "$arch" =~ ^(amd64|arm64)$ && "$output" == /* ]]
version="$(<VERSION)"
[[ "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]]
inputs=(VERSION go.mod go.sum flowcore/go.mod cores/versions.tsv cores/xray.patch cores/xray.dependencies.patch
    cores/sing-box.patch cores/sing-box.dependencies.patch)
if [[ "$kind" == panel ]]; then
    inputs+=(panel/Dockerfile panel/composer.lock panel/package-lock.json)
fi
case "$kind" in
    node) artifact="VasmaX_linux_$arch" ;;
    xray|sbox) artifact="VasmaX2_flow_${kind}_linux_$arch" ;;
    panel) artifact="vasmax2-panel-$arch.tar" ;;
esac
[[ -s "$output/$artifact" && -s "$output/$artifact.sha256" && -s "$output/$artifact.spdx.json" ]]
jq -e '.spdxVersion and (.packages | type == "array" and length > 0)' "$output/$artifact.spdx.json" >/dev/null
{
    printf 'format=vasmax2-candidate-v1\nversion=%s\ncommit=%s\ncomponent=%s\narchitecture=%s\n' "$version" "$revision" "$kind" "$arch"
    printf 'workflow_run=%s\nworkflow_attempt=%s\n' "${GITHUB_RUN_ID:-local}" "${GITHUB_RUN_ATTEMPT:-local}"
    sha256sum -- "${inputs[@]}"
} > "$output/candidate-provenance.txt"
(
    cd "$output"
    sha256sum --check --strict "$artifact.sha256"
    if [[ "$kind" == xray || "$kind" == sbox ]]; then
        bash "$root/scripts/flow-core-provenance.sh" verify "$kind" "$arch" "$output" "$revision"
    fi
    find . -maxdepth 1 -type f ! -name candidate-sha256.txt -print0 |
        sort -z | xargs -0 sha256sum -- > candidate-sha256.txt
    sha256sum --check --strict candidate-sha256.txt
)
