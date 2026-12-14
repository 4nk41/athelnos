# AthelnOS Bug Audit — 2026-12-14

Four parallel QA subagents audited the whole monorepo (panel/API, Rust daemon/CLI,
licensing/quota, build/config) with **no source files modified**. This file is the
deduplicated merge of their reports (originals: `/tmp/opencode/audit-1-panel-api.md`,
`audit-2-daemon-cli.md`, `audit-3-licensing-quota.md`, `audit-4-build-config.md`).
Bug IDs keep their subagent prefixes (`P` panel, `D` daemon, `L` licensing, `B` build);
the build report has no B4 (numbering gap in the original). Status key:
**CONFIRMED** = reproduced by execution · **SUSPECTED** = static analysis only.

## Environment prep (parent session)

- PHP 8.5.13: `pdo_sqlite`/`sqlite3` were not enabled in `php.ini` (`.so` files present).
  Also missing/disabled: `bcmath`, `iconv`, `intl`, `gmp`, and `sodium` entirely
  (separate `php-sodium` package not installed — installed it via pacman).
  Enabled all of the above via `/etc/php/conf.d/athelnos-test.ini`. Subagents were
  additionally told to pass `-d extension=pdo_sqlite -d extension=sqlite3` on direct
  `php` invocations (harmless "already loaded" warnings). Without this, the first
  `composer install` failed platform checks (first on `ext-sodium`, then `ext-iconv`).
- **GD is absent on this host and has no `.so`** — could not be enabled. This caused
  all 21 non-passing tests in the clean Pest run (BUG-P4). Both shipped Dockerfiles
  install GD, so CI/images are unaffected.
- Installed: `composer install` (panel/), `npm ci` (panel/),
  `cargo fetch --locked` (daemon/ and tools/athelnos-license/). All outputs gitignored;
  tracked tree stayed clean (`git status` showed only the pre-existing untracked
  `.opencode/` before this file was written).
- Note on ordering artifacts: the first Pest run and subagent 3's filtered runs hit
  missing `APP_KEY`/`public/build/manifest.json` because the tree was initially
  unbuilt. After subagent 4's `npm run build`, subagent 1's clean rerun passed
  everything non-GD. These are environment/build-order effects, folded into BUG-B6 —
  not separate product bugs.

## Test-suite results (summary)

| Suite | Result | Baseline |
|---|---|---|
| Panel Pest (clean run, `--parallel --processes=3`) | **3,732 tests: 3,709 passed, 1 failed, 20 errors, 2 skipped, 38,056 assertions** — all 21 non-passes are missing-GD (BUG-P4); expected with GD: 3,730 passed | HANDOFF: 3,691 passed / 2 skipped |
| Panel filtered | License 32/32 · Permission 10/10 · Role 92/92 · Workspace 451/454 (3 GD) · Passkey 25/25 · Sso 296/296 · Scim 92/92 · ApiTest 11/11 | — |
| Daemon `cargo test --offline --workspace -j 3` | **833 passed, 0 failed, 14 ignored** (ignored = live/host tests) | HANDOFF: 831/0/14 |
| License tool `cargo test` | **13 passed, 0 failed** | — |
| Panel lint/build | Pint PASS · `vp check` PASS · `npm run build` PASS (23.4s, 5,517 modules, 9.1 MB) · `composer validate` PASS · routes 774, route:cache/clear PASS · `bash -n` 24/24 scripts PASS | — |
| PHPStan level 7 | **FAIL — 1 error** (BUG-B1) | AGENTS.md claims pass (PHP 8.4 host) |
| `npm run types:check` | FAIL on clean tree (341 TS2307), PASS after build (BUG-B6) | — |
| Cargo fmt/clippy `-D warnings`/check | PASS (daemon + license tool) | — |
| CLI matrices | Daemon ~127 invocations + license CLI 35 cases: **zero panics**; all bad input exits 1/2 appropriately except bugs below | — |

