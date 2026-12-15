use std::collections::HashMap;
use std::future::Future;
use std::panic::AssertUnwindSafe;
use std::pin::Pin;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use daemon_protocol::{Command, Job, JobState, JobUpdate, PanelMode};
use daemon_state::{JobStatus, State};
use futures_util::FutureExt;
use tokio::sync::{mpsc, watch};
use tracing::{info, warn};
use uuid::Uuid;

use crate::progress::Progress;
use crate::Failure;

/// How long a job that reached its deadline is given to stop its helper
/// processes and remove what it scoped before its future is dropped. Covered
/// work includes a drill's process-group kill and its own container and
/// directory cleanup; a handler that ignores the cancellation is dropped when
/// this ends.
const TIMEOUT_CLEANUP_GRACE: Duration = Duration::from_secs(10);

pub struct JobContext {
    pub id: Uuid,
    pub command: Command,
    pub progress: Progress,
    pub cancel: watch::Receiver<bool>,
    pub timeout: Duration,
}

pub type HandlerFuture = Pin<Box<dyn Future<Output = Result<serde_json::Value, Failure>> + Send>>;

pub trait Handler: Send + Sync + 'static {
    fn handle(&self, ctx: JobContext) -> HandlerFuture;

    /// Values to keep out of the job as state.db records it: each is
    /// replaced wherever it is a whole value, and scrubbed from longer text.
    fn known_secrets(&self, _job: &Job) -> Vec<String> {
        Vec::new()
    }

    /// Values to scrub from the job's log wherever they turn up. Without
    /// a list of its own, a job's known secrets of 8 characters or more.
    fn log_secrets(&self, job: &Job) -> Vec<String> {
        daemon_core::redact::long_values(self.known_secrets(job))
    }
}

pub struct Runner {
    state: Arc<State>,
    handler: Arc<dyn Handler>,
    updates: mpsc::Sender<JobUpdate>,
    default_timeout: Duration,
    running: Arc<Mutex<HashMap<Uuid, watch::Sender<bool>>>>,
    mode: Arc<Mutex<PanelMode>>,
}

impl Runner {
    pub fn new(
        state: Arc<State>,
        handler: Arc<dyn Handler>,
        updates: mpsc::Sender<JobUpdate>,
        default_timeout: Duration,
    ) -> Self {
        Self {
            state,
            handler,
            updates,
            default_timeout,
            running: Arc::default(),
            mode: Arc::new(Mutex::new(PanelMode::Managed)),
        }
    }

    pub fn set_mode(&self, mode: PanelMode) {
        *self.mode.lock().unwrap_or_else(|p| p.into_inner()) = mode;
    }

    pub fn running_count(&self) -> usize {
        self.running.lock().unwrap_or_else(|p| p.into_inner()).len()
    }

