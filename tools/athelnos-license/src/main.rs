use std::collections::{BTreeMap, BTreeSet};
use std::env;
use std::fs::{self, OpenOptions};
use std::io::{Read, Write};
use std::os::unix::fs::{MetadataExt, OpenOptionsExt, PermissionsExt};
use std::path::{Path, PathBuf};
use std::str;
use std::time::{SystemTime, UNIX_EPOCH};

use anyhow::{bail, Context, Result};
use base64::{engine::general_purpose::URL_SAFE_NO_PAD, Engine as _};
use ed25519_dalek::{Signature, Signer, SigningKey, VerifyingKey};
use rand::rngs::OsRng;
use rand::RngCore;
use serde_json::{json, Map, Value};
use uuid::Uuid;
use zeroize::Zeroizing;

const PREFIX: &str = "ATHELNOS1";
const DEFAULT_KID: &str = "operator-1";
const MAX_TOKEN_BYTES: usize = 4096;
const MAX_SEATS: u64 = 1_000_000;

struct ParsedToken {
    kid: String,
    signing_input: String,
    payload: Vec<u8>,
    signature: Vec<u8>,
}

fn main() {
    let args = env::args().skip(1).collect::<Vec<_>>();
    if let Err(error) = run(args) {
        eprintln!("error: {error}");
        std::process::exit(1);
    }
}

fn run(args: Vec<String>) -> Result<()> {
    let (command, rest) = args
        .split_first()
        .context("usage: athelnos-license <keygen|issue|verify|inspect> ...")?;

    match command.as_str() {
        "keygen" => cmd_keygen(rest),
        "issue" => cmd_issue(rest),
        "verify" => cmd_verify(rest),
        "inspect" => cmd_inspect(rest),
        _ => bail!("unknown command: use keygen, issue, verify or inspect"),
    }
}

fn cmd_keygen(args: &[String]) -> Result<()> {
    let options = parse_options(args, &["--key"])?;
    let key_path = PathBuf::from(required(&options, "--key")?);
    create_seed_file(&key_path)
}

fn cmd_issue(args: &[String]) -> Result<()> {
    let options = parse_options(
        args,
        &[
            "--key",
            "--install-id",
            "--seats",
            "--expires-at",
            "--customer",
            "--kid",
        ],
    )?;

    let key_path = PathBuf::from(required(&options, "--key")?);
    let install_id = required(&options, "--install-id")?;
    validate_canonical_uuid(install_id).context("invalid --install-id")?;

    let seats = parse_u64(required(&options, "--seats")?, "--seats")?;
    if !(2..=MAX_SEATS).contains(&seats) {
        bail!("--seats must be between 2 and {MAX_SEATS}");
    }

    let now = unix_now()?;
    let expires_at = match options.get("--expires-at") {
        Some(raw) => {
            let value = parse_u64(raw, "--expires-at")?;
            if value <= now || value > 253_402_300_799 {
                bail!("--expires-at must be after the current time");
            }
            Some(value)
        }
        None => None,
    };

    let customer = match options.get("--customer") {
        Some(value) => {
            validate_customer(value).context("invalid --customer")?;
            Some(value.clone())
        }
        None => None,
    };

    let kid = options
        .get("--kid")
        .cloned()
        .unwrap_or_else(|| DEFAULT_KID.to_string());
    validate_kid(&kid).context("invalid --kid")?;

    let seed = read_seed(&key_path)?;
    let signing_key = SigningKey::from_bytes(&seed);

    let mut payload = Map::new();
    payload.insert("v".to_string(), json!(1));
    payload.insert("product".to_string(), json!("athelnos"));
    payload.insert("license_id".to_string(), json!(Uuid::new_v4().to_string()));
    payload.insert("install_id".to_string(), json!(install_id));
    payload.insert("seats".to_string(), json!(seats));
    payload.insert("iat".to_string(), json!(now));
    if let Some(value) = expires_at {
        payload.insert("exp".to_string(), json!(value));
    }
    if let Some(value) = customer {
        payload.insert("customer".to_string(), json!(value));
    }

    let payload_bytes =
        serde_json::to_vec(&Value::Object(payload)).context("serialize license payload")?;
    let payload_segment = URL_SAFE_NO_PAD.encode(&payload_bytes);
    let signing_input = format!("{PREFIX}.{kid}.{payload_segment}");
    let signature = signing_key.sign(signing_input.as_bytes());
    let signature_segment = URL_SAFE_NO_PAD.encode(signature.to_bytes());
    let token = format!("{signing_input}.{signature_segment}");

    if token.len() > MAX_TOKEN_BYTES {
        bail!("token exceeds {MAX_TOKEN_BYTES} bytes");
    }

    println!("{token}");
    Ok(())
}