Explicitly **untested** (not passed): PostgreSQL/MySQL (CI-only here; quota-race logic
is static-only for those drivers), Docker/musl/e2e drills, real systemd install,
enrol success against a live panel, `actionlint`/`shellcheck` (not installed),
PHP 8.4 PHPStan behaviour (host is 8.5; CI type gate runs 8.4 only).

---

## Confirmed bugs

### Panel & API

#### BUG-P1 (Medium) — View-as impersonation of the install owner unlocks install-admin endpoints
- **Files:** `panel/app/Support/Edition.php:20-25` (`installAdmin()` has no impersonation
  check); contrast `panel/app/Http/Controllers/LicenseController.php:129-136` (the only
  controller adding `! Impersonation::active(...)`). Unblocked: `PanelUpdateController.php:22,30,46`,
  `SupportBundleController.php:16`, `PanelBackupController.php:18-24`,
  `MailDiagnosticsController.php:21`, `GitHubAppSetupController.php:42` (+ store/destroy
  using it); also leaking props in `WorkspaceSettingsController.php:69-72`,
  `WorkspaceHomeController.php:72,86`. Routes `panel/routes/web.php:595-603` are absent from
  the `NOT_WHILE_VIEWING_AS` lists in `panel/app/Http/Middleware/AccountGuard.php:17-64`.
- **Repro:** staff `is_admin` user starts View-as (`Impersonation::start`, gated
  `can:viewAdmin`) on the first-user/install owner, then requests the settings endpoints.
  Observed: `GET settings/panel-update` 200, `GET settings/support-bundle` 200,
  `GET settings/github/app` 200, `PUT settings/panel-backups` 302 (saved),
  `POST settings/panel-update` / `.../check` 302 (authorization passed, update triggered),
  `POST settings/mail/test` 302, `DELETE settings/github/app` 302. License equivalents
  correctly 404 (existing test `CommunityLicenseTest.php:136-155` passes).
- **Impact:** support acting through the owner's identity can trigger a panel self-update,
  download the support bundle, replace/delete the installation GitHub App (incl. its
  secrets), and change the backup schedule — installation-wide changes the View-as design
  (and License) explicitly tries to prevent. Actions are audit-credited, which mitigates
  but does not prevent. Self-hosted only (`installAdmin` always false in cloud edition).
- **Fix direction:** fold `! Impersonation::active` into the shared install-admin guard
  (or `Edition::installAdmin` with the request) and/or add the route names to `AccountGuard`.

#### BUG-P2 (Low/Medium) — Viewer without `ManageMachines` can mint write/commands MCP keys and OAuth tokens
- **Files:** `panel/app/Http/Controllers/WorkspaceMcpController.php:91-118` (`store` — no
  `ManageMachines` check; `write`→READ+WRITE, `commands`→ALL) and
  `panel/app/Support/Mcp/WorkspaceAudience.php:116-128` (`approve` OAuth consent; the
  `canChange` prop at :87 is computed but not enforced). Correct behaviour for contrast:
  `panel/app/Http/Controllers/WorkspaceApiController.php:91-93` (422 for non-read API keys).
- **Repro:** viewer member → `POST settings/api/keys {access:write}` → **422** (correct);
  same viewer → `POST settings/mcp/keys {access:write}` → **201** with scopes
  `["workspace:read","workspace:write"]`.
- **Impact (bounded):** use-time backstop `panel/app/Mcp/ToolRegistry.php:54-72` denies
  non-read tools when the user's *current* role lacks the permission — verified live
  (write attempt errored, machine unchanged). Residual risk is dormant tokens: a viewer can
  bank WRITE/COMMANDS tokens that silently become effective on later promotion, without
  re-consent. Fix: mirror the API-key check in both MCP mint paths.

#### BUG-P3 (Low) — Unauthenticated 500s on array-typed params in public OAuth / daemon-release endpoints
- **Files:** `(string)` casts of unvalidated input: `panel/app/Http/Controllers/Mcp/OAuthTokenController.php:29-30,52,56,65,79-80,118,127,141`,
  `Mcp/OAuthRegistrationController.php:36`, `Api/DaemonReleaseController.php:21`
  (PHP 8.5 turns "Array to string conversion" into an `ErrorException` → 500).
  Same pattern statically in ~10 authenticated controllers (listed in audit-1 §2 P3).
