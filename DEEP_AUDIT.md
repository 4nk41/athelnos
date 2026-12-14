# AthelnOS Deep Audit — 2026-12-14

Four parallel subagents performed a deep white-box security, protocol, and live
E2E audit with **no tracked source files modified** (`git status` before writing
this file: only pre-existing untracked `.audit-logs/`, `.opencode/`,
`BUG_AUDIT.md`). Originals: `/tmp/opencode/deep-audit-1-auth-idor.md`,
`deep-audit-2-protocol-rce.md`, `deep-audit-3-e2e.md`,
`deep-audit-4-frontend-db-shell.md`.

**Dedup rule:** `BUG_AUDIT.md` was read first. Already-known items are **not**
repeated as new bugs: P1–P4, D1–D9, L1, B1–B6, D1-suspected, S-P1…S-P5,
S-L1…S-L6, S-B1…S-B9, and all Verified-clean bullets. Where a subagent found a
new site/facet of a known family (A1–A3 vs P3, A4–A6 vs P1, E1 vs D2, E2 vs
D3/D6), the distinction and fix separation are stated explicitly.
Status: **CONFIRMED** = reproduced by execution · **SUSPECTED** = static
analysis (reachability bounds stated). IDs: `A` auth/IDOR, `R` protocol/RCE,
`E` live E2E, `F` frontend, `DB` database, `SH` shell/Docker.

## Counts

- **38 new findings:** A1–A6 (6) · R1–R16 (16) · E1–E2 (2) · F1–F4 (4) ·
  DB1–DB5 (5) · SH1–SH5 (5)
- **22 CONFIRMED** (incl. R3 daemon-confirmed/no panel issuer yet, DB3 schema
  fact): A1–A5, R1,R2,R3,R5,R6,R7, E1,E2, F1,F2,F3, DB1,DB2,DB3,DB5, SH2,SH4
- **16 SUSPECTED/static:** A6, R4,R8,R9,R10,R11,R12,R13,R14,R15,R16, F4, DB4,
  SH1,SH3,SH5
- Highest severity: **R1 (High)** — backup mount spoof → arbitrary host file
  read as root. Next: A4/R3/R4/R8/R11 (Medium), DB1 (Medium-Low).

## Live E2E / GD headline (Subagent 3)

- **GD (P4) does not reproduce with ext-gd enabled:** `gd_info() = 2.3.3`;
  196 GD-dependent tests pass, 0 fail (134 + 62 across Avatar, StatusPage
  og.png, WorkspaceSettings, DashboardTheme, AssistantImages, AppReleases,
  Groups, WorkspaceAudit, AccountEvents, ViewAsAudit, WorkflowAgent,
  CustomDomains, SocialLogin), incl. the former `StatusPageTest` og.png
  failure. Static half of P4 unchanged (undeclared ext-gd, unguarded
  `StatusOgImage.php:36`) — already known, not re-reported.
- **Live stack PASS** (localhost; panel SQLite on a `/tmp` copy so tracked
  `panel/.env`/`LicenseKeyring.php` untouched; ports panel HTTPS 18287 →
  php 18288, gateway 18281/18290; daemon `--root /tmp/e2e-sandbox{,2,3}`):
  real enrol ×2 (`machines/connect` token + `athelnosd enrol --panel-ca`,
  CA via `daemon:ca init/issue-server`; machines `9ff9e1a3…866eed`,
  `103d4c78…b119d` in DB); heartbeats/metrics live (`control channel up`,
  `last_seen_at` advancing, `services_count=19`, `machine_samples` ingested,
  status `discovered`, `doctor` all-ok); license (Rust-signed test tokens,
  ephemeral key injected only into the /tmp copy) seats 2→4→6, expiry at
  exp+2s fell back to limit 2 with both machines still connected
  (`disconnected_at` null), DELETE → free/2; seat gates live (3rd connect →
  409 `machine_limit`; real CLI enrol → exit 1, no machine created);
  gateway SIGTERM → daemons backed off/`last_seen_at` froze, restart →
  reconnected ~17s, no duplicate machine. Recurrences of known D2/D3/D4/D6
  observed live (not new). Cleanup verified: all processes killed, ports
  free, `/tmp/e2e-sandbox*` and real `/etc/systemd/system/athelnosd.service`
  + `/var/log/athelnos` removed.

---

## 1. Auth, IDOR & Tenant Isolation (A1–A6)

Checked clean (no new issue): cross-workspace IDOR across all
`withoutScopedBindings` routes and body-ID lookups (workspace-relation
queries / `Rule::exists` workspace guards, incl. MCP tools); role ceilings
(web + MCP replicate `canGrant`); mass assignment (all fill/create paths
rebuild validated keys; `hosted_by`/`plan`/`workspace_id`/`is_admin` not
settable); jobs (scalar IDs only, no model payloads/unserialize); broadcasts
(none exist — no `routes/channels.php`/`ShouldBroadcast`); FormRequests,
single strict `WorkspacePolicy`; `installAdmin` beyond P1. Discounted:
webhook `(string)` casts (signature verified first; executed control → 401).

