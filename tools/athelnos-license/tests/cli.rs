use std::fs::{self, OpenOptions};
use std::io::Write;
use std::os::unix::fs::{symlink, MetadataExt, OpenOptionsExt, PermissionsExt};
use std::path::{Path, PathBuf};
use std::process::{Command, Output};
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{SystemTime, UNIX_EPOCH};

use base64::{engine::general_purpose::URL_SAFE_NO_PAD, Engine as _};
use ed25519_dalek::{Signer, SigningKey};
use rand::rngs::OsRng;
use serde_json::{json, Value};
use uuid::Uuid;

const INSTALL: &str = "11111111-2222-4333-8444-555555555555";

static COUNTER: AtomicU64 = AtomicU64::new(0);

struct TempDir {
    path: PathBuf,
}

impl TempDir {
    fn new(label: &str) -> Self {
        let unique = COUNTER.fetch_add(1, Ordering::SeqCst);
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap()
            .as_nanos();
        let mut path = std::env::temp_dir();
        path.push(format!(
            "athelnos-license-{label}-{}-{nanos}-{unique}",
            std::process::id()
        ));
        fs::create_dir(&path).unwrap();
        fs::set_permissions(&path, fs::Permissions::from_mode(0o700)).unwrap();
        Self { path }
    }

    fn join(&self, name: &str) -> PathBuf {
        self.path.join(name)
    }
}

impl Drop for TempDir {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.path);
    }
}

fn binary() -> &'static str {
    env!("CARGO_BIN_EXE_athelnos-license")
}

fn run_ok(command: &mut Command) -> Output {
    let output = command.output().expect("run athelnos-license");
    assert!(
        output.status.success(),
        "expected success\nstdout:\n{}\nstderr:\n{}",
        String::from_utf8_lossy(&output.stdout),
        String::from_utf8_lossy(&output.stderr)
    );
    output
}

fn run_fail(command: &mut Command) -> Output {
    let output = command.output().expect("run athelnos-license");
    assert!(
        !output.status.success(),
        "expected failure but command succeeded\nstdout:\n{}\nstderr:\n{}",
        String::from_utf8_lossy(&output.stdout),
        String::from_utf8_lossy(&output.stderr)
    );
    output
}

fn create_key(dir: &TempDir) -> (PathBuf, String) {
    let key = dir.join("operator.key");
    let output = run_ok(Command::new(binary()).arg("keygen").arg("--key").arg(&key));
    let public_hex = String::from_utf8(output.stdout).unwrap().trim().to_string();
    (key, public_hex)
}

fn issue_command(key: &Path, install_id: &str, seats: &str) -> Command {
    let mut command = Command::new(binary());
    command
        .arg("issue")
        .arg("--key")
        .arg(key)
        .arg("--install-id")
        .arg(install_id)
        .arg("--seats")
        .arg(seats);
    command
}

fn issue_token(key: &Path, install_id: &str, seats: u64, extra: &[&str]) -> String {
    let mut command = issue_command(key, install_id, &seats.to_string());
    for argument in extra {
        command.arg(argument);
    }
    let output = run_ok(&mut command);
    String::from_utf8(output.stdout).unwrap().trim().to_string()
}

fn verify(public_hex: &str, install_id: &str, token: &str, extra: &[&str]) -> Command {
    let mut command = Command::new(binary());
    command
        .arg("verify")
        .arg("--public-key")
        .arg(public_hex)
        .arg("--install-id")
        .arg(install_id)
        .arg("--token")
        .arg(token);
    for argument in extra {
        command.arg(argument);
    }
    command
}

fn inspect(token: &str) -> Command {
    let mut command = Command::new(binary());
    command.args(["inspect", "--token", token]);
    command
}

fn now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .unwrap()
        .as_secs()
}

fn write_raw_key(path: &Path, seed: &[u8; 32]) {
    let mut file = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .open(path)
        .unwrap();
    file.write_all(seed).unwrap();
}

