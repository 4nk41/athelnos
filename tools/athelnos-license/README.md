# athelnos-license

Standalone Rust CLI for issuing and checking offline AthelnOS license tokens.

The tool never contacts the network, never reads an operator key outside the path it
is given, and never prints a private seed. Keys and tokens are handled as opaque
files and strings. It is intentionally outside the daemon workspace and does not
modify the daemon.

## Token contract

```
ATHELNOS1.<kid>.<payload>.<signature>
```

- `kid` matches `[a-z0-9-]{1,32}`. `issue` defaults to `operator-1`.
- `payload` and `signature` are canonical, unpadded base64url.
- `payload` is UTF-8 JSON with exactly these fields:
  - `v`: integer `1`
  - `product`: `"athelnos"`
  - `license_id`: lowercase canonical UUID
  - `install_id`: lowercase canonical UUID
  - `seats`: integer from `2` through `1000000`
  - `iat`: positive Unix seconds, not in the future
  - `exp`: optional integer Unix seconds, after `iat` and after the current time
  - `customer`: optional string of 1 to 160 bytes, not blank
- `signature` is Ed25519 over the ASCII first three segments and dots:
  `ATHELNOS1.<kid>.<payload>`.
- The complete token is limited to 4096 bytes.

`verify` checks the signature, schema, install ID, `iat`, and `exp` before printing
the JSON payload. `inspect` only decodes the payload. **`inspect` output is
explicitly untrusted: it does not verify the signature and must not be used to make
authorization decisions.** Use `verify` for that.

## Offline build and checks

This crate is standalone. Run these from `tools/athelnos-license`, with the cached
toolchain configured by the caller:

```sh
cargo fmt -- --check
cargo test --offline
cargo clippy --offline --all-targets -- -D warnings
```

Build with `cargo build --offline --locked --release` on a trusted Unix operator machine. Keep an encrypted offline backup of the seed, separate from panel backups. Only the hex public key goes into `LicenseKeyring`. For rotation add a new key ID and public key to the panel first, then issue under that ID. Removing an old public key invalidates all licenses signed by it. There is no remote revocation.

## Key generation

Create a new raw 32-byte Ed25519 seed. The file is created with `create_new` and
mode `0600`; existing files and symlinks are refused. The seed is never printed.
The public key is printed as lowercase hex.

```sh
umask 077
mkdir -p "$HOME/.athelnos-issuer"
cargo run --offline -- keygen --key "$HOME/.athelnos-issuer/operator.key"
# stdout: <64 hex characters>
```

Store the key offline. Do not copy it into a repository, image, or logs. `issue`
rejects keys with group/other permissions and refuses to follow symlinks.

## Issue a license

```sh
cargo run --offline -- issue \
  --key "$HOME/.athelnos-issuer/operator.key" \
  --install-id 11111111-2222-4333-8444-555555555555 \
  --seats 25 \
  --expires-at 2051222400 \
  --customer "Acme, Inc." \
  --kid operator-1
```

- `--key`, `--install-id`, and `--seats` are required.
- `--expires-at`, `--customer`, and `--kid` are optional.
- `--expires-at` must be after the current time.
- `license_id` is generated fresh as a lowercase canonical UUID v4.
- The token is written to stdout. Only the token is written; diagnostics go to
  stderr and failures exit non-zero.

## Verify a license

```sh
cargo run --offline -- verify \
  --public-key <64 hex characters> \
  --install-id 11111111-2222-4333-8444-555555555555 \
  --token «redacted-secret» \
  --kid operator-1
```

`--kid` defaults to `operator-1` and must match the token. On success, the
verified JSON payload is printed to stdout. The token's `install_id` must match
`--install-id`.

## Inspect an untrusted token

```sh
cargo run --offline -- inspect --token «redacted-secret»
```

`inspect` prints the decoded JSON payload without checking the signature or the
semantic fields. Treat the result as attacker-controlled data. It is useful for
support triage only.

## Operational runbook

1. Generate the operator key on a trusted machine:
   `athelnos-license keygen --key /secure/operator.key`.
2. Record the public key from stdout in `panel/app/Support/Licensing/LicenseKeyring.php` before distributing the panel.
   Never transfer the private key to a fleet host.
3. Issue a license with the customer's installation UUID and seat count. Deliver
   only the token (stdout) to the customer.
4. On the operator machine, verify with the recorded public key, the expected install
   UUID, and the token. Reject anything that exits non-zero. The installation administrator pastes the token into Settings › License. The panel verifies it again independently.
5. If a token expires, issue a new one with a new `--expires-at`. Expiry and `iat`
   are evaluated against the current system clock.
6. For diagnostics, use `inspect` only. Never accept its output as proof of a
   valid license.
7. Back up the private key with restrictive permissions. Losing it means tokens
   must be reissued with a new public key. A leaked key means replacing the public
   key and reissuing affected licenses.

## Failure behavior

All commands print a short sanitized error to stderr and exit non-zero on failure.
They do not print private key material, and malformed or oversized tokens are
rejected without panicking. Tests use ephemeral temporary keys only; no operator
key is required.