### A1 (Low, CONFIRMED) — Remaining `(string)` casts on unvalidated input, beyond P3's list
PHP 8.5/Laravel turns array-to-string into `ErrorException` → 500, before
validation/state change. All executed → 500:
- `panel/app/Http/Controllers/GitHubAppSetupController.php:125` (+`:134`
  secondary) — `(string) $request->query('state')`; any verified user,
  `GET /github/app/created?state[]=x`.
- `panel/app/Http/Controllers/GitHubConnectionController.php:93` — distinct
  from P3's `:56`; state cast in `workspaceFromState()`. Precondition:
  `GitHubApp::enabled()` (`:41`). `GET /github/setup?state[]=x`.
- `panel/app/Http/Controllers/IntegrationOAuthController.php:114` — state
  cast in `callback()`; precondition Slack configured
  (`SlackProvider.php:51-54`). `GET /integrations/oauth/slack/callback?state[]=x`.
  Secondary static: `SlackProvider.php:73` `$request->string('code')`.
- `panel/app/Http/Controllers/WorkspaceCodeController.php:71` —
  `folder((string) $request->input('folder',''))` before `validate()` at
  `:72-76`; `manageMachines` member, `PUT {ws}/code/repository {folder:["x"]}`.
- `panel/app/Enums/Currency.php:48` — `(string) $request->query('currency')`
  via `WorkspaceWelcomeController` (`props():53`/`forWorkspace():55`,
  `NoBilling.php:15-18` always null); welcoming owner,
  `GET {ws}/welcome?currency[]=EUR`.
Impact: same class as P3 (error-contract/log noise, no state change).
Fix: validate/`is_string` guard before casting.

### A2 (Low, CONFIRMED) — `$request->string()` on array params (mechanism not in P3)
- `panel/app/Http/Controllers/AgentTaskController.php:36` — `string('from')`
  unvalidated (agents enabled + membership); `GET {ws}/agents?from[]=x` → 500.
- `panel/app/Http/Controllers/WorkspaceCodeController.php:38` —
  `string('project')` into `CodeScreens::setup()`; any member;
  `GET {ws}/code/setup?project[]=x` → 500.
- `panel/app/Http/Controllers/IntegrationRoutingController.php:63` —
  `string('team')`, Linear arm only; `manageMachines` + Linear integration;
  `GET {ws}/integrations/{id}/options?team[]=x` → 500.
(Safe sites checked: `WorkspaceAvailabilityController.php:17` post-validation;
`IntegrationAccountController.php:253` is A3.) Fix: nullable/string validation.

### A3 (Low, CONFIRMED) — `array_map('strval',…)` on unvalidated `choices`
`panel/app/Http/Controllers/IntegrationAccountController.php:249-252`:
`array_map('strval',(array)$request->input('choices',[]))` with no validation;
owner `DELETE {ws}/integrations/{id}` with `choices=[["x"]]` (confirm set) →
500, before disconnect/delete. Secondary static: `:253` `string('confirm')`.
Fix: validate `choices.* => string` / filter `is_scalar` (cf. `Api/SlackController.php:35`).

### A4 (Medium, CONFIRMED) — View-as can mint a chat link code binding impersonator's chat account to the viewed user
Not P1 (`installAdmin` unused here); gap is `panel/app/Http/Middleware/AccountGuard.php`
lists (`:17-60`: sign-in/`social.connect`, `KEYS`, `CONNECTIONS`, `WORKFLOWS`).
- `panel/app/Http/Controllers/ChatAccountController.php:30-41` `code()`:
  only `Gate::authorize('view',$workspace)`, returns `ChatLinks::make(..., $request->user(), ...)`
  (`panel/app/Support/Integrations/Chat/ChatLinks.php:29-46` stores viewed user id
  while impersonating). Route `workspace.settings.chat-accounts.code`
  (`panel/routes/web.php:624`) in no AccountGuard list.
- Redeem binds redeemer's external id: `ChatLinks::redeem()` (`ChatLinks.php:52-70`,
  via `TelegramUpdates.php:129`/`DiscordInteractions.php:143`); future commands
  resolve to viewed user (`ChatCommands::allowed()`, `ChatCommands.php:54-57`).
- Repro (executed): staff View-as owner `sam` → `POST {ws}/settings/chat-accounts/discord`
  → **200 with code** (control sam also 200; secure expectation 403 like `social.connect`).
Impact: persistent chat identity for the impersonator, survives View-as end and
`is_admin` revocation; can drive permitted chat deploys/restarts/rollbacks as viewed user.
Fix: add chat code/destroy (+ Slack link, A6) to `AccountGuard::NOT_WHILE_VIEWING_AS`.

### A5 (Low, CONFIRMED) — View-as can mint a Grafana metrics token; secret returned to impersonator
- `panel/app/Http/Controllers/GrafanaController.php:80-94` `storeToken()` →
  `MetricsTokens::issue()` (`panel/app/Support/Metrics/MetricsTokens.php:27-34`,
  `McpToken` audience `metrics`, user = viewed user), plaintext secret in 201 JSON.
  Route `workspace.integrations.grafana.tokens.store` (`web.php:378`) absent from
  AccountGuard `KEYS` (`:44-49`) unlike API/MCP/SCIM keys. Mint Gate itself correct
  (`own()` `manageMachines`, `:112-116`); honoured by `MetricsController.php:26-40`
  while owner is a member → survives session end.