fn base_payload(install_id: &str, now: u64) -> Value {
    json!({
        "v": 1,
        "product": "athelnos",
        "license_id": Uuid::new_v4().to_string(),
        "install_id": install_id,
        "seats": 5,
        "iat": now.saturating_sub(1),
    })
}

fn sign_payload_text(signing_key: &SigningKey, kid: &str, payload: &str) -> String {
    let payload_segment = URL_SAFE_NO_PAD.encode(payload.as_bytes());
    let signing_input = format!("ATHELNOS1.{kid}.{payload_segment}");
    let signature = signing_key.sign(signing_input.as_bytes());
    format!(
        "{}.{}",
        signing_input,
        URL_SAFE_NO_PAD.encode(signature.to_bytes())
    )
}

fn sign_token(signing_key: &SigningKey, kid: &str, payload: &Value) -> String {
    let payload = serde_json::to_string(payload).unwrap();
    sign_payload_text(signing_key, kid, &payload)
}

#[test]
fn keygen_creates_raw_secure_key_and_refuses_overwrite() {
    let dir = TempDir::new("keygen");
    let (key, public_hex) = create_key(&dir);

    assert_eq!(public_hex.len(), 64);
    assert!(public_hex.bytes().all(|byte| byte.is_ascii_hexdigit()));

    let metadata = fs::metadata(&key).unwrap();
    assert_eq!(metadata.len(), 32);
    assert_eq!(metadata.mode() & 0o777, 0o600);

    let seed = fs::read(&key).unwrap();
    let seed_array: [u8; 32] = seed.as_slice().try_into().unwrap();
    let signing_key = SigningKey::from_bytes(&seed_array);
    assert_eq!(
        hex::encode(signing_key.verifying_key().to_bytes()),
        public_hex
    );

    run_fail(Command::new(binary()).arg("keygen").arg("--key").arg(&key));
    assert_eq!(fs::read(&key).unwrap(), seed);
}

#[test]
fn keygen_does_not_follow_symlinks() {
    let dir = TempDir::new("keygen-symlink");
    let target = dir.join("target.key");
    let link = dir.join("link.key");
    symlink(&target, &link).unwrap();

    run_fail(Command::new(binary()).arg("keygen").arg("--key").arg(&link));

    assert!(!target.exists());
    assert!(fs::symlink_metadata(&link)
        .unwrap()
        .file_type()
        .is_symlink());
}

#[test]
fn issue_and_verify_roundtrip() {
    let dir = TempDir::new("roundtrip");
    let (key, public_hex) = create_key(&dir);
    let token = issue_token(&key, INSTALL, 25, &[]);

    assert_eq!(token.split('.').count(), 4);
    assert!(token.starts_with("ATHELNOS1.operator-1."));
    assert!(token.len() <= 4096);

    let output = run_ok(&mut {
        let mut command = Command::new(binary());
        command
            .arg("verify")
            .arg("--public-key")
            .arg(&public_hex)
            .arg("--install-id")
            .arg(INSTALL)
            .arg("--token")
            .arg(&token);
        command
    });
    let payload: Value = serde_json::from_slice(&output.stdout).unwrap();

    assert_eq!(payload["v"], json!(1));
    assert_eq!(payload["product"], json!("athelnos"));
    assert_eq!(payload["install_id"], json!(INSTALL));
    assert_eq!(payload["seats"], json!(25));
    assert!(payload["iat"].as_u64().unwrap() > 0);
    assert!(payload.get("exp").is_none());
    assert!(payload.get("customer").is_none());

    let license_id = payload["license_id"].as_str().unwrap();
    assert_eq!(
        Uuid::parse_str(license_id)
            .unwrap()
            .hyphenated()
            .to_string(),
        license_id
    );
}

