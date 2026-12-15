# AthelnOS monorepo integration

The canonical private repository is `4nk41/athelnos`. The cutover updates `main` by fast-forward only. It does not authorize a release, package publication, or deployment. Use the push-triggered CI run for the exact commit on `main` to verify the cutover.

## Imported history

| Component | Source `main` commit | Commits reachable from imported tip |
| --- | --- | --- |
| Panel | `4b84d65f717327339dd7e7775ba92fba9cc0709d` | 7 |
| Daemon | `d58580a3dd3d58f43a64dc1d82c612b7604af664` | 4 |

The integration base `4f41ecfc7a939599b6000e7775819bc4ca1c746b` has the original panel tip as its first parent and original daemon tip as its second parent. Its `panel/` and `daemon/` trees exactly match their source trees. No source commits were rewritten. This import covers the existing `main` histories, not pre-squash backups.

## Existing release (unchanged)

- Annotated ref: `refs/tags/v0.1.0`
- Tag object: `09721e37ab1b08647d3183f9e66db8dc4eca2486`
- Peeled commit: `7f101d483c30392459889be3936cf42033279695`
- Images: `ghcr.io/4nk41/athelnos-panel:0.1.0` and `ghcr.io/4nk41/athelnos-panel:latest`
- Published index digest: `sha256:16cb16796bc317f750741f08014fe3305d97336ad6924059ccc3ba1dab5aaeac`

The legacy tag points to the original panel tree, not the integration tree. The registry name stays the same so existing installations can upgrade without changing the configured image path. No new image has been published. A future tagged publication must verify the renamed repository can write to the existing private package, without changing package settings from this checkout.

## Release handoff contract

Main builds use `.github/workflows/release-handoff.yml`, dispatched from `main` with `source_ref` equal to the full `GITHUB_SHA`. It builds only `linux/amd64` and publishes:

- image: `ghcr.io/4nk41/athelnos-panel:<full-commit-sha>`
- manifest artifact: `release-manifest-<full-commit-sha>` containing `release.json`
- image artifact: `release-image-amd64-<full-commit-sha>` containing `release-image-amd64.tar.gz`

The tag is the immutable source commit. These builds never use the `latest` tag. The image archive is the uncompressed `docker save` archive, then gzip-compressed for the downloadable artifact.

`release.json` records:

| Field | Meaning |
| --- | --- |
| `source.commit` | Full commit SHA the image was built from. |
| `image.reference` | Registry image reference tagged with that SHA. |
| `image.digest` | SHA-256 digest of the published image. |
| `image.compressed_size_bytes` | Size of the gzip-compressed image archive. |
| `image.uncompressed_size_bytes` | Size of the uncompressed image archive. |
| `env_example.baseline_ref` / `baseline_commit` | Release tag or commit used for the configuration diff. On an initial handoff this is the latest `v*` tag. |
| `env_example.added` / `changed` / `removed` | Documented `.env.example` keys added, changed (with before and after values), or removed since that baseline. Commented example keys are included. |
| `athelnosd.update_required` | True when the baseline has no daemon tree or the daemon tree differs; the reason, current version and both trees are recorded. |

The workflow resolves the baseline from `baseline_ref` when supplied, otherwise the latest `v*` tag. Use `scripts/release-manifest.py` for any handoff outside the workflow; it reads the Git refs and validates the SHA tag, digest and size inputs.

### Admin install and upgrade

`admin` owns the host. The manifest is a handoff, not deployment authorization.

For a fresh install, use the exact SHA rather than `latest`:

```sh
sudo bash panel/docker/self-hosted/install.sh \
  --version=<full-commit-sha> --domain=<panel-domain> --email=<email>
```

For an existing install, upgrade to the exact SHA; the command backs up first and keeps the existing `.env`:

```sh
athelnos-panel upgrade <full-commit-sha>
```

Before the upgrade, compare `image.digest` with the published image and verify the downloaded artifact against its recorded sizes. After the upgrade, read `env_example` and apply only the new operator keys the host needs. Never copy `.env.example` over `.env`: that would replace `APP_KEY`, database passwords and the daemon gateway secret. Changed entries are default changes, not instructions to overwrite live values. If `athelnosd.update_required` is true, update the daemon using the panel or the daemon installer after the panel is healthy. Keep `.env` backups with the upgrade backup.

## Unified workflows

- `.github/workflows/ci.yml` runs the existing panel and daemon checks from their component directories. `ci-ok` summarizes the required results. The PostgreSQL, MySQL and Redis restore matrix checks out once, records the commit and both subtree IDs, and runs the same daemon drill with the original isolation and cleanup assertions.
- `.github/workflows/self-hosted-image.yml` builds amd64 and arm64 from `panel/` and an archive of `daemon/` from the same commit. It runs on an approved `vX.Y.Z` tag push and retains the existing image destination. Main builds use the Release handoff workflow instead.
- Component-level workflows such as the standalone daemon release workflow are retained as reference but do not run from nested `.github/workflows/` directories. They were not migrated as part of this CI and container-image change.


## Local verification before cutover

- Passed locally: `actionlint`, `zizmor --offline` on the two active workflows, shell syntax for 37 workflow steps and `panel/docker/daemon-local/build.sh`, and `git diff --check`.
- Local fixtures verified the CI aggregate result handling, image dispatch and tag inputs, export of 255 tracked daemon files, checkout provenance rejection paths, and developer build script cleanup with a Docker test double.
- Panel passed `npm run build`, `npm run check`, `npm run types:check`, `composer lint:check`, `composer validate --no-check-publish`, `COMPOSER_PROCESS_TIMEOUT=900 composer types:check`, and `php artisan route:list`/`route:cache`/`route:clear`. The first in-memory SQLite Pest run had 3,617 passed, 74 failed and 2 skipped with a runner-supplied `APP_URL=http://localhost` overriding the suite's `https://athelnos.test` fixture. After letting `phpunit.xml` supply the test defaults, the focused rerun passed all 125 tests and the full `php artisan test --compact --parallel --processes=3` rerun passed with 3,691 passed, 2 skipped and 37,994 assertions. No application code or assertions were changed.
- Daemon passed `cargo fmt --all --check`, `cargo check --offline --workspace --all-targets -j 2`, `cargo clippy --offline --workspace --all-targets -j 2 -- -D warnings`, and `cargo build --offline --workspace -j 2`. The built `athelnosd` and `athelnos-gateway` both report `0.1.0`. `cargo test --offline --workspace -j 2` passed: 831 passed, 0 failed and 14 ignored. Historical split-repository results do not count as monorepo results.
- Deferred: actual amd64/arm64 Docker builds, Compose configuration and Docker-backed proxy checks, PostgreSQL 16 and MySQL 8 migrations, MinIO, all three live restore drills, and the musl build matrix. The local Docker socket and Compose plugin are unavailable; neither musl target is installed.

## Implementation provenance

OpenCode assisted with CI and packaging in separate push-disabled worktrees. The operator integrated and reviewed the changes and ran the local checks.
