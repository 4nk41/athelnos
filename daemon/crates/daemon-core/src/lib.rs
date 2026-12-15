pub mod buildinfo;
pub mod config;
pub mod error_reports;
pub mod ipmask;
pub mod links;
pub mod logskip;
pub mod paths;
pub mod redact;
#[cfg(unix)]
pub mod safefs;
pub mod signals;
pub mod ws;

pub use buildinfo::BuildInfo;
pub use config::Config;
pub use paths::Paths;

/// The start of `value`, at most `max` bytes and never inside a character.
pub fn short(value: &str, max: usize) -> &str {
    let mut end = value.len().min(max);
    while !value.is_char_boundary(end) {
        end -= 1;
    }
    &value[..end]
}
