#!/usr/bin/env bash
# Build a Docker-only Linux release (for this machine's CPU) from the
# tracked daemon/ subtree of the same checkout.
set -euo pipefail

# The test node runs at the machine's own architecture.
case "$(uname -m)" in arm64|aarch64) ARCH=arm64 ;; *) ARCH=amd64 ;; esac

PANEL_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
REPO_ROOT="$(git -C "$PANEL_ROOT" rev-parse --show-toplevel)"
SOURCE_COMMIT="$(git -C "$REPO_ROOT" rev-parse --verify HEAD)"
DAEMON_SOURCE="$REPO_ROOT/daemon"
VERSION=v0.0.0-local

if [ ! -d "$DAEMON_SOURCE" ]; then
  echo "Expected the daemon/ subtree next to panel/ in $REPO_ROOT." >&2
  exit 1
fi

# Export only tracked files from the sibling daemon/ directory, so ignored
# local files and credentials stay out of the build context.
DAEMON_TREE="$(mktemp -d "${TMPDIR:-/tmp}/athelnos-daemon.XXXXXX")"
trap 'rm -rf "$DAEMON_TREE" || true' EXIT
git -C "$REPO_ROOT" archive --format=tar "$SOURCE_COMMIT:daemon" | tar -xf - -C "$DAEMON_TREE"

# The local panel's install command pins its CA (Herd's), which needs
# `athelnosd enrol --panel-ca`.
if ! grep -q 'panel_ca' "$DAEMON_TREE/crates/athelnosd/src/main.rs"; then
  echo "The daemon/ subtree at $SOURCE_COMMIT is older than athelnosd enrol --panel-ca. Update the checkout." >&2
  exit 1
fi

docker run --rm --platform "linux/$ARCH" \
  -e ATHELNOS_VERSION="$VERSION" \
  -e ATHELNOS_CHANNEL=dev \
  -e ATHELNOS_PANEL_URL=https://athelnos.test \
  -v "$DAEMON_TREE:/src" \
  -v athelnos-cargo-registry:/usr/local/cargo/registry \
  -w /src rust:1-bookworm \
  cargo build --release -p athelnosd -p athelnos-gateway

RELEASE="$PANEL_ROOT/public/releases/daemon/$VERSION"
mkdir -p "$RELEASE" "$PANEL_ROOT/public/releases/daemon/stable" "$PANEL_ROOT/storage/app/private/gateway"
cp "$DAEMON_TREE/target/release/athelnosd" "$RELEASE/athelnosd-$VERSION-linux-$ARCH"
cp "$DAEMON_TREE/target/release/athelnos-gateway" "$PANEL_ROOT/storage/app/private/gateway/athelnos-gateway"
(
  cd "$RELEASE"
  shasum -a 256 "athelnosd-$VERSION-linux-$ARCH" > SHA256SUMS
)
printf '%s\n' "$VERSION" > "$PANEL_ROOT/public/releases/daemon/stable/VERSION"
echo "Local daemon release is served at https://athelnos.test/releases/daemon/$VERSION/"