- **Repro (unauthenticated):** `POST /oauth/token` with array `client_id`/`refresh_token`/
  `code_verifier` → 500 (expected 400/401); `POST /oauth/revoke {token:[x]}` → 500
  (RFC 7009: always 200); `POST /oauth/register {client_name:[x]}` → 500;
  `GET /api/daemon/releases/latest?arch[]=x` → 500 (expected 404).
- **Impact:** no state change (transactions abort); OAuth error-contract violations and
  log/error-budget noise. Fix: `validate([... 'string' ...])` or `is_string` guards.

#### BUG-P4 (Low) — GD is an undeclared runtime dependency; public OG image 500s without ext-gd
- **Files:** `panel/app/Support/StatusPages/StatusOgImage.php:36` (unguarded
  `imagecreatetruecolor()`, called from `PublicStatusController.php:84` `og()`);
  `panel/composer.json:24` requires only `ext-sodium` (no `ext-gd`). Laravel `image`/
  `dimensions` validation (avatars/logos/uploads) likewise needs GD.
- **Evidence:** clean full-suite run — all 21 non-passes trace to missing GD here
  (1 failure: `StatusPageTest` link-preview 500 on `GET /status/{slug}/og.png`;
  20 errors in image-upload tests).
- **Impact:** contained — shipped Dockerfiles install GD
  (`panel/docker/dev/Dockerfile:15`, `panel/docker/self-hosted/Dockerfile:61`).
  A bare-metal/composer install without php-gd gets 500s with no install-time signal.
  Fix: declare `ext-gd` in composer.json or guard `StatusOgImage::png()`.

### Rust daemon & CLI

#### BUG-D2 (Medium, CONFIRMED) — `--root` sandbox leaks the real systemd unit path
- **Files:** `daemon/crates/daemon-core/src/paths.rs:97-99` (`systemd_unit()` always
  returns `/etc/systemd/system/athelnosd.service`, ignoring the sandbox root that
  `Paths::under()` applies to everything else). Consumers: enrol writes it
  (`athelnosd/src/cli/enrol.rs:147-148`), uninstall deletes it
  (`athelnosd/src/cli/uninstall.rs:111-119`).
- **Repro:** `sudo athelnosd --root /tmp/sandbox uninstall --plan` lists the host's real
  `/etc/systemd/system/athelnosd.service` while binary/config/state are sandboxed;
  with `--yes` it would delete that real unit. Enrol under `--root` likewise writes the
  real unit. Fix: rebase `systemd_unit()` under the root like other paths.

#### BUG-D3 (Medium, CONFIRMED) — Update checks ignore `panel.port` (always dial 443)
- **Files:** `daemon/crates/athelnosd/src/cli/update.rs:13-18` and
  `daemon/crates/athelnosd/src/daemon/workers.rs:376-381` build
  `https://{config.panel.host}/...` dropping the port. The port is by design
  (`daemon-core/src/config.rs:565-571` test; control channel and `doctor` use it).
- **Repro:** sandbox config `host="127.0.0.1" port=9` → `athelnosd update` reports
  "could not reach 127.0.0.1 on port **443**". Panels on non-443 ports never get manual
  or automatic update checks (and a foreign HTTPS service on 443 could be hit).

#### BUG-D4 (Low-Medium, CONFIRMED) — Gateway ignores SIGTERM (systemd's stop signal)
- **Files:** `daemon/crates/athelnos-gateway/src/main.rs:66-69` handles only
  `tokio::signal::ctrl_c()` (SIGINT); `daemon/deploy/athelnos-gateway.service` sets no
  `KillSignal=`. Contrast `athelnosd` (`daemon/mod.rs:189-193`, handles both).
- **Repro (live gateway, loopback):** SIGINT → exit 0 + "shutting down"; SIGTERM →
  killed by signal 15, no drain/log. Every `systemctl stop`/restart drops in-flight
  relay connections abruptly.

