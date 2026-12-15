#!/usr/bin/env python3
"""Write the AthelnOS release handoff manifest for a main build.

The workflow supplies the image digest and size measurements. This script
reads both commits from Git, compares the documented panel environment keys,
and records whether the daemon tree changed since the baseline release.
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

REPOSITORY = "4nk41/athelnos"
ENV_ASSIGNMENT = re.compile(r"^(#\s*)?([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$")
VERSION_LINE = re.compile(r"^version\s*=\s*\"([^\"]+)\"", re.MULTILINE)
SHA256 = re.compile(r"^sha256:[0-9a-f]{64}$")


def git(root: Path, *args: str) -> str:
    result = subprocess.run(
        ["git", "-C", str(root), *args],
        check=False,
        capture_output=True,
        text=True,
    )
    if result.returncode != 0:
        raise ValueError(f"git {' '.join(args)} failed: {result.stderr.strip()}")
    return result.stdout


def resolve_commit(root: Path, ref: str) -> str:
    return git(root, "rev-parse", "--verify", f"{ref}^{{commit}}").strip()


def read_env(root: Path, commit: str) -> tuple[dict[str, dict[str, object]], str | None]:
    for path in ("panel/.env.example", ".env.example"):
        try:
            text = git(root, "show", f"{commit}:{path}")
        except ValueError:
            continue
        entries: dict[str, dict[str, object]] = {}
        for line in text.splitlines():
            match = ENV_ASSIGNMENT.match(line)
            if match is None:
                continue
            entries[match.group(2)] = {
                "value": match.group(3).strip(),
                "active": match.group(1) is None,
            }
        return entries, path
    return {}, None


def read_daemon(root: Path, commit: str) -> tuple[str | None, str | None]:
    try:
        tree = git(root, "rev-parse", "--verify", f"{commit}:daemon").strip()
    except ValueError:
        return None, None
    try:
        manifest = git(root, "show", f"{commit}:daemon/Cargo.toml")
    except ValueError:
        return tree, None
    workspace = manifest.split("[workspace.package]", 1)
    if len(workspace) != 2:
        return tree, None
    match = VERSION_LINE.search(workspace[1])
    return tree, match.group(1) if match else None


def compare_env(
    old: dict[str, dict[str, object]], new: dict[str, dict[str, object]]
) -> dict[str, object]:
    added = sorted(set(new) - set(old))
    removed = sorted(set(old) - set(new))
    changed = []
    for key in sorted(set(old) & set(new)):
        before, after = old[key], new[key]
        if before == after:
            continue
        changed.append(
            {
                "name": key,
                "from": before["value"],
                "to": after["value"],
                "from_active": before["active"],
                "to_active": after["active"],
            }
        )
    return {"added": added, "changed": changed, "removed": removed}


def positive_int(value: str) -> int:
    number = int(value)
    if number <= 0:
        raise argparse.ArgumentTypeError("must be greater than zero")
    return number


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source-ref", required=True)
    parser.add_argument("--baseline-ref", required=True)
    parser.add_argument("--image-ref", required=True)
    parser.add_argument("--image-digest", required=True)
    parser.add_argument("--compressed-size", required=True, type=positive_int)
    parser.add_argument("--uncompressed-size", required=True, type=positive_int)
    parser.add_argument("--output", required=True, type=Path)
    args = parser.parse_args()

    root = Path(git(Path.cwd(), "rev-parse", "--show-toplevel").strip())
    source_commit = resolve_commit(root, args.source_ref)
    baseline_commit = resolve_commit(root, args.baseline_ref)

    if re.fullmatch(r"[0-9a-f]{40}", args.source_ref) is None:
        parser.error("source-ref must be a full lowercase commit SHA")
    if not SHA256.fullmatch(args.image_digest):
        parser.error("image-digest must be a sha256: digest")
    if f":{source_commit}" not in args.image_ref:
        parser.error("image-ref must be tagged with the source commit SHA")

    current_env, current_env_path = read_env(root, source_commit)
    baseline_env, baseline_env_path = read_env(root, baseline_commit)
    env_changes = compare_env(baseline_env, current_env)
    daemon_tree, daemon_version = read_daemon(root, source_commit)
    baseline_daemon_tree, baseline_daemon_version = read_daemon(root, baseline_commit)

    if baseline_daemon_tree is None:
        daemon_required = True
        daemon_reason = "baseline release has no daemon tree"
    elif daemon_tree != baseline_daemon_tree:
        daemon_required = True
        daemon_reason = "daemon source differs from the baseline release"
    else:
        daemon_required = False
        daemon_reason = "daemon source is unchanged from the baseline release"

    manifest = {
        "schema_version": 1,
        "product": "AthelnOS",
        "source": {
            "repository": REPOSITORY,
            "ref": "main",
            "commit": source_commit,
        },
        "image": {
            "reference": args.image_ref,
            "platform": "linux/amd64",
            "digest": args.image_digest,
            "compressed_size_bytes": args.compressed_size,
            "uncompressed_size_bytes": args.uncompressed_size,
        },
        "env_example": {
            "baseline_ref": args.baseline_ref,
            "baseline_commit": baseline_commit,
            "baseline_path": baseline_env_path,
            "current_path": current_env_path,
            **env_changes,
        },
        "athelnosd": {
            "update_required": daemon_required,
            "reason": daemon_reason,
            "version": daemon_version,
            "tree": daemon_tree,
            "baseline_version": baseline_daemon_version,
            "baseline_tree": baseline_daemon_tree,
            "baseline_commit": baseline_commit,
        },
    }

    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    print(args.output)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (ValueError, OSError) as error:
        print(f"release manifest: {error}", file=sys.stderr)
        raise SystemExit(1)