- Repro (executed): control 201; View-as sam → **201, secretPresent=yes**.
Impact bounded (read-only aggregate Prometheus metrics for that workspace) but
durable credential minted under viewed identity. Fix: add route to `KEYS`.

### A6 (Low, SUSPECTED/static) — Same AccountGuard omission: deploy hook, workflow webhook, Slack link, integration connects
All absent from `AccountGuard.php:17-60`; chains read, not executed (need deployed-app/Slack pending setups):
- Deploy-hook issue: `panel/app/Http/Controllers/AppDeployController.php:182-192`
  mints/regenerates hook, returns URL+token; route `workspace.apps.hook.store` (`web.php:471`).
- Workflow webhook rotation: `panel/app/Http/Controllers/WorkflowController.php:275-281`
  (`manageMachines`); URL exposed at `:118`/`panel/app/Models/Workflow.php:125`;
  route `workspace.workflows.webhook` (`web.php:423`) not in `WORKFLOWS` (`:57-60`).
- Slack identity link: `panel/app/Http/Controllers/SlackLinkController.php:46-61`
  binds pending Slack identity to signed-in (viewed) user; route `web.php:354` — Slack analogue of A4.
- Integration connects (weaker): `IntegrationOAuthController.php:52-109`
  (`created_by` viewed user `:102`), `DiscordConnectionController.php:102-111`;
  not in `CONNECTIONS` (`AccountGuard.php:51-55`). No credential returned to impersonator.
Fix: audit every credential-minting/identity-binding route against the four lists.

---

## 2. Daemon Protocol, RCE & Gateway Security (R1–R16)

Checked clean (file:line evidence in subagent report): enrol-token/MTLS binding
(256-bit token, SHA-256 stored, 15-min/single-use under lock, CSR forced
`CA:FALSE,clientAuth`, cert-serial+panel lookup binds hello, `hash_equals`);
TLS 1.3 CA-pinned, no plaintext fallback; exec/env name-only discipline,
env-cleared root children, package/firewall/network charset validation;
`daemon-files`/`safefs`/`base_dir` canonicalize+no-follow confinement; git
arg-injection/token discipline (except R15); backup checksum/no-follow restore;
self-update Ed25519+SHA-256; command replay ledger. Duplicate-key `payload:Value`
collapse is same class as known L1 (needs panel/gateway compromise) — not counted new.

### R1 (High, CONFIRMED) — Backup mount spoof via multiline container env → arbitrary host files tarred as root and uploaded
- `daemon/crates/athelnosd/src/daemon/backup_ops.rs:1300` `container_strategy`
  runs `docker inspect --format "...{{range .Config.Env}}env {{.}}\n{{end}}{{range .Mounts}}mount {{.Source}}\n..."`,
  re-parsed line-by-line (`:1318-1328`): any `mount ` line = backup mount.
  Multiline env is legitimate (`daemon-deploy/src/container.rs:712-744` `plan_env`).
- `daemon/crates/daemon-backup/src/strategy.rs:169-182` `backup_paths` only
  requires leading `/`, not `.sock`, not exactly `/ /proc /sys /dev /run /var/run /etc`
  (`/etc/shadow`, `/root/.ssh`, `/var/lib/athelnos/keys` pass);
  `daemon-backup/src/snapshot.rs:570-595` tars as root; upload `backup_ops.rs:1051-1107`.
- Repro (real Docker executed): `docker run -e $'X=a\nmount /tmp/opencode/audit2-fixture' alpine:3`
  → inspect output contains spoofed `mount /tmp/opencode/audit2-fixture` →
  real parser+`backup_paths` → `["/tmp/opencode/audit2-fixture"]`.
Impact: workspace user who can deploy a multiline env + queue `BackupTo` to own
S3/SFTP gets root tar of arbitrary host paths (`/etc/shadow`, SSH host keys,
daemon keys/state, other apps). Fix: parse inspect as JSON
(cf. `daemon-services/src/docker.rs:398-415`) or NUL-delimited.

### R2 (Low, CONFIRMED) — `database_query` read-only bypass on both engines
`athelnosd/src/daemon/database.rs:197-212` MySQL `SET SESSION TRANSACTION READ ONLY; …$SOS_SQL`;
`:223-233` Postgres `default_transaction_read_only=on` + `psql -c`. Executed
against shipped `postgres:16-alpine`/`mysql:8`: `START TRANSACTION READ WRITE; UPDATE…`
(MySQL) and `BEGIN READ WRITE; UPDATE…` (Postgres) both write and persist.
Bound: panel `write` is a same-user toggle (`MachineServiceController.php:361,387`;
documented "guard against mistakes, not a wall", `panel/app/Support/Databases/DatabaseConsole.php:132-133`)
— policy-enforcement gap, not escalation today; bites if a future read-scope caller
sets `read_only`. Fix: reject transaction-control statements when read-only / wrap in explicit READ ONLY tx.

