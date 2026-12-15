pub mod config;
pub mod daemon_conn;
pub mod internal;
pub mod panel;
pub mod registry;
pub mod replay;
pub mod ticket;
pub mod tls;

use std::sync::Arc;

use tokio::net::TcpListener;
use tokio::sync::{OwnedSemaphorePermit, Semaphore};
use tokio_rustls::TlsAcceptor;
use tokio_tungstenite::tungstenite::protocol::WebSocketConfig;
use tracing::warn;

use crate::panel::PanelClient;
use crate::registry::Registry;

const MAX_DAEMON_CONNECTIONS: usize = 512;
const MAX_INTERNAL_CONNECTIONS: usize = 128;

pub struct Context {
    pub panel: PanelClient,
    pub registry: Registry,
    pub secret: String,
}

pub(crate) fn websocket_config() -> WebSocketConfig {
    WebSocketConfig {
        max_message_size: Some(daemon_core::ws::MAX_MESSAGE_BYTES),
        max_frame_size: Some(daemon_core::ws::MAX_FRAME_BYTES),
        ..Default::default()
    }
}

fn accept_slot(slots: &Arc<Semaphore>) -> Option<OwnedSemaphorePermit> {
    slots.clone().try_acquire_owned().ok()
}

pub async fn run_listeners(
    daemons: TcpListener,
    internal: TcpListener,
    acceptor: TlsAcceptor,
    context: Arc<Context>,
) {
    let daemon_ctx = Arc::clone(&context);
    let daemon_slots = Arc::new(Semaphore::new(MAX_DAEMON_CONNECTIONS));
    let daemon_loop = tokio::spawn(async move {
        loop {
            match daemons.accept().await {
                Ok((tcp, peer)) => {
                    let Some(slot) = accept_slot(&daemon_slots) else {
                        warn!(%peer, "daemon connection limit reached; refusing connection");
                        continue;
                    };
                    let acceptor = acceptor.clone();
                    let ctx = Arc::clone(&daemon_ctx);
                    tokio::spawn(async move {
                        let _slot = slot;
                        daemon_conn::serve(tcp, peer, acceptor, ctx).await;
                    });
                }
                Err(e) => {
                    warn!(error = %e, "accept failed on the daemon listener");
                    tokio::time::sleep(std::time::Duration::from_millis(100)).await;
                }
            }
        }
    });

    let internal_slots = Arc::new(Semaphore::new(MAX_INTERNAL_CONNECTIONS));
    let internal_loop = tokio::spawn(async move {
        loop {
            match internal.accept().await {
                Ok((tcp, peer)) => {
                    let Some(slot) = accept_slot(&internal_slots) else {
                        warn!(%peer, "internal connection limit reached; refusing connection");
                        continue;
                    };
                    let ctx = Arc::clone(&context);
                    tokio::spawn(async move {
                        let _slot = slot;
                        if let Err(e) = internal::serve(tcp, peer, ctx).await {
                            warn!(%peer, error = %e, "internal request failed");
                        }
                    });
                }
                Err(e) => {
                    warn!(error = %e, "accept failed on the internal listener");
                    tokio::time::sleep(std::time::Duration::from_millis(100)).await;
                }
            }
        }
    });

    tokio::select! {
        r = daemon_loop => warn!(result = ?r, "daemon listener ended"),
        r = internal_loop => warn!(result = ?r, "internal listener ended"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn websocket_limits_are_explicit_and_protocol_sized() {
        let config = websocket_config();

        assert_eq!(
            config.max_message_size,
            Some(daemon_core::ws::MAX_MESSAGE_BYTES)
        );
        assert_eq!(
            config.max_frame_size,
            Some(daemon_core::ws::MAX_FRAME_BYTES)
        );
        assert!(config.max_message_size.unwrap() > 64 * 1024 * 1024);
    }

    #[tokio::test]
    async fn accept_slots_are_bounded() {
        let slots = Arc::new(Semaphore::new(1));
        let first = accept_slot(&slots).expect("first slot");
        assert!(accept_slot(&slots).is_none());
        drop(first);
        assert!(accept_slot(&slots).is_some());
    }
}
