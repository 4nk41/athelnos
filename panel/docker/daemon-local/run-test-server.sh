#!/usr/bin/env bash
# Copy the one-time token from the dashboard command and pass it as argument 1.
set -euo pipefail

# The test node runs at the Mac's own architecture.
case "$(uname -m)" in arm64|aarch64) ARCH=arm64 ;; *) ARCH=amd64 ;; esac

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
if [ "${1:-}" = "--token-file" ]; then
  IFS= read -r TOKEN < "${2:?provide a token file}" || [ -n "$TOKEN" ]
else
  TOKEN="${1:-}"
fi
if [[ ! "$TOKEN" =~ ^[a-f0-9]{64}$ ]]; then
  echo 'Usage: docker/daemon-local/run-test-server.sh <64-character-token>' >&2
  exit 2
fi
if docker container inspect athelnos-daemon-test >/dev/null 2>&1; then
  echo 'athelnos-daemon-test is already running. Stop or reset it first.' >&2
  exit 1
fi
printf '%s' "$TOKEN" > "$ROOT/storage/app/private/daemon-local-token"
chmod 0600 "$ROOT/storage/app/private/daemon-local-token"

docker run --rm --name athelnos-daemon-test --platform "linux/$ARCH" \
  --add-host=athelnos.test:host-gateway \
  --add-host=gateway.athelnos.test:host-gateway \
  -e ATHELNOS_ENROL_TOKEN="$TOKEN" \
  -e ATHELNOS_PANEL_CA_SHA256="$(shasum -a 256 "$ROOT/docker/test-node/herd-ca.pem" | awk '{print $1}')" \
  -v "$ROOT/docker/test-node/herd-ca.pem:/usr/local/share/ca-certificates/herd-ca.crt:ro" \
  -v "$ROOT/docker/daemon-local/fake-systemctl:/usr/local/bin/systemctl:ro" \
  rust:1-bookworm bash -lc '
    set -euo pipefail
    update-ca-certificates >/dev/null
    mkdir -p /run/systemd/system
    python3 -m http.server 8080 >/tmp/sample-service.log 2>&1 &
    curl -fsSL https://athelnos.test/install.sh | bash -s -- \
      --token="$ATHELNOS_ENROL_TOKEN" \
      --panel=https://athelnos.test \
      --releases=https://athelnos.test/releases/daemon \
      --panel-ca-sha256="$ATHELNOS_PANEL_CA_SHA256"
    exec /usr/local/bin/athelnosd run
  '
