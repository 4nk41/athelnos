# AGENTS.md

This repository is the AthelnOS daemon (`athelnosd`).
Read `CONTRIBUTING.md` before changing anything that widens what the daemon may do.

## Release handoff

Main builds use the monorepo's `.github/workflows/release-handoff.yml`; the
image is tagged with the full source commit SHA, never `latest`, and the
workflow records whether this daemon tree requires an update in `release.json`.
Follow [HANDOFF.md](../HANDOFF.md#release-handoff-contract) for the handoff
contract. Do not deploy or edit a live host's configuration from this checkout.

## The stack

- Rust workspace, edition 2021, `rust-version = "1.87"`, 25 crates under `crates/`.
- The binary crate is `crates/athelnosd`; the gateway is `crates/athelnos-gateway`.
  Feature crates: `daemon-core`, `-protocol`, `-audit`, `-capability`, `-http`, `-state`,
  `-identity`, `-transport`, `-telemetry`, `-inventory`, `-jobs`, `-import`, `-services`,
  `-files`, `-streams`, `-deploy`, `-backup`, `-supervisor`, `-selfupdate`, `-uninstall`,
  `-network`, plus `release-tool`.
- `deploy/` holds the systemd units (`athelnosd.service`, `athelnos-gateway.service`).
- `tests/e2e/` and `scripts/` hold the Docker-based end-to-end and fixture harnesses.

## Commands

The toolchain on this host is user-local and lives on the USB volume at
`/opt/data/profiles/coder/usb`; `/opt/data/profiles/coder/toolchains` symlinks
to `usb/toolchains`. Source the env file:

```sh
source /opt/data/profiles/coder/toolchains/env.sh
```

It exports `CARGO_HOME`, `RUSTUP_HOME`, `CARGO_TARGET_DIR` (USB
`cargo-target`) and `CARGO_BUILD_JOBS=2`. Keep jobs at 2 on this 4-core,
10 GiB host; raising it competes for memory and USB bandwidth.

Baseline local verification (Rust 1.100.1):

```sh
cargo fmt --all -- --check                                  # pass
cargo check --workspace --all-targets                      # pass
cargo clippy --workspace --all-targets -- -D warnings       # pass
cargo test --workspace                                      # 790 passed, 0 failed
```

`make build`, `make test`, `make check`, `make clippy` and `make fmt` wrap the same
commands. CI (`.github/workflows/ci.yml`) runs fmt, clippy, the workspace tests, a
root test pass with `--include-ignored`, and static `musl` builds.

Not runnable on this host yet: `make linux-check`, `make release`, `make e2e-*`
and `make proxy-configs` need Docker (daemon not running) or `cargo-zigbuild` +
`musl-tools` (not installed). Record them as unrun, never as passed.

## Privacy defaults

AthelnOS ships no hardcoded external fallbacks. `BUILT_IN_DSN` is `None` and
`[error_reports] enabled` defaults to false, so no report leaves the machine
unless an operator sets a DSN and enables it. `updates.allowed_hosts` is empty;
a release URL is only accepted from the configured panel or an explicit host.
`athelnosd --panel` has no default URL. `links::docs` returns a relative
`docs/daemon/...` path unless `ATHELNOS_DOCS_URL` is set. Keep it that way and
verify egress with local fakes, never by calling a real external host.

## Delegated worker isolation

`unshare -n` is unavailable in this zero-capability container, so delegated
workers use directory/worktree isolation. Create a `git worktree` under
`/opt/data/profiles/coder/usb/worktrees/daemon-<job>`, set its per-worktree
`remote.origin.pushurl` to `no-push://disabled`, and confirm it with
`git remote get-url --push origin`. Every `opencode run` must pass
`--model opencode-go/deepseek-v4.1-flash`; never use `opencode/big-pickle`.
Worktrees contain no `.env` or credentials; run Cargo checks in the main tree
after the parent applies the diff. One `opencode run` per worktree, never two in
one directory. The parent inspects the diff and reruns every check.

## Rules the daemon keeps

These are tests, not just promises; do not weaken them:

- Everything it can do is a fixed, reviewed list in `crates/daemon-capability`.
  It is not a remote shell.
- Every privileged action is written to the audit log in plain English before it happens.
- It never reads `/etc/shadow` or SSH private keys, never leaves permitted directories,
  and never connects anywhere but the panel and configured storage.
- Secrets never end up in logs, job output, error reports or state.

## Conventions

- Keep changes small and scoped to one crate where possible.
- Add or update tests next to the crate you change; the workspace suite must stay green.
- Unused dependencies have been pruned, so `cargo check` and
  `cargo clippy -- -D warnings` finish with zero warnings. Keep it that way:
  do not add a dependency that nothing uses.
- Do not commit generated `target/` or `dist/` output.
