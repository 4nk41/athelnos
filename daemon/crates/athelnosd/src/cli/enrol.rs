use std::path::Path;

use daemon_core::{BuildInfo, Config, Paths};
use daemon_http::Trust;
use daemon_identity::{enrol, Identity, KeyMaterial};
use daemon_uninstall::{Artifact, Manifest};

use super::{require_root, runtime};

pub const UNIT_NAME: &str = "athelnosd.service";

pub fn unit_file(binary: &Path) -> String {
    unit_file_for_root(binary, None)
}

pub fn unit_file_for_root(binary: &Path, root: Option<&Path>) -> String {
    let docs = if daemon_core::links::DOCS_URL.is_empty() {
        daemon_core::links::REPOSITORY_URL
    } else {
        daemon_core::links::DOCS_URL
    };
    let invoke = match root {
        Some(root) => format!("{} --root {} run", binary.display(), root.display()),
        None => format!("{} run", binary.display()),
    };
    format!(
        "[Unit]\nDescription=AthelnOS daemon\nDocumentation={}\nAfter=network-online.target\nWants=network-online.target\n\n[Service]\nType=simple\nExecStart={}\nRestart=always\nRestartSec=5\nTimeoutStopSec=90\nKillMode=mixed\nLimitNOFILE=65536\nEnvironment=ATHELNOS_LOG=info\n\n[Install]\nWantedBy=multi-user.target\n",
        docs,
        invoke
    )
}

fn validate_args(panel: &str, token: &str) -> anyhow::Result<()> {
    let parsed = url::Url::parse(panel)
        .map_err(|_| anyhow::anyhow!("--panel must be a valid https:// URL (got {panel})"))?;
    if parsed.scheme() != "https" || parsed.host_str().is_none() {
        anyhow::bail!("--panel must be an https:// URL (got {panel})");
    }
    if token.trim().is_empty() {
        anyhow::bail!("--token must not be empty; copy the full install command from the panel");
    }
    Ok(())
}

fn ensure_binary(paths: &Paths, source: &Path) -> anyhow::Result<()> {
    if paths.binary.is_file() {
        return Ok(());
    }
    if paths.binary.exists() {
        anyhow::bail!("{} exists but is not a file", paths.binary.display());
    }
    if let Some(parent) = paths.binary.parent() {
        std::fs::create_dir_all(parent).map_err(|e| {
            anyhow::anyhow!(
                "could not create the binary directory {}: {e}",
                parent.display()
            )
        })?;
    }
    std::fs::copy(source, &paths.binary).map_err(|e| {
        anyhow::anyhow!(
            "could not install the daemon binary at {}: {e}",
            paths.binary.display()
        )
    })?;
    set_mode(&paths.binary, 0o755);
    Ok(())
}

