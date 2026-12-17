import base64
import hashlib
import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("fork_ed25519", HERE / "ed25519.py")
ed25519 = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ed25519)


def run(*args, env=None):
    return subprocess.run([sys.executable, "-I", str(HERE / "fp-keys.py"), *args], check=True,
                          capture_output=True, text=True, env=env).stdout


class FpKeysTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.keys = Path(self.temp.name) / "keys"

    def test_init_creates_private_keys_once(self):
        run("--dir", str(self.keys), "init")
        first = (self.keys / "license.key").read_text()
        run("--dir", str(self.keys), "init")
        self.assertEqual((self.keys / "license.key").read_text(), first)
        if os.name == "posix":
            self.assertEqual((self.keys / "release.key").stat().st_mode & 0o777, 0o600)

    def test_issued_key_is_signed_for_the_installation(self):
        run("--dir", str(self.keys), "init")
        token = run("--dir", str(self.keys), "issue", "fp-aaaa-bbbb-cccc-dddd", "--label", "Kunde", "--days", "30")
        token = token.strip().splitlines()[-1]
        prefix, payload, signature = token.split(".")
        claims = json.loads(base64.urlsafe_b64decode(payload + "=" * (-len(payload) % 4)))
        self.assertEqual(claims["iid"], "FP-AAAA-BBBB-CCCC-DDDD")
        self.assertEqual(claims["lbl"], "Kunde")
        self.assertGreater(claims["exp"], claims["iat"])
        public = ed25519.public_key(bytes.fromhex((self.keys / "license.key").read_text().strip()))
        self.assertTrue(ed25519.verify(public, f"{prefix}.{payload}".encode(),
                                       base64.urlsafe_b64decode(signature + "=" * (-len(signature) % 4))))

    def test_invalid_installation_id_is_refused(self):
        run("--dir", str(self.keys), "init")
        with self.assertRaises(subprocess.CalledProcessError):
            run("--dir", str(self.keys), "issue", "not-an-id")

    def test_sign_release_writes_a_verifiable_manifest(self):
        out = Path(self.temp.name)
        (out / "b.tar.gz").write_bytes(b"bbb")
        (out / "a.tar.gz").write_bytes(b"aaa")
        seed = bytes(range(32))
        run("sign-release", "--output", str(out), str(out / "b.tar.gz"), str(out / "a.tar.gz"),
            env=dict(os.environ, RELEASE_SIGNING_KEY=seed.hex()))
        manifest = (out / "SHA256SUMS").read_bytes()
        self.assertEqual(manifest.decode().splitlines(), [
            hashlib.sha256(b"aaa").hexdigest() + "  a.tar.gz",
            hashlib.sha256(b"bbb").hexdigest() + "  b.tar.gz",
        ])
        signature = base64.b64decode((out / "SHA256SUMS.sig").read_text())
        self.assertTrue(ed25519.verify(ed25519.public_key(seed), manifest, signature))

    def test_sign_release_refuses_a_key_for_another_public_key(self):
        env = dict(os.environ, RELEASE_SIGNING_KEY=bytes(range(32)).hex())
        with self.assertRaises(subprocess.CalledProcessError):
            run("sign-release", "--output", self.temp.name, "--expect-public", "00" * 32, __file__, env=env)
        run("sign-release", "--output", self.temp.name, "--expect-public",
            ed25519.public_key(bytes(range(32))).hex(), __file__, env=env)

    def test_sign_release_fails_without_the_secret(self):
        env = {k: v for k, v in os.environ.items() if k != "RELEASE_SIGNING_KEY"}
        with self.assertRaises(subprocess.CalledProcessError):
            run("sign-release", "--output", self.temp.name, __file__, env=env)


if __name__ == "__main__":
    unittest.main()