#[test]
fn issue_supports_custom_kid_customer_and_expiry() {
    let dir = TempDir::new("custom");
    let (key, public_hex) = create_key(&dir);
    let expires_at = (now() + 3600).to_string();
    let extras = [
        "--kid",
        "acme-7",
        "--expires-at",
        expires_at.as_str(),
        "--customer",
        "Acme, Inc.",
    ];
    let token = issue_token(&key, INSTALL, 42, &extras);

    assert!(token.starts_with("ATHELNOS1.acme-7."));

    let mut output = verify(&public_hex, INSTALL, &token, &["--kid", "acme-7"]);
    let output = run_ok(&mut output);
    let payload: Value = serde_json::from_slice(&output.stdout).unwrap();
    assert_eq!(payload["seats"], json!(42));
    assert_eq!(payload["customer"], json!("Acme, Inc."));
    assert_eq!(
        payload["exp"].as_u64().unwrap(),
        expires_at.parse::<u64>().unwrap()
    );

    run_fail(&mut verify(&public_hex, INSTALL, &token, &[]));
    run_fail(&mut verify(
        &public_hex,
        INSTALL,
        &token,
        &["--kid", "other-1"],
    ));
}

#[test]
fn inspect_does_not_verify_the_signature() {
    let dir = TempDir::new("inspect-untrusted");
    let (key, public_hex) = create_key(&dir);
    let token = issue_token(&key, INSTALL, 10, &[]);
    let parts = token.split('.').collect::<Vec<_>>();
    let bad_signature = URL_SAFE_NO_PAD.encode([0u8; 64]);
    let untrusted = format!("{}.{}.{}.{}", parts[0], parts[1], parts[2], bad_signature);

    let output = run_ok(&mut {
        let mut command = Command::new(binary());
        command.arg("inspect").arg("--token").arg(&untrusted);
        command
    });
    let payload: Value = serde_json::from_slice(&output.stdout).unwrap();
    assert_eq!(payload["install_id"], json!(INSTALL));
    assert_eq!(payload["seats"], json!(10));

    run_fail(&mut verify(&public_hex, INSTALL, &untrusted, &[]));
}

#[test]
fn verify_rejects_tampered_payload_but_inspect_reveals_it() {
    let dir = TempDir::new("tamper");
    let (key, public_hex) = create_key(&dir);
    let token = issue_token(&key, INSTALL, 10, &[]);
    let parts = token.split('.').collect::<Vec<_>>();

    let decoded = URL_SAFE_NO_PAD.decode(parts[2]).unwrap();
    let mut payload: Value = serde_json::from_slice(&decoded).unwrap();
    payload["seats"] = json!(999);
    let tampered_payload = URL_SAFE_NO_PAD.encode(serde_json::to_vec(&payload).unwrap());
    let tampered = format!(
        "{}.{}.{}.{}",
        parts[0], parts[1], tampered_payload, parts[3]
    );

    run_fail(&mut verify(&public_hex, INSTALL, &tampered, &[]));

    let output = run_ok(&mut {
        let mut command = Command::new(binary());
        command.arg("inspect").arg("--token").arg(&tampered);
        command
    });
    let inspected: Value = serde_json::from_slice(&output.stdout).unwrap();
    assert_eq!(inspected["seats"], json!(999));
}

#[test]
fn verify_rejects_noncanonical_base64_and_oversized_tokens() {
    let dir = TempDir::new("encoding");
    let (key, public_hex) = create_key(&dir);
    let token = issue_token(&key, INSTALL, 10, &[]);
    let parts = token.split('.').collect::<Vec<_>>();

    let padded = format!("{}.{}.{}=.{}", parts[0], parts[1], parts[2], parts[3]);
    run_fail(&mut verify(&public_hex, INSTALL, &padded, &[]));

    let padded_signature = format!("{}.{}.{}.{}=", parts[0], parts[1], parts[2], parts[3]);
    run_fail(&mut verify(&public_hex, INSTALL, &padded_signature, &[]));

    let oversized = "A".repeat(4097);
    run_fail(&mut verify(&public_hex, INSTALL, &oversized, &[]));
}