#### BUG-D5 (Low, CONFIRMED) — `athelnosd status` hangs forever against a wedged socket
- **Files:** `daemon/crates/athelnosd/src/cli/status.rs:11-13` — bare
  `read_to_string` with no read timeout.
- **Repro:** fake unix-socket server that accepts but never replies → `status` still
  blocked after 6s (harness-killed). Garbage/empty replies fail gracefully; only the
  never-reply case hangs.

#### BUG-D6 (Low, CONFIRMED) — Error text duplicated/triplicated on update/enrol paths
- **Files:** `daemon/crates/athelnosd/src/main.rs:120` prints `{e:#}` (full anyhow chain)
  over error types that already embed their source (`daemon-core/src/config.rs:12-26`,
  `daemon-http/src/lib.rs:16`, …).
- **Evidence:** TOML parse error printed twice; enrol connection error ×3
  ("could not reach … : could not reach … : Connection refused …"). Exit codes (1) are
  correct; `doctor`/`run` format the same failures single-level, so output differs per
  subcommand. Cosmetic/confusing only.

#### BUG-D7 (Low, CONFIRMED) — `enrol` does no https/empty-token pre-validation
- **Files:** `daemon/crates/athelnosd/src/cli/enrol.rs:27-55` (root check, CA read, plan
  print — no scheme/non-empty checks on `--panel`/`--token`).
- **Repro:** `enrol --dry-run --panel=http://…` and `--token=` both exit **0**;
  a real http enrol creates dirs + keygen before the HTTP layer refuses the scheme
  (`daemon-http/src/lib.rs:217`). Token is never sent plaintext, so this is UX/state
  litter, not a leak — but `--dry-run` (the "check first" mode) lies. Both install
  scripts do validate https; the binary should too.

#### BUG-D8 (Low, CONFIRMED divergence) — Panel-served `install.sh` dropped the https checks
- **Files:** `panel/resources/daemon/install.sh:29,58-59` (only non-empty `$PANEL` check;
  `$RELEASES` never validated before `curl` downloads of binary + SHA256SUMS) vs
  `daemon/scripts/install.sh:52-59` (rejects non-https panel *and* releases).
  Substitution helper `panel/app/Http/Controllers/DaemonInstallScriptController.php:32`
  (`safe()`) explicitly allows `http://`.
- **Impact:** operator-config dependent. With no panel release key configured, binary
  integrity rests on a SHA256SUMS fetched from the same possibly-plaintext origin
  (signature check only runs when a key is set). The two copies of "the same" installer
  now have different security postures. Related theme to BUG-D7, different file/fix.

#### BUG-D9 (Low, CONFIRMED text) — Stale split-repo URLs (monorepo leftovers)
- **Files:** `daemon/deploy/athelnosd.service:4`, `daemon/deploy/athelnos-gateway.service:5`
  (`Documentation=https://github.com/4nk41/athelnos-daemon`),
  `panel/resources/daemon/install.sh:23`, `daemon/CONTRIBUTING.md:8`,
  `panel/docker/self-hosted/install.sh:4-5` (still clones `athelnos-panel.git`).
  Canonical repo is `4nk41/athelnos` (HANDOFF.md:3). Related inconsistency: enrol-generated
  units emit a bare `Documentation=` (`links.rs:1-5` + `enrol.rs:14`).
- **Impact:** link text only — no install/uninstall mechanic breaks — but operators get
  the wrong repo from `systemctl cat`. Same cutover-leftover family as BUG-B5, distinct fix.

### Licensing & quota

#### BUG-L1 (Low, CONFIRMED) — Duplicate JSON keys in a signed payload accepted last-wins by both verifiers
- **Files:** `panel/app/Support/Licensing/LicenseVerifier.php:101` (`get_object_vars` on
  the decoded stdClass collapses duplicates before the field allow-list at :102-105);
  `tools/athelnos-license/src/main.rs:171-173,288-299` (serde_json `Value` likewise).
- **Repro:** sign (valid key) `{"seats":2,…,"seats":999}` → panel verifier ACCEPTS with
  seats=999; Rust `verify` exits 0 printing seats=999.
