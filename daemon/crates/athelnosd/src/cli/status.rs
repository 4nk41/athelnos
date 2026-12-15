use std::io::{Read, Write};
use std::time::Duration;

use daemon_core::Paths;

const SOCKET_IO_TIMEOUT: Duration = Duration::from_secs(2);

pub fn run(paths: Paths, json: bool) -> anyhow::Result<()> {
    let socket = paths.control_socket();
    let mut stream = std::os::unix::net::UnixStream::connect(&socket).map_err(|e| {
        anyhow::anyhow!("the daemon is not running or {} is not reachable ({e}). Try `systemctl status athelnosd`.", socket.display())
    })?;
    stream.set_read_timeout(Some(SOCKET_IO_TIMEOUT))?;
    stream.set_write_timeout(Some(SOCKET_IO_TIMEOUT))?;

    stream.write_all(b"status\n")?;
    let mut body = String::new();
    stream.read_to_string(&mut body).map_err(|e| {
        anyhow::anyhow!(
            "the daemon did not answer on {} within {:?} ({e})",
            socket.display(),
            SOCKET_IO_TIMEOUT
        )
    })?;

    if json {
        println!("{body}");
        return Ok(());
    }

    let status: serde_json::Value = serde_json::from_str(&body)?;
    let get = |k: &str| status.get(k).cloned().unwrap_or(serde_json::Value::Null);

    println!("athelnosd {}", get("version").as_str().unwrap_or("?"));
    println!(
        "  machine:     {}",
        get("machine_id").as_str().unwrap_or("?")
    );
    println!("  panel:       {}", get("panel").as_str().unwrap_or("?"));
    println!(
        "  connection:  {}",
        if get("connected").as_bool().unwrap_or(false) {
            format!("connected (protocol v{})", get("protocol_major"))
        } else {
            format!("reconnecting (attempt {})", get("reconnect_attempt"))
        }
    );
    println!("  uptime:      {}s", get("uptime_secs"));
    println!(
        "  jobs:        {} running, {} queued for the panel",
        get("running_jobs"),
        get("outbox")
    );
    println!("  managed:     {} services", get("managed_services"));
    println!(
        "  mode:        {}",
        get("mode").as_str().unwrap_or("managed")
    );
    println!(
        "  memory:      {} MB",
        get("rss_bytes").as_u64().unwrap_or(0) / (1024 * 1024)
    );
    println!("  audit log:   {}", paths.actions_log().display());

    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_stalled_status_socket_times_out() {
        let dir = tempfile::tempdir().unwrap();
        let paths = Paths::under(dir.path());
        std::fs::create_dir_all(&paths.run_dir).unwrap();
        let listener = std::os::unix::net::UnixListener::bind(paths.control_socket()).unwrap();
        std::thread::spawn(move || {
            if let Ok((stream, _)) = listener.accept() {
                std::thread::sleep(Duration::from_secs(5));
                drop(stream);
            }
        });

        let started = std::time::Instant::now();
        let error = run(paths, true).unwrap_err();

        assert!(started.elapsed() < Duration::from_secs(4));
        assert!(error.to_string().contains("did not answer"), "{error}");
    }
}