#[test]
fn issue_rejects_invalid_install_ids_seats_and_expiry() {
    let dir = TempDir::new("issue-validation");
    let (key, _) = create_key(&dir);

    run_fail(&mut issue_command(
        &key,
        "11111111-2222-4333-8444-55555555555A",
        "10",
    ));
    run_fail(&mut issue_command(&key, "not-a-uuid", "10"));

    for seats in ["1", "1000001", "not-a-number", "0"] {
        run_fail(&mut issue_command(&key, INSTALL, seats));
    }

    let past = now().saturating_sub(100).to_string();
    let mut command = issue_command(&key, INSTALL, "10");
    command.arg("--expires-at").arg(&past);
    run_fail(&mut command);

    let mut command = issue_command(&key, INSTALL, "10");
    command.arg("--expires-at").arg("0");
    run_fail(&mut command);

    let mut command = issue_command(&key, INSTALL, "10");
    command.arg("--kid").arg("Operator-1");
    run_fail(&mut command);

    let mut command = issue_command(&key, INSTALL, "10");
    command.arg("--customer").arg("   ");
    run_fail(&mut command);
}

#[test]
fn issue_rejects_insecure_key_permissions_and_symlinks() {
    let dir = TempDir::new("key-security");
    let (key, _) = create_key(&dir);

    fs::set_permissions(&key, fs::Permissions::from_mode(0o640)).unwrap();
    let output = run_fail(&mut issue_command(&key, INSTALL, "10"));
    assert!(String::from_utf8_lossy(&output.stderr).contains("permissions"));

    fs::set_permissions(&key, fs::Permissions::from_mode(0o600)).unwrap();

    let link = dir.join("linked.key");
    symlink(&key, &link).unwrap();
    run_fail(&mut issue_command(&link, INSTALL, "10"));
}

#[test]
fn issue_rejects_wrong_key_size_and_unreadable_keys() {
    let dir = TempDir::new("key-size");
    let short_key = dir.join("short.key");
    write_raw_key(&short_key, &[7u8; 32]);
    fs::write(&short_key, [7u8; 31]).unwrap();
    fs::set_permissions(&short_key, fs::Permissions::from_mode(0o600)).unwrap();
    run_fail(&mut issue_command(&short_key, INSTALL, "10"));

    let missing = dir.join("missing.key");
    run_fail(&mut issue_command(&missing, INSTALL, "10"));
}

#[test]
fn verify_rejects_wrong_public_key_and_malformed_inputs() {
    let dir_a = TempDir::new("wrong-key-a");
    let (key, _) = create_key(&dir_a);
    let token = issue_token(&key, INSTALL, 10, &[]);

    let dir_b = TempDir::new("wrong-key-b");
    let (_, other_public) = create_key(&dir_b);
    run_fail(&mut verify(&other_public, INSTALL, &token, &[]));

    run_fail(&mut verify("zz", INSTALL, &token, &[]));
    run_fail(&mut verify(&"00".repeat(32), INSTALL, &token, &[]));
    run_fail(&mut verify(
        &other_public,
        INSTALL,
        "ATHELNOS1.operator-1.e30",
        &[],
    ));
    run_fail(&mut verify(
        &other_public,
        INSTALL,
        "NOPE.operator-1.e30.AAAA",
        &[],
    ));

    run_fail(&mut inspect("ATHELNOS1.operator-1.e30"));
    run_fail(&mut inspect("NOPE.operator-1.e30.AAAA"));
}