### R3 (Medium, CONFIRMED daemon behaviour) — `tail_logs` file source escapes permitted roots via symlink
`athelnosd/src/daemon/handler.rs:2049-2079` → `LogTail::start`;
broker checks lexical only (`daemon-capability/src/policy.rs:28-49`,
`roots.rs:35-39,77-95` `normalize` collapses `..` textually, no canonicalize);
`daemon-streams/src/logs.rs:33,61-65` `tail -F` follows symlinks as root.
Contrast hardened `daemon-files/src/lib.rs:91-124` (canonicalize + re-check + `O_NOFOLLOW`).
Repro (real crates): root `srv/app` with `innocent.log → outside/shadow-like.txt`:
broker `permits=true`, `is_forbidden_read=false`, streamed shadow-like lines verbatim.
Bound: no panel issuer for `tail_logs` today — live the moment a panel path can name a file source.

### R4 (Medium, SUSPECTED) — No WS size/connection limits (tungstenite 64 MiB/16 MiB defaults)
Gateway `daemon_conn.rs:78`, `internal.rs:196`, daemon `daemon-transport/src/link.rs:82-96`
(`config=None`); defaults verified in vendored tungstenite 0.24
(`max_message_size=64MiB`, `max_frame_size=16MiB`). Gateway `daemon_conn.rs:249-255`
decodes up to 64 MiB, flushes by count only (`>=200`, `:278-284`) into 64-batch
channel (`:186`); accept spawns unbounded tasks (`athelnos-gateway/src/lib.rs:32-48`),
bounded only by 10s handshake/15s hello timeouts, no per-IP/serial cap.
Impact: rogue enrolled tenant daemon forces gateway to buffer/parse 64 MiB frames
at rate and build oversized panel ingest (up to 200×64 MiB pending); unauthenticated
clients pile handshake tasks. Also legit 64 MiB `WriteFile` serializes ~85 MiB base64
(`daemon-files/src/lib.rs:82`) — limits never sized to protocol. Fix: explicit
`WebSocketConfig` all 4 sites, byte+count flush, connection caps.

### R5 (Low, CONFIRMED) — Handler panics (byte-slicing panel strings) wedge jobs in `Running`, leak runner entries
`daemon-deploy/src/container.rs:14-28` (`&commit[..len.min(12)]`), `deployer.rs:321-324,996,2234`,
`handler.rs:878,1041,1163` (`&commit[..7]`); `deployer.rs:461` calls `slot_for` before
`valid_commit` (files-only deploy never validates). Runner `daemon-jobs/src/runner.rs:191-232`
plain `tokio::spawn`, no `catch_unwind` anywhere in daemon-jobs/athelnosd; entry removed
only on completion (`:225-228`) → panic leaves job `Running` in state.db, leaked entry,
no terminal update until restart (`:314-339`). Panel timeout uncapped (`:156-159` → `Duration::from_secs`).
Repro (real Runner): non-char-boundary commit `'é…'` → panic at `container.rs:26`,
updates `["Accepted"]`, `terminal=false running_count=1 db_status=Some("Running")`.
Bound: current panel validates 40-hex (`DeployRequest.php:23`); needs panel bypass/future path/compromise.

### R6 (Low, CONFIRMED) — `WriteFile`/`Chmod` preserve setuid/setgid bits
`daemon-files/src/lib.rs:229-295`: write applies caller `mode` unmasked (`:277-279`),
new files stay daemon/root-owned; `chmod` masks `0o7777` (`:357-362`). Contrast backup
copy stripping to `&0o777` (`:326-330`). Repro: `write(0o4755)` → `4755 setuid=true`;
`chmod(0o2755)` → `setgid=true`. Bound: current panel file API sends no mode/chmod —
latent protocol hole. Fix: mask `0o777`.

### R7 (Low, CONFIRMED) — `is_forbidden_read` denylist gaps
`daemon-capability/src/policy.rs:15-49`. Executed real function:
`/etc/ssh/ssh_host_ed25519_key=false`, `/etc/shadow-=false`, `/etc/shadow.bak=false`,
`/etc/gshadow-=false`, `/etc/sudoers.d/admin=false`, `~/.gnupg/private-keys-v1.d/ABC.key=false`
(`/etc/shadow`, `/root/.ssh/id_ed25519` correctly true). Causes: `ssh_host_*_key` matches
neither `.key` nor `.ssh`; `starts_with("/etc/shadow")` component-wise; sudoers exact-path only.
Bound: exploitable only if a root covers parent (`/etc`, home via adoption/`extra_roots`).
Fix: allow-style patterns `ssh_host_*`, `shadow*`, `gshadow*`, `sudoers.d/*`, `private-keys*`, `*.key/*.pem`.