    pub async fn submit(&self, id: Uuid, command: Command) {
        let secrets = self.handler.known_secrets(&command.job);
        let log_secrets = self.handler.log_secrets(&command.job);
        let payload = recorded_payload(&command.job, &secrets);
        let actor = format!("{:?} {}", command.actor.kind, command.actor.name).to_lowercase();
        let kind = job_kind(&command.job);

        let fresh = match self.state.record_job(id, &actor, kind, &payload) {
            Ok(fresh) => fresh,
            Err(e) => {
                warn!(error = %e, "could not record job; refusing rather than running unrecorded");
                self.terminal(
                    id,
                    JobState::Refused,
                    None,
                    Some(Failure::new(
                        "ledger",
                        format!("state.db is not writable: {e}"),
                    )),
                )
                .await;
                return;
            }
        };

        if !fresh {
            match self.state.job(id) {
                Ok(Some(record)) if record.payload == payload => self.replay(id).await,
                // The id is already owned by another job. An update carries
                // only the id on the wire, so emitting one here would be
                // taken as that job's state; do nothing but warn.
                Ok(_) => {
                    warn!(job = %id, "job id was reused with a different command; ignoring the delivery");
                }
                Err(e) => {
                    warn!(job = %id, error = %e, "could not read the stored job to tell a replay from a reused id; ignoring the delivery");
                }
            }
            return;
        }

        let _ = self
            .updates
            .send(JobUpdate {
                job_id: id,
                state: JobState::Accepted,
                phase: None,
                progress: None,
                log: vec![],
                result: None,
                error: None,
            })
            .await;

        let read_only = matches!(
            *self.mode.lock().unwrap_or_else(|p| p.into_inner()),
            PanelMode::ReadOnly
        );

        if read_only && mutates(&command.job) {
            self.terminal(
                id,
                JobState::Refused,
                None,
                Some(
                    Failure::new("policy", "this machine is in read-only mode")
                        .with_next_step("Turn off read-only mode for this machine in the panel."),
                ),
            )
            .await;
            return;
        }

        let timeout = command
            .timeout_secs
            .map(Duration::from_secs)
            .unwrap_or(self.default_timeout);
        let (cancel_tx, cancel_rx) = watch::channel(false);
        // The task below keeps this so a deadline can ask the handler to
        // stop its helpers and clean up before its future is dropped.
        let cancel_on_timeout = cancel_tx.clone();
        self.running
            .lock()
            .unwrap_or_else(|p| p.into_inner())
            .insert(id, cancel_tx);

        let progress = Progress::new(
            id,
            Arc::clone(&self.state),
            self.updates.clone(),
            log_secrets,
        );
        let held = progress.clone();
        let ctx = JobContext {
            id,
            command,
            progress,
            cancel: cancel_rx,
            timeout,
        };
        let handler = Arc::clone(&self.handler);
        let state = Arc::clone(&self.state);
        let updates = self.updates.clone();
        let running = Arc::clone(&self.running);

        let _ = state.start_job(id);
        info!(job = %id, kind, "job started");

        tokio::spawn(async move {
            let mut task =
                Box::pin(AssertUnwindSafe(async move { handler.handle(ctx).await }).catch_unwind());
            let completed = tokio::select! {
                result = &mut task => Some(result),
                _ = tokio::time::sleep(timeout) => None,
            };

            let (status, result, error) = match completed {
                Some(Ok(Ok(value))) => (JobState::Succeeded, Some(value), None),
                Some(Ok(Err(failure))) if failure.phase == "cancelled" => {
                    (JobState::Cancelled, None, Some(failure))
                }
                Some(Ok(Err(failure))) => (JobState::Failed, None, Some(failure)),
                Some(Err(_)) => (
                    JobState::Failed,
                    None,
                    Some(
                        Failure::new("panic", "the job handler panicked")
                            .with_next_step(
                                "Report this as a daemon bug; the job was stopped and recorded as failed.",
                            ),
                    ),
                ),
                None => {
                    // The deadline passed. Ask the handler to stop and give
                    // it a bounded window to kill its helper processes and
                    // remove the container and directory it scoped. Whatever
                    // it returns during that window is cleanup, not a result.
                    let _ = cancel_on_timeout.send(true);
                    let _ = tokio::time::timeout(TIMEOUT_CLEANUP_GRACE, &mut task).await;
                    drop(task);
                    (
                        JobState::TimedOut,
                        None,
                        Some(
                            Failure::new("timeout", format!("gave up after {timeout:?}"))
                                .with_next_step(
                                    "Retry; if it keeps timing out, raise limits.job_timeout_secs in daemon.toml.",
                                ),
                        ),
                    )
                }
            };

            running
                .lock()
                .unwrap_or_else(|p| p.into_inner())
                .remove(&id);

            held.flush().await;
            finish(&state, &updates, id, status, result, error).await;
        });
    }

    pub fn cancel(&self, id: Uuid) -> bool {
        match self
            .running
            .lock()
            .unwrap_or_else(|p| p.into_inner())
            .get(&id)
        {
            Some(tx) => tx.send(true).is_ok(),
            None => false,
        }
    }

    async fn replay(&self, id: Uuid) {
        let Ok(Some(record)) = self.state.job(id) else {
            return;
        };

        let (state, result, error) = match record.status {
            JobStatus::Accepted | JobStatus::Running => (JobState::Running, None, None),
            JobStatus::Succeeded => (
                JobState::Succeeded,
                record
                    .result
                    .as_deref()
                    .and_then(|r| serde_json::from_str(r).ok()),
                None,
            ),
            JobStatus::Failed => (
                JobState::Failed,
                None,
                record
                    .error
                    .as_deref()
                    .and_then(|e| serde_json::from_str(e).ok()),
            ),
            JobStatus::TimedOut => (
                JobState::TimedOut,
                None,
                record
                    .error
                    .as_deref()
                    .and_then(|e| serde_json::from_str(e).ok()),
            ),
            JobStatus::Refused => (
                JobState::Refused,
                None,
                record
                    .error
                    .as_deref()
                    .and_then(|e| serde_json::from_str(e).ok()),
            ),
            JobStatus::Cancelled => (JobState::Cancelled, None, None),
        };

        info!(job = %id, ?state, "re-delivered job answered from the ledger");
        let _ = self
            .updates
            .send(JobUpdate {
                job_id: id,
                state,
                phase: record.phase,
                progress: None,
                log: vec![],
                result,
                error,
            })
            .await;
    }