pub fn run(
    paths: Paths,
    token: &str,
    panel: &str,
    panel_ca: Option<&Path>,
    dry_run: bool,
) -> anyhow::Result<()> {
    validate_args(panel, token)?;
    require_root("enrolment")?;

    // Read first, so a wrong file stops here with nothing changed.
    let pinned = panel_ca
        .map(|path| -> anyhow::Result<(Vec<u8>, Trust)> {
            let pem = std::fs::read(path).map_err(|e| {
                anyhow::anyhow!("could not read the panel's CA at {}: {e}", path.display())
            })?;
            let trust = Trust::pinned_pem(&pem)
                .map_err(|_| anyhow::anyhow!("{} isn't a CA certificate (PEM)", path.display()))?;
            Ok((pem, trust))
        })
        .transpose()?;

    println!("AthelnOS daemon {} enrolment", BuildInfo::current().version);
    println!();
    println!("This will:");
    println!("  1. check this machine can run the daemon");
    println!(
        "  2. generate a private key in {} (it never leaves this machine)",
        paths.config_dir.display()
    );
    println!("  3. ask {panel} for a certificate using your one-time token");
    if let Some(path) = panel_ca {
        println!("     (trusting only the panel CA in {})", path.display());
    }
    println!("  4. install and start {UNIT_NAME}");
    println!("  5. run a first read-only scan of what is running here");
    println!();

    let facts = daemon_telemetry::gather_facts();

    if !cfg!(target_os = "linux") {
        anyhow::bail!(
            "the daemon runs on Linux only (this is {})",
            std::env::consts::OS
        );
    }

    if facts.init_system != "systemd" {
        anyhow::bail!("systemd was not found (/run/systemd/system). The daemon needs systemd to stay running; other init systems are not supported yet.");
    }

    if Identity::exists(&paths) {
        anyhow::bail!("this machine is already enrolled ({}). Run `athelnosd disconnect` first to enrol it somewhere else.", paths.config_file().display());
    }

    if let Some(free) = free_bytes(paths.state_dir.parent().unwrap_or(Path::new("/"))) {
        if free < 512 * 1024 * 1024 {
            anyhow::bail!("only {} MB free on the root filesystem; the daemon needs at least 512 MB for state, job workspaces, and backup staging.", free / (1024 * 1024));
        }
    }

    println!(
        "  machine: {} ({} {}, {}, {} cores, {} GB RAM)",
        facts.hostname,
        facts.os,
        facts.os_version,
        facts.arch,
        facts.cpu_cores,
        facts.memory_bytes / (1024 * 1024 * 1024)
    );

    if dry_run {
        println!("\nDry run: stopping here. Nothing was changed.");
        return Ok(());
    }

    for (dir, mode) in paths.owned_directories() {
        std::fs::create_dir_all(&dir)?;
        set_mode(&dir, mode);
    }

    let key = KeyMaterial::generate()?;
    println!("  generated keypair");

    let rt = runtime()?;
    let trust = pinned
        .as_ref()
        .map_or(Trust::WebPki, |(_, trust)| trust.clone());
    let (answer, identity) = rt.block_on(enrol(
        panel,
        trust,
        token,
        &key,
        &facts.hostname,
        BuildInfo::current().version,
        &facts,
    ))?;
    identity.save(&paths)?;
    // Later calls straight to the panel (the release feed) trust it too.
    match &pinned {
        Some((pem, _)) => {
            std::fs::write(paths.panel_ca(), pem)?;
            println!("  pinned the panel's CA in {}", paths.panel_ca().display());
        }
        None => {
            let _ = std::fs::remove_file(paths.panel_ca());
        }
    }

    let host = answer.panel_host.clone().unwrap_or_else(|| {
        panel
            .trim_start_matches("https://")
            .trim_end_matches('/')
            .to_string()
    });
    let mut config = Config::new(host, answer.machine_id.clone());
    config.machine.label = answer.label.clone();
    // What the workspace decided for its machines holds from the first
    // start: no scan or log line goes out that it said no to.
    if let Some(settings) = answer.settings.clone() {
        let applied = crate::settings::apply(&mut config, settings);
        if !applied.is_empty() {
            println!("  settings from the panel: {}", applied.join(", "));
        }
    }
    config.save(&paths.config_file())?;
    println!("  enrolled as machine {}", answer.machine_id);

    if paths.is_rooted() {
        let source = std::env::current_exe().map_err(|e| {
            anyhow::anyhow!("could not find the running athelnosd binary to install: {e}")
        })?;
        ensure_binary(&paths, &source)?;
    }
    let unit_path = paths.systemd_unit();
    if let Some(parent) = unit_path.parent() {
        std::fs::create_dir_all(parent)?;
    }
    let unit_contents = if paths.is_rooted() {
        unit_file_for_root(&paths.binary, paths.root())
    } else {
        unit_file(&paths.binary)
    };
    std::fs::write(&unit_path, unit_contents)?;
    Manifest::record(
        &paths.manifest_file(),
        Artifact::SystemdUnit {
            name: UNIT_NAME.into(),
        },
    )?;

    if paths.is_rooted() {
        println!(
            "  {UNIT_NAME} written to {} (not started under --root)",
            unit_path.display()
        );
    } else {
        run_quiet("systemctl", &["daemon-reload"])?;
        run_quiet("systemctl", &["enable", "--now", UNIT_NAME])?;
        println!("  {UNIT_NAME} enabled and started");
    }

    println!();
    println!("Done. The machine will show as connected in the panel within a few seconds,");
    if config.discovery.enabled {
        println!("and its first service scan will follow.");
    } else {
        println!("Discovery is off for this machine, so nothing is scanned until it's turned on.");
    }
    println!();
    println!("  status:    athelnosd status");
    println!("  audit log: {}", paths.actions_log().display());
    println!("  remove:    athelnosd uninstall --yes");

    Ok(())
}