### R8 (Medium, SUSPECTED) — `compose_file` never confined to deploy workspace (unlike `dockerfile`)
`deployer.rs:1041-1046,1529-1539`, `container.rs:1356-1362` (`docker compose -f <file>`);
no check in `deploy_inner`. Contrast `dockerfile_in_repository` (`deployer.rs:2322-2343`,
canonicalize+contain) and `base_dir_path` (`:2185-2201`). Absolute/`..`/symlinked compose
outside checkout runs with app `--env-file` secrets; host compose can bind `docker.sock`/
mount host paths, or redeploy another app's stack. Bound: panel constrains field today
(`DeployRequest.php:26` relative alnum `.yaml`; MCP routes through same). Fix: mirror dockerfile check.

### R9 (Low, SUSPECTED) — Self-update host extraction ≠ URL parsing (userinfo trick)
`daemon-selfupdate/src/install.rs:26-46,117-124` hand-rolled host (after `https://` to first `/ : ?`)
vs `url` crate in `daemon-http/src/lib.rs:215-225`; `permits_host` `daemon-core/src/config.rs:139-148`.
Repro (real `url` crate): `https://panel.example:443@evil.example/athelnosd` →
daemon host `panel.example`, `url::host_str=evil.example` (also `allowed.example:8443@evil.example`).
Egress check + panel-pinned trust see allowed name, TLS/DNS go to attacker.
Bound: binary still needs Ed25519+SHA-256 (`verify.rs:31-32`); matters with compromised feed/panel.
Fix: `Url::parse(..).host_str()`.

### R10 (Low, SUSPECTED) — Stream tickets replayable; second attach hijacks session, kills PTY
`athelnos-gateway/src/ticket.rs:14-43` stateless HMAC `machine|session|expires`, no nonce/consumed-set,
accepts `expires==now` (`:38`); `registry.rs:158-170` `attach_stream` replaces existing sender;
`internal.rs:283-296` cleanup detaches by session id + EOFs daemon PTY. Leaked ticket → steal routing;
first viewer's cleanup removes second viewer + kills PTY. Bound: no panel ticket issuer today (latent).

### R11 (Medium, SUSPECTED) — `open_terminal`: no confirmation, no managed-user check (root PTY)
`handler.rs:2035-2047` authorizes only `OpenTerminal{user}`; `policy.rs:99-126` gives it only
read-only-mode check (no `ManagedUser` as for SSH keys `:120`, no `Confirmation` in
`ops.rs:325-343` `requires_confirmation`, unlike `ServiceOp::Exec`);
`daemon-streams/src/pty.rs:44-54,88-108` setuids to any passwd user incl. root, `nologin/false`→`/bin/bash`;
`session.rs:75-104` no session cap, duplicate id orphans prior PTY task.
Bound: panel terminal today is container `service_exec`; daemon broker is the backstop that checks ~nothing here.

### R12 (Low, SUSPECTED) — Backup S3 egress check tautology; SFTP host-key TOFU discarded every upload
S3: `backup_ops.rs:1100-1106` `egress_ok=|h| h==host` where host is `target.host()` →
`daemon-backup/src/remote.rs:112-114` can never fail; endpoint/bucket interpolated
unvalidated (`remote.rs:21-35`, SigV4 host re-parsed `:76` so real destination can differ from message string).
SFTP: `backup_ops.rs:1371-1393` `StrictHostKeyChecking=accept-new` in scratch dir, deleted after
every upload (`:1443`) — never persisted (normal flow stores receiver key via
`BackupDestination.php:86-93`/`BackupRunner.php:779`, so bites legacy/unset destinations).

### R13 (Low, SUSPECTED) — Handler branches skip broker authorization/audit
All `athelnosd/src/daemon/handler.rs`: `Job::Snapshots` (`:1493-1496`, no `authorize` at all,
returns manifests incl. `uploaded_to` S3/SFTP locations, no audit); `Adopt{dry_run:true}`
(`:1990-1996`, unaudited preview, stored report only); `TrafficTiming/Logging{apply:false}`
(`:1910-1911,:1945-1946`, unaudited plan, scans web configs). Read-shaped/same-trust-domain;
dry-run intentionality suggested by `runner.rs:479-499`, but `Snapshots` has no excuse.

### R14 (Low, SUSPECTED) — `traffic_source` accepts any absolute path
`handler.rs:2105-2161` `set_manual`: only lexical `/proc|/sys|/dev|/run/secrets` prefix reject
(`:2120-2126`), no roots/forbidden/canonicalize (symlink points anywhere); broker op carries no
path (`ops.rs:345-362` `WriteProxyConfig.path()=None`). File then read by rollup
(`daemon/traffic.rs:61-83`), derived paths/hosts reported to panel; accept/refuse is existence oracle.

### R15 (Low, SUSPECTED) — `file://` repos accepted in production protocol
`daemon-deploy/src/git.rs:158-165` allows `file://`, `:137-139` sets `protocol.file.allow=always`,
comment `:121-122` "for tests"; deploy fetch (`:399-404`) + `RepoInspect` (`inspect.rs:313-318`) accept.
Any job caller can clone any local git repo into a workspace. Panel allows only https/ssh
(`DeployRequest.php:430-436`) — latent daemon hole like R8. Fix: gate behind non-production flag.

