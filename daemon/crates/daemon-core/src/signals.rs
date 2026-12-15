//! Process shutdown signals shared by the daemon and the gateway.

/// Wait for either `SIGINT` or `SIGTERM`. Both binaries use this so a
/// supervisor's stop signal and a terminal interrupt have the same path.
pub async fn shutdown_signal() {
    #[cfg(unix)]
    {
        use tokio::signal::unix::{signal, SignalKind};

        let mut term = signal(SignalKind::terminate()).expect("SIGTERM handler");
        let mut int = signal(SignalKind::interrupt()).expect("SIGINT handler");

        tokio::select! {
            _ = term.recv() => {}
            _ = int.recv() => {}
        }
    }

    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}

#[cfg(all(test, unix))]
mod tests {
    use std::time::Duration;

    use tokio::signal::unix::{signal, SignalKind};

    use super::shutdown_signal;

    #[tokio::test]
    async fn sigterm_completes_shutdown() {
        // Keep handlers installed in the test process before raising the
        // signal, so a race in task startup cannot terminate the test binary.
        let _int = signal(SignalKind::interrupt()).unwrap();
        let _term = signal(SignalKind::terminate()).unwrap();

        let wait = tokio::spawn(shutdown_signal());
        tokio::time::sleep(Duration::from_millis(100)).await;
        assert_eq!(unsafe { libc::raise(libc::SIGTERM) }, 0);

        tokio::time::timeout(Duration::from_secs(2), wait)
            .await
            .expect("SIGTERM should complete shutdown")
            .unwrap();
    }
}
