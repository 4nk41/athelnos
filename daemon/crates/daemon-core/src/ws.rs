//! Limits shared by every WebSocket endpoint in the control path.

/// A 64 MiB file write becomes roughly 85 MiB once JSON and base64 encode
/// it, so the message ceiling covers that worst case without falling back
/// to tungstenite's unrelated 64 MiB default.
pub const MAX_MESSAGE_BYTES: usize = 96 * 1024 * 1024;

/// The largest single frame accepted on a control WebSocket. Kept in step
/// with the message ceiling because a legal file-write message is one frame.
pub const MAX_FRAME_BYTES: usize = MAX_MESSAGE_BYTES;