### R16 (Info, SUSPECTED) — No certificate rotation (365-day cliff)
Client certs 365d (`panel/app/Support/DaemonCertificateAuthority.php:41`), gateway 365d
(`panel/app/Console/Commands/DaemonCa.php:92`), CA 10y (`:49`). Daemon only warns
(`athelnosd/src/daemon/mod.rs:73-75`), `doctor` says re-enrol (`cli/doctor.rs:42-47`);
re-enrol mints new machine (`DaemonEnrolController.php:123-159`) orphaning history + consuming
new seat; expired gateway cert breaks fleet at once. Fix: `connect`-style re-issuance bound to existing cert.

---

## 3. Live E2E new findings (E1–E2)

### E1 (Low-Medium, CONFIRMED live) — `--root` enrol installs systemd unit that cannot run the sandboxed daemon
- `daemon/crates/athelnosd/src/cli/enrol.rs:12-18` `unit_file()` takes only binary path —
  no `--root` ever emitted; `:147-148` writes to `paths.systemd_unit()`
  (`daemon-core/src/paths.rs:97-99`, always real `/etc/systemd/system/` — known D2 half);
  binary rebased under root (`paths.rs:30`).
- Live: enrol exit 0, unit contained `ExecStart=/tmp/e2e-sandbox/usr/local/bin/athelnosd run`
  (no `--root`); systemd started it → journal `could not read /etc/athelnos/daemon.toml` exit 1,
  `Restart=always` crash-loop ~5s, created real `/var/log/athelnos/daemon.log`; enrol printed
  "enabled and started" exit 0. Enrol never installs binary at `paths.binary` (sandbox binary
  existed only via prior symlink) — without it `ExecStart` doesn't exist.
- Distinct from D2 (unit *path* leak only): missing `--root` in `ExecStart` + never-installed
  binary are separate defects/fixes. On a host with real enrolment, misdirected unit runs real identity.

### E2 (Low, CONFIRMED live) — Control-channel error hint hardcodes "only dials out on 443"
`daemon/crates/daemon-transport/src/link.rs:22`:
`could not connect to {url}: {source} (the daemon only dials out on 443; check outbound firewall rules and DNS)`.
Live during gateway outage at `panel.port=18281`: log correctly shows `wss://127.0.0.1:18281/daemon/control`
then asserts daemon "only dials out on 443" — misleading firewall debugging. Distinct from D3
(update URL drops port) and D6 (error duplication); control channel honours port (verified live).

---

## 4. Frontend / Database / Shell-Docker (F, DB, SH)

Checked clean: all 69 Inertia render sites' required props provided (spreads/deferred/optional
triaged per-component); non-null assertions guarded; TDZ watcher scan 0 hits; `v-html` inventory
(static SVG/escaped CssEditor/DatabaseBrowser/QR) besides F1 sinks; URL sinks server-validated/
same-origin-guarded/`noopener`; `can*` UI hides re-checked server-side; no tokens in localStorage;
postMessage origin-checked (embed sender `'*'` non-sensitive by design); FK actions 222 =
136 CASCADE + 86 SET NULL, zero restrict; fresh SQLite migrate 181/181; PG/MySQL driver-guards
visually correct (unrun locally — no server/Docker); entrypoint `exec` PID-1 signals; secret
generation `/dev/urandom`+`umask 077`, `.dockerignore` hygiene, digest-pinned image bases.

### F1 (Low, CONFIRMED Chromium) — Fixes/Assistant markdown rendered without `untrusted` flag → UI spoofing
- `panel/resources/js/pages/workspace/Fixes.vue:396-398` `renderMarkdown(props.selected.explanation)`
  and `panel/resources/js/components/workspace/AssistantPanel.vue:594` `v-html="renderMarkdown(item.text)"`
  (default `untrusted=false`). Correct: `AgentTaskShow.vue:692` passes `true`.
  Flag strips `class`/`id`/`name` (`panel/resources/js/lib/markdown.ts:49-54,82-88`).
- Content is LLM text from machine evidence/logs (`FixController.php:150`) / tool results —
  prompt-injectable markup class. Headless Chromium with repo DOMPurify+marked:
  `<div class="fake-button" id="x"><a href="javascript:…">` → script vectors stripped
  (**no script XSS**) but `class`/`id` survive → panel-style spoofing inside explanation/assistant.
  Fix: pass `true` at both sites.

### F2 (Low, CONFIRMED Node) — Markdown `allowed()` strips panel's own links on subdomain/IP/HTTP installs
`panel/resources/js/lib/markdown.ts:4-17` (`site`=last 2 labels `:9`; allows `[site,docs.site,status.site]`
https-only `:10-13`). Executed verbatim: on `https://panel.example.com`, `/machines/1` and
`https://panel.example.com/settings` → **false** (`docs.example.com` true); `http://localhost:8000`,
`https://192.168.1.20`, `https://app.example.co.uk` own links all false. Fail-closed (nothing
dangerous passes) — functional breakage of assistant "Open" navigation on documented default shape.
Fix: allow `window.location.hostname`; handle loopback http / registrable domain.