fn cmd_verify(args: &[String]) -> Result<()> {
    let options = parse_options(args, &["--public-key", "--install-id", "--token", "--kid"])?;

    let public_hex = required(&options, "--public-key")?;
    let public_bytes = hex::decode(public_hex).context("public key must be hex")?;
    if public_bytes.len() != 32 {
        bail!("public key must be exactly 32 bytes");
    }
    let mut key_array = [0u8; 32];
    key_array.copy_from_slice(&public_bytes);
    let verifying_key = VerifyingKey::from_bytes(&key_array).context("invalid public key")?;

    let install_id = required(&options, "--install-id")?;
    validate_canonical_uuid(install_id).context("invalid --install-id")?;

    let token = required(&options, "--token")?;
    let expected_kid = options.get("--kid").map_or(DEFAULT_KID, String::as_str);

    let parsed = parse_token(token, true)?;
    if parsed.kid != expected_kid {
        bail!("token kid does not match --kid");
    }

    let signature =
        Signature::from_slice(&parsed.signature).context("signature must be 64 bytes")?;
    verifying_key
        .verify_strict(parsed.signing_input.as_bytes(), &signature)
        .context("signature verification failed")?;

    let payload_text =
        str::from_utf8(&parsed.payload).context("license payload is not valid UTF-8")?;
    let value = parse_payload(payload_text)?;
    validate_payload(&value, install_id, unix_now()?)?;

    println!(
        "{}",
        serde_json::to_string(&value).context("serialize license payload")?
    );
    Ok(())
}

fn cmd_inspect(args: &[String]) -> Result<()> {
    eprintln!("Unverified payload. Use verify before trusting any field.");
    let options = parse_options(args, &["--token"])?;
    let token = required(&options, "--token")?;
    let parsed = parse_token(token, false)?;

    let payload_text =
        str::from_utf8(&parsed.payload).context("license payload is not valid UTF-8")?;
    let value = parse_payload(payload_text)?;

    println!(
        "{}",
        serde_json::to_string(&value).context("serialize license payload")?
    );
    Ok(())
}

fn parse_payload(payload_text: &str) -> Result<Value> {
    reject_duplicate_json_keys(payload_text)?;
    serde_json::from_str(payload_text).context("license payload is not valid JSON")
}

struct JsonFrame {
    is_object: bool,
    keys: BTreeSet<String>,
    expect_key: bool,
}

fn reject_duplicate_json_keys(json: &str) -> Result<()> {
    let bytes = json.as_bytes();
    let mut frames: Vec<JsonFrame> = Vec::new();
    let mut index = 0;

    while index < bytes.len() {
        match bytes[index] {
            b'"' => {
                let start = index;
                index += 1;
                while index < bytes.len() {
                    match bytes[index] {
                        b'\\' => index = (index + 2).min(bytes.len()),
                        b'"' => {
                            index += 1;
                            break;
                        }
                        _ => index += 1,
                    }
                }

                if let Some(frame) = frames.last_mut() {
                    if frame.is_object && frame.expect_key {
                        let key: String = serde_json::from_str(&json[start..index])
                            .context("license payload key is not a valid JSON string")?;
                        if !frame.keys.insert(key) {
                            bail!("license payload contains duplicate JSON key");
                        }
                        frame.expect_key = false;
                    }
                }
            }
            b'{' => {
                frames.push(JsonFrame {
                    is_object: true,
                    keys: BTreeSet::new(),
                    expect_key: true,
                });
                index += 1;
            }
            b'[' => {
                frames.push(JsonFrame {
                    is_object: false,
                    keys: BTreeSet::new(),
                    expect_key: false,
                });
                index += 1;
            }
            b'}' | b']' => {
                frames.pop();
                index += 1;
            }
            b',' => {
                if let Some(frame) = frames.last_mut() {
                    if frame.is_object {
                        frame.expect_key = true;
                    }
                }
                index += 1;
            }
            b':' => {
                if let Some(frame) = frames.last_mut() {
                    if frame.is_object {
                        frame.expect_key = false;
                    }
                }
                index += 1;
            }
            _ => index += 1,
        }
    }

    Ok(())
}

