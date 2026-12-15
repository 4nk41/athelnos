# AthelnOS

AthelnOS is a private, self-hosted control plane for Linux fleets. Deploy and monitor services, handle backups and updates, and manage access across workspaces without moving your servers.

[![AthelnOS dashboard with simulated data](panel/.github/assets/dashboard.png)](panel/.github/assets/dashboard.png)

## Repository layout

| Path | Purpose |
| --- | --- |
| [`panel/`](panel/) | Laravel and Vue web panel, API, MCP, and installer |
| [`daemon/`](daemon/) | Rust workspace for `athelnosd`, `athelnos-gateway`, and tooling |
| [`tools/athelnos-license/`](tools/athelnos-license/) | Standalone offline license issuer. Never ship private keys with the panel or daemon. |
| [`.github/workflows/`](.github/workflows/) | Monorepo CI and self-hosted image build |
| [`HANDOFF.md`](HANDOFF.md) | Integration and release verification status |

## Getting started

Every self-hosted installation includes two managed servers shared by all workspaces and all features. [Settings › License](panel/docs/self-hosting.md#server-seats-and-offline-licenses) accepts an offline signed increase. Expiration never disconnects existing servers.

- **Self-hosting:** See the [installation and upgrade guide](panel/docs/self-hosting.md). The image stays at `ghcr.io/4nk41/athelnos-panel`, including for existing installations. A repository rename is not an image rename.
- **Panel development:** See [the panel setup guide](panel/.github/CONTRIBUTING.md#setting-up-the-panel-locally). Run PHP and Node commands from `panel/`.
- **Daemon development:** See the [daemon contributor guide](daemon/CONTRIBUTING.md). Run Cargo commands from `daemon/`.
- **Verification:** See [the panel checks](panel/AGENTS.md#commands), [the daemon checks](daemon/AGENTS.md#commands), and [the integration handoff](HANDOFF.md). CI builds the panel and daemon at the same commit, including the daemon-backed restore drills. The image workflow builds from the two component directories of that commit.
- **Release handoff:** See [the handoff contract](HANDOFF.md#release-handoff-contract). A build from `main` publishes a full-commit-SHA image tag, never `latest`, with `release.json` and a compressed image artifact.

Report vulnerabilities privately through the [security policy](panel/.github/SECURITY.md). AthelnOS is proprietary; see the [panel notice](panel/LICENSE) and [daemon notice](daemon/LICENSE).