### F3 (Info, CONFIRMED) — Dead frontend surface
Unused `chatAccounts` prop: sent `panel/app/Http/Controllers/WorkspaceSettingsController.php:223`
(from `ChatAccountController.php:71-90`), 0 uses in `resources/js/pages|components` (Wayfinder
helper unrelated); `panel/resources/js/pages/Dashboard.vue` (48 lines starter) never rendered —
no `Dashboard` in 69 `Inertia::render`/`Route::inertia` sites; `dashboard` route is
`DashboardRedirectController` (`panel/routes/web.php:221`).

### F4 (Info, SUSPECTED/hardening) — No script-level CSP
`panel/app/Http/Middleware/SecurityHeaders.php:16-22` sets only `Content-Security-Policy: frame-ancestors 'self'`
(+ correct HSTS/nosniff/referrer `:23-29`). No `default-src`/`script-src` for panel pages
(exceptions: SSO `SsoController.php:294`, OAuth `OAuthPage.php:18`, public embed
`PublicStatusController.php:70` `frame-ancestors *` intended). Defense-in-depth only; inline
theme script (`resources/views/app.blade.php` ~:10) requires nonce policy to tighten.

### DB1 (Medium-Low, CONFIRMED SQLite execution) — Full rollback fails in 3 migrations dropping indexed columns
1. `panel/database/migrations/2026_11_03_000000_link_mcp_calls_to_daemon_jobs.php:21-22`
   drops indexed `call_id`/`mcp_call_id` (indexed `:12/:15`) — first failure.
2. `2026_10_10_000000_add_restores_to_backups.php:34` drops indexed `restore_job_id`
   (`:15`) in multi-column drop — partially executes (`snapshot` dropped first), retry
   fails differently (`no such column: "snapshot"`), not retry-safe.
3. `2026_10_02_030000_add_daemon_connection_tables.php:36` drops `machines.uid`/
   `certificate_serial` (unique `:13-14`).
Contrast correct pattern `2026_12_10_000000_add_drill_columns_to_backups.php:24-27` (dropIndex first).
Execution: fresh migrate 181/181 PASS; rollback dies at #1 (`error in index mcp_tool_calls_call_id_index
after drop column`), then #2, #3 surfaced sequentially in temp DB; remaining 178 downs + re-migrate pass.
Why CI misses it: rollback gate `panel/.github/scripts/ci-migrations.sh:24-30,203-205` rejects
SQLite outright (PG16/MySQL8 only in root `ci.yml`); PG/MySQL expected to pass (static, unrun here).
SQLite is a supported installer driver (`InstallController.php:462`) — cannot roll back/downgrade
past 2026-10-03, half-migrated on failure. Fix: dropIndex/dropUnique first; add SQLite to gate.

### DB2 (Low, CONFIRMED execution) — DemoMachinesSeeder crashes after 2 machines in default edition
`panel/database/seeders/DemoMachinesSeeder.php:15-32` creates 18/ws, no quota handling;
`Machine::creating` hook enforces install quota (`panel/app/Models/Machine.php:130-140`);
default edition self-hosted (`config/athelnos.php:15`). Temp DB executed:
`MachineLimitReached … machines created=2`, aborts mid-loop, re-run skips workspace
(`doesntHave('machines')`). Demo-only (nothing in install/compose invokes it). Fix: quota-exempt demo machines.

### DB3 (Low, CONFIRMED schema / SUSPECTED impact) — 115 FK columns lack leading index (PG/SQLite)
Introspected fresh SQLite schema (`pragma foreign_key_list`×`index_list`): 115 FK columns not
leading any index, incl. `machines.workspace_id` (`2026_10_02_022847_create_machines_table.php:11`
no index), `monitors/projects.workspace_id`, most `*_by→users`. Correctness unaffected;
PG/SQLite seq-scans on relation queries/cascade/SET NULL; MySQL auto-indexes FKs.
Fix: `->index()` on `foreignId` / follow-up migration for hot columns.

### DB4 (Low, SUSPECTED) — Incomplete downs
- `2026_10_08_000000_add_audience_to_mcp_tables.php:29-40` down drops column/index but never
  reverts `workspace_id->nullable()->change()` (`:16,:21` on 3 tables) — schema differs post-rollback.
- `2026_10_06_090531_create_daemon_releases_table.php:47-50` down only drops new table;
  pre-existing DBs stranded with `daemon_releases_legacy` (`:16`) — rollback+re-migrate loses that data silently.
- Empty downs: `2026_10_06_060329_use_public_ipv4_…:19`, `2026_12_31_010000_clear_unsafe_sso_urls.php:27`
  (irreversible by design), `2026_12_31_005700_add_auth_mount_…:46` (commented intentional `:45`).

### DB5 (Info, CONFIRMED) — Default seeder creates known-password user if manually run
`panel/database/seeders/DatabaseSeeder.php:15-18` creates `test@example.com` via
`UserFactory.php:24` password literal `'password'`. Nothing invokes `db:seed` in
install/compose/entrypoint (grep-verified) — manual-run footgun only, distinct from S-P1.
Fix: guard to local/testing or remove.

### SH1 (Low, SUSPECTED) — Installer `curl get.docker.com | sh` as root, unpinned
`panel/docker/self-hosted/install.sh:289` (`curl -fsSL https://get.docker.com | sh`, root gate `:287`)
when Docker absent. No version/checksum/signature (TLS only); fetched script runs rm/apt/systemctl as root.
Fix: pin+verify or instruct operator to install Docker first.