#[test]
fn verify_rejects_tokens_with_invalid_payloads() {
    let signing_key = SigningKey::generate(&mut OsRng);
    let public_hex = hex::encode(signing_key.verifying_key().to_bytes());
    let timestamp = now();
    let base = base_payload(INSTALL, timestamp);
    let mut variants = Vec::new();

    let mut payload = base.clone();
    payload["v"] = json!(2);
    variants.push(payload);

    let mut payload = base.clone();
    payload["v"] = json!("1");
    variants.push(payload);

    let mut payload = base.clone();
    payload.as_object_mut().unwrap().remove("v");
    variants.push(payload);

    let mut payload = base.clone();
    payload["product"] = json!("other");
    variants.push(payload);

    let mut payload = base.clone();
    payload.as_object_mut().unwrap().remove("license_id");
    variants.push(payload);

    let mut payload = base.clone();
    payload["license_id"] = json!("11111111-2222-4333-8444-55555555555A");
    variants.push(payload);

    let mut payload = base.clone();
    payload["install_id"] = json!("22222222-3333-4444-8555-666666666666");
    variants.push(payload);

    let mut payload = base.clone();
    payload["seats"] = json!(1);
    variants.push(payload);

    let mut payload = base.clone();
    payload["seats"] = json!(1_000_001);
    variants.push(payload);

    let mut payload = base.clone();
    payload["extra"] = json!(true);
    variants.push(payload);

    let mut payload = base.clone();
    payload["iat"] = json!(timestamp + 3600);
    variants.push(payload);

    let mut payload = base.clone();
    payload["iat"] = json!(0);
    variants.push(payload);

    let mut payload = base.clone();
    payload["iat"] = json!(timestamp.saturating_sub(100));
    payload["exp"] = json!(timestamp.saturating_sub(1));
    variants.push(payload);

    let mut payload = base.clone();
    payload["iat"] = json!(timestamp.saturating_sub(100));
    payload["exp"] = json!(timestamp.saturating_sub(100));
    variants.push(payload);

    let mut payload = base.clone();
    payload["exp"] = json!("soon");
    variants.push(payload);

    let mut payload = base.clone();
    payload["customer"] = json!("");
    variants.push(payload);

    let mut payload = base.clone();
    payload["customer"] = json!("   ");
    variants.push(payload);

    let mut payload = base.clone();
    payload["customer"] = json!("x".repeat(161));
    variants.push(payload);

    for payload in variants {
        let token = sign_token(&signing_key, "operator-1", &payload);
        run_fail(&mut verify(&public_hex, INSTALL, &token, &[]));
    }
}

#[test]
fn verify_and_inspect_reject_duplicate_json_keys() {
    let signing_key = SigningKey::generate(&mut OsRng);
    let public_hex = hex::encode(signing_key.verifying_key().to_bytes());
    let timestamp = now();
    let base = serde_json::to_string(&base_payload(INSTALL, timestamp)).unwrap();
    let without_brace = &base[..base.len() - 1];

    for raw in [
        format!("{without_brace},\"seats\":999}}"),
        format!("{without_brace},\"se\\u0061ts\":999}}"),
    ] {
        let token = sign_payload_text(&signing_key, "operator-1", &raw);
        let output = run_fail(&mut verify(&public_hex, INSTALL, &token, &[]));
        assert!(String::from_utf8_lossy(&output.stderr).contains("duplicate JSON key"));

        let output = run_fail(&mut inspect(&token));
        assert!(String::from_utf8_lossy(&output.stderr).contains("duplicate JSON key"));
    }
}

#[test]
fn verify_accepts_a_valid_crafted_token() {
    let signing_key = SigningKey::generate(&mut OsRng);
    let public_hex = hex::encode(signing_key.verifying_key().to_bytes());
    let timestamp = now();
    let mut payload = base_payload(INSTALL, timestamp);
    payload["exp"] = json!(timestamp + 600);
    payload["customer"] = json!("Crafted Customer");
    let token = sign_token(&signing_key, "crafted-1", &payload);

    let output = run_ok(&mut verify(
        &public_hex,
        INSTALL,
        &token,
        &["--kid", "crafted-1"],
    ));
    let verified: Value = serde_json::from_slice(&output.stdout).unwrap();
    assert_eq!(verified["customer"], json!("Crafted Customer"));
    assert_eq!(verified["install_id"], json!(INSTALL));
}