- **Impact bound:** forging still requires the operator signing key (the signer could just
  sign 999), so no escalation was demonstrated — this is spec drift/interop risk with any
  future strict verifier. Fix: reject duplicate keys on the raw JSON in both implementations.
- Everything else in this area verified clean — see Verified-clean below.

### Build & config

#### BUG-B1 (Medium, CONFIRMED on PHP 8.5) — PHPStan level-7 gate fails
- **File:** `panel/app/Support/Integrations/Grafana/GrafanaDashboards.php:104` —
  `chr(65 + $i)` with unbounded `int $i`; PHPStan expects `int<0,255>`.
- **Evidence:** both `COMPOSER_PROCESS_TIMEOUT=900 composer types:check` and direct
  `vendor/bin/phpstan analyse --memory-limit=2G` exit 1 with this single identical error
  (not a bootstrap-cache race). Runtime callers in the same file pass only 0/1
  (:127,139-149,158,168) — type-gate failure, no live crash.
- **Caveat:** CI runs types only on PHP 8.4 (`.github/workflows/ci.yml:115-116,170`,
  whose comment assumes version-independence) while this host is 8.5.13 (possibly
  stricter stubs). 8.4 behaviour untested here; on this environment the documented
  `types:check` gate is red, contradicting the panel/AGENTS.md baseline.

#### BUG-B2 (Medium-Low, CONFIRMED) — 132 operator-facing env keys missing from `panel/.env.example`
83 keys are defined in the example (no duplicates, all syntactically valid, no truly dead
keys), but the code reads many more operator settings with no example line to set them
from. All code defaults are safe/empty (privacy defaults verified clean), so the failure
mode is undiscoverability/misconfiguration by plain-server operators following the docs.
Grouped (config file:line in subagent 4's report §5):
- Privacy/feeds: `ATHELNOS_SUPPORT_EMAIL` (`config/athelnos.php:6`),
  `ATHELNOS_UPDATE_FEED_URL` (:54), `DAEMON_RELEASE_FEED_URL` (`config/daemon.php:86`) —
  docs (`panel/docs/self-hosting.md:374,376`) tell operators to set these.
- Daemon security/releases: `DAEMON_RELEASE_PUBKEY` (`config/daemon.php:87`),
  `DAEMON_PANEL_CA` (:96), `DAEMON_RELEASES_PATH` (:88), `DAEMON_LOCAL_NODE_PORTS` (:91).
- GitHub App: `GITHUB_APP_ID/SLUG/CLIENT_ID/CLIENT_SECRET/PRIVATE_KEY/WEBHOOK_SECRET`
  (`config/services.php:94-100`; docs/self-hosting.md:336 instructs setting exactly these).
- Self-hosted quotas/admin: `ATHELNOS_SELF_HOSTED_*` ×9 (`config/athelnos.php:74-82`),
  `ATHELNOS_ADMIN_EMAILS` (:87); branding/tunnel/install keys (:4-48 passim).
- Integrations: `GROQ_VISION_MODEL/TRANSLATE_KEY/TRANSLATE_MODEL` (`services.php:41,44,45`;
  example has only `GROQ_API_KEY/MODEL`), `TURNSTILE_*`, `GOOGLE_*`, `DISCORD_*`, `SLACK_*`,
  `CLOUDFLARE_*`, mail providers, `SSO_ALLOW_INSECURE_URLS`, `INERTIA_SSR_*`
  (`config/inertia.php:6-10`), `DB_URL`, OAuth/SAML keys.
(Full 132-key enumeration: audit-4 report §5(i) + Appendix A.)

#### BUG-B3 (Low, CONFIRMED) — Misleading commented defaults in `panel/.env.example`
- `:122` `# ATHELNOS_TELEMETRY_URL=https://panel.example.com/telemetry/install` —
  contradicts the documented empty default (panel/AGENTS.md, docs/self-hosting.md:367).
  Code is safe (`config/athelnos.php:58-59`, `InstallPing.php:20-25` requires opt-in +
  URL), but uncommenting both lines sends telemetry to a placeholder domain.
- `:14` `# DAEMON_INSTALL_READY=true` — code/compose default is `false`
  (`config/daemon.php:7`, `compose.yaml:53`); uncommenting verbatim enables the daemon
  install command before releases are configured (compounded by missing
  `DAEMON_RELEASE_PUBKEY` line, BUG-B2).

#### BUG-B5 (Medium, CONFIRMED) — Nested `.github/workflows/` are dead in the monorepo
GitHub only runs root workflows (`.github/workflows/ci.yml`, `self-hosted-image.yml`).
Never executed: `panel/.github/workflows/{pr-ready,release,scorecard}.yml` and
`daemon/.github/workflows/{pr-ready,release}.yml`. The daemon release workflow is
additionally gated on repo name `athelnos-daemon` (false for `athelnos`), and the panel
release workflow references `.github/scripts/release-plan.sh` paths that don't exist at
root. Root CI covers the panel image on tags and unsigned musl builds, but the
PR-ready labelling, scorecard, release-plan and signed daemon release silently do
nothing. (Root-workflow and dependabot path references were all verified to exist.)
Related cutover leftovers: BUG-D9.

#### BUG-B6 (Low-Medium, CONFIRMED) — Clean-tree `npm run types:check` / `composer ci:check` broken
- **Files:** `panel/package.json` (`types:check`), `panel/composer.json:92-97`
  (`ci:check` = check + types:check + @test, **no build step**); Wayfinder output dirs
  are gitignored (`panel/.gitignore:21-23`).
- **Evidence/repro:** on a clean tree `npm run types:check` fails with 341 TS2307
  "Cannot find module '@/routes…'" errors; after `npm run build` the identical command
  passes. CI masks this by building first (`.github/workflows/ci.yml:160` → `:177`).
- Same root cause as this audit's initial Inertia test failures (missing
  `public/build/manifest.json` before any build): anything rendering Inertia needs a
  prior `npm run build` (+ `APP_KEY`). Fix: add the build step to `ci:check` (or a
  `pretypes:check` hook) and document the prerequisite in panel/AGENTS.md.