fn create_seed_file(path: &Path) -> Result<()> {
    if path.as_os_str().is_empty() {
        bail!("key path must not be empty");
    }

    let mut seed = Zeroizing::new([0u8; 32]);
    OsRng.fill_bytes(&mut *seed);

    let mut file = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .custom_flags(libc::O_NOFOLLOW | libc::O_CLOEXEC)
        .open(path)
        .with_context(|| format!("create key {}", path.display()))?;
    file.set_permissions(fs::Permissions::from_mode(0o600))
        .context("set key permissions")?;
    file.write_all(&*seed).context("write key")?;
    file.sync_all().context("sync key")?;

    let signing_key = SigningKey::from_bytes(&seed);
    let public_key = signing_key.verifying_key().to_bytes();

    println!("{}", hex::encode(public_key));
    Ok(())
}

fn read_seed(path: &Path) -> Result<Zeroizing<[u8; 32]>> {
    let mut file = OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NOFOLLOW | libc::O_CLOEXEC | libc::O_NONBLOCK)
        .open(path)
        .with_context(|| format!("open key {}", path.display()))?;

    let metadata = file.metadata().context("stat key")?;
    if !metadata.is_file() {
        bail!("key must be a regular file");
    }
    if metadata.mode() & 0o7777 != 0o600 || metadata.nlink() != 1 {
        bail!("insecure key permissions: key must be mode 0600");
    }
    if metadata.len() != 32 {
        bail!("key file must contain exactly 32 raw bytes");
    }

    let mut seed = Zeroizing::new([0u8; 32]);
    file.read_exact(&mut *seed).context("read key")?;
    Ok(seed)
}

fn parse_token(token: &str, require_signature_length: bool) -> Result<ParsedToken> {
    if token.len() > MAX_TOKEN_BYTES {
        bail!("token exceeds {MAX_TOKEN_BYTES} bytes");
    }

    let parts = token.split('.').collect::<Vec<_>>();
    if parts.len() != 4 {
        bail!("token must have four dot-separated segments");
    }
    if parts[0] != PREFIX {
        bail!("unsupported token prefix");
    }

    validate_kid(parts[1]).context("invalid token kid")?;
    let payload = decode_canonical(parts[2]).context("invalid payload encoding")?;
    let signature = decode_canonical(parts[3]).context("invalid signature encoding")?;
    if require_signature_length && signature.len() != 64 {
        bail!("signature must be exactly 64 bytes");
    }

    Ok(ParsedToken {
        kid: parts[1].to_string(),
        signing_input: format!("{PREFIX}.{}.{}", parts[1], parts[2]),
        payload,
        signature,
    })
}

fn decode_canonical(segment: &str) -> Result<Vec<u8>> {
    let decoded = URL_SAFE_NO_PAD
        .decode(segment)
        .context("invalid unpadded base64url")?;
    if URL_SAFE_NO_PAD.encode(&decoded) != segment {
        bail!("base64url value is not canonical and unpadded");
    }
    Ok(decoded)
}

