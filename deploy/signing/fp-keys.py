#!/usr/bin/env python3
"""Signing keys for the ServerPanel fork: activation keys and release signatures.

Run this on your own PC. The private keys stay in a folder on that PC
(default: ~/featherpanel-keys) and are never uploaded by this script.

  python fp-keys.py init                      create both key pairs once
  python fp-keys.py pubkeys                   show the public keys again
  python fp-keys.py issue FP-1A2B-3C4D-5E6F-7A8B --label "Kunde GmbH" [--days 365]
  python fp-keys.py inspect <activation key>  show what a key contains
  python fp-keys.py sign-release FILE...      (release workflow) write SHA256SUMS(.sig)

Only Python 3.9+ is needed; no packages have to be installed.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import re
import secrets
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ed25519  # noqa: E402

TOKEN_PREFIX = "FP1"
INSTALLATION_PATTERN = re.compile(r"^FP-[0-9A-F]{4}(?:-[0-9A-F]{4}){3}$")
KEY_NAMES = ("license", "release")


def b64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def b64url_decode(text: str) -> bytes:
    return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))


def key_dir(args) -> Path:
    return Path(args.dir).expanduser()


def load_seed(directory: Path, name: str) -> bytes:
    path = directory / f"{name}.key"
    if not path.is_file():
        sys.exit(f"Missing {path}. Run 'python fp-keys.py init' first.")
    seed = bytes.fromhex(path.read_text().strip())
    if len(seed) != 32:
        sys.exit(f"{path} is not a valid key file.")
    return seed


def cmd_init(args) -> None:
    directory = key_dir(args)
    directory.mkdir(parents=True, exist_ok=True)
    for name in KEY_NAMES:
        path = directory / f"{name}.key"
        if path.exists():
            print(f"{path} exists already and was kept.")
            continue
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "w") as handle:
            handle.write(secrets.token_bytes(32).hex() + "\n")
        print(f"Created {path}")
    print()
    cmd_pubkeys(args)
    print()
    print("Next steps:")
    print(f"  1. Back up the folder {directory} (e.g. on a USB stick). Never share it.")
    print("  2. In GitHub: Settings > Secrets and variables > Actions > New repository secret")
    print("     Name: RELEASE_SIGNING_KEY   Value: the content of release.key")
    print("  3. Send the two PUBLIC keys above to whoever builds the release.")
    print("  4. After the release: paste the content of license.key in your own panel under")
    print("     System > Activation > Issue activation keys. This PC stays your backup.")


def cmd_pubkeys(args) -> None:
    directory = key_dir(args)
    for name in KEY_NAMES:
        print(f"{name} public key: {ed25519.public_key(load_seed(directory, name)).hex()}")


def cmd_issue(args) -> None:
    installation = args.installation.strip().upper()
    if not INSTALLATION_PATTERN.fullmatch(installation):
        sys.exit("The installation ID looks like FP-1A2B-3C4D-5E6F-7A8B (shown on the panel's activation screen).")
    now = int(time.time())
    payload = {"v": 1, "kid": secrets.token_hex(8), "iid": installation, "iat": now}
    if args.label:
        payload["lbl"] = args.label.strip()[:80]
    if args.days:
        payload["exp"] = now + args.days * 86400
    encoded = b64url(json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode())
    signed = f"{TOKEN_PREFIX}.{encoded}".encode()
    signature = ed25519.sign(load_seed(key_dir(args), "license"), signed)
    token = f"{TOKEN_PREFIX}.{encoded}.{b64url(signature)}"
    print(f"Key ID (for revoking): {payload['kid']}")
    print(f"Installation: {installation}")
    if "exp" in payload:
        print("Valid until: " + time.strftime("%Y-%m-%d", time.gmtime(payload["exp"])))
    print()
    print(token)


def cmd_inspect(args) -> None:
    parts = args.key.strip().split(".")
    if len(parts) != 3 or parts[0] != TOKEN_PREFIX:
        sys.exit("This is not a per-installation activation key.")
    payload = json.loads(b64url_decode(parts[1]))
    print(json.dumps(payload, indent=2, ensure_ascii=False))
    directory = key_dir(args)
    if (directory / "license.key").is_file():
        public = ed25519.public_key(load_seed(directory, "license"))
        valid = ed25519.verify(public, f"{parts[0]}.{parts[1]}".encode(), b64url_decode(parts[2]))
        print("Signature: " + ("valid" if valid else "INVALID"))


def cmd_sign_release(args) -> None:
    secret = os.environ.get(args.key_env, "").strip()
    if not secret:
        sys.exit(f"The environment variable {args.key_env} is empty: add the RELEASE_SIGNING_KEY secret first.")
    seed = bytes.fromhex(secret)
    if args.expect_public and ed25519.public_key(seed).hex() != args.expect_public.strip().lower():
        sys.exit("RELEASE_SIGNING_KEY does not belong to the expected release public key. "
                 "Copy the content of release.key into the secret again.")
    lines = []
    for name in sorted(args.files, key=lambda item: Path(item).name):
        digest = hashlib.sha256()
        with open(name, "rb") as handle:
            for chunk in iter(lambda: handle.read(1024 * 1024), b""):
                digest.update(chunk)
        lines.append(f"{digest.hexdigest()}  {Path(name).name}\n")
    manifest = "".join(lines).encode()
    output = Path(args.output)
    (output / "SHA256SUMS").write_bytes(manifest)
    (output / "SHA256SUMS.sig").write_text(base64.b64encode(ed25519.sign(seed, manifest)).decode() + "\n")
    print(f"Signed {len(lines)} files with release key {ed25519.public_key(seed).hex()}")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--dir", default="~/featherpanel-keys", help="folder with the private keys")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("init").set_defaults(func=cmd_init)
    commands.add_parser("pubkeys").set_defaults(func=cmd_pubkeys)
    issue = commands.add_parser("issue")
    issue.add_argument("installation")
    issue.add_argument("--label", help="customer name, shown in the panel")
    issue.add_argument("--days", type=int, help="valid for this many days (default: no expiry)")
    issue.set_defaults(func=cmd_issue)
    inspect = commands.add_parser("inspect")
    inspect.add_argument("key")
    inspect.set_defaults(func=cmd_inspect)
    release = commands.add_parser("sign-release")
    release.add_argument("files", nargs="+")
    release.add_argument("--output", default=".")
    release.add_argument("--key-env", default="RELEASE_SIGNING_KEY")
    release.add_argument("--expect-public", help="fail unless the key matches this public key (hex)")
    release.set_defaults(func=cmd_sign_release)
    args = parser.parse_args()
    args.func(args)


if __name__ == "__main__":
    main()