---

## Suspected issues (static analysis — not reproduced)

**BUG-D1 (High for the documented bare-metal path, SUSPECTED)** — Gateway systemd unit
requires user/group `athelnos-gateway` that no install path creates:
`daemon/deploy/athelnos-gateway.service:11-12`; the documented manual install
(`daemon/README.md:119-124`) never creates it (no `useradd`/sysusers anywhere in the
repo — verified), and `gateway.key` is written 0600 by artisan
(`panel/app/Console/Commands/DaemonCa.php:96,113`) with no `chown` step, so even with
the user present the service couldn't read its key. `systemd-analyze verify` passes
(syntax only; doesn't resolve `User=`). Docker path unaffected (runs as root, creates
only panel user `athelnos`). Not run on a real fresh VM, hence suspected — but every
static link in the chain is verified. Fix: ship user creation (sysusers.d or documented
`useradd`) + chown steps.

**Panel (audit-1):**
- **S-P1 (Low/Med, conditional)** Unauthenticated `/__dev/login/{id}` exists whenever
  `APP_ENV=local` (`panel/routes/web.php:136-143`), and `.env.example:2-4` defaults to
  `APP_ENV=local, APP_DEBUG=true`; the installer never rewrites them. Docker path forces
  production. Residual risk only for non-Docker deploys left on example defaults.
  (Same file as BUG-B2/B3 — consider together when fixing the example.)
- **S-P2 (Low)** Turnstile fails open on siteverify exceptions
  (`panel/app/Support/Auth/Turnstile.php:38-41`) — bot protection silently off during a
  Cloudflare outage (signup rate limiting still applies).
- **S-P3 (Low/info)** MCP connection-delete lacks the audience check the API-key delete
  has (`WorkspaceMcpController.php:125-128` vs `WorkspaceApiController.php:118-121`) —
  an API-audience key id can be revoked via the MCP endpoint by its owner. No privilege gain.
- **S-P4 (Low/info)** Activity search doesn't escape LIKE wildcards
  (`ActivityController.php:248-251`) — broader matches within the searcher's own
  workspace only; correctness wart.
