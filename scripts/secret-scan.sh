#!/usr/bin/env bash
# CI half of AGENTS.md → Security And Data Safety: reports/ and fixtures are committed, so a
# secret that reaches a commit is published; this gate refuses the commit range instead.
set -euo pipefail

GITLEAKS_VERSION="8.30.1"
GITLEAKS_LINUX_SHA256="551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb"

root="$(cd "$(dirname "$0")/.." && pwd)"
range="${1:-}"
bin="${GITLEAKS_BIN:-}"

if [ -z "$bin" ] && command -v gitleaks >/dev/null 2>&1; then
  bin="$(command -v gitleaks)"
fi

if [ -z "$bin" ]; then
  if [ "$(uname -s)" != "Linux" ]; then
    echo "gitleaks not found: install v${GITLEAKS_VERSION} or set GITLEAKS_BIN" >&2
    exit 2
  fi
  dir="$(mktemp -d "${RUNNER_TEMP:-/tmp}/gitleaks.XXXXXX")"
  curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 -o "$dir/gitleaks.tar.gz" \
    "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/gitleaks_${GITLEAKS_VERSION}_linux_x64.tar.gz"
  echo "${GITLEAKS_LINUX_SHA256}  ${dir}/gitleaks.tar.gz" | sha256sum -c - >/dev/null
  tar -xzf "$dir/gitleaks.tar.gz" -C "$dir" gitleaks
  bin="$dir/gitleaks"
fi

found="$("$bin" version 2>/dev/null | tr -d '[:space:]')"
if [ "$found" != "$GITLEAKS_VERSION" ]; then
  echo "gitleaks ${found:-unknown} found, ${GITLEAKS_VERSION} required: the allowlist form is version-bound" >&2
  exit 2
fi

args=(git "$root" --no-banner --redact --config "$root/.gitleaks.toml" --gitleaks-ignore-path "$root")
if [ -n "$range" ]; then
  args+=(--log-opts="$range")
fi

exec "$bin" "${args[@]}"