fn validate_payload(value: &Value, expected_install_id: &str, now: u64) -> Result<()> {
    let object = value
        .as_object()
        .context("license payload must be a JSON object")?;

    for key in object.keys() {
        match key.as_str() {
            "v" | "product" | "license_id" | "install_id" | "seats" | "iat" | "exp"
            | "customer" => {}
            _ => bail!("license payload contains an unexpected field"),
        }
    }

    if object.get("v").and_then(Value::as_u64) != Some(1) {
        bail!("license payload v must be the integer 1");
    }

    if object.get("product").and_then(Value::as_str) != Some("athelnos") {
        bail!("license payload product must be athelnos");
    }

    let license_id = object
        .get("license_id")
        .and_then(Value::as_str)
        .context("license payload is missing license_id")?;
    validate_canonical_uuid(license_id).context("invalid license_id")?;

    let install_id = object
        .get("install_id")
        .and_then(Value::as_str)
        .context("license payload is missing install_id")?;
    validate_canonical_uuid(install_id).context("invalid install_id")?;
    if install_id != expected_install_id {
        bail!("license payload install_id does not match --install-id");
    }

    let seats = object
        .get("seats")
        .and_then(Value::as_u64)
        .context("license payload is missing seats")?;
    if !(2..=MAX_SEATS).contains(&seats) {
        bail!("license payload seats must be between 2 and {MAX_SEATS}");
    }

    let iat = object
        .get("iat")
        .and_then(Value::as_u64)
        .context("license payload is missing iat")?;
    if iat == 0 || iat > now {
        bail!("license payload iat must be a positive Unix time not in the future");
    }

    if let Some(exp_value) = object.get("exp") {
        let exp = exp_value
            .as_u64()
            .context("license payload exp must be an integer")?;
        if exp <= iat || exp > 253_402_300_799 {
            bail!("license payload exp must be after iat");
        }
        if exp <= now {
            bail!("license token has expired");
        }
    }

    if let Some(customer_value) = object.get("customer") {
        let customer = customer_value
            .as_str()
            .context("license payload customer must be a string")?;
        validate_customer(customer).context("invalid license payload customer")?;
    }

    Ok(())
}

fn validate_kid(kid: &str) -> Result<()> {
    let bytes = kid.as_bytes();
    if bytes.is_empty() || bytes.len() > 32 {
        bail!("kid must be 1 to 32 characters");
    }
    if !bytes
        .iter()
        .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || *byte == b'-')
    {
        bail!("kid may only contain lowercase letters, digits, and hyphens");
    }
    Ok(())
}

fn validate_customer(customer: &str) -> Result<()> {
    let length = customer.len();
    if length == 0 || length > 160 {
        bail!("customer must be 1 to 160 bytes");
    }
    if customer.trim().is_empty() {
        bail!("customer must not be blank");
    }
    Ok(())
}

fn validate_canonical_uuid(value: &str) -> Result<()> {
    let parsed = Uuid::parse_str(value).context("invalid UUID")?;
    if parsed.hyphenated().to_string() != value {
        bail!("UUID must be lowercase canonical form");
    }
    Ok(())
}

fn unix_now() -> Result<u64> {
    let seconds = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .context("system clock is before the Unix epoch")?
        .as_secs();
    if seconds == 0 {
        bail!("system clock is before the Unix epoch");
    }
    Ok(seconds)
}

fn parse_u64(raw: &str, option: &str) -> Result<u64> {
    raw.parse::<u64>()
        .with_context(|| format!("{option} must be an unsigned integer"))
}

fn parse_options(args: &[String], allowed: &[&str]) -> Result<BTreeMap<String, String>> {
    let mut options = BTreeMap::new();
    let mut index = 0;

    while index < args.len() {
        let argument = &args[index];
        if !argument.starts_with("--") {
            bail!("unexpected argument");
        }

        let (name, inline_value) = match argument.split_once('=') {
            Some((name, value)) => (name, Some(value.to_string())),
            None => (argument.as_str(), None),
        };
        if !allowed.contains(&name) {
            bail!("unknown option");
        }

        let value = match inline_value {
            Some(value) => value,
            None => {
                index += 1;
                args.get(index)
                    .with_context(|| format!("missing value for {name}"))?
                    .clone()
            }
        };

        if options.insert(name.to_string(), value).is_some() {
            bail!("duplicate option {name}");
        }
        index += 1;
    }

    Ok(options)
}

fn required<'a>(options: &'a BTreeMap<String, String>, name: &str) -> Result<&'a str> {
    options
        .get(name)
        .map(String::as_str)
        .with_context(|| format!("missing required option {name}"))
}