- **S-P5 (Low/info)** Social sign-in trusts non-Google provider email without a verified
  check (`SocialLoginController.php:283-287`); only GitHub besides Google today, so the
  default-true branch becomes a linking risk only if a provider is added later.

**Daemon (audit-2):**
- `inventory` ignores `--root` by design (`main.rs:100`) and scans the real host —
  contradicts sandbox expectations; low.

**Licensing (audit-3):**
- **S-L1 (Low, availability)** CSR signing happens inside the enrolment transaction
  after the quota lock (`DaemonEnrolController.php:77,115-121`); SQLite lock-waiters
  past `busy_timeout` can get a DB-busy 500 instead of a clean 409. No over-admission.
- **S-L2 (Info)** MySQL same-value UPDATE reports 0 rows, so `MachineQuota::lock()`'s
  fallback branch (`MachineQuota.php:122-134`) always runs there — lock still held,
  correctness unaffected (static only; no MySQL here).
- **S-L3 (Info, hardening)** Panel verifier kid/base64 regexes lack `/D`
  (`LicenseVerifier.php:47,172` vs UUID regexes :118,122) — no bypass found (keyring
  lookup + canonical re-encode backstop).
- **S-L4 (Info, cosmetic)** Same `machine_limit` condition returns 403 on redemption
  (`DaemonEnrolController.php:105-108`) but 409 on connect
  (`DaemonConnectController.php:76-81`).
- **S-L5 (Info)** `InstallPing.php:68` hard-codes `licensed=false`, never reflecting the
  offline license (telemetry default-off; likely intentional placeholder).
- **S-L6 (Info)** License token input isn't trimmed (`LicenseController.php:58-63`) —
  trailing newline fails closed; UX only.

**Build/config (audit-4):**
- **S-B1** Build warns on >500 kB chunks (largest `hi-*.js` 1,033 kB). Performance only.
- **S-B2** `build:ssr` untested; SSR entry exists only with the absent vendor package.
- **S-B3** `INERTIA_SSR_ENABLED` defaults true (`config/inertia.php:6`) while compose/
  phpunit force false and the example is silent — fallback behaviour unproven.
- **S-B4** Panel↔daemon env naming collisions (`ATHELNOS_DOCS_URL` means different
  things per process; `DAEMON_PANEL_URL` vs `ATHELNOS_PANEL_URL`) — confusion risk, no
  functional mismatch found (gateway-secret bridging verified clean).
- **S-B5** phpunit-only `ATHELNOS_COMING_SOON/SITE_ONBOARDING/TELESCOPE_ENABLED` have no
  reader in this repo (presumably stripped cloud hooks).
- **S-B6** More `.env.example` placeholder hazards beyond BUG-B3: `/secure/path/…` CA
  paths (:13,15), literal `generate-a-long-random-secret` (:17), `DB_PORT=3306` beside
  the sqlite/pgsql block (:41-44).
- **S-B7** `daemon/deploy/gateway.env.example` comment conflates `GATEWAY_SECRET` naming
  (Docker entrypoint bridges `DAEMON_GATEWAY_SECRET`→`GATEWAY_SECRET`; standalone
  operators get no hint). Connects to BUG-D1's bare-metal guidance gap.
- **S-B8** `actionlint`/`shellcheck` absent locally — workflow/shell lint unrun (only
  `bash -n` + YAML parse). **S-B9** React/Inertia-react deps serve the absent vendor
  package; unused bloat only.

**Cross-audit dedup notes:** (1) The 21 Pest failures and subagent 3's 5 Inertia
failures are single environment causes (BUG-P4 GD; BUG-B6 build-order), not 26 bugs.
(2) BUG-Family `B5` (dead workflows) and `D9` (stale URLs) are distinct fixes from the
same monorepo cutover. (3) `D7`/`D8` are distinct https-validation gaps (binary vs
panel-served script). (4) License impersonation blocking (audit-3 clean) and BUG-P1 are
complementary: License is the one install-admin surface that does it right.

---