### SH2 (Low, CONFIRMED by reading) — Undocumented ipify egress during install/`--check`
`panel/docker/self-hosted/install.sh:314` `curl https://api.ipify.org` on public installs (only for
DNS-mismatch warning `:326-328`); `--check` (`:156-157` ipify+api6) despite "change nothing" (`:119-120`);
no-domain fallback (`:255-256`, genuinely needed for sslip.io name). Third-party egress on
default-deny posture installs, undocumented. Fix: derive from interface/DNS or gate behind opt-in + document.

### SH3 (Low, SUSPECTED) — Prod compose mutable tags; updater pulls without digest/signature verification
`panel/docker/self-hosted/compose.yaml:18,118` `athelnos-panel:latest`, `:142` `cloudflared:latest`,
`:153` `postgres:16-bookworm`, `:168` `redis:7-bookworm` — no `@sha256:` (contrast digest-pinned
build bases `panel/docker/self-hosted/Dockerfile:35-36,47,60`). Updater
(`panel/docker/self-hosted/athelnos-panel:214-251`, cron/min `:169`) pulls configured tag
(default `latest`) and installs compose + its own next version from that image (`:232-240`) —
moved/compromised GHCR `latest` ⇒ code exec in containers holding DB creds + daemon CA key volume,
no signature/digest check. Dependabot (`.github/dependabot.yml:96-110`) can't pin a release channel.
Dev/test unpinned bases noted in report (not prod finding).

### SH4 (Info, CONFIRMED — ShellCheck 0.11.0 actually run; supersedes unrun S-B8 for shell)
All 24 `*.sh` + extensionless `athelnos-panel`, `bash -n` PASS. Production scripts: zero
error/warning except verified-benign `install.sh:190` SC2221/SC2222 (subsumed case alt, same
`fail` branch) and `:546` SC2034 false positive (expanded in heredoc `:574`). E2e harnesses
(`daemon/tests/e2e/*/run.sh`): SC2164 `cd` w/o `|| exit`, SC2046 unquoted substitution
(`networks/run.sh:368,373`), SC2034 unused vars. Default-severity notes benign/fail-closed
(e.g. SC2059 `panel/resources/daemon/install.sh:121` printf format from hex key — misformat
fails verification closed `:165`, distinct from D8).

### SH5 (Info, SUSPECTED/hardening) — Prod compose: no `read_only`/`cap_drop`/`no-new-privileges`
`panel/docker/self-hosted/compose.yaml` (all services, grep-verified; also no `privileged`/`cap_add`).
Mitigated: panel uid 1000 `USER athelnos` (`Dockerfile:141`) + `setcap CAP_NET_BIND_SERVICE` (`:131`),
healthchecks, `${VAR:?}` fail-fast secrets, only 80/443/8443 published, internal services network-only.
`read_only` needs tmpfs exceptions (storage/cache/`/gateway` writable by design); cheap subset is
`cap_drop:[ALL]`+`no-new-privileges`.

---

## Blockers / not run

- PostgreSQL/MySQL execution (migrations, quota, DB1 driver scope): no servers/Docker locally for
  Subagent 4 (static + root-CI reasoning); Subagent 3 live stack was SQLite-only.
- `hadolint`/`actionlint` absent (manual Dockerfile review instead); ShellCheck 0.11.0 present and run.
- Authenticated browser page renders: static systematic frontend scans + headless sink execution,
  no logged-in Playwright session.
- Panel `install.sh` download path / Docker / musl installs not exercised live (direct binary enrol used).

## Cross-audit dedup notes

1. A1–A3 extend P3's family to **new files/mechanisms** (incl. `string()`/`strval` spellings P3 didn't track) — grouped, not double-counted with P3's listed sites.
2. A4–A6 are **AccountGuard-list omissions**, mechanistically distinct from P1's `installAdmin` leak — same impersonation theme, different fix surface.
3. E1 is **not** D2: D2 = unit path; E1 = missing `--root` in `ExecStart` + never-installed binary. E2 is not D3/D6 (static hint text in transport).
4. R3/R10/R11/R15 bounds are explicit: daemon-confirmed/latent where no panel issuer exists yet — reported as protocol-level, not claimed live-exploitable via current panel.
5. R9's parser differential was executed with the real `url` crate but overall impact SUSPECTED (needs compromised feed/panel; signature still binds).
6. SH4 closes S-B8 for shell (run, prod clean) — a coverage update, filed as Info, not a product bug.
7. DB3's count (115) is a schema fact executed on SQLite; performance impact SUSPECTED/static for PG.
