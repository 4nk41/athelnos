use std::path::Path;

use daemon_http::{Client, Trust};
use tracing::info;
use url::Url;

use crate::policy::Candidate;
use crate::rollback::Marker;
use crate::{verify, UpdateError};

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Installed {
    pub from: String,
    pub to: String,
    pub previous_binary: std::path::PathBuf,
}

pub async fn install(
    binary: &Path,
    state_dir: &Path,
    current_version: &str,
    candidate: &Candidate,
    panel_host: &str,
    panel_trust: impl FnOnce() -> Result<Trust, daemon_http::HttpError>,
    egress_ok: impl Fn(&str) -> bool,
) -> Result<Installed, UpdateError> {
    let host = host(&candidate.url)
        .ok_or_else(|| UpdateError::Refused(format!("{} is not an https URL", candidate.url)))?;

    if !egress_ok(&host) {
        return Err(UpdateError::Refused(format!(
            "{host} is not a release host this daemon will download from"
        )));
    }

    info!(version = %candidate.version, url = %candidate.url, "downloading release");

    // A release served by the panel is trusted the way the panel is:
    // through the CA pinned at enrolment, when there is one. A distinct
    // release host the panel allowed uses the public web PKI instead.
    let trust = match artifact_trust(&host, panel_host) {
        ArtifactTrust::Panel => panel_trust()?,
        ArtifactTrust::WebPki => Trust::WebPki,
    };
    let client = Client::new(trust, format!("athelnosd/{current_version} (update)"))
        .with_timeout(std::time::Duration::from_secs(600));
    let response = client.get(&candidate.url).await?;

    if response.status != 200 {
        return Err(UpdateError::Refused(format!(
            "release download answered HTTP {}",
            response.status
        )));
    }

    verify::verify(&response.body, &candidate.sha256, &candidate.signature)?;

    let staged = binary.with_extension("new");
    let previous = binary.with_extension("previous");

    write_executable(&staged, &response.body)?;

    if binary.exists() {
        std::fs::rename(binary, &previous)?;
    }
    std::fs::rename(&staged, binary)?;

    Marker {
        from: current_version.into(),
        to: candidate.version.clone(),
        installed_at: time::OffsetDateTime::now_utc().unix_timestamp(),
        attempts: 0,
    }
    .write(state_dir)?;

    info!(from = current_version, to = %candidate.version, "release installed; restarting to apply");

    Ok(Installed {
        from: current_version.into(),
        to: candidate.version.clone(),
        previous_binary: previous,
    })
}

fn write_executable(path: &Path, bytes: &[u8]) -> std::io::Result<()> {
    use std::io::Write;

    let mut file = std::fs::File::create(path)?;
    file.write_all(bytes)?;
    file.sync_all()?;

    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(path, std::fs::Permissions::from_mode(0o755))?;
    }

    Ok(())
}

/// Which certificate store checks a release artifact: the panel's own
/// pinned trust for an artifact served by the panel, else the web PKI for
/// a distinct release host the panel authorized.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum ArtifactTrust {
    Panel,
    WebPki,
}

fn artifact_trust(host: &str, panel_host: &str) -> ArtifactTrust {
    if host == panel_host {
        ArtifactTrust::Panel
    } else {
        ArtifactTrust::WebPki
    }
}

fn host(url: &str) -> Option<String> {
    let parsed = Url::parse(url).ok()?;
    if parsed.scheme() != "https" {
        return None;
    }
    parsed.host_str().map(str::to_string)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn extracts_hosts_from_https_urls_only_and_ignores_userinfo() {
        assert_eq!(
            host("https://releases.example.com/v1.2.0/athelnosd-linux-amd64").as_deref(),
            Some("releases.example.com")
        );
        assert_eq!(host("http://insecure/x"), None);
        assert_eq!(
            host("https://panel.example:secret@evil.example/athelnosd").as_deref(),
            Some("evil.example")
        );
        assert_eq!(
            host("https://allowed.example:8443@evil.example/athelnosd").as_deref(),
            Some("evil.example")
        );
    }

    #[tokio::test]
    async fn userinfo_cannot_mask_the_release_host() {
        let candidate = Candidate {
            version: "1.2.3".into(),
            url: "https://panel.example:secret@evil.example/athelnosd".into(),
            sha256: String::new(),
            signature: String::new(),
            channel: "stable".into(),
            min_from: None,
            notes_url: None,
        };
        let dir = tempfile::tempdir().unwrap();
        let trust_asked = std::cell::Cell::new(false);

        let refused = super::install(
            &dir.path().join("athelnosd"),
            dir.path(),
            "1.2.2",
            &candidate,
            "panel.example",
            || -> Result<Trust, daemon_http::HttpError> {
                trust_asked.set(true);
                Ok(Trust::WebPki)
            },
            |host| host == "panel.example",
        )
        .await
        .unwrap_err();

        assert!(matches!(refused, UpdateError::Refused(_)), "{refused}");
        assert!(refused.to_string().contains("evil.example"));
        assert!(!trust_asked.get(), "trust was resolved for a refused host");
    }

    #[test]
    fn a_release_from_the_panel_uses_the_panel_trust() {
        assert_eq!(
            super::artifact_trust("panel.example", "panel.example"),
            super::ArtifactTrust::Panel
        );
    }

    #[test]
    fn a_distinct_release_host_uses_the_web_pki() {
        assert_eq!(
            super::artifact_trust("releases.example.com", "panel.example"),
            super::ArtifactTrust::WebPki
        );
    }

    #[tokio::test]
    async fn an_unpermitted_release_host_is_refused_before_trust_or_download() {
        let candidate = Candidate {
            version: "1.2.3".into(),
            url: "https://evil.example/athelnosd".into(),
            sha256: String::new(),
            signature: String::new(),
            channel: "stable".into(),
            min_from: None,
            notes_url: None,
        };
        let dir = tempfile::tempdir().unwrap();
        let trust_asked = std::cell::Cell::new(false);

        let refused = super::install(
            &dir.path().join("athelnosd"),
            dir.path(),
            "1.2.2",
            &candidate,
            "panel.example",
            || -> Result<Trust, daemon_http::HttpError> {
                trust_asked.set(true);
                Ok(Trust::WebPki)
            },
            |_| false,
        )
        .await
        .unwrap_err();

        assert!(matches!(refused, UpdateError::Refused(_)), "{refused}");
        assert!(!trust_asked.get(), "trust was resolved for a refused host");
    }
}