## Verified clean (no bugs found — how)

- **`serveros` sweep: completely clean.** Case-insensitive search over the whole tree
  (incl. hidden dirs, excl. gitignored build dirs) plus filenames and git history:
  **0 hits**. Non-hits adjudicated: `sos{network}` WireGuard prefix (consistent
  panel+daemon, `daemon-network/src/spec.rs:46-49`, `panel/app/Models/Project.php:99`),
  `/run/wings` (Pterodactyl, external).
- **Licensing crypto:** every tamper class rejected by both Rust CLI and PHP verifier —
  payload flip, signature flip, malleable S+L signature, truncate/extend token and
  pubkey, zero pubkey, expired (incl. `exp==now`), future `iat`, wrong-UUID, wrong
  keypair, garbage/empty/non-base64/padded input, insecure key perms, duplicate CLI
  options. No panics, no exit-0-on-failure, no secrets on stdout; sanitized `error:`
  lines only. Rust↔PHP cross-verification agrees in both directions. Uppercase-hex
  pubkeys accepted by both (public material; agree, not a defect).
- **Quota:** exactly 2 install-wide free seats (across workspaces), 3rd rejected with
  clear copy; valid signed license raises the total; expired/invalid falls back to
  exactly 2 without disconnecting/removing existing servers or breaking gateway
  reconnects (tested end-to-end); disconnect does **not** free a seat, delete **does**
  (matches docs/tests); `hosted_by` package machines exempt and not user-settable;
  no alternate machine-creation path. Concurrency: all admission paths take the
  first-write `MachineQuota::lock()` on `install_identity` inside a transaction in
  consistent order; the repo's two-process race harness
  (`panel/tests/Support/quota-race.php`) passes on SQLite — no over-admission found.
  PG/MySQL reasoning static only.
- **Auth/session/SSO/SCIM:** Fortify throttling, password/2FA/passkey rules, session
  regeneration, suspended-account enforcement; SSO SSRF IP-pinning, proof-before-link,
  role ceilings (296/296 tests); SCIM tenant binding (92/92); OAuth PKCE/redirect
  registration/single-use codes; webhook HMACs; upload/sort/filter validation;
  installer setup-code gating. Installation-admin vs workspace separation is correct
  for non-impersonators (incl. License: workspace admins, later owners, view-as all
  404 — tested); all 92 `withoutScopedBindings` routes inspected for workspace/owner
  checks; workspace role ceilings (`canGrant`) enforced in invites/roles/SSO/SCIM.
- **Daemon CLI robustness:** ~127 invocations (athelnosd/athelnos-gateway/release-tool)
  — zero panics; clap exit 2 / validation exit 1 used correctly; 9 malformed-config
  variants × 3 subcommands all fail gracefully; sandbox writes contained (except D2);
  gateway env wiring (unit ↔ example ↔ clap ↔ compose/entrypoint) agrees.
- **Build/config:** composer validate, Pint, `vp check`, post-build vue-tsc, cargo
  fmt/clippy/check (both workspaces), route cache/list, `bash -n` 24/24, workflow YAML
  parse, all root-CI/dependabot referenced paths exist; `.env.example` has no duplicate
  or truly dead keys; all privacy defaults in code/compose are correct
  (`ATHELNOS_TELEMETRY=false`, empty feed/telemetry URLs — BUG-B3 is example-text only);
  gateway-secret panel→daemon bridging (`entrypoint.sh:148`) and install.sh placeholder
  substitution verified clean.

## Counts

- **18 confirmed bugs:** P1–P4 (4) · D2–D9 (8) · L1 (1) · B1,B2,B3,B5,B6 (5)
- **1 suspected high:** D1 (gateway user never created; bare-metal path)
- **~19 suspected/info items** (S-P1…S-P5, inventory/`--root`, S-L1…S-L6, S-B1…S-B9)
- Highest severity confirmed: BUG-P1 (Medium, impersonation unlocks install-admin
  endpoints) and BUG-D2/D3 (Medium). No quota bypass, signature forgery, unauthenticated
  data exposure, or `serveros` leftovers were found.