    async fn terminal(
        &self,
        id: Uuid,
        status: JobState,
        result: Option<serde_json::Value>,
        error: Option<Failure>,
    ) {
        finish(&self.state, &self.updates, id, status, result, error).await;
    }

    pub async fn close_unfinished(&self, reason: &str) -> usize {
        let Ok(unfinished) = self.state.unfinished_jobs() else {
            return 0;
        };
        let count = unfinished.len();

        for record in unfinished {
            let failure = Failure::new(
                "interrupted",
                format!("the daemon {reason} while this job was {:?}", record.status)
                    .to_lowercase(),
            )
            .with_next_step("Check the service's state, then retry the job.");
            finish(
                &self.state,
                &self.updates,
                record.id,
                JobState::Failed,
                None,
                Some(failure),
            )
            .await;
        }

        count
    }
}

/// The job as state.db keeps it: a setting, token or password the handler
/// knows of is replaced wherever it is a whole value, and scrubbed from
/// longer text as the log is, so it never rests on disk.
fn recorded_payload(job: &Job, secrets: &[String]) -> String {
    fn scrub(value: &mut serde_json::Value, whole: &[&str], within: &[&str]) {
        match value {
            serde_json::Value::String(s) => {
                *s = if !s.is_empty() && whole.contains(&s.as_str()) {
                    daemon_core::redact::REDACTED.to_string()
                } else {
                    daemon_core::redact::redact_known(s, within)
                };
            }
            serde_json::Value::Array(items) => {
                items.iter_mut().for_each(|v| scrub(v, whole, within))
            }
            serde_json::Value::Object(map) => {
                map.values_mut().for_each(|v| scrub(v, whole, within))
            }
            _ => {}
        }
    }

    let mut value = serde_json::to_value(job).unwrap_or_default();
    let whole: Vec<&str> = secrets.iter().map(String::as_str).collect();
    // Inside longer text only the longer ones: a short value (a port) is
    // too likely to be part of something else.
    let within: Vec<&str> = whole.iter().copied().filter(|s| s.len() >= 8).collect();
    scrub(&mut value, &whole, &within);
    value.to_string()
}

async fn finish(
    state: &State,
    updates: &mpsc::Sender<JobUpdate>,
    id: Uuid,
    status: JobState,
    result: Option<serde_json::Value>,
    error: Option<Failure>,
) {
    let ledger_status = match status {
        JobState::Succeeded => JobStatus::Succeeded,
        JobState::TimedOut => JobStatus::TimedOut,
        JobState::Refused => JobStatus::Refused,
        JobState::Cancelled => JobStatus::Cancelled,
        _ => JobStatus::Failed,
    };
    let error_json = error
        .as_ref()
        .map(|e| serde_json::to_string(&e.clone().into_protocol()).unwrap_or_default());
    let result_json = result.as_ref().map(|r| r.to_string());

    let _ = state.finish_job(
        id,
        ledger_status,
        result_json.as_deref(),
        error_json.as_deref(),
    );

    match &error {
        Some(e) => info!(job = %id, ?status, phase = %e.phase, "job finished: {}", e.message),
        None => info!(job = %id, ?status, "job finished"),
    }

    let _ = updates
        .send(JobUpdate {
            job_id: id,
            state: status,
            phase: error.as_ref().map(|e| e.phase.clone()),
            progress: None,
            log: vec![],
            result,
            error: error.map(Failure::into_protocol),
        })
        .await;
}