fn run_quiet(program: &str, args: &[&str]) -> anyhow::Result<()> {
    let out = std::process::Command::new(program)
        .args(args)
        .output()
        .map_err(|e| anyhow::anyhow!("could not run {program}: {e}"))?;

    if !out.status.success() {
        anyhow::bail!(
            "{program} {} failed: {}",
            args.join(" "),
            String::from_utf8_lossy(&out.stderr).trim()
        );
    }

    Ok(())
}

fn set_mode(path: &Path, mode: u32) {
    use std::os::unix::fs::PermissionsExt;
    let _ = std::fs::set_permissions(path, std::fs::Permissions::from_mode(mode));
}

fn free_bytes(dir: &Path) -> Option<u64> {
    use std::ffi::CString;
    use std::os::unix::ffi::OsStrExt;

    let c_path = CString::new(dir.as_os_str().as_bytes()).ok()?;
    let mut stat: libc::statvfs = unsafe { std::mem::zeroed() };

    (unsafe { libc::statvfs(c_path.as_ptr(), &mut stat) } == 0)
        .then(|| stat.f_bavail as u64 * stat.f_frsize as u64)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_rooted_unit_rebases_its_path_and_passes_the_root() {
        let paths = Paths::under(Path::new("/tmp/sandbox"));
        let unit = unit_file_for_root(&paths.binary, paths.root());

        assert!(
            unit.contains("ExecStart=/tmp/sandbox/usr/local/bin/athelnosd --root /tmp/sandbox run")
        );
        if daemon_core::links::DOCS_URL.is_empty() {
            assert!(unit.contains("Documentation=https://github.com/4nk41/athelnos\n"));
        }
        assert_eq!(
            paths.systemd_unit(),
            Path::new("/tmp/sandbox/etc/systemd/system/athelnosd.service")
        );
        assert!(!unit_file(&paths.binary).contains("--root"));
    }

    #[test]
    fn bad_panel_urls_and_empty_tokens_are_refused_before_any_state() {
        let dir = tempfile::tempdir().unwrap();
        let paths = Paths::under(dir.path());

        for (panel, token) in [
            ("http://panel.example", "token"),
            ("not a url", "token"),
            ("https://", "token"),
            ("https://panel.example", "  "),
        ] {
            assert!(validate_args(panel, token).is_err(), "{panel:?} {token:?}");
            assert!(run(paths.clone(), token, panel, None, false).is_err());
            assert!(!paths.config_dir.exists());
            assert!(!paths.state_dir.exists());
        }
        assert!(validate_args("https://panel.example:8443", "token").is_ok());
    }

    #[test]
    fn a_rooted_enrol_installs_the_binary_at_the_rebased_path() {
        let dir = tempfile::tempdir().unwrap();
        let paths = Paths::under(dir.path());
        let source = dir.path().join("source-athelnosd");
        std::fs::write(&source, b"fake daemon").unwrap();

        ensure_binary(&paths, &source).unwrap();

        assert_eq!(std::fs::read(&paths.binary).unwrap(), b"fake daemon");
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            assert_eq!(
                std::fs::metadata(&paths.binary)
                    .unwrap()
                    .permissions()
                    .mode()
                    & 0o777,
                0o755
            );
        }
        ensure_binary(&paths, &source).unwrap();
    }
}
