# AGENTS.md

Read [CONTRIBUTING.md](.github/CONTRIBUTING.md) and [AI_POLICY.md](.github/AI_POLICY.md)
first. This is a single-operator private repository: `coder` commits approved work
straight to `main`, with no pull-request requirement and no branch protection on
the repository. Keep changes small and say if AI wrote a large part of it.

## Release handoff

Main builds use the monorepo's `.github/workflows/release-handoff.yml`, not a
local image build. The image is tagged with the full source commit SHA and must
never use `latest`; the workflow emits `release.json` plus the compressed image
artifact. Follow the contract in [HANDOFF.md](../HANDOFF.md#release-handoff-contract),
including the `.env.example` diff and daemon-update result. Do not copy
`.env.example` over a live `.env`, and do not deploy from this checkout.

## The stack

- Laravel 13 on PHP 8.4, Inertia 3. The pages are Vue 3
  (`resources/js/pages`, `resources/js/components`).
- Vite+ (`vp`) builds, lints and formats the frontend. Tailwind 4.
- Pest for tests, PHPStan (Larastan, level 7), Pint.
- Machines run the AthelnOS daemon ([4nk41/athelnos-daemon](https://github.com/4nk41/athelnos-daemon));
  the panel talks to it through the gateway (`app/Support/DaemonGatewayClient.php`).

## Commands

```sh
composer setup             # first time: install, .env, key, migrate, npm install, build
composer dev               # the panel, queue worker, logs and Vite together
php artisan test --compact # Pest
composer lint              # Pint (composer lint:check to only check)
composer types:check       # PHPStan
npm run check:fix          # vp check --fix: frontend format and lint (not prettier)
npm run types:check        # vue-tsc and tsc
```

CI runs all of them; run the ones your change touches before you push.

Run PHPStan and Pest **sequentially, never concurrently**: both touch
`bootstrap/cache`, and a route cache/clear racing a Larastan boot makes the
analysis fail on a missing `routes-v7.php`.

## This machine

Toolchains and package caches live on the USB volume at
`/opt/data/profiles/coder/usb`. `/opt/data/profiles/coder/toolchains` is a
symlink to `usb/toolchains`, so the paths below stay valid. Source the env file:

```sh
source /opt/data/profiles/coder/toolchains/env.sh
```

The env file exports `COMPOSER_CACHE_DIR`, `NPM_CONFIG_CACHE` and
`CARGO_TARGET_DIR` under `usb/`. On this 4-core, 10 GiB host run Pest with
`--processes=3`; do not raise it while PHPStan or a Vite build is running.

Baseline local verification (PHP 8.4.28, Composer 2.11.4, Node 26.12.1):

- `composer install`, `npm ci`, `npm run build` pass.
- `composer lint:check` passes (Pint).
- `npm run check` and `npm run types:check` pass.
- `php artisan route:list`, `route:cache`, `route:clear` pass.
- `php artisan test --parallel --processes=3` passes: 3,642 tests, 3,640 passed, 2 skipped.
- `COMPOSER_PROCESS_TIMEOUT=900 composer types:check` passes; the default 300 s
  Composer process timeout is too short for PHPStan on this host. Standalone
  `vendor/bin/phpstan analyse --memory-limit=2G --no-progress` also passes.

Not available here: PostgreSQL (CI migrates on it) and Docker. SQLite migrations
pass; record PostgreSQL as unrun, never as passed.

## Privacy defaults

This repository is default-deny for external callbacks. `ATHELNOS_TELEMETRY` defaults to
false, `ATHELNOS_TELEMETRY_URL` and both release feed URLs default to empty, and
`install:ping` has no schedule. There is no support-ask or license-upsell card.
The release commands are only scheduled when an operator sets
`DAEMON_RELEASE_FEED_URL` or `ATHELNOS_UPDATE_FEED_URL`. Do not add an external
domain as a fallback, and do not test egress by calling a real endpoint; use a
local fake. `ATHELNOS_SUPPORT_EMAIL` is the only reply-to address for
vulnerability mail.

Outbound panel connections use `App\Support\Network\DestinationPolicy` with
per-feature `ATHELNOS_ALLOWED_<FEATURE>_ORIGINS` exact-origin allowlists
(`config/destinations.php`). Public addresses are allowed by default; private
addresses only when their exact origin is allowlisted for that feature;
loopback, link-local/metadata, multicast, reserved/documentation/benchmark and
transition ranges are always denied. Never reintroduce `MONITORS_ALLOW_PRIVATE`
or store allowlists in workspace data.

## Self-hosted MSP features

`SelfHostedEntitlements::FREE_FEATURES` includes every `Feature` case, so a
self-hosted workspace has custom client domains, its own log storage and the
fleet status page without a license. `MachineQuota` includes two managed servers
per installation. Settings › License is for installation administrators only;
signed offline licenses replace that total without gating any feature. Test
with ephemeral keys only. Never copy a signing seed into the panel or CI.
Do not reintroduce a feature paywall in self-hosted code. Cloud plans still
resolve through `App\Support\Extensions`; keep using
`$workspace->hasFeature(...)` rather than naming a plan.

Client organizations are workspaces, with members and roles managed per
workspace. Multi-location grouping uses tags (`location:berlin`) and regions;
status pages can include whole tags, which gives one fleet page across sites.
Private mesh access is the existing Tailscale, NetBird and Cloudflare Tunnel
integrations, and backups are the existing per-machine schedule.

## Audit archive

`audit:archive` copies `activities` older than `ATHELNOS_AUDIT_ARCHIVE_AFTER_DAYS`
to the configured `ATHELNOS_AUDIT_ARCHIVE_DISK` as private, gzipped JSONL. The
`audit_archives` cursor means each entry uploads once. It never deletes rows;
`logs:prune` still owns local retention. The schedule is registered only when a
disk is configured. Tests use `Storage::fake`, never a real bucket.
`league/flysystem-aws-s3-v3` supplies the S3 driver; keep the bucket private.

## Delegated worker isolation

`unshare -n` is unavailable in this zero-capability container, so delegated
workers use directory/worktree isolation. Create a `git worktree` under
`/opt/data/profiles/coder/usb/worktrees/panel-<job>`, set its per-worktree
`remote.origin.pushurl` to `no-push://disabled`, and confirm it with
`git remote get-url --push origin`. Every `opencode run` must pass
`--model opencode-go/deepseek-v4.1-flash`; never use `opencode/big-pickle`.
Worktrees contain no `.env` or credentials. Symlink `vendor/` and
`node_modules/` from the main panel tree for dependency resolution; workers
must not edit those targets. Run final tests in the main tree after the parent
applies the diff. One `opencode run` per worktree, never two in one directory.
The parent inspects the diff and reruns every check.

## Conventions

- **Copy is plain and short.** Apps, sites, databases; no hype. No em dashes
  in anything a user reads.
- **Collections are tables**, with a toolbar and filter pills (see
  `resources/js/pages/workspace/Machines.vue`), not card grids. Detail pages
  follow the machine page.
- **Ask the workspace, not the plan**: `$workspace->hasFeature(...)`,
  `$workspace->limitOf(...)`. Paid features live outside this repo and plug
  in through `App\Support\Extensions` (see `docs/extensions.md`); don't add
  code that names a package or a plan.
- **Vue `<script setup>`**: declare a `const` before any `watch` or
  `computed` that reads it. A block that reads a later `const` crashes at
  runtime with a TDZ error that no check catches.
- **Import every component a template uses.** A missing import passes
  vue-tsc and lint and renders nothing; check the browser console for
  "Failed to resolve component".
- **Tests**: a feature test for every behaviour you change, in
  `tests/Feature`. Tests use SQLite in memory (phpunit.xml); migrations must
  also run on PostgreSQL and MySQL.
- **Destructive artisan commands** (`migrate:fresh`, `db:wipe`) only against
  a throwaway database.
- **Translations**: after adding a string to `lang/*.json`, run
  `composer lang:sort`. If those files conflict in a merge, run
  `composer lang:merge`; don't resolve them by hand.
- Don't commit generated files: `resources/js/actions`, `resources/js/routes`
  and `resources/js/wayfinder` are written by Wayfinder at build time.