pub fn job_kind(job: &Job) -> &'static str {
    match job {
        Job::Discover => "discover",
        Job::Facts => "facts",
        Job::ServiceAction { .. } => "service_action",
        Job::ServiceLogs { .. } => "service_logs",
        Job::ServiceInspect { .. } => "service_inspect",
        Job::ReadFile { .. } => "read_file",
        Job::WriteFile { .. } => "write_file",
        Job::ListDir { .. } => "list_dir",
        Job::DeleteFile { .. } => "delete_file",
        Job::Chmod { .. } => "chmod",
        Job::Chown { .. } => "chown",
        Job::Deploy(_) => "deploy",
        Job::Release(_) => "release",
        Job::Rollback { .. } => "rollback",
        Job::Scale { .. } => "scale",
        Job::Backup { .. } => "backup",
        Job::BackupTo { .. } => "backup_to",
        Job::BackupReceiver { .. } => "backup_receiver",
        Job::Restore { .. } => "restore",
        Job::BackupDrill { .. } => "backup_drill",
        Job::PackageUpdates { .. } => "package_updates",
        Job::PackageInstall { .. } => "package_install",
        Job::PackageInstallVersions { .. } => "package_install_versions",
        Job::PackageAdd { .. } => "package_add",
        Job::PackageHold { .. } => "package_hold",
        Job::RestartStale { .. } => "restart_stale",
        Job::Reboot => "reboot",
        Job::FirewallRule { .. } => "firewall_rule",
        Job::SshKey { .. } => "ssh_key",
        Job::Adopt { .. } => "adopt",
        Job::Unadopt { .. } => "unadopt",
        Job::ServiceExec { .. } => "service_exec",
        Job::DatabaseQuery { .. } => "database_query",
        Job::ServiceRemove { .. } => "service_remove",
        Job::ServiceRepair { .. } => "service_repair",
        Job::OpenTerminal { .. } => "open_terminal",
        Job::TailLogs { .. } => "tail_logs",
        Job::DeployKey { .. } => "deploy_key",
        Job::ResolveRef { .. } => "resolve_ref",
        Job::RepoInspect { .. } => "repo_inspect",
        Job::DockerInstall => "docker_install",
        Job::Snapshots { .. } => "snapshots",
        Job::DiskUsage { .. } => "disk_usage",
        Job::ServiceClone { .. } => "service_clone",
        Job::Network(_) => "network",
        Job::Tunnel { .. } => "tunnel",
        Job::SiteOptions { .. } => "site_options",
        Job::Traffic { .. } => "traffic",
        Job::TrafficTiming { .. } => "traffic_timing",
        Job::TrafficLogging { .. } => "traffic_logging",
        Job::TrafficSource { .. } => "traffic_source",
        Job::DockerResources => "docker_resources",
        Job::DockerPrune { .. } => "docker_prune",
        Job::ImageUpdate { .. } => "image_update",
        Job::ImagePackages { .. } => "image_packages",
    }
}

pub fn mutates(job: &Job) -> bool {
    !matches!(
        job,
        Job::Discover
            | Job::Facts
            | Job::ServiceLogs { .. }
            | Job::ServiceInspect { .. }
            | Job::ReadFile { .. }
            | Job::ListDir { .. }
            | Job::TailLogs { .. }
            | Job::PackageUpdates { apply: false, .. }
            | Job::TrafficTiming { apply: false, .. }
            | Job::TrafficLogging { apply: false, .. }
            | Job::Snapshots { .. }
            | Job::DiskUsage { .. }
            | Job::ResolveRef { .. }
            | Job::RepoInspect { .. }
            | Job::DockerResources
            | Job::ImagePackages { .. }
    )
}

#[cfg(test)]
mod tests {
    use daemon_protocol::{Actor, ActorKind};

    use super::*;

    struct EchoHandler;

    impl Handler for EchoHandler {
        fn handle(&self, ctx: JobContext) -> HandlerFuture {
            Box::pin(async move {
                match ctx.command.job {
                    Job::Discover => {
                        ctx.progress.phase("scanning", Some(50)).await;
                        Ok(serde_json::json!({"services": 2}))
                    }
                    Job::Facts => {
                        Err(Failure::new("facts", "procfs missing")
                            .with_output(vec!["boom".into()]))
                    }
                    Job::Reboot => {
                        tokio::time::sleep(Duration::from_secs(30)).await;
                        Ok(serde_json::Value::Null)
                    }
                    _ => Ok(serde_json::Value::Null),
                }
            })
        }
    }

