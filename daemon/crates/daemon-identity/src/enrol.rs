use daemon_core::Paths;
use daemon_http::{Client, HttpError, Trust};
use daemon_protocol::MachineFacts;
use serde::{Deserialize, Serialize};
use thiserror::Error;

use crate::keys::{Identity, KeyMaterial};

#[derive(Debug, Error)]
pub enum EnrolError {
    #[error(transparent)]
    Network(#[from] HttpError),
    #[error("could not trust the panel's certificate. If the panel is on its own certificate (like on a home network), copy the full install command from the panel again: it checks that certificate first")]
    Untrusted(#[source] HttpError),
    #[error("the panel's certificate isn't signed by the CA this machine was given (--panel-ca); copy the install command from the panel again")]
    NotPinnedCa(#[source] HttpError),
    #[error(
        "the enrolment token has expired; create a new one in the panel (tokens last 15 minutes)"
    )]
    TokenExpired,
    #[error("the enrolment token was already used; create a new one in the panel")]
    TokenUsed,
    #[error("the enrolment token was not recognised; copy the full command from the panel again")]
    TokenInvalid,
    #[error("machine_limit: no server seats available. Ask the panel operator to free a seat or update the license before retrying enrolment")]
    MachineLimit,
    #[error("the panel refused this machine: {0}")]
    Refused(String),
    #[error("the panel answered with HTTP {status}: {body}")]
    Unexpected { status: u16, body: String },
    #[error("the panel's answer was missing {0}")]
    Incomplete(&'static str),
    #[error(transparent)]
    Identity(#[from] crate::keys::IdentityError),
}

#[derive(Debug, Serialize)]
pub struct EnrolRequest<'a> {
    pub token: &'a str,
    pub csr: &'a str,
    pub daemon_version: &'a str,
    pub protocol_majors: &'a [u16],
    pub facts: &'a MachineFacts,
}

#[derive(Debug, Deserialize)]
pub struct EnrolResponse {
    pub machine_id: String,
    pub certificate: String,
    pub ca: String,
    #[serde(default)]
    pub panel_host: Option<String>,
    #[serde(default)]
    pub label: Option<String>,
    /// What the panel decided for this machine (logs, discovery, updates),
    /// written into its config before the daemon first starts.
    #[serde(default)]
    pub settings: Option<daemon_protocol::MachineSettings>,
}

#[derive(Debug, Deserialize)]
struct ErrorBody {
    #[serde(default)]
    error: String,
    #[serde(default)]
    code: String,
}

impl ErrorBody {
    fn refusal(self, status: u16) -> EnrolError {
        match (status, self.code.as_str()) {
            (403 | 409, "machine_limit") => EnrolError::MachineLimit,
            (410, _) | (_, "token_expired") => EnrolError::TokenExpired,
            (409, _) | (_, "token_used") => EnrolError::TokenUsed,
            (404, _) | (_, "token_invalid") => EnrolError::TokenInvalid,
            _ => EnrolError::Refused(if self.error.is_empty() {
                "no reason given".into()
            } else {
                self.error
            }),
        }
    }
}

/// How calls straight to the panel (not the gateway) check its certificate:
/// against the CA pinned at enrolment when there is one, else the public
/// web PKI.
pub fn panel_trust(paths: &Paths) -> Result<Trust, HttpError> {
    match std::fs::read(paths.panel_ca()) {
        Ok(pem) => Trust::pinned_pem(&pem),
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(Trust::WebPki),
        Err(e) => Err(e.into()),
    }
}

pub async fn enrol(
    panel_url: &str,
    trust: Trust,
    token: &str,
    key: &KeyMaterial,
    hostname: &str,
    daemon_version: &str,
    facts: &MachineFacts,
) -> Result<(EnrolResponse, Identity), EnrolError> {
    let csr = key.certificate_request("pending", hostname)?;
    let pinned = matches!(trust, Trust::Pinned(_));
    let client = Client::new(trust, format!("athelnosd/{daemon_version} (enrol)"));
    let request = EnrolRequest {
        token,
        csr: &csr,
        daemon_version,
        protocol_majors: daemon_protocol::SUPPORTED_MAJORS,
        facts,
    };

    let response = client
        .post_json(
            &format!("{}/api/daemon/enrol", panel_url.trim_end_matches('/')),
            &request,
        )
        .await
        .map_err(|e| match e {
            HttpError::Tls { .. } if pinned => EnrolError::NotPinnedCa(e),
            HttpError::Tls { .. } => EnrolError::Untrusted(e),
            e => EnrolError::Network(e),
        })?;

    match response.status {
        200 | 201 => {}
        401 | 403 | 404 | 409 | 410 => {
            let body: ErrorBody = response.json().unwrap_or(ErrorBody {
                error: response.text(),
                code: String::new(),
            });

            return Err(body.refusal(response.status));
        }
        status => {
            return Err(EnrolError::Unexpected {
                status,
                body: response.text(),
            })
        }
    }

    let answer: EnrolResponse = response
        .json()
        .map_err(|_| EnrolError::Incomplete("a JSON body"))?;

    if answer.certificate.trim().is_empty() {
        return Err(EnrolError::Incomplete("a certificate"));
    }

    if answer.ca.trim().is_empty() {
        return Err(EnrolError::Incomplete("the CA certificate"));
    }

    if answer.machine_id.trim().is_empty() {
        return Err(EnrolError::Incomplete("a machine id"));
    }

    let identity = Identity {
        key_pem: key.private_key_pem(),
        cert_pem: answer.certificate.clone(),
        ca_pem: answer.ca.clone(),
    };

    identity.cert_chain_der()?;
    identity.ca_der()?;

    Ok((answer, identity))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn capacity_refusal_is_actionable_without_echoing_panel_data() {
        for status in [403, 409] {
            let body: ErrorBody =
                serde_json::from_str(r#"{"code":"machine_limit","error":"private detail"}"#)
                    .unwrap();
            let error = body.refusal(status);
            assert!(matches!(error, EnrolError::MachineLimit));
            assert!(error.to_string().contains("free a seat"));
            assert!(!error.to_string().contains("private detail"));
        }
    }

    #[test]
    fn legacy_token_errors_still_work() {
        let refusal = |status| {
            serde_json::from_str::<ErrorBody>("{}")
                .unwrap()
                .refusal(status)
        };
        assert!(matches!(refusal(410), EnrolError::TokenExpired));
        assert!(matches!(refusal(409), EnrolError::TokenUsed));
        assert!(matches!(refusal(404), EnrolError::TokenInvalid));
    }

    #[test]
    fn network_errors_do_not_repeat_their_cause() {
        let error = EnrolError::Network(HttpError::Connect {
            host: "panel.example".into(),
            port: 18281,
            source: std::io::Error::new(std::io::ErrorKind::ConnectionRefused, "refused"),
        });
        let mut messages = vec![error.to_string()];
        let mut cause = std::error::Error::source(&error);
        while let Some(current) = cause {
            messages.push(current.to_string());
            cause = current.source();
        }
        assert_eq!(
            messages,
            vec![
                "could not reach panel.example on port 18281 (check outbound firewall rules)"
                    .to_string(),
                "refused".to_string()
            ]
        );
    }
}
