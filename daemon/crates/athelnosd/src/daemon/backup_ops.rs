use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};

use daemon_audit::Actor;
use daemon_backup::remote::{self, S3Target};
use daemon_backup::{Manifest, Snapshotter, Strategy};
use daemon_capability::{MachineOp, Operation, Request};
use daemon_jobs::{run_child, ChildOutcome, Failure, JobContext};
use daemon_protocol::BackupDestination;
use daemon_services::ManagedService;
use daemon_state::State;
use serde_json::{json, Value};
use tokio::process::Command;
use tracing::{info, warn};

use super::app::App;
use super::service_ops::container_of;

pub const RECEIVER_USER: &str = "athelnos-backups";
/// The receiver's home, and the jail its SFTP sessions are locked in: owned
/// by root, so nothing inside can change the jail or the keys that open it.
const RECEIVER_HOME: &str = "/var/lib/athelnos-backups";
/// Inside the jail, the one folder senders can write to. Sessions start
/// here, so the relative paths senders use land in it.
const RECEIVER_DATA: &str = "backups";

const SSHD_CONFIG: &str = "/etc/ssh/sshd_config";
const SSHD_DROP_IN: &str = "/etc/ssh/sshd_config.d/athelnos-backups.conf";
const SSHD_BEGIN: &str = "# BEGIN athelnos-backups (managed by athelnosd)";
const SSHD_END: &str = "# END athelnos-backups";

const NO_LOGIN: &[&str] = &[
    "/usr/sbin/nologin",
    "/sbin/nologin",
    "/usr/bin/false",
    "/bin/false",
];

/// What a receiver job does to the keys allowed in.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ReceiverKeys {
    /// Keep the keys already there and add this one (panels that only send one).
    Add(String),
    /// Exactly these keys, and no others; none switches the receiver off.
    Exactly(Vec<String>),
}

pub fn secrets(destination: &BackupDestination) -> Vec<String> {
    match destination {
        BackupDestination::S3 { secret_key, .. } => vec![secret_key.clone()],
        BackupDestination::Sftp { private_key, .. } => vec![private_key.clone()],
    }
}

/// How many of a service's backups a job keeps. A number the panel sends
/// is remembered for the service, so a job that sends none (a local
/// backup, and older panels' jobs) prunes to the number the panel last
/// asked for, never below what it lists. Where no number was ever sent,
/// `None`: the default. One that can't be read keeps the most a panel can
/// ask for, so it never prunes what the panel lists.
///
/// It's remembered for `machine`, the id the panel gave the machine when it
/// was enrolled. Enrolled with another panel, the machine has a new id, so a
/// panel that sends no number gets the default, not what the last one sent.
pub fn keep_for(state: &State, machine: &str, service: &str, sent: Option<usize>) -> Option<usize> {
    let key = format!("backup.{service}.keep.{machine}");
    match sent {
        Some(keep) => {
            let keep = keep.clamp(daemon_backup::MIN_KEEP, daemon_backup::MAX_KEEP);
            if let Err(e) = state.kv_set(&key, &keep.to_string()) {
                warn!(service, error = %e, "could not remember how many backups to keep");
            }
            Some(keep)
        }
        None => match state.kv_get(&key) {
            Ok(None) => None,
            Ok(Some(value)) => match value.parse() {
                Ok(keep) => Some(keep),
                Err(_) => {
                    warn!(
                        service,
                        value, "the number of backups to keep is unreadable; keeping the most"
                    );
                    Some(daemon_backup::MAX_KEEP)
                }
            },
            Err(e) => {
                warn!(service, error = %e, "could not read how many backups to keep; keeping the most");
                Some(daemon_backup::MAX_KEEP)
            }
        },
    }
}

/// Authorizes a job that prunes a service's backups, and only once it's
/// allowed takes in the number it sent: a refused job changes nothing.
pub fn keep_once_allowed<G>(
    state: &State,
    machine: &str,
    service: &str,
    sent: Option<usize>,
    authorize: impl FnOnce() -> Result<G, Failure>,
) -> Result<(G, Option<usize>), Failure> {
    let grant = authorize()?;
    Ok((grant, keep_for(state, machine, service, sent)))
}

/// A local snapshot, from a job that sends no number, pruned to `keep`:
/// the one the panel last sent for the service, from [`keep_for`].
pub async fn take_local(
    snapshotter: &Snapshotter,
    keep: Option<usize>,
    service: &ManagedService,
    strategy: &Strategy,
    reason: &str,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
    progress: &daemon_jobs::Progress,
) -> Result<Manifest, Failure> {
    let estimate = snapshotter
        .list(&service.name)
        .last()
        .map(|m| m.total_bytes)
        .unwrap_or(256 * 1024 * 1024);
    snapshotter
        .keeping(keep)
        .take(service, strategy, reason, estimate, cancel, progress)
        .await
}

/// Proves a kept backup can be read and replayed, without touching the
/// service it came from: no lifecycle change, no pre-restore snapshot, no
/// write to its data directory, no pruning. Everything it writes goes in a
/// fresh temporary directory or a throwaway container, both removed again.
pub async fn drill(
    app: &App,
    ctx: &JobContext,
    service: &ManagedService,
    strategy: &Strategy,
    snapshot: &str,
) -> Result<Value, Failure> {
    drill_with(
        &app.snapshotter,
        ctx,
        service,
        strategy,
        snapshot,
        "docker",
        &std::env::temp_dir(),
    )
    .await
}

/// The drill itself, with the Docker program named so a test can run it
/// without a daemon on the machine.
async fn drill_with(
    snapshotter: &Snapshotter,
    ctx: &JobContext,
    service: &ManagedService,
    strategy: &Strategy,
    snapshot: &str,
    docker: &str,
    temp_parent: &Path,
) -> Result<Value, Failure> {
    let started = Instant::now();
    let manifest = snapshotter
        .list(&service.name)
        .into_iter()
        .find(|m| m.id == snapshot)
        .ok_or_else(|| {
            Failure::new(
                "verify",
                format!("snapshot {snapshot} is no longer kept on the machine"),
            )
            .with_next_step("Drill a backup that is in the machine's backups history.")
        })?;
    let dir = snapshotter.service_dir(&service.name).join(&manifest.id);

    if dir.join("not-uploaded").exists() {
        return Err(Failure::new(
            "verify",
            format!("snapshot {snapshot} is a backup whose upload hasn't finished, or failed"),
        )
        .with_next_step("Drill a backup whose upload worked."));
    }

    ctx.progress.phase("verify", Some(5)).await;
    let mut bytes_verified = 0u64;
    for file in &manifest.files {
        let path = dir.join(&file.name);
        let (bytes, sha256) = daemon_backup::sha256_file(&path)
            .await
            .map_err(|e| Failure::new("verify", format!("{}: {e}", file.name)))?;
        if bytes != file.bytes || sha256 != file.sha256 {
            return Err(Failure::new(
                "verify",
                format!(
                    "{} does not match its recorded size and checksum; the snapshot is damaged",
                    file.name
                ),
            ));
        }
        bytes_verified += bytes;
    }
    ctx.progress
        .line(format!(
            "verified {} file(s), {bytes_verified} bytes",
            manifest.files.len()
        ))
        .await;

    // A fresh target of its own, gone on every path out of here: never the
    // daemon state, never a service's data directory. The scope owns both
    // this directory and, for a database replay, the one container named for
    // this drill, so dropping the job future cleans up exactly those.
    let temp = tempfile::Builder::new()
        .prefix("athelnos-drill-")
        .tempdir_in(temp_parent)
        .map_err(|e| {
            Failure::new(
                "prepare",
                format!("could not create a temporary directory for the drill: {e}"),
            )
        })?;
    let mut scope = DrillScope::new(temp, docker);

    let mut cancel = ctx.cancel.clone();
    let replay = match strategy {
        Strategy::Files { .. } => replay_files(ctx, &dir, scope.path(), &mut cancel).await,
        Strategy::Postgres { .. } | Strategy::PostgresContainer { .. } => {
            postgres_in_container(ctx, &dir, docker, &mut scope, &mut cancel).await
        }
        Strategy::Mysql | Strategy::MysqlContainer { .. } => {
            mysql_in_container(ctx, &dir, docker, &mut scope, &mut cancel).await
        }
        Strategy::Redis { .. } => {
            redis_in_container(ctx, &dir, docker, &mut scope, &mut cancel).await
        }
    };

    ctx.progress.phase("cleanup", Some(95)).await;
    // Remove the drill's own container before the scope removes its temp
    // directory; on a timeout the scope's Drop does the same in one task.
    scope.remove_container(&ctx.progress).await;
    let (_replayed_files, _replayed_bytes) = replay?;
    drop(scope);

    Ok(json!({
        "snapshot": manifest.id,
        "strategy": strategy_name(strategy),
        "target": strategy_target(strategy),
        "files_verified": manifest.files.len(),
        "bytes_verified": bytes_verified,
        "replayed": true,
        "duration_ms": started.elapsed().as_millis() as u64,
    }))
}

/// Removes drill temp directories a crashed daemon left in `root`.
///
/// This is startup-only: a drill that is running now owns a live temp
/// directory, and the drill path never calls this, so an active drill is
/// never removed. Only direct child directories named `athelnos-drill-*`
/// are considered; symlinks are neither followed nor removed. A missing
/// `root` is not an error and removes nothing.
pub fn cleanup_orphaned_drills(root: &Path) -> std::io::Result<usize> {
    let entries = match std::fs::read_dir(root) {
        Ok(entries) => entries,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(0),
        Err(e) => return Err(e),
    };

    let mut removed = 0;
    for entry in entries {
        let entry = entry?;
        if !entry
            .file_name()
            .to_string_lossy()
            .starts_with("athelnos-drill-")
        {
            continue;
        }

        let path = entry.path();
        let meta = match std::fs::symlink_metadata(&path) {
            Ok(meta) => meta,
            // Gone since it was listed: nothing left to remove.
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => continue,
            Err(e) => return Err(e),
        };
        if meta.file_type().is_symlink() || !meta.is_dir() {
            continue;
        }

        std::fs::remove_dir_all(&path)?;
        removed += 1;
    }

    Ok(removed)
}

fn strategy_name(strategy: &Strategy) -> &'static str {
    match strategy {
        Strategy::Files { .. } => "files",
        Strategy::Postgres { .. } => "postgres",
        Strategy::Mysql => "mysql",
        Strategy::Redis { .. } => "redis",
        Strategy::PostgresContainer { .. } => "postgres_container",
        Strategy::MysqlContainer { .. } => "mysql_container",
    }
}

fn strategy_target(strategy: &Strategy) -> &'static str {
    match strategy {
        Strategy::Files { .. } => "temporary-directory",
        Strategy::Postgres { .. } | Strategy::PostgresContainer { .. } => {
            "container:postgres:16-alpine"
        }
        Strategy::Mysql | Strategy::MysqlContainer { .. } => "container:mysql:8",
        Strategy::Redis { .. } => "container:redis:7-alpine",
    }
}