    fn command(job: Job) -> Command {
        Command {
            actor: Actor {
                kind: ActorKind::User,
                name: "dylan@athelnos.test".into(),
                id: None,
                via: None,
                client: None,
                tool: None,
                call: None,
            },
            confirmed: true,
            timeout_secs: None,
            job,
        }
    }

    async fn collect_until_terminal(rx: &mut mpsc::Receiver<JobUpdate>) -> Vec<JobUpdate> {
        let mut updates = Vec::new();
        while let Some(update) = rx.recv().await {
            let terminal = update.state.is_terminal();
            updates.push(update);
            if terminal {
                break;
            }
        }
        updates
    }

    #[tokio::test]
    async fn runs_a_job_and_replays_it_on_redelivery() {
        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let runner = Runner::new(
            Arc::clone(&state),
            Arc::new(EchoHandler),
            tx,
            Duration::from_secs(5),
        );
        let id = Uuid::new_v4();

        runner.submit(id, command(Job::Discover)).await;
        let updates = collect_until_terminal(&mut rx).await;

        assert_eq!(updates[0].state, JobState::Accepted);
        assert!(updates
            .iter()
            .any(|u| u.phase.as_deref() == Some("scanning")));
        assert_eq!(updates.last().unwrap().state, JobState::Succeeded);
        assert_eq!(
            updates.last().unwrap().result,
            Some(serde_json::json!({"services": 2}))
        );

        runner.submit(id, command(Job::Discover)).await;
        let replay = rx.recv().await.unwrap();

        assert_eq!(replay.state, JobState::Succeeded);
        assert_eq!(replay.result, Some(serde_json::json!({"services": 2})));
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Succeeded);
    }

    #[tokio::test]
    async fn a_reused_job_id_with_a_different_command_is_ignored_not_run() {
        use std::sync::atomic::{AtomicUsize, Ordering};

        struct BlockingHandler {
            runs: Arc<AtomicUsize>,
            started: Arc<tokio::sync::Notify>,
            release: Arc<tokio::sync::Notify>,
        }

        impl Handler for BlockingHandler {
            fn handle(&self, ctx: JobContext) -> HandlerFuture {
                let runs = Arc::clone(&self.runs);
                let started = Arc::clone(&self.started);
                let release = Arc::clone(&self.release);
                Box::pin(async move {
                    runs.fetch_add(1, Ordering::SeqCst);
                    started.notify_one();
                    match ctx.command.job {
                        Job::Discover => {
                            release.notified().await;
                            Ok(serde_json::json!({"done": true}))
                        }
                        _ => Ok(serde_json::Value::Null),
                    }
                })
            }
        }

        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let runs = Arc::new(AtomicUsize::new(0));
        let started = Arc::new(tokio::sync::Notify::new());
        let release = Arc::new(tokio::sync::Notify::new());
        let runner = Runner::new(
            Arc::clone(&state),
            Arc::new(BlockingHandler {
                runs: Arc::clone(&runs),
                started: Arc::clone(&started),
                release: Arc::clone(&release),
            }),
            tx,
            Duration::from_secs(5),
        );
        let id = Uuid::new_v4();

        runner.submit(id, command(Job::Discover)).await;
        assert_eq!(rx.recv().await.unwrap().state, JobState::Accepted);
        started.notified().await;
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Running);

        // Same id, different job, while the original is still active: it
        // must not run and must send no update, because an update carries
        // only the id and would be taken as the original job's state.
        runner.submit(id, command(Job::Facts)).await;
        assert!(rx.try_recv().is_err());
        assert_eq!(runs.load(Ordering::SeqCst), 1);
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Running);

        // The original still finishes with its own result.
        release.notify_one();
        let first = collect_until_terminal(&mut rx).await;
        assert_eq!(first.last().unwrap().state, JobState::Succeeded);
        assert_eq!(
            first.last().unwrap().result,
            Some(serde_json::json!({"done": true}))
        );
        assert_eq!(runs.load(Ordering::SeqCst), 1);

        // A conflict with the completed original is ignored too.
        runner.submit(id, command(Job::Facts)).await;
        assert!(rx.try_recv().is_err());
        assert_eq!(runs.load(Ordering::SeqCst), 1);
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Succeeded);

        // The recorded job is still the first one, so an exact replay of it
        // still works and neither reuse overwrote it.
        runner.submit(id, command(Job::Discover)).await;
        let replay = rx.recv().await.unwrap();
        assert_eq!(replay.state, JobState::Succeeded);
        assert_eq!(replay.result, Some(serde_json::json!({"done": true})));
    }

    #[tokio::test]
    async fn a_panicking_handler_becomes_a_closed_failed_job() {
        struct PanicHandler;

        impl Handler for PanicHandler {
            fn handle(&self, _ctx: JobContext) -> HandlerFuture {
                Box::pin(async {
                    panic!("handler exploded");
                })
            }
        }

        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let runner = Runner::new(
            Arc::clone(&state),
            Arc::new(PanicHandler),
            tx,
            Duration::from_secs(5),
        );
        let id = Uuid::new_v4();

        runner.submit(id, command(Job::Discover)).await;
        let updates = collect_until_terminal(&mut rx).await;
        let last = updates.last().unwrap();

        assert_eq!(last.state, JobState::Failed);
        assert_eq!(last.error.as_ref().unwrap().phase, "panic");
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Failed);
        assert_eq!(runner.running_count(), 0);
    }

    #[tokio::test]
    async fn failures_name_the_phase_and_carry_output() {
        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let runner = Runner::new(state, Arc::new(EchoHandler), tx, Duration::from_secs(5));

        runner.submit(Uuid::new_v4(), command(Job::Facts)).await;
        let updates = collect_until_terminal(&mut rx).await;
        let last = updates.last().unwrap();

        assert_eq!(last.state, JobState::Failed);
        let error = last.error.as_ref().unwrap();
        assert_eq!(error.phase, "facts");
        assert_eq!(error.output_tail, vec!["boom"]);
    }

    #[tokio::test]
    async fn slow_jobs_time_out_and_read_only_refuses_mutations() {
        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let runner = Runner::new(state, Arc::new(EchoHandler), tx, Duration::from_millis(200));

        runner.submit(Uuid::new_v4(), command(Job::Reboot)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::TimedOut
        );

        runner.set_mode(PanelMode::ReadOnly);
        runner.submit(Uuid::new_v4(), command(Job::Reboot)).await;
        let updates = collect_until_terminal(&mut rx).await;
        assert_eq!(updates.last().unwrap().state, JobState::Refused);

        let network = Job::Network(Box::new(daemon_protocol::NetworkSpec {
            network: "p7k2q9".into(),
            action: daemon_protocol::NetworkAction::Down,
            address: None,
            listen_port: None,
            peers: vec![],
            expose: vec![],
        }));
        assert!(mutates(&network));
        runner.submit(Uuid::new_v4(), command(network)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Refused
        );

        let tunnel = Job::Tunnel {
            action: daemon_protocol::TunnelAction::Down,
            token: None,
        };
        assert!(mutates(&tunnel));
        runner.submit(Uuid::new_v4(), command(tunnel)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Refused
        );

        // Adding response times to a site's own config is a change; asking
        // what it would add is not.
        let timing = Job::TrafficTiming {
            site: "nginx.shop.test".into(),
            apply: true,
        };
        assert!(mutates(&timing));
        assert!(!mutates(&Job::TrafficTiming {
            site: "nginx.shop.test".into(),
            apply: false,
        }));
        runner.submit(Uuid::new_v4(), command(timing)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Refused
        );

        // So is starting or stopping a site's log, and counting a file by
        // hand; a dry run of the first is not.
        let logging = Job::TrafficLogging {
            site: "caddy.shop.test".into(),
            action: daemon_protocol::TrafficLoggingAction::Add,
            apply: true,
        };
        assert!(mutates(&logging));
        assert!(!mutates(&Job::TrafficLogging {
            site: "caddy.shop.test".into(),
            action: daemon_protocol::TrafficLoggingAction::Remove,
            apply: false,
        }));
        assert!(mutates(&Job::TrafficSource {
            action: daemon_protocol::TrafficLoggingAction::Add,
            name: "api".into(),
            path: Some("/srv/api/access.log".into()),
        }));
        runner.submit(Uuid::new_v4(), command(logging)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Refused
        );

        // Installing Docker changes the machine; reading a repository
        // doesn't.
        assert_eq!(job_kind(&Job::DockerInstall), "docker_install");
        assert!(mutates(&Job::DockerInstall));
        runner
            .submit(Uuid::new_v4(), command(Job::DockerInstall))
            .await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Refused
        );
        let inspect = Job::RepoInspect {
            service: None,
            repo: "https://github.com/acme/web.git".into(),
            git_ref: None,
            base_dir: None,
            repo_token: None,
        };
        assert_eq!(job_kind(&inspect), "repo_inspect");
        assert!(!mutates(&inspect));
        runner.submit(Uuid::new_v4(), command(inspect)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Succeeded
        );

        runner.submit(Uuid::new_v4(), command(Job::Discover)).await;
        assert_eq!(
            collect_until_terminal(&mut rx).await.last().unwrap().state,
            JobState::Succeeded
        );
    }

    #[tokio::test]
    async fn a_timed_out_job_is_cancelled_and_given_time_to_clean_up() {
        use std::sync::atomic::{AtomicBool, Ordering};

        struct CancelAwareHandler {
            saw_cancel: Arc<AtomicBool>,
        }

        impl Handler for CancelAwareHandler {
            fn handle(&self, mut ctx: JobContext) -> HandlerFuture {
                let saw_cancel = Arc::clone(&self.saw_cancel);
                Box::pin(async move {
                    // Never completes on its own: only the runner's deadline
                    // can stop it, and it records that it was told to.
                    let _ = ctx.cancel.changed().await;
                    if *ctx.cancel.borrow() {
                        saw_cancel.store(true, Ordering::SeqCst);
                    }
                    Err(Failure::new(
                        "cancelled",
                        "the job stopped for its deadline",
                    ))
                })
            }
        }

        let state = Arc::new(State::in_memory().unwrap());
        let (tx, mut rx) = mpsc::channel(64);
        let saw_cancel = Arc::new(AtomicBool::new(false));
        let runner = Runner::new(
            Arc::clone(&state),
            Arc::new(CancelAwareHandler {
                saw_cancel: Arc::clone(&saw_cancel),
            }),
            tx,
            Duration::from_millis(100),
        );
        let id = Uuid::new_v4();

        runner.submit(id, command(Job::Reboot)).await;
        let updates = collect_until_terminal(&mut rx).await;
        let last = updates.last().unwrap();

        assert_eq!(last.state, JobState::TimedOut);
        assert!(
            saw_cancel.load(Ordering::SeqCst),
            "the handler was asked to stop before its future was dropped"
        );
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::TimedOut);
    }

    #[tokio::test]
    async fn unfinished_jobs_are_closed_on_restart() {
        let state = Arc::new(State::in_memory().unwrap());
        let id = Uuid::new_v4();
        state.record_job(id, "user", "deploy", "{}").unwrap();
        state.start_job(id).unwrap();
        let (tx, mut rx) = mpsc::channel(64);
        let runner = Runner::new(
            Arc::clone(&state),
            Arc::new(EchoHandler),
            tx,
            Duration::from_secs(1),
        );

        assert_eq!(runner.close_unfinished("restarted").await, 1);

        let update = rx.recv().await.unwrap();
        assert_eq!(update.state, JobState::Failed);
        assert!(update.error.unwrap().message.contains("restarted"));
        assert_eq!(state.job(id).unwrap().unwrap().status, JobStatus::Failed);
    }

    #[test]
    fn recorded_jobs_keep_no_secrets() {
        let job = Job::ServiceExec {
            service: "docker:abc".into(),
            command: "pg_dump -h \"$SOURCE_HOST\" > /tmp/x".into(),
            timeout_secs: Some(3600),
            env: [
                ("SOURCE_PASSWORD", "pa\"ss\\word-with-quotes"),
                ("SOURCE_PORT", "5432"),
            ]
            .into_iter()
            .map(|(k, v)| (k.to_string(), v.to_string()))
            .collect(),
        };
        let secrets = vec!["pa\"ss\\word-with-quotes".to_string(), "5432".to_string()];
        let payload = recorded_payload(&job, &secrets);

        assert!(!payload.contains("word-with-quotes"), "{payload}");
        assert!(!payload.contains("5432"), "{payload}");
        // What isn't a secret is kept, and it is still the job's JSON.
        let back: serde_json::Value = serde_json::from_str(&payload).unwrap();
        assert_eq!(back["type"], "service_exec");
        assert_eq!(back["env"]["SOURCE_PASSWORD"], "[redacted]");
        assert_eq!(back["command"], "pg_dump -h \"$SOURCE_HOST\" > /tmp/x");
        assert_eq!(back["timeout_secs"], 3600);
    }
}