async fn replay_files(
    ctx: &JobContext,
    dir: &Path,
    target: &Path,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(u64, u64), Failure> {
    ctx.progress.phase("replay", Some(40)).await;
    let archive = dir.join("files.tar.gz");
    let archive = archive.to_string_lossy().into_owned();
    let target_dir = target.to_string_lossy().into_owned();
    let outcome = run_child(
        "tar",
        &["-xzf", &archive, "-C", &target_dir],
        None,
        &[],
        Duration::from_secs(3600),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !outcome.success() {
        return Err(outcome_failure("replay", "tar", outcome));
    }
    let (files, bytes) = walk_tree(target)
        .map_err(|e| Failure::new("replay", format!("could not read the replay: {e}")))?;
    ctx.progress
        .line(format!("extracted {files} file(s), {bytes} bytes"))
        .await;
    Ok((files, bytes))
}

/// Counts the regular files in a directory tree and their bytes, following
/// no symlinks.
fn walk_tree(root: &Path) -> std::io::Result<(u64, u64)> {
    fn walk(dir: &Path, files: &mut u64, bytes: &mut u64) -> std::io::Result<()> {
        for entry in std::fs::read_dir(dir)? {
            let entry = entry?;
            let kind = entry.file_type()?;
            if kind.is_dir() {
                walk(&entry.path(), files, bytes)?;
            } else if kind.is_file() {
                *files += 1;
                *bytes += entry.metadata()?.len();
            }
        }
        Ok(())
    }
    let mut files = 0;
    let mut bytes = 0;
    walk(root, &mut files, &mut bytes)?;
    Ok((files, bytes))
}

async fn postgres_in_container(
    ctx: &JobContext,
    dir: &Path,
    docker: &str,
    scope: &mut DrillScope,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(u64, u64), Failure> {
    docker_ready(docker, ctx, cancel).await?;
    let name = scope.container_name().to_owned();

    ctx.progress.phase("replay", Some(40)).await;
    let mount = format!("{}:/drill:ro", dir.to_string_lossy());
    let run = run_child(
        docker,
        &[
            "run",
            "--rm",
            "--name",
            name.as_str(),
            "--network",
            "none",
            "--pull=never",
            "-e",
            "POSTGRES_HOST_AUTH_METHOD=trust",
            "-v",
            &mount,
            "-d",
            "postgres:16-alpine",
        ],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    start_or_image_failure(run, "postgres:16-alpine")?;

    wait_ready(
        docker,
        &name,
        &["pg_isready", "-h", "127.0.0.1", "-U", "postgres"],
        ctx,
        cancel,
    )
    .await?;

    let replay = run_child(
        docker,
        &[
            "exec",
            name.as_str(),
            "psql",
            "-U",
            "postgres",
            "-v",
            "ON_ERROR_STOP=1",
            "-f",
            "/drill/postgres.sql",
            "postgres",
        ],
        None,
        &[],
        Duration::from_secs(3600),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !replay.success() {
        return Err(outcome_failure("replay", "psql", replay));
    }
    if replay.tail().iter().any(|line| line.contains("ERROR:")) {
        return Err(Failure::new(
            "replay",
            "the temporary PostgreSQL server reported an error replaying the dump",
        )
        .with_output(replay.tail().to_vec()));
    }

    let check = run_child(
        docker,
        &[
            "exec",
            name.as_str(),
            "psql",
            "-U",
            "postgres",
            "-tAc",
            "select count(*) from pg_database where not datistemplate",
        ],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !check.success() {
        return Err(outcome_failure(
            "verify",
            "the PostgreSQL replay check",
            check,
        ));
    }
    let databases = check
        .tail()
        .iter()
        .find_map(|line| line.trim().parse::<u64>().ok())
        .unwrap_or(0);
    ctx.progress
        .line(format!("the replay holds {databases} database(s)"))
        .await;
    Ok((1, databases))
}

async fn mysql_in_container(
    ctx: &JobContext,
    dir: &Path,
    docker: &str,
    scope: &mut DrillScope,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(u64, u64), Failure> {
    docker_ready(docker, ctx, cancel).await?;
    let name = scope.container_name().to_owned();

    ctx.progress.phase("replay", Some(40)).await;
    let mount = format!("{}:/drill:ro", dir.to_string_lossy());
    let run = run_child(
        docker,
        &[
            "run",
            "--rm",
            "--name",
            name.as_str(),
            "--network",
            "none",
            "--pull=never",
            "-e",
            "MYSQL_ALLOW_EMPTY_PASSWORD=yes",
            "-v",
            &mount,
            "-d",
            "mysql:8",
        ],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    start_or_image_failure(run, "mysql:8")?;

    wait_ready(
        docker,
        &name,
        &[
            "sh",
            "-c",
            "test \"$(cat /proc/1/comm)\" = mysqld && mysql -uroot -Nse 'SELECT 1'",
        ],
        ctx,
        cancel,
    )
    .await?;

    let replay = run_child(
        docker,
        &[
            "exec",
            name.as_str(),
            "sh",
            "-c",
            "mysql -uroot < /drill/mysql.sql",
        ],
        None,
        &[],
        Duration::from_secs(3600),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !replay.success() {
        return Err(outcome_failure("replay", "mysql", replay));
    }
    if replay.tail().iter().any(|line| line.contains("ERROR")) {
        return Err(Failure::new(
            "replay",
            "the temporary MySQL server reported an error replaying the dump",
        )
        .with_output(replay.tail().to_vec()));
    }

    let check = run_child(
        docker,
        &[
            "exec",
            name.as_str(),
            "mysql",
            "-uroot",
            "-N",
            "-e",
            "show databases",
        ],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !check.success() {
        return Err(outcome_failure("verify", "the MySQL replay check", check));
    }
    let databases = check
        .tail()
        .iter()
        .filter(|line| !line.trim().is_empty())
        .count() as u64;
    ctx.progress
        .line(format!("the replay holds {databases} database(s)"))
        .await;
    Ok((1, databases))
}

async fn redis_in_container(
    ctx: &JobContext,
    dir: &Path,
    docker: &str,
    scope: &mut DrillScope,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(u64, u64), Failure> {
    docker_ready(docker, ctx, cancel).await?;
    let name = scope.container_name().to_owned();

    ctx.progress.phase("replay", Some(40)).await;
    let rdb = dir.join("dump.rdb");
    // The entrypoint chowns files under /data and drops root. Stage just
    // the RDB below the private scope for a readable, read-only mount
    // outside /data, without relaxing the original snapshot's permissions.
    let input = scope.path().join("input");
    let stage = async {
        use std::os::unix::fs::PermissionsExt;
        tokio::fs::create_dir(&input).await?;
        let copy = input.join("dump.rdb");
        tokio::fs::copy(&rdb, &copy).await?;
        tokio::fs::set_permissions(&input, std::fs::Permissions::from_mode(0o755)).await?;
        tokio::fs::set_permissions(&copy, std::fs::Permissions::from_mode(0o444)).await
    };
    stage.await.map_err(|e| {
        Failure::new(
            "prepare",
            format!("could not stage the Redis snapshot: {e}"),
        )
    })?;
    let mount = format!("{}:/drill:ro", input.to_string_lossy());
    let run = run_child(
        docker,
        &[
            "run",
            "--rm",
            "--name",
            name.as_str(),
            "--network",
            "none",
            "--pull=never",
            "-v",
            &mount,
            "-d",
            "redis:7-alpine",
            "redis-server",
            "--dir",
            "/drill",
            "--save",
            "",
            "--appendonly",
            "no",
            "--protected-mode",
            "no",
        ],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    start_or_image_failure(run, "redis:7-alpine")?;

    wait_ready(docker, &name, &["redis-cli", "ping"], ctx, cancel).await?;

    let check = run_child(
        docker,
        &["exec", name.as_str(), "redis-cli", "dbsize"],
        None,
        &[],
        Duration::from_secs(120),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    if !check.success() {
        return Err(outcome_failure("verify", "the Redis replay check", check));
    }
    let keys = check
        .tail()
        .iter()
        .find_map(|line| line.trim().parse::<u64>().ok())
        .unwrap_or(0);
    ctx.progress
        .line(format!("the replay holds {keys} key(s)"))
        .await;
    Ok((1, keys))
}

fn new_container_name() -> String {
    format!("athelnos-drill-{}", uuid::Uuid::new_v4().simple())
}

/// Owns what one drill creates outside the snapshot it replays: its own
/// temporary directory and, for a database replay, the one container named
/// for this drill. Dropping it cleans up exactly those, so a job that is
/// cancelled or times out cannot leave either behind. It never names another
/// drill's container and never asks Docker to remove anything globally.
struct DrillScope {
    docker: String,
    temp: Option<tempfile::TempDir>,
    container: Option<DrillContainer>,
}

struct DrillContainer {
    name: String,
    removed: bool,
}

impl DrillScope {
    fn new(temp: tempfile::TempDir, docker: &str) -> Self {
        Self {
            docker: docker.to_string(),
            temp: Some(temp),
            container: None,
        }
    }

    fn path(&self) -> &Path {
        self.temp
            .as_ref()
            .expect("a live drill scope keeps its temporary directory")
            .path()
    }

    /// The name of this drill's own container, made once and reused for
    /// every step so teardown can name exactly that container.
    fn container_name(&mut self) -> &str {
        if self.container.is_none() {
            self.container = Some(DrillContainer {
                name: new_container_name(),
                removed: false,
            });
        }
        &self
            .container
            .as_ref()
            .expect("the container was just named")
            .name
    }

    async fn remove_container(&mut self, progress: &daemon_jobs::Progress) {
        let Some(container) = self.container.as_mut() else {
            return;
        };
        if container.removed {
            return;
        }
        remove_container(&self.docker, &container.name, progress).await;
        container.removed = true;
    }
}

impl Drop for DrillScope {
    fn drop(&mut self) {
        let temp = self.temp.take();
        let container = self.container.take().filter(|c| !c.removed);
        let docker = std::mem::take(&mut self.docker);
        match (temp, container) {
            (Some(temp), Some(container)) => {
                if let Ok(handle) = tokio::runtime::Handle::try_current() {
                    handle.spawn(async move {
                        remove_container_quiet(&docker, &container.name).await;
                        // Removed only after the container that mounts it, so
                        // the directory is not still in use.
                        drop(temp);
                    });
                } else {
                    remove_container_blocking(&docker, &container.name);
                    drop(temp);
                }
            }
            (Some(temp), None) => drop(temp),
            (None, Some(container)) => {
                if let Ok(handle) = tokio::runtime::Handle::try_current() {
                    handle.spawn(async move {
                        remove_container_quiet(&docker, &container.name).await;
                    });
                } else {
                    remove_container_blocking(&docker, &container.name);
                }
            }
            (None, None) => {}
        }
    }
}

async fn docker_ready(
    docker: &str,
    ctx: &JobContext,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(), Failure> {
    let outcome = run_child(
        docker,
        &["version", "--format", "{{.Server.Version}}"],
        None,
        &[],
        Duration::from_secs(20),
        cancel,
        &ctx.progress,
        None,
    )
    .await;
    match outcome {
        ChildOutcome::Exited { code: 0, .. } => Ok(()),
        other => Err(docker_required(other)),
    }
}

async fn wait_ready(
    docker: &str,
    name: &str,
    check: &[&str],
    ctx: &JobContext,
    cancel: &mut tokio::sync::watch::Receiver<bool>,
) -> Result<(), Failure> {
    let deadline = Instant::now() + Duration::from_secs(90);
    loop {
        let mut args = vec!["exec", name];
        args.extend_from_slice(check);
        let outcome = run_child(
            docker,
            &args,
            None,
            &[],
            Duration::from_secs(15),
            cancel,
            &ctx.progress,
            None,
        )
        .await;
        if outcome.success() {
            return Ok(());
        }
        if matches!(outcome, ChildOutcome::Cancelled { .. }) {
            return Err(cancelled());
        }
        if Instant::now() >= deadline {
            return Err(Failure::new(
                "replay",
                "the temporary database container did not become ready in time",
            )
            .with_output(outcome.tail().to_vec()));
        }
        tokio::time::sleep(Duration::from_millis(500)).await;
    }
}

async fn remove_container(docker: &str, name: &str, progress: &daemon_jobs::Progress) {
    // A cancellation that already fired must not stop this: the container is
    // still there to remove.
    let (_tx, mut cancel) = tokio::sync::watch::channel(false);
    let _ = run_child(
        docker,
        &["rm", "-fv", name],
        None,
        &[],
        Duration::from_secs(60),
        &mut cancel,
        progress,
        None,
    )
    .await;
}

/// Removes only the container named for this drill, without the job's log.
/// Used when the job future is being dropped (its deadline passed) and there
/// is no later point to report from.
async fn remove_container_quiet(docker: &str, name: &str) {
    use std::process::Stdio;
    let _ = tokio::process::Command::new(docker)
        .args(["rm", "-fv", name])
        .env_clear()
        .env(
            "PATH",
            "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
        )
        .env("LC_ALL", "C.UTF-8")
        .env("HOME", "/var/lib/athelnos")
        .stdin(Stdio::null())
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .kill_on_drop(true)
        .status()
        .await;
}

/// The same removal when there is no runtime to spawn it on. It waits for
/// the one helper it starts, so no zombie is left behind.
fn remove_container_blocking(docker: &str, name: &str) {
    use std::process::Stdio;
    let _ = std::process::Command::new(docker)
        .args(["rm", "-fv", name])
        .env_clear()
        .env(
            "PATH",
            "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
        )
        .env("LC_ALL", "C.UTF-8")
        .env("HOME", "/var/lib/athelnos")
        .stdin(Stdio::null())
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status();
}

fn start_or_image_failure(outcome: ChildOutcome, image: &str) -> Result<(), Failure> {
    match outcome {
        ChildOutcome::Exited { code: 0, .. } => Ok(()),
        ChildOutcome::Cancelled { .. } => Err(cancelled()),
        other => {
            let tail = other.tail();
            let missing = tail.iter().any(|line| {
                let line = line.to_ascii_lowercase();
                line.contains("no such image")
                    || line.contains("unable to find image")
                    || line.contains("pull access denied")
                    || line.contains("not found")
            });
            if missing {
                Err(Failure::new(
                    "replay",
                    format!("the Docker image {image} isn't on the machine, so the drill can't replay this backup"),
                )
                .with_output(tail.to_vec())
                .with_next_step(format!(
                    "Pull {image} on the machine, then run the drill again."
                )))
            } else {
                Err(outcome_failure(
                    "replay",
                    "the temporary database container",
                    other,
                ))
            }
        }
    }
}

fn docker_required(outcome: ChildOutcome) -> Failure {
    let mut failure = Failure::new(
        "docker",
        "A database restore drill needs Docker, and nothing was changed on the machine.",
    )
    .with_next_step("Install Docker and start it, then run the drill again.");
    match outcome {
        ChildOutcome::Unstartable(e) => {
            failure = Failure::new(
                "docker",
                format!(
                    "A database restore drill needs Docker, and nothing was changed on the machine ({e})."
                ),
            )
            .with_next_step("Install Docker and start it, then run the drill again.");
        }
        other if !other.tail().is_empty() => {
            failure = failure.with_output(other.tail().to_vec());
        }
        _ => {}
    }
    failure
}

fn cancelled() -> Failure {
    Failure::new(
        "cancelled",
        "the backup drill was cancelled and its temporary target removed",
    )
}

fn outcome_failure(phase: &str, what: &str, outcome: ChildOutcome) -> Failure {
    match outcome {
        ChildOutcome::Cancelled { .. } => cancelled(),
        ChildOutcome::Unstartable(e) => Failure::new(phase, format!("could not run {what}: {e}")),
        ChildOutcome::TimedOut { tail } => {
            Failure::new(phase, format!("{what} took too long")).with_output(tail)
        }
        ChildOutcome::Exited { code, tail } => {
            Failure::new(phase, format!("{what} failed (exit {code})")).with_output(tail)
        }
    }
}

pub async fn backup_to(
    app: &App,
    ctx: &JobContext,
    service: &ManagedService,
    reason: &str,
    prefix: &str,
    destination: &BackupDestination,
    keep: Option<usize>,
) -> Result<Value, Failure> {
    // Before anything is copied: where it would go has to be a plain path.
    check_object_path(&object_base(prefix, &service.name, "snapshot"))?;
    if let BackupDestination::Sftp {
        host,
        user,
        host_key,
        ..
    } = destination
    {
        check_sftp_target(host, user, host_key.as_deref())?;
    }
    let strategy = strategy_for(service).await?;
    ctx.progress
        .line(format!(
            "backing up {} with {}",
            service.name,
            strategy.label()
        ))
        .await;

    let estimate = app
        .snapshotter
        .list(&service.name)
        .last()
        .map(|m| m.total_bytes)
        .unwrap_or(256 * 1024 * 1024);
    let mut cancel = ctx.cancel.clone();
    // Until the upload works, this snapshot doesn't count toward the backups
    // kept. The service's lock is held only while it's taken: no other job
    // prunes or restores it while it's being sent, and a deploy doesn't wait.
    let (mut manifest, uploading) = app
        .snapshotter
        .keeping(keep)
        .take_for_upload(
            service,
            &strategy,
            reason,
            estimate,
            &mut cancel,
            &ctx.progress,
        )
        .await?;
    let dir = app
        .snapshotter
        .service_dir(&service.name)
        .join(&manifest.id);
    let base = object_base(prefix, &service.name, &manifest.id);

    let location = match destination {
        BackupDestination::S3 { bucket, .. } => format!("s3://{bucket}/{base}"),
        BackupDestination::Sftp { host, .. } => format!("sftp://{host}/{base}"),
    };
    manifest.uploaded_to = Some(location.clone());
    let sent = send(ctx, &dir, &manifest, &base, destination).await;
    let finished = uploading
        .finish(sent.is_ok(), &mut cancel, &ctx.progress)
        .await;
    sent?;
    finished?;

    Ok(summary(&manifest, &location))
}

/// Uploads a snapshot's files, then its manifest.
async fn send(
    ctx: &JobContext,
    dir: &Path,
    manifest: &Manifest,
    base: &str,
    destination: &BackupDestination,
) -> Result<(), Failure> {
    // Outside the service's lock: a restore listing its snapshots now must
    // still find this one.
    daemon_backup::write_manifest(dir, manifest)
        .map_err(|e| Failure::new("record", e.to_string()))?;

    ctx.progress.phase("upload", Some(96)).await;
    let mut names: Vec<String> = manifest.files.iter().map(|f| f.name.clone()).collect();
    names.push("manifest.json".into());

    match destination {
        BackupDestination::S3 {
            endpoint,
            region,
            bucket,
            access_key,
            secret_key,
            path_style,
        } => {
            let target = S3Target {
                endpoint: endpoint.clone(),
                region: region.clone(),
                bucket: bucket.clone(),
                access_key: access_key.clone(),
                secret_key: secret_key.clone(),
                path_style: *path_style,
            };
            let host = target.host();
            for name in &names {
                ctx.progress.line(format!("uploading {name}")).await;
                remote::upload(&target, &format!("{base}/{name}"), &dir.join(name), |h| {
                    h == host
                })
                .await?;
            }
        }
        BackupDestination::Sftp {
            host,
            port,
            user,
            private_key,
            host_key,
        } => {
            sftp_upload(
                ctx,
                dir,
                &names,
                base,
                host,
                *port,
                user,
                private_key,
                host_key.as_deref(),
            )
            .await?;
        }
    }
    Ok(())
}

fn summary(manifest: &Manifest, location: &str) -> Value {
    json!({
        "snapshot": manifest.id,
        "strategy": manifest.strategy,
        "bytes": manifest.total_bytes,
        "files": manifest.files.len(),
        "location": location,
    })
}

fn object_base(prefix: &str, service: &str, snapshot: &str) -> String {
    let service: String = service
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || "-_.".contains(c) {
                c
            } else {
                '-'
            }
        })
        .collect();

    [prefix.trim_matches('/'), &service, snapshot]
        .into_iter()
        .filter(|s| !s.is_empty())
        .collect::<Vec<_>>()
        .join("/")
}

/// A backup's place in its destination has to be a plain path: parts with
/// no control character (a line break would be a line of its own in an
/// sftp batch file), none of them `.` or `..`. The panel makes the prefix
/// from names people type, so it is checked here whatever the panel did.
fn check_object_path(base: &str) -> Result<(), Failure> {
    let plain = !base.is_empty()
        && base.len() <= 1024
        && base.split('/').all(|part| part != "." && part != "..")
        && !base.chars().any(char::is_control);
    if plain {
        Ok(())
    } else {
        Err(Failure::new(
            "upload",
            "the backup's folder name has a line break or another character that can't be in a path",
        )
        .with_next_step("Rename the machine (letters, digits, spaces, dashes) and run the backup again."))
    }
}

/// Who and where sftp is told to connect: they become one argument of the
/// sftp command and a line of its known_hosts file, so neither can start
/// with a dash or hold anything but the characters names are made of.
fn check_sftp_target(host: &str, user: &str, host_key: Option<&str>) -> Result<(), Failure> {
    let named = |s: &str, extra: &str| {
        (1..=255).contains(&s.len())
            && s.starts_with(|c: char| c.is_ascii_alphanumeric() || c == '_')
            && s.chars()
                .all(|c| c.is_ascii_alphanumeric() || extra.contains(c))
    };
    let key_ok = host_key.is_none_or(|key| {
        let key = key.trim();
        !key.is_empty() && key.len() <= 8192 && !key.chars().any(char::is_control)
    });
    // A host is a name or an address (IPv6 has colons); a user is an
    // account name.
    if named(host, ".-_:") && named(user, ".-_") && user.len() <= 64 && key_ok {
        Ok(())
    } else {
        Err(Failure::new(
            "upload",
            "the backup destination's host, user or host key isn't one SFTP can be given",
        )
        .with_next_step("Check the destination's settings and run the backup again."))
    }
}

/// A path as one word of an sftp batch line: in double quotes, with the
/// quote and the backslash escaped. Nothing else means anything to sftp
/// inside quotes for a path on the far side, which it never matches names
/// against. Control characters are refused before this is reached.
fn sftp_quote(path: &str) -> String {
    let mut quoted = String::with_capacity(path.len() + 2);
    quoted.push('"');
    for c in path.chars() {
        if matches!(c, '"' | '\\') {
            quoted.push('\\');
        }
        quoted.push(c);
    }
    quoted.push('"');
    quoted
}

/// The batch file sftp is run with: a folder made for each part of `base`
/// (carrying on when it's there already), then each file put in it. Every
/// path is quoted, and the remote ones start `./` so none reads as an
/// option. Nothing but these two commands is ever in the file.
fn sftp_batch(dir: &Path, names: &[String], base: &str) -> Result<String, Failure> {
    check_object_path(base)?;
    let mut script = String::new();
    let mut path = String::from(".");
    for part in base.split('/').filter(|part| !part.is_empty()) {
        path = format!("{path}/{part}");
        script.push_str(&format!("-mkdir {}\n", sftp_quote(&path)));
    }
    for name in names {
        check_object_path(name)?;
        let local = dir.join(name);
        let local = local.to_string_lossy();
        // sftp matches the local path against names (`*`, `?`, `[`), so
        // the daemon's own folder can't have those in it.
        if local
            .chars()
            .any(|c| c.is_control() || "\"\\*?[".contains(c))
            || !local.starts_with('/')
        {
            return Err(Failure::new(
                "upload",
                "the backup's own folder has a character that can't be in a path",
            ));
        }
        script.push_str(&format!(
            "put {} {}\n",
            sftp_quote(&local),
            sftp_quote(&format!("./{base}/{name}"))
        ));
    }
    Ok(script)
}

/// How to copy a service's data, or why there's nothing to copy. Containers
/// go by what they run and mount, read now: a database's own dump tool, or
/// their mounts; everything else by what's known about it.
pub async fn strategy_for(service: &ManagedService) -> Result<Strategy, Failure> {
    let Some(container) = container_of(service) else {
        return Strategy::for_service(service).ok_or_else(|| {
            Failure::new(
                "backup",
                format!("AthelnOS does not know how to snapshot {}", service.name),
            )
            .with_next_step("Set a data directory for the service, or back it up by files.")
        });
    };

    container_strategy(container).await?.ok_or_else(|| {
        Failure::new(
            "backup",
            format!("{} keeps no data outside its container", service.name),
        )
        .with_next_step("There is nothing to back up; redeploying it gets it back.")
    })
}

/// Like `strategy_for`, but None when there's simply nothing to copy, so a
/// deploy can snapshot what has data and pass over what doesn't.
pub async fn data_strategy(service: &ManagedService) -> Result<Option<Strategy>, Failure> {
    match container_of(service) {
        None => Ok(Strategy::for_service(service)),
        Some(container) => container_strategy(container).await,
    }
}

async fn container_strategy(container: &str) -> Result<Option<Strategy>, Failure> {
    let output = Command::new("docker")
        .args(["inspect", container])
        .kill_on_drop(true)
        .output()
        .await
        .map_err(|e| Failure::new("backup", format!("could not run docker: {e}")))?;
    if !output.status.success() {
        return Err(Failure::new(
            "backup",
            format!(
                "docker could not inspect {container}: {}",
                String::from_utf8_lossy(&output.stderr).trim()
            ),
        ));
    }

    let (running, image, env, mounts) = parse_inspect(&output.stdout)?;
    Ok(Strategy::for_container(
        container,
        &image,
        &env,
        existing(mounts),
        running,
    ))
}

fn parse_inspect(output: &[u8]) -> Result<(bool, String, Vec<String>, Vec<PathBuf>), Failure> {
    let parsed: Value = serde_json::from_slice(output)
        .map_err(|e| Failure::new("backup", format!("docker inspect did not return JSON: {e}")))?;
    let Some(container) = parsed.as_array().and_then(|items| items.first()) else {
        return Err(Failure::new(
            "backup",
            "docker inspect returned no container",
        ));
    };
    let running = container
        .pointer("/State/Running")
        .and_then(Value::as_bool)
        .unwrap_or(false);
    let config = container.get("Config");
    let image = config
        .and_then(|c| c.get("Image"))
        .and_then(Value::as_str)
        .unwrap_or("")
        .to_string();
    let env = config
        .and_then(|c| c.get("Env"))
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
        .filter_map(Value::as_str)
        .map(str::to_string)
        .collect();
    let mounts = container
        .get("Mounts")
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
        .filter_map(|mount| mount.get("Source").and_then(Value::as_str))
        .collect::<Vec<_>>();

    Ok((
        running,
        image,
        env,
        daemon_backup::strategy::backup_paths(mounts.into_iter()),
    ))
}

/// Mount sources still on disk. A stack deployed before its files were kept
/// can still point at a deploy folder that's gone, with nothing there to copy.
fn existing(paths: Vec<PathBuf>) -> Vec<PathBuf> {
    paths.into_iter().filter(|p| p.exists()).collect()
}

#[allow(clippy::too_many_arguments)]
async fn sftp_upload(
    ctx: &JobContext,
    dir: &Path,
    names: &[String],
    base: &str,
    host: &str,
    port: u16,
    user: &str,
    private_key: &str,
    host_key: Option<&str>,
) -> Result<(), Failure> {
    check_sftp_target(host, user, host_key)?;
    let script = sftp_batch(dir, names, base)?;
    let scratch = dir.join(".sftp");
    std::fs::create_dir_all(&scratch).map_err(|e| Failure::new("upload", e.to_string()))?;
    let result = async {
        let key = scratch.join("key");
        let known = scratch.join("known_hosts");
        let batch = scratch.join("batch");
        write_private(&key, &format!("{}\n", private_key.trim()))?;

        let host_pattern = if port == 22 {
            host.to_string()
        } else {
            format!("[{host}]:{port}")
        };
        write_private(
            &known,
            &host_key
                .map(|k| format!("{host_pattern} {}\n", k.trim()))
                .unwrap_or_default(),
        )?;

        write_private(&batch, &script)?;

        let port = port.to_string();
        let target = format!("{user}@{host}");
        let options = [
            format!("UserKnownHostsFile={}", known.to_string_lossy()),
            format!(
                "StrictHostKeyChecking={}",
                if host_key.is_some() { "yes" } else { "accept-new" }
            ),
        ];
        let key_path = key.to_string_lossy().into_owned();
        let batch_path = batch.to_string_lossy().into_owned();
        let args = [
            "-b",
            &batch_path,
            "-i",
            &key_path,
            "-P",
            &port,
            "-o",
            "BatchMode=yes",
            "-o",
            "IdentitiesOnly=yes",
            "-o",
            "ConnectTimeout=20",
            "-o",
            &options[0],
            "-o",
            &options[1],
            "--",
            &target,
        ];

        ctx.progress.line(format!("sending to {host} over SFTP")).await;
        let mut cancel = ctx.cancel.clone();
        let outcome = run_child(
            "sftp",
            &args,
            None,
            &[],
            Duration::from_secs(6 * 3600),
            &mut cancel,
            &ctx.progress,
            None,
        )
        .await;

        if outcome.success() {
            Ok(())
        } else {
            Err(Failure::new("upload", format!("could not send the backup to {host}"))
                .with_output(outcome.tail().to_vec())
                .with_next_step(
                    "Check that the receiving machine is online and that SSH (port 22) is open to this one.",
                ))
        }
    }
    .await;

    let _ = std::fs::remove_dir_all(&scratch);
    result
}

fn write_private(path: &Path, contents: &str) -> Result<(), Failure> {
    use std::io::Write;
    use std::os::unix::fs::OpenOptionsExt;

    std::fs::OpenOptions::new()
        .write(true)
        .create(true)
        .truncate(true)
        .mode(0o600)
        .open(path)
        .and_then(|mut f| f.write_all(contents.as_bytes()))
        .map_err(|e| Failure::new("upload", format!("{}: {e}", path.display())))
}

pub async fn receiver(keys: ReceiverKeys) -> Result<Value, Failure> {
    let wanted = match &keys {
        ReceiverKeys::Add(key) => vec![key.clone()],
        ReceiverKeys::Exactly(keys) => keys.clone(),
    };
    if wanted.iter().any(|k| !super::machine::valid_public_key(k)) {
        return Err(Failure::new(
            "receiver",
            "that is not a public key AthelnOS recognises",
        ));
    }
    if !supports_chroot_sftp() {
        return Err(
            Failure::new("receiver", "OpenSSH's SFTP server is not installed")
                .with_next_step("Install openssh-server on this machine, then try again."),
        );
    }

    if !user_exists(RECEIVER_USER).await {
        run(
            "useradd",
            &[
                "--system",
                "--home-dir",
                RECEIVER_HOME,
                "--shell",
                no_login(),
                RECEIVER_USER,
            ],
        )
        .await?;
    }
    harden(Some(keys)).await?;

    let host_key = ["ed25519", "ecdsa", "rsa"].iter().find_map(|kind| {
        std::fs::read_to_string(format!("/etc/ssh/ssh_host_{kind}_key.pub"))
            .ok()
            .map(|k| k.split_whitespace().take(2).collect::<Vec<_>>().join(" "))
    });

    Ok(json!({
        "user": RECEIVER_USER,
        "home": RECEIVER_HOME,
        "host_key": host_key,
    }))
}

/// Brings a receiver set up by an older daemon onto the jailed layout, keeping
/// the keys it has. Runs on start; nothing happens on machines that aren't one.
pub async fn harden_on_start(app: std::sync::Arc<App>) {
    if !user_exists(RECEIVER_USER).await {
        return;
    }
    let grant = match app.broker.authorize(Request {
        actor: Actor::daemon(),
        operation: Operation::Machine(MachineOp::ManageSshKeys {
            user: RECEIVER_USER.into(),
        }),
        confirmed: false,
    }) {
        Ok(grant) => grant,
        Err(denied) => {
            warn!(reason = %denied, "not locking the backup receiver into its folder");
            return;
        }
    };
    let result = harden(None).await;
    grant.finish(
        &result.as_ref().map(|_| ()),
        Some("backup receiver locked into its folder on start"),
    );
    match result {
        Ok(()) => info!("backup receiver is locked into its folder"),
        Err(e) => warn!(error = %e.message, "couldn't lock the backup receiver into its folder"),
    }
}

/// Locks the receiver account into its jail: SFTP only, inside
/// RECEIVER_HOME, starting in RECEIVER_DATA, with the keys file owned by
/// root. `keys` changes who's allowed in; None keeps the keys already there.
async fn harden(keys: Option<ReceiverKeys>) -> Result<(), Failure> {
    run(
        "usermod",
        &["--shell", no_login(), "-p", "*", RECEIVER_USER],
    )
    .await?;
    let (uid, gid, _, _) = daemon_streams::pty::lookup(RECEIVER_USER)
        .ok_or_else(|| Failure::new("receiver", format!("user {RECEIVER_USER} is missing")))?;

    let home = Path::new(RECEIVER_HOME);
    let data = home.join(RECEIVER_DATA);
    let ssh_dir = home.join(".ssh");
    let file = ssh_dir.join("authorized_keys");
    let fail = |e: std::io::Error| Failure::new("receiver", e.to_string());

    std::fs::create_dir_all(&data).map_err(fail)?;
    std::fs::create_dir_all(&ssh_dir).map_err(fail)?;
    // Backups an older daemon wrote straight into the home move into the
    // data folder, where senders' paths now resolve.
    let names: Vec<String> = std::fs::read_dir(home)
        .map_err(fail)?
        .filter_map(|e| e.ok())
        .map(|e| e.file_name().to_string_lossy().into_owned())
        .collect();
    for name in entries_to_move(&names) {
        let target = data.join(&name);
        if !target.exists() {
            std::fs::rename(home.join(&name), target).map_err(fail)?;
        }
    }

    let existing = std::fs::read_to_string(&file).unwrap_or_default();
    let contents = authorized_keys(&existing, keys.as_ref());
    if contents != existing {
        std::fs::write(&file, contents).map_err(fail)?;
    }

    // The jail and everything above the data folder belong to root, as sshd
    // requires for ChrootDirectory; only the data folder is the account's.
    for (path, owner, mode) in [
        (home, (0, 0), 0o755),
        (ssh_dir.as_path(), (0, 0), 0o755),
        (file.as_path(), (0, 0), 0o644),
        (data.as_path(), (uid, gid), 0o700),
    ] {
        std::os::unix::fs::chown(path, Some(owner.0), Some(owner.1)).map_err(fail)?;
        std::fs::set_permissions(path, std::os::unix::fs::PermissionsExt::from_mode(mode))
            .map_err(fail)?;
    }

    install_sshd_jail().await
}

/// Writes the Match block that jails the account, as a drop-in when sshd
/// reads them and at the end of sshd_config when it doesn't, checks it with
/// `sshd -t` (putting things back if it fails) and reloads sshd.
async fn install_sshd_jail() -> Result<(), Failure> {
    let main = std::fs::read_to_string(SSHD_CONFIG).unwrap_or_default();
    let fail = |e: std::io::Error| Failure::new("receiver", e.to_string());

    let (path, before, after) = if reads_drop_ins(&main) {
        let before = std::fs::read_to_string(SSHD_DROP_IN).ok();
        let after = sshd_match_block();
        (SSHD_DROP_IN, before, after)
    } else {
        (SSHD_CONFIG, Some(main.clone()), with_managed_block(&main))
    };
    if before.as_deref() == Some(after.as_str()) {
        return Ok(());
    }

    if let Some(parent) = Path::new(path).parent() {
        std::fs::create_dir_all(parent).map_err(fail)?;
    }
    std::fs::write(path, &after).map_err(fail)?;
    let _ = std::fs::set_permissions(path, std::os::unix::fs::PermissionsExt::from_mode(0o644));

    if let Err(e) = run(sshd_binary(), &["-t"]).await {
        match before {
            Some(old) => {
                let _ = std::fs::write(path, old);
            }
            None => {
                let _ = std::fs::remove_file(path);
            }
        }
        return Err(Failure::new(
            "receiver",
            "sshd didn't accept the settings that lock backups into their folder, so nothing was changed",
        )
        .with_output(vec![e.message.to_string()]));
    }

    for unit in ["ssh", "sshd"] {
        let active = Command::new("systemctl")
            .args(["is-active", "--quiet", unit])
            .status()
            .await
            .map(|s| s.success())
            .unwrap_or(false);
        if active {
            run("systemctl", &["reload", unit]).await?;
            break;
        }
    }
    Ok(())
}

fn sshd_match_block() -> String {
    format!(
        "# Backups other machines send here over SFTP: locked into {RECEIVER_HOME},\n\
         # SFTP only. Written by athelnosd; changes are overwritten.\n\
         Match User {RECEIVER_USER}\n\
         \x20   ChrootDirectory {RECEIVER_HOME}\n\
         \x20   ForceCommand internal-sftp -d /{RECEIVER_DATA}\n\
         \x20   AllowTcpForwarding no\n\
         \x20   AllowAgentForwarding no\n\
         \x20   X11Forwarding no\n\
         \x20   PermitTunnel no\n\
         \x20   PermitTTY no\n"
    )
}

/// sshd_config with the jail's Match block at its end, where a Match block
/// can't swallow the settings after it, replacing one written before.
fn with_managed_block(main: &str) -> String {
    let mut kept = String::new();
    let mut inside = false;
    for line in main.lines() {
        if line.trim() == SSHD_BEGIN {
            inside = true;
        } else if line.trim() == SSHD_END {
            inside = false;
        } else if !inside {
            kept.push_str(line);
            kept.push('\n');
        }
    }
    format!(
        "{}\n{SSHD_BEGIN}\n{}{SSHD_END}\n",
        kept.trim_end(),
        sshd_match_block()
    )
}

/// Whether sshd_config includes /etc/ssh/sshd_config.d/*.conf.
fn reads_drop_ins(main: &str) -> bool {
    main.lines().any(|line| {
        let mut words = line.split_whitespace();
        words
            .next()
            .is_some_and(|w| w.eq_ignore_ascii_case("include"))
            && words.any(|w| w.contains("sshd_config.d"))
    })
}

/// The authorized_keys file for the receiver: each key allowed only SFTP,
/// in the data folder.
fn authorized_keys(existing: &str, change: Option<&ReceiverKeys>) -> String {
    let mut keys: Vec<String> = match change {
        Some(ReceiverKeys::Exactly(keys)) => keys.iter().map(|k| bare_key(k)).collect(),
        _ => existing.lines().filter_map(key_in_line).collect(),
    };
    if let Some(ReceiverKeys::Add(key)) = change {
        keys.push(bare_key(key));
    }
    let mut seen = std::collections::HashSet::new();
    keys.retain(|k| !k.is_empty() && seen.insert(k.clone()));

    keys.iter()
        .map(|key| {
            format!(
                "restrict,command=\"internal-sftp -d /{RECEIVER_DATA}\" {key} {RECEIVER_USER}\n"
            )
        })
        .collect()
}

/// "algorithm base64" from a public key, dropping its comment.
fn bare_key(key: &str) -> String {
    key.split_whitespace().take(2).collect::<Vec<_>>().join(" ")
}

/// The key in an authorized_keys line, after any options before it.
fn key_in_line(line: &str) -> Option<String> {
    let line = line.trim();
    if line.is_empty() || line.starts_with('#') {
        return None;
    }
    let words: Vec<&str> = line.split_whitespace().collect();
    words.iter().enumerate().find_map(|(i, w)| {
        let candidate = format!("{w} {}", words.get(i + 1).unwrap_or(&""));
        super::machine::valid_public_key(&candidate).then(|| bare_key(&candidate))
    })
}

/// Entries an older daemon left in the home that belong in the data folder:
/// everything but the keys, the data folder and the account's dotfiles.
fn entries_to_move(names: &[String]) -> Vec<String> {
    let mut moving: Vec<String> = names
        .iter()
        .filter(|n| n.as_str() != RECEIVER_DATA && !n.starts_with('.'))
        .cloned()
        .collect();
    moving.sort();
    moving
}

fn no_login() -> &'static str {
    NO_LOGIN
        .iter()
        .find(|p| Path::new(p).is_file())
        .copied()
        .unwrap_or("/usr/sbin/nologin")
}

fn sshd_binary() -> &'static str {
    ["/usr/sbin/sshd", "/sbin/sshd", "/usr/bin/sshd"]
        .iter()
        .find(|p| Path::new(p).is_file())
        .copied()
        .unwrap_or("sshd")
}

/// internal-sftp is built into sshd, so a jail needs no SFTP binary inside
/// it; sshd itself has to be there.
fn supports_chroot_sftp() -> bool {
    Path::new(sshd_binary()).is_file()
}

async fn user_exists(user: &str) -> bool {
    Command::new("id")
        .args(["-u", user])
        .kill_on_drop(true)
        .output()
        .await
        .map(|o| o.status.success())
        .unwrap_or(false)
}

async fn run(program: &str, args: &[&str]) -> Result<(), Failure> {
    let output = Command::new(program)
        .args(args)
        .kill_on_drop(true)
        .output()
        .await
        .map_err(|e| Failure::new("receiver", format!("could not run {program}: {e}")))?;
    if output.status.success() {
        Ok(())
    } else {
        Err(Failure::new(
            "receiver",
            format!(
                "{program} failed: {}",
                String::from_utf8_lossy(&output.stderr).trim()
            ),
        ))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    mod live_docker_tests {
        include!("backup_ops/live_docker_tests.rs");
    }

    const KEY_A: &str =
        "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    const KEY_B: &str =
        "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIObbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb";

    #[test]
    fn every_key_is_sftp_only_in_the_data_folder() {
        let written = authorized_keys(
            "",
            Some(&ReceiverKeys::Add(format!("{KEY_A} athelnos-backups"))),
        );
        assert_eq!(
            written,
            format!("restrict,command=\"internal-sftp -d /backups\" {KEY_A} athelnos-backups\n")
        );
    }

    #[test]
    fn an_exact_list_drops_every_other_key_and_an_empty_one_drops_them_all() {
        let old =
            format!("restrict,command=\"/usr/lib/openssh/sftp-server\" {KEY_A} athelnos-backups\n");
        let written = authorized_keys(&old, Some(&ReceiverKeys::Exactly(vec![KEY_B.into()])));
        assert!(written.contains(KEY_B) && !written.contains(KEY_A));
        assert_eq!(
            authorized_keys(&old, Some(&ReceiverKeys::Exactly(vec![]))),
            ""
        );
    }

    #[test]
    fn adding_keeps_the_keys_there_and_moves_them_into_the_jail() {
        let old = format!(
            "restrict,command=\"/usr/lib/openssh/sftp-server\" {KEY_A} athelnos-backups\n# a note\n"
        );
        let written = authorized_keys(&old, Some(&ReceiverKeys::Add(KEY_B.into())));
        assert_eq!(written.lines().count(), 2);
        assert!(written
            .lines()
            .all(|l| l.starts_with("restrict,command=\"internal-sftp -d /backups\" ")));
        assert_eq!(
            authorized_keys(&written, Some(&ReceiverKeys::Add(KEY_B.into()))),
            written
        );
        assert!(!authorized_keys(&old, None).contains("sftp-server"));
    }

    #[test]
    fn the_jail_confines_the_account_to_sftp_in_its_home() {
        let block = sshd_match_block();
        assert!(block.contains("Match User athelnos-backups\n"));
        assert!(block.contains("    ChrootDirectory /var/lib/athelnos-backups\n"));
        assert!(block.contains("    ForceCommand internal-sftp -d /backups\n"));
        assert!(block.contains("    PermitTTY no\n"));
    }

    #[test]
    fn without_drop_ins_the_block_goes_at_the_end_once() {
        let main = "Port 22\nSubsystem sftp /usr/libexec/openssh/sftp-server\n";
        assert!(!reads_drop_ins(main));
        assert!(reads_drop_ins(
            "Include /etc/ssh/sshd_config.d/*.conf\nPort 22\n"
        ));
        let once = with_managed_block(main);
        assert!(once.starts_with(main));
        assert!(once.trim_end().ends_with(SSHD_END));
        assert_eq!(with_managed_block(&once), once);
    }

    /// On a throwaway Linux machine, as root, with openssh-server installed:
    /// ATHELNOS_RECEIVER_E2E_KEY="$(cat key.pub)" cargo test -p athelnosd -- --ignored receiver_on_a_real_machine
    /// Changes users, /var/lib/athelnos-backups and sshd's config, so never
    /// run it anywhere else.
    #[tokio::test]
    #[ignore]
    async fn receiver_on_a_real_machine() {
        // CI runs ignored tests as root too; this one only runs when asked.
        let Ok(key) = std::env::var("ATHELNOS_RECEIVER_E2E_KEY") else {
            return;
        };
        // A receiver as an older daemon left it: the backups in the home,
        // owned by the account, and a key forced to the external sftp-server.
        run(
            "useradd",
            &[
                "--system",
                "--create-home",
                "--home-dir",
                RECEIVER_HOME,
                "--shell",
                "/bin/sh",
                RECEIVER_USER,
            ],
        )
        .await
        .unwrap();
        let home = Path::new(RECEIVER_HOME);
        std::fs::create_dir_all(home.join("acme/web-1")).unwrap();
        std::fs::write(home.join("acme/web-1/old.sql"), "old").unwrap();
        std::fs::create_dir_all(home.join(".ssh")).unwrap();
        std::fs::write(
            home.join(".ssh/authorized_keys"),
            format!("restrict,command=\"/usr/lib/openssh/sftp-server\" {KEY_A} athelnos-backups\n"),
        )
        .unwrap();

        harden(None).await.unwrap();
        assert!(home.join("backups/acme/web-1/old.sql").is_file());
        assert!(!home.join("acme").exists());
        receiver(ReceiverKeys::Exactly(vec![key.clone()]))
            .await
            .unwrap();

        let keys = std::fs::read_to_string(home.join(".ssh/authorized_keys")).unwrap();
        assert!(keys.contains(&bare_key(&key)) && !keys.contains(KEY_A));
        use std::os::unix::fs::MetadataExt;
        assert_eq!(std::fs::metadata(home).unwrap().uid(), 0);
        assert_eq!(
            std::fs::metadata(home.join(".ssh/authorized_keys"))
                .unwrap()
                .uid(),
            0
        );
        // Again changes nothing.
        receiver(ReceiverKeys::Exactly(vec![key])).await.unwrap();
    }

    #[test]
    fn older_backups_move_into_the_data_folder_but_keys_and_dotfiles_stay() {
        let names = [".ssh", ".bashrc", "backups", "acme", "web-1"].map(String::from);
        assert_eq!(
            entries_to_move(&names),
            vec!["acme".to_string(), "web-1".to_string()]
        );
    }

    #[test]
    fn objects_go_under_the_prefix_service_and_snapshot() {
        assert_eq!(
            object_base("/workspace/machine/", "athelnos-mc", "1700-daily"),
            "workspace/machine/athelnos-mc/1700-daily"
        );
        assert_eq!(object_base("", "a b", "1"), "a-b/1");
    }

    #[test]
    fn a_machine_name_can_never_add_a_line_or_a_word_to_the_sftp_batch() {
        let dir = Path::new("/var/lib/athelnos/backups/shop-db/1700-daily");
        let names = ["data.tar.gz".to_string(), "manifest.json".to_string()];

        // A line break (or any control character) anywhere is refused.
        for prefix in [
            "acme/web-1\n!id>marker\n-mkdir x",
            "acme/web\r1",
            "acme/web\t1",
            "acme/web\u{0}1",
            "acme/web\u{7f}1",
            "acme/web\u{85}1",
            "acme/../../etc",
            "acme/./x",
        ] {
            let base = object_base(prefix, "shop-db", "1700-daily");
            assert!(check_object_path(&base).is_err(), "{prefix:?}");
            assert!(sftp_batch(dir, &names, &base).is_err(), "{prefix:?}");
        }
        assert!(sftp_batch(dir, &["a\nb".to_string()], "acme/web").is_err());
        assert!(sftp_batch(dir, &["../b".to_string()], "acme/web").is_err());
        assert!(sftp_batch(Path::new("/var/lib/b*"), &names, "acme/web").is_err());

        // Everything else is one quoted word, whatever is in it.
        let base = object_base("acme/My \"big\" #1 [prod]* box\\?", "shop-db", "1700-daily");
        let batch = sftp_batch(dir, &names, &base).unwrap();
        let lines: Vec<&str> = batch.lines().collect();
        assert_eq!(lines.len(), 6);
        assert_eq!(lines[0], "-mkdir \"./acme\"");
        assert_eq!(lines[1], r#"-mkdir "./acme/My \"big\" #1 [prod]* box\\?""#);
        assert_eq!(
            lines[4],
            r#"put "/var/lib/athelnos/backups/shop-db/1700-daily/data.tar.gz" "./acme/My \"big\" #1 [prod]* box\\?/shop-db/1700-daily/data.tar.gz""#
        );
        assert!(lines
            .iter()
            .all(|l| l.starts_with("-mkdir \"./") || l.starts_with("put \"/")));
        // A name that starts with a dash is a path, not an option.
        assert!(sftp_batch(dir, &names, "-R/x")
            .unwrap()
            .starts_with("-mkdir \"./-R\"\n"));
    }

    #[test]
    fn sftp_is_never_given_a_host_or_user_that_reads_as_an_option() {
        assert!(check_sftp_target("vault.example.com", "athelnos-backups", None).is_ok());
        assert!(check_sftp_target("203.0.113.9", "backup_1", Some("ssh-ed25519 AAAA")).is_ok());
        assert!(check_sftp_target("2001:db8::1", "root", None).is_ok());
        for (host, user) in [
            ("-oProxyCommand=id", "u"),
            ("h", "-oProxyCommand=id"),
            ("h h", "u"),
            ("h", "u@x"),
            ("h\nx", "u"),
            ("", "u"),
            ("h", ""),
            ("h/x", "u"),
        ] {
            assert!(
                check_sftp_target(host, user, None).is_err(),
                "{host:?} {user:?}"
            );
        }
        assert!(check_sftp_target("h", "u", Some("ssh-ed25519 AAAA\n* ssh-ed25519 BBBB")).is_err());
    }

    /// The batch as the real OpenSSH sftp reads it, against a local
    /// sftp-server: every file lands under the name it was given, and no
    /// line of a name is run. Skipped where sftp isn't installed.
    #[test]
    fn real_sftp_puts_files_under_awkward_names_and_runs_nothing() {
        let server = Path::new("/usr/lib/openssh/sftp-server");
        let client = Path::new("/usr/bin/sftp");
        if !server.exists() || !client.exists() {
            eprintln!("skipped: no sftp client and server here");
            return;
        }
        let local = tempfile::tempdir().unwrap();
        let local_dir = local.path().canonicalize().unwrap();
        std::fs::write(local_dir.join("data.tar.gz"), b"backup").unwrap();
        let remote = tempfile::tempdir().unwrap();
        let names = ["data.tar.gz".to_string()];

        let prefix = "acme/My \"big\" #1 [prod]* box\\? !id>marker 'x' $(id) -R";
        let base = object_base(prefix, "shop-db", "1700-daily");
        let batch = local_dir.join("batch");
        std::fs::write(&batch, sftp_batch(&local_dir, &names, &base).unwrap()).unwrap();
        let out = std::process::Command::new(client)
            .arg("-b")
            .arg(&batch)
            .arg("-D")
            .arg(server)
            .current_dir(remote.path())
            .output()
            .unwrap();
        assert!(
            out.status.success(),
            "{}",
            String::from_utf8_lossy(&out.stderr)
        );
        assert_eq!(
            std::fs::read(remote.path().join(&base).join("data.tar.gz")).unwrap(),
            b"backup"
        );
        assert!(!remote.path().join("marker").exists());
        assert_eq!(std::fs::read_dir(remote.path()).unwrap().count(), 1);
    }

    #[test]
    fn skips_mount_sources_that_are_gone() {
        let dir = tempfile::tempdir().unwrap();
        let gone = dir.path().join("jobs/old/volumes");
        assert_eq!(
            existing(vec![dir.path().to_path_buf(), gone]),
            vec![dir.path().to_path_buf()]
        );
    }

    #[test]
    fn keeps_volumes_and_skips_sockets_and_system_paths() {
        let inspect = serde_json::json!([{
            "State": {"Running": true},
            "Config": {
                "Image": "nginx:1.25",
                "Env": ["NOTE=first\nmount /srv/spoofed\nmount /etc/shadow"],
            },
            "Mounts": [
                {"Source": "/var/lib/docker/volumes/mc_data/_data"},
                {"Source": "/var/run/docker.sock"},
                {"Source": "/etc"},
                {"Source": "/etc/shadow"},
                {"Source": "/root/.ssh"},
                {"Source": "/var/lib/athelnos/keys"},
                {"Source": "/srv/world"},
                {"Source": "/srv/world"},
            ],
        }]);
        let (running, image, env, mounts) =
            parse_inspect(&serde_json::to_vec(&inspect).unwrap()).unwrap();
        assert!(running);
        assert_eq!(image, "nginx:1.25");
        assert_eq!(
            env,
            vec!["NOTE=first\nmount /srv/spoofed\nmount /etc/shadow"]
        );
        assert_eq!(
            mounts,
            vec![
                PathBuf::from("/srv/world"),
                PathBuf::from("/var/lib/docker/volumes/mc_data/_data")
            ]
        );
        assert!(parse_inspect(b"not json").is_err());
        assert!(parse_inspect(b"[]").is_err());
    }

    #[test]
    fn the_number_a_panel_sent_is_remembered_per_service_across_restarts() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("state.db");
        {
            let state = State::open(&path).unwrap();
            // Never sent: the default.
            assert_eq!(keep_for(&state, "m1", "db", None), None);
            assert_eq!(keep_for(&state, "m1", "db", Some(30)), Some(30));
        }

        let state = State::open(&path).unwrap();
        assert_eq!(keep_for(&state, "m1", "db", None), Some(30));
        assert_eq!(keep_for(&state, "m1", "web", None), None);
        // The last one sent, between 2 and 90, as kept.
        assert_eq!(keep_for(&state, "m1", "db", Some(3)), Some(3));
        assert_eq!(keep_for(&state, "m1", "db", None), Some(3));
        assert_eq!(keep_for(&state, "m1", "db", Some(500)), Some(90));
        assert_eq!(keep_for(&state, "m1", "db", None), Some(90));
    }

    #[test]
    fn a_machine_enrolled_with_another_panel_forgets_the_number() {
        let state = State::in_memory().unwrap();
        assert_eq!(keep_for(&state, "m1", "db", Some(30)), Some(30));

        // Disconnected and enrolled again: a new machine id. A panel that
        // sends no number gets the default.
        assert_eq!(keep_for(&state, "m2", "db", None), None);
        assert_eq!(keep_for(&state, "m2", "db", Some(5)), Some(5));
        assert_eq!(keep_for(&state, "m2", "db", None), Some(5));
    }

    #[test]
    fn a_refused_job_never_changes_the_number_kept() {
        let state = State::in_memory().unwrap();
        keep_for(&state, "m1", "db", Some(30));

        let refused = keep_once_allowed(&state, "m1", "db", Some(3), || {
            Err::<(), _>(Failure::new("denied", "read-only mode"))
        });
        assert!(refused.is_err());
        assert_eq!(keep_for(&state, "m1", "db", None), Some(30));

        let ((), keep) = keep_once_allowed(&state, "m1", "db", Some(3), || Ok(())).unwrap();
        assert_eq!(keep, Some(3));
        assert_eq!(keep_for(&state, "m1", "db", None), Some(3));
    }

    #[test]
    fn a_number_that_can_t_be_read_keeps_the_most() {
        let state = State::in_memory().unwrap();
        for stored in ["abc", "-1", ""] {
            state.kv_set("backup.db.keep.m1", stored).unwrap();
            assert_eq!(
                keep_for(&state, "m1", "db", None),
                Some(daemon_backup::MAX_KEEP),
                "{stored:?}"
            );
        }
    }

    #[tokio::test]
    async fn a_rollback_after_a_restart_keeps_the_number_the_panel_last_sent() {
        use daemon_protocol::{ServiceAction, ServiceStatus};
        use daemon_services::Lifecycle;
        use tokio::sync::watch;

        struct StoppedUnit;
        impl Lifecycle for StoppedUnit {
            async fn act(&self, _: &str, action: ServiceAction) -> daemon_services::Result<()> {
                panic!("a stopped test unit should not be acted on: {action:?}");
            }

            async fn status(&self, _: &str) -> daemon_services::Result<ServiceStatus> {
                Ok(ServiceStatus::Stopped)
            }

            async fn logs(&self, _: &str, _: u32) -> daemon_services::Result<Vec<String>> {
                Ok(Vec::new())
            }
        }

        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("state.db");
        let app_dir = dir.path().join("srv/app");
        std::fs::create_dir_all(&app_dir).unwrap();
        std::fs::write(app_dir.join("index.php"), "one").unwrap();
        let service = ManagedService {
            key: "x:app".into(),
            name: "app".into(),
            run_by: daemon_services::RunBy::Systemd {
                unit: "app.service".into(),
            },
            origin: daemon_protocol::ServiceOrigin::Discovered,
            adopted_at: 0,
            capabilities: vec![],
            roots: vec![app_dir.clone()],
            config_paths: vec![],
            data_dir: None,
            added_artifacts: vec![],
        };
        let strategy = Strategy::Files {
            paths: vec![app_dir],
        };
        let backups = dir.path().join("backups");
        let jobs = std::sync::Arc::new(State::in_memory().unwrap());
        let job = uuid::Uuid::new_v4();
        jobs.record_job(job, "test", "restore", "{}").unwrap();
        let (tx, _rx) = tokio::sync::mpsc::channel(64);
        let progress = daemon_jobs::Progress::new(job, jobs, tx, vec![]);
        let (_cancel_tx, mut cancel) = watch::channel(false);

        // The panel keeps 30, and the machine has 30 backups of the app.
        let keep = keep_for(&State::open(&path).unwrap(), "m1", "app", Some(30));
        let snapshotter = Snapshotter::new(backups.clone(), 100, daemon_backup::DEFAULT_RETENTION);
        let mut oldest = snapshotter
            .keeping(keep)
            .take(
                &service,
                &strategy,
                "scheduled",
                1024,
                &mut cancel,
                &progress,
            )
            .await
            .unwrap();
        oldest.created_at -= 100;
        let write = |manifest: &Manifest| {
            let dir = snapshotter.service_dir("app").join(&manifest.id);
            std::fs::create_dir_all(&dir).unwrap();
            std::fs::write(
                dir.join("manifest.json"),
                serde_json::to_vec(manifest).unwrap(),
            )
            .unwrap();
        };
        write(&oldest);
        for n in 1..30 {
            write(&Manifest {
                id: format!("newer-{n}"),
                created_at: oldest.created_at + n,
                files: vec![],
                total_bytes: 0,
                ..oldest.clone()
            });
        }

        // After a restart, a rollback from a panel that sends no number on
        // one restores the oldest. None of the 30 the panel lists is pruned.
        let state = State::open(&path).unwrap();
        let snapshotter = Snapshotter::new(backups, 100, daemon_backup::DEFAULT_RETENTION);
        let keep = keep_for(&state, "m1", "app", None);
        assert_eq!(keep, Some(30));
        let (safety, _) = snapshotter
            .keeping(keep)
            .restore(
                &service,
                &strategy,
                &oldest.id,
                &StoppedUnit,
                &mut cancel,
                &progress,
            )
            .await
            .unwrap();
        let kept: Vec<String> = snapshotter.list("app").into_iter().map(|m| m.id).collect();
        assert_eq!(kept.len(), 31);
        assert!(kept.contains(&oldest.id) && kept.contains(&safety));
        assert!((1..30).all(|n| kept.contains(&format!("newer-{n}"))));

        // A local backup, which sends no number either, keeps 30 too: the
        // pre-restore snapshot and itself make 32, and only 2 go.
        let local = take_local(
            &snapshotter,
            keep_for(&state, "m1", "app", None),
            &service,
            &strategy,
            "manual",
            &mut cancel,
            &progress,
        )
        .await
        .unwrap();
        let kept: Vec<String> = snapshotter.list("app").into_iter().map(|m| m.id).collect();
        assert_eq!(kept.len(), 30);
        assert!(kept.contains(&safety) && kept.contains(&local.id));
        assert!((2..30).all(|n| kept.contains(&format!("newer-{n}"))));

        // Where no number was ever sent, the default.
        assert_eq!(keep_for(&state, "m1", "web", None), None);
        assert_eq!(snapshotter.keeping(None).kept(), 7);
    }

    #[test]
    fn startup_cleanup_removes_a_matching_directory_with_its_contents() {
        let root = tempfile::tempdir().unwrap();
        let orphan = root.path().join("athelnos-drill-crashed");
        std::fs::create_dir_all(orphan.join("nested")).unwrap();
        std::fs::write(orphan.join("nested/file"), "left behind").unwrap();

        assert_eq!(cleanup_orphaned_drills(root.path()).unwrap(), 1);
        assert!(!orphan.exists());
    }

    #[test]
    fn startup_cleanup_leaves_other_directories_and_plain_files_alone() {
        let root = tempfile::tempdir().unwrap();
        let other = root.path().join("something-else");
        std::fs::create_dir_all(&other).unwrap();
        std::fs::write(other.join("file"), "keep").unwrap();
        let plain = root.path().join("athelnos-drill-but-a-file");
        std::fs::write(&plain, "keep").unwrap();

        assert_eq!(cleanup_orphaned_drills(root.path()).unwrap(), 0);
        assert!(other.join("file").is_file());
        assert!(plain.is_file());
    }

    #[test]
    fn startup_cleanup_does_not_follow_or_remove_a_matching_symlink() {
        let root = tempfile::tempdir().unwrap();
        let target = root.path().join("target");
        std::fs::create_dir_all(&target).unwrap();
        std::fs::write(target.join("file"), "keep").unwrap();
        let link = root.path().join("athelnos-drill-link");

        #[cfg(unix)]
        {
            if std::os::unix::fs::symlink(&target, &link).is_ok() {
                assert_eq!(cleanup_orphaned_drills(root.path()).unwrap(), 0);
                assert!(target.join("file").is_file());
                assert!(std::fs::symlink_metadata(&link)
                    .unwrap()
                    .file_type()
                    .is_symlink());
            } else {
                eprintln!("skipped: this filesystem cannot create a symlink");
            }
        }

        #[cfg(not(unix))]
        {
            let _ = &link;
            eprintln!("skipped: symlinks are not available on this platform");
        }
    }

    #[test]
    fn startup_cleanup_of_a_missing_root_removes_nothing() {
        let root = tempfile::tempdir().unwrap();
        let missing = root.path().join("does-not-exist");

        assert_eq!(cleanup_orphaned_drills(&missing).unwrap(), 0);
    }

    fn drill_context() -> JobContext {
        use daemon_protocol::{Actor, ActorKind, Command, Job};

        let state = std::sync::Arc::new(State::in_memory().unwrap());
        let id = uuid::Uuid::new_v4();
        state.record_job(id, "test", "backup_drill", "{}").unwrap();
        let (tx, _rx) = tokio::sync::mpsc::channel(64);
        let progress = daemon_jobs::Progress::new(id, state, tx, vec![]);
        let (_cancel_tx, cancel) = tokio::sync::watch::channel(false);
        JobContext {
            id,
            command: Command {
                actor: Actor {
                    kind: ActorKind::User,
                    name: "test".into(),
                    id: None,
                    via: None,
                    client: None,
                    tool: None,
                    call: None,
                },
                confirmed: true,
                timeout_secs: None,
                job: Job::BackupDrill {
                    service: "app".into(),
                    snapshot: "1760000000-manual".into(),
                },
            },
            progress,
            cancel,
            timeout: Duration::from_secs(120),
        }
    }

    fn files_service(path: PathBuf) -> ManagedService {
        ManagedService {
            key: "x:app".into(),
            name: "app".into(),
            run_by: daemon_services::RunBy::Systemd {
                unit: "app.service".into(),
            },
            origin: daemon_protocol::ServiceOrigin::Discovered,
            adopted_at: 0,
            capabilities: vec![],
            roots: vec![path],
            config_paths: vec![],
            data_dir: None,
            added_artifacts: vec![],
        }
    }

    fn postgres_service() -> ManagedService {
        ManagedService {
            key: "postgresql".into(),
            name: "postgresql".into(),
            run_by: daemon_services::RunBy::Systemd {
                unit: "postgresql.service".into(),
            },
            origin: daemon_protocol::ServiceOrigin::Discovered,
            adopted_at: 0,
            capabilities: vec![],
            roots: vec![],
            config_paths: vec![],
            data_dir: None,
            added_artifacts: vec![],
        }
    }

    /// A drill's own temp parent, so what it leaves (if anything) is
    /// checked without racing tests running beside it.
    fn drills_dir(work: &Path) -> PathBuf {
        let dir = work.join("drills");
        std::fs::create_dir_all(&dir).unwrap();
        dir
    }

    fn drill_dirs(dir: &Path) -> Vec<String> {
        std::fs::read_dir(dir)
            .unwrap()
            .flatten()
            .map(|e| e.file_name().to_string_lossy().into_owned())
            .filter(|name| name.starts_with("athelnos-drill-"))
            .collect()
    }

    fn assert_no_drill_dirs(dir: &Path) {
        let leftovers = drill_dirs(dir);
        assert!(leftovers.is_empty(), "a drill left {leftovers:?} behind");
    }

    /// Every regular file under `root`: its path, bytes and mtime, sorted so
    /// two walks can be compared directly.
    fn tree_state(root: &Path) -> Vec<(PathBuf, Vec<u8>, (i64, i64))> {
        use std::os::unix::fs::MetadataExt;

        fn walk(base: &Path, dir: &Path, out: &mut Vec<(PathBuf, Vec<u8>, (i64, i64))>) {
            let mut entries: Vec<_> = std::fs::read_dir(dir)
                .unwrap()
                .map(|entry| entry.unwrap())
                .collect();
            entries.sort_by_key(|entry| entry.file_name());
            for entry in entries {
                let path = entry.path();
                let kind = entry.file_type().unwrap();
                if kind.is_dir() {
                    walk(base, &path, out);
                } else if kind.is_file() {
                    let meta = entry.metadata().unwrap();
                    out.push((
                        path.strip_prefix(base).unwrap().to_path_buf(),
                        std::fs::read(&path).unwrap(),
                        (meta.mtime(), meta.mtime_nsec()),
                    ));
                }
            }
        }

        let mut out = Vec::new();
        walk(root, root, &mut out);
        out
    }

    /// A real `files.tar.gz`, a matching manifest, and the snapshotter that
    /// lists it. Returns the snapshot's id.
    async fn files_fixture(
        work: &Path,
        snapshotter: &Snapshotter,
        service: &ManagedService,
        id: &str,
    ) -> Manifest {
        let dir = snapshotter.service_dir(&service.name).join(id);
        std::fs::create_dir_all(&dir).unwrap();
        let source = work.join("data");
        std::fs::create_dir_all(source.join("nested")).unwrap();
        std::fs::write(source.join("one.txt"), "one\n").unwrap();
        std::fs::write(source.join("nested/two.txt"), "two\n").unwrap();

        let archive = dir.join("files.tar.gz");
        let status = std::process::Command::new("tar")
            .arg("-czf")
            .arg(&archive)
            .arg("-C")
            .arg(&source)
            .arg(".")
            .status()
            .unwrap();
        assert!(status.success(), "tar could not build the fixture");

        let (bytes, sha256) = daemon_backup::sha256_file(&archive).await.unwrap();
        let manifest = Manifest {
            service: service.name.clone(),
            id: id.into(),
            created_at: 1_760_000_000,
            reason: "manual".into(),
            strategy: "tar".into(),
            files: vec![daemon_backup::snapshot::ManifestFile {
                name: "files.tar.gz".into(),
                bytes,
                sha256,
            }],
            total_bytes: bytes,
            uploaded_to: None,
        };
        daemon_backup::write_manifest(&dir, &manifest).unwrap();
        manifest
    }

    #[tokio::test]
    async fn a_files_drill_extracts_and_counts_into_a_removed_temp_dir() {
        let work = tempfile::tempdir().unwrap();
        let backups = work.path().join("backups");
        let snapshotter = Snapshotter::new(backups.clone(), 100, daemon_backup::DEFAULT_RETENTION);
        let service = files_service(work.path().join("data"));
        let id = "1760000000-manual";
        let manifest = files_fixture(work.path(), &snapshotter, &service, id).await;
        let strategy = Strategy::Files {
            paths: vec![work.path().join("data")],
        };

        let drills = drills_dir(work.path());
        let ctx = drill_context();
        let result = drill_with(
            &snapshotter,
            &ctx,
            &service,
            &strategy,
            &manifest.id,
            "/nonexistent/docker-for-drills",
            &drills,
        )
        .await
        .unwrap();

        assert_eq!(result["snapshot"].as_str(), Some(manifest.id.as_str()));
        assert_eq!(result["strategy"], "files");
        assert_eq!(result["target"], "temporary-directory");
        assert_eq!(result["replayed"], true);
        assert_eq!(result["files_verified"], 1);
        assert_eq!(result["bytes_verified"], manifest.total_bytes);
        assert_no_drill_dirs(&drills);
    }

    /// A behavioral tripwire, not a runtime call spy. The drill gets a service
    /// the daemon cannot manage (`RunBy::Observed`, so no systemd unit exists
    /// to start, stop, restart or repair), a Docker program that does not
    /// exist (so any Docker call fails the job), and a live tree with a
    /// sentinel written after the archive was taken (so a restore would put
    /// the archive's bytes back over it). The snapshotter keeps only one
    /// backup and three are listed, so any retention pass would prune two.
    /// If restore, lifecycle, Docker, a pre-restore snapshot or retention ran,
    /// the drill would fail or one of the recorded trees/snapshot sets would
    /// change.
    #[tokio::test]
    async fn a_files_drill_has_no_side_effects_on_live_files_or_snapshots() {
        let work = tempfile::tempdir().unwrap();
        let backups = work.path().join("backups");
        // Deliberately tiny retention: a prune here would drop two snapshots.
        let snapshotter = Snapshotter::new(backups.clone(), 100, 1);
        let live = work.path().join("data");
        let mut service = files_service(live.clone());
        service.run_by = daemon_services::RunBy::Observed {
            manager: "test-observed".into(),
        };
        let id = "1760000000-manual";
        let manifest = files_fixture(work.path(), &snapshotter, &service, id).await;

        // Older, keepable backups so a retention pass has something to prune.
        for (older_id, created_at) in [
            ("1759999990-manual", 1_759_999_990),
            ("1759999995-manual", 1_759_999_995),
        ] {
            let mut older = manifest.clone();
            older.id = older_id.into();
            older.created_at = created_at;
            let dir = snapshotter.service_dir(&service.name).join(older_id);
            std::fs::create_dir_all(&dir).unwrap();
            daemon_backup::write_manifest(&dir, &older).unwrap();
        }

        // The archive says "one\n"; a live restore would replace this.
        let sentinel = live.join("one.txt");
        let sentinel_bytes = b"live sentinel: must not be restored over\n".to_vec();
        std::fs::write(&sentinel, &sentinel_bytes).unwrap();

        let live_before = tree_state(&live);
        let snapshots_before = snapshotter.list(&service.name);
        assert_eq!(snapshots_before.len(), 3);
        let drills = drills_dir(work.path());
        let drill_dirs_before = drill_dirs(&drills);

        let result = drill_with(
            &snapshotter,
            &drill_context(),
            &service,
            &Strategy::Files {
                paths: vec![live.clone()],
            },
            &manifest.id,
            "/nonexistent/docker-for-drills",
            &drills,
        )
        .await
        .unwrap();

        assert_eq!(result["strategy"], "files");
        assert_eq!(result["target"], "temporary-directory");
        // The report names its throwaway target, never the live service path.
        let live_text = live.to_string_lossy().into_owned();
        assert_ne!(result["target"].as_str(), Some(live_text.as_str()));
        assert!(!serde_json::to_string(&result).unwrap().contains(&live_text));

        // No restore: every live path, byte and mtime is exactly as before,
        // and the sentinel is still there.
        assert_eq!(tree_state(&live), live_before);
        assert_eq!(std::fs::read(&sentinel).unwrap(), sentinel_bytes);

        // No pre-restore snapshot and no pruning: same ids and manifests.
        assert_eq!(snapshotter.list(&service.name), snapshots_before);
        assert!(snapshotter
            .list(&service.name)
            .iter()
            .any(|m| m.id == manifest.id));

        // The drill left no target behind and removed none that existed.
        assert_eq!(drill_dirs(&drills), drill_dirs_before);
        assert_no_drill_dirs(&drills);
    }

    #[tokio::test]
    async fn a_damaged_snapshot_fails_before_anything_is_replayed() {
        let work = tempfile::tempdir().unwrap();
        let backups = work.path().join("backups");
        let snapshotter = Snapshotter::new(backups.clone(), 100, daemon_backup::DEFAULT_RETENTION);
        let service = files_service(work.path().join("data"));
        let id = "1760000000-manual";
        let manifest = files_fixture(work.path(), &snapshotter, &service, id).await;
        // Damage the archive after the manifest recorded its checksum.
        std::fs::write(
            snapshotter
                .service_dir(&service.name)
                .join(id)
                .join("files.tar.gz"),
            b"not a tarball",
        )
        .unwrap();

        let drills = drills_dir(work.path());
        let ctx = drill_context();
        let failure = drill_with(
            &snapshotter,
            &ctx,
            &service,
            &Strategy::Files {
                paths: vec![work.path().join("data")],
            },
            &manifest.id,
            "/nonexistent/docker-for-drills",
            &drills,
        )
        .await
        .unwrap_err();

        assert_eq!(failure.phase, "verify");
        assert!(failure.message.contains("does not match"));
        assert_no_drill_dirs(&drills);
    }

    #[tokio::test]
    async fn a_missing_snapshot_says_it_is_no_longer_kept() {
        let work = tempfile::tempdir().unwrap();
        let snapshotter = Snapshotter::new(
            work.path().join("backups"),
            100,
            daemon_backup::DEFAULT_RETENTION,
        );
        let service = files_service(work.path().join("data"));

        let drills = drills_dir(work.path());
        let ctx = drill_context();
        let failure = drill_with(
            &snapshotter,
            &ctx,
            &service,
            &Strategy::Files {
                paths: vec![work.path().join("data")],
            },
            "1760000000-manual",
            "/nonexistent/docker-for-drills",
            &drills,
        )
        .await
        .unwrap_err();

        assert_eq!(failure.phase, "verify");
        assert!(
            failure.message.contains("no longer kept on the machine"),
            "{}",
            failure.message
        );
    }

    #[tokio::test]
    async fn a_database_drill_without_docker_changes_nothing() {
        let work = tempfile::tempdir().unwrap();
        let backups = work.path().join("backups");
        let snapshotter = Snapshotter::new(backups.clone(), 100, daemon_backup::DEFAULT_RETENTION);
        let service = postgres_service();
        let id = "1760000000-manual";
        let dir = snapshotter.service_dir(&service.name).join(id);
        std::fs::create_dir_all(&dir).unwrap();
        let file = dir.join("postgres.sql");
        std::fs::write(&file, "select 1;\n").unwrap();
        let (bytes, sha256) = daemon_backup::sha256_file(&file).await.unwrap();
        let manifest = Manifest {
            service: service.name.clone(),
            id: id.into(),
            created_at: 1_760_000_000,
            reason: "manual".into(),
            strategy: "pg_dumpall".into(),
            files: vec![daemon_backup::snapshot::ManifestFile {
                name: "postgres.sql".into(),
                bytes,
                sha256,
            }],
            total_bytes: bytes,
            uploaded_to: None,
        };
        daemon_backup::write_manifest(&dir, &manifest).unwrap();

        let drills = drills_dir(work.path());
        let ctx = drill_context();
        let failure = drill_with(
            &snapshotter,
            &ctx,
            &service,
            &Strategy::Postgres {
                user: "postgres".into(),
            },
            &manifest.id,
            "/nonexistent/docker-for-drills",
            &drills,
        )
        .await
        .unwrap_err();

        assert_eq!(failure.phase, "docker");
        assert!(
            failure.message.contains("needs Docker")
                && failure.message.contains("nothing was changed"),
            "{}",
            failure.message
        );
        assert_no_drill_dirs(&drills);
    }

    fn fake_docker(dir: &Path, body: &str) -> PathBuf {
        let path = dir.join("docker");
        std::fs::write(&path, format!("#!/bin/sh\n{body}\n")).unwrap();
        std::fs::set_permissions(&path, std::os::unix::fs::PermissionsExt::from_mode(0o755))
            .unwrap();
        path
    }

    async fn postgres_fixture(
        snapshotter: &Snapshotter,
        service: &ManagedService,
        id: &str,
    ) -> Manifest {
        let dir = snapshotter.service_dir(&service.name).join(id);
        std::fs::create_dir_all(&dir).unwrap();
        let file = dir.join("postgres.sql");
        std::fs::write(&file, "select 1;\n").unwrap();
        let (bytes, sha256) = daemon_backup::sha256_file(&file).await.unwrap();
        let manifest = Manifest {
            service: service.name.clone(),
            id: id.into(),
            created_at: 1_760_000_000,
            reason: "manual".into(),
            strategy: "pg_dumpall".into(),
            files: vec![daemon_backup::snapshot::ManifestFile {
                name: "postgres.sql".into(),
                bytes,
                sha256,
            }],
            total_bytes: bytes,
            uploaded_to: None,
        };
        daemon_backup::write_manifest(&dir, &manifest).unwrap();
        manifest
    }

    fn logged_arg_after<'a>(line: &'a str, flag: &str) -> Option<&'a str> {
        let mut words = line.split_whitespace();
        while let Some(word) = words.next() {
            if word == flag {
                return words.next();
            }
        }
        None
    }

    #[tokio::test]
    async fn dropping_a_drill_scope_removes_only_its_own_container_then_its_directory() {
        let work = tempfile::tempdir().unwrap();
        let docker = fake_docker(
            work.path(),
            r#"log="$(dirname "$0")/docker.log"
printf '%s\n' "$*" >> "$log"
exit 0"#,
        );
        let drills = drills_dir(work.path());
        let temp = tempfile::Builder::new()
            .prefix("athelnos-drill-")
            .tempdir_in(&drills)
            .unwrap();
        let path = temp.path().to_path_buf();
        std::fs::write(path.join("leftover"), "x").unwrap();

        let mut scope = DrillScope::new(temp, docker.to_string_lossy().as_ref());
        let name = scope.container_name().to_owned();
        drop(scope);

        let log = work.path().join("docker.log");
        let deadline = Instant::now() + Duration::from_secs(5);
        while !log.exists() {
            assert!(
                Instant::now() < deadline,
                "dropping the scope did not remove its container"
            );
            tokio::time::sleep(Duration::from_millis(10)).await;
        }
        let text = std::fs::read_to_string(&log).unwrap();
        assert!(text.contains(&format!("rm -fv {name}")), "{text}");
        assert!(!text.contains("prune"), "no global removal: {text}");
        assert!(!text.contains("system"), "no global removal: {text}");

        let deadline = Instant::now() + Duration::from_secs(5);
        while path.exists() {
            assert!(
                Instant::now() < deadline,
                "the drill left its temporary directory behind"
            );
            tokio::time::sleep(Duration::from_millis(10)).await;
        }
    }

    #[tokio::test]
    async fn a_cancelled_database_drill_removes_its_own_container_and_temp_dir() {
        let work = tempfile::tempdir().unwrap();
        let backups = work.path().join("backups");
        let snapshotter = Snapshotter::new(backups, 100, daemon_backup::DEFAULT_RETENTION);
        let service = postgres_service();
        let manifest = postgres_fixture(&snapshotter, &service, "1760000000-manual").await;

        let docker = fake_docker(
            work.path(),
            r#"log="$(dirname "$0")/docker.log"
printf '%s\n' "$*" >> "$log"
case "$1" in
  version) echo "28.0.0"; exit 0 ;;
  run|rm) exit 0 ;;
  exec) exit 1 ;;
  *) exit 0 ;;
esac"#,
        );

        let drills = drills_dir(work.path());
        let (cancel_tx, cancel_rx) = tokio::sync::watch::channel(false);
        let mut ctx = drill_context();
        ctx.cancel = cancel_rx;

        let logs = work.path().join("docker.log");
        let watcher = tokio::spawn(async move {
            let deadline = Instant::now() + Duration::from_secs(5);
            loop {
                if let Ok(text) = std::fs::read_to_string(&logs) {
                    if text.lines().any(|line| line.starts_with("run ")) {
                        break;
                    }
                }
                if Instant::now() >= deadline {
                    break;
                }
                tokio::time::sleep(Duration::from_millis(10)).await;
            }
            let _ = cancel_tx.send(true);
        });

        let failure = drill_with(
            &snapshotter,
            &ctx,
            &service,
            &Strategy::Postgres {
                user: "postgres".into(),
            },
            &manifest.id,
            docker.to_string_lossy().as_ref(),
            &drills,
        )
        .await
        .unwrap_err();
        watcher.await.unwrap();

        assert_eq!(failure.phase, "cancelled", "{}", failure.message);
        let text = std::fs::read_to_string(work.path().join("docker.log")).unwrap();
        let run = text
            .lines()
            .find(|line| line.starts_with("run "))
            .expect("the fake Docker was asked to run a container");
        let name = logged_arg_after(run, "--name").expect("the run named its container");
        assert!(text.contains(&format!("rm -fv {name}")), "{text}");
        assert!(!text.contains("prune"), "no global removal: {text}");
        assert_no_drill_dirs(&drills);
    }
}
